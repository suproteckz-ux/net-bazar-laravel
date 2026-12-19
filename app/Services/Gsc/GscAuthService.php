<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fetches OAuth2 access tokens for a Google service account using JWT.
 * Does NOT require the google/auth SDK — uses PHP's built-in OpenSSL + Laravel HTTP.
 *
 * Two token flavours:
 *  - read-only  (getAccessToken)      → webmasters.readonly  — for analytics, listing sitemaps
 *  - read-write (getWriteAccessToken) → webmasters           — for sitemap submission (PUT)
 *
 * Each flavour has its own cache entry so a cached readonly token is never
 * reused for a write operation, which would result in HTTP 403.
 */
class GscAuthService
{
    private const TOKEN_ENDPOINT  = 'https://oauth2.googleapis.com/token';
    private const SCOPE_READONLY  = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const SCOPE_READWRITE = 'https://www.googleapis.com/auth/webmasters';
    private const GRANT_TYPE      = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    /** Read-only token — for search analytics, sitemap listing, URL inspection. */
    public function getAccessToken(GscSetting $setting): string
    {
        return Cache::remember('gsc_access_token_' . $setting->id, 3300, function () use ($setting) {
            return $this->fetchFreshToken($setting, self::SCOPE_READONLY);
        });
    }

    /**
     * Full-access token — required for sitemap submission (PUT) and other write operations.
     * Cached under a separate key so it is never confused with the readonly token.
     */
    public function getWriteAccessToken(GscSetting $setting): string
    {
        return Cache::remember('gsc_write_token_' . $setting->id, 3300, function () use ($setting) {
            return $this->fetchFreshToken($setting, self::SCOPE_READWRITE);
        });
    }

    private function fetchFreshToken(GscSetting $setting, string $scope): string
    {
        $keyData = $setting->decryptKeyJson();

        $jwt = $this->buildSignedJwt(
            $keyData['client_email'],
            $keyData['private_key'],
            $scope,
        );

        $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
            'grant_type' => self::GRANT_TYPE,
            'assertion'  => $jwt,
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                'GSC token request failed: ' . $response->body()
            );
        }

        return $response->json('access_token')
            ?? throw new \RuntimeException('GSC: missing access_token in response');
    }

    private function buildSignedJwt(string $clientEmail, string $privateKey, string $scope): string
    {
        $now = time();

        $header = $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64url(json_encode([
            'iss'   => $clientEmail,
            'scope' => $scope,
            'aud'   => self::TOKEN_ENDPOINT,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $unsigned = "{$header}.{$claims}";

        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new \RuntimeException('GSC: invalid private key in service account JSON');
        }

        $signature = '';
        if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('GSC: failed to sign JWT');
        }

        return $unsigned . '.' . $this->base64url($signature);
    }

    private function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
