<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper around the Google Search Console Search Analytics API.
 * All requests use a service-account access token from GscAuthService.
 */
class GscApiClient
{
    private const BASE_URL = 'https://www.googleapis.com/webmasters/v3';

    public function __construct(private GscAuthService $auth) {}

    /**
     * Query the Search Analytics API.
     *
     * @param  array{startDate: string, endDate: string, dimensions: array, rowLimit?: int, startRow?: int} $payload
     * @return array{rows: array, responseAggregationType?: string}
     */
    public function querySearchAnalytics(GscSetting $setting, array $payload): array
    {
        $token    = $this->auth->getAccessToken($setting);
        $siteUrl  = rawurlencode($setting->site_url);

        $response = Http::withToken($token)
            ->timeout(30)
            ->post(self::BASE_URL . "/sites/{$siteUrl}/searchAnalytics/query", $payload);

        $this->assertSuccess($response, 'searchAnalytics/query');

        return $response->json() ?? [];
    }

    /**
     * Retrieve the sitemap list for the site.
     */
    public function listSitemaps(GscSetting $setting): array
    {
        $token   = $this->auth->getAccessToken($setting);
        $siteUrl = rawurlencode($setting->site_url);

        $response = Http::withToken($token)
            ->timeout(15)
            ->get(self::BASE_URL . "/sites/{$siteUrl}/sitemaps");

        $this->assertSuccess($response, 'sitemaps/list');

        return $response->json('sitemap') ?? [];
    }

    /**
     * Inspect a single URL via the URL Inspection API.
     */
    public function inspectUrl(GscSetting $setting, string $pageUrl): array
    {
        $token = $this->auth->getAccessToken($setting);

        $response = Http::withToken($token)
            ->timeout(15)
            ->post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
                'inspectionUrl' => $pageUrl,
                'siteUrl'       => $setting->site_url,
            ]);

        $this->assertSuccess($response, 'urlInspection/inspect');

        return $response->json('inspectionResult') ?? [];
    }

    /**
     * Submit (or re-submit) a sitemap to Google Search Console.
     * Endpoint: PUT /sites/{siteUrl}/sitemaps/{feedpath}
     * Returns true on success, throws on error.
     *
     * Uses the write-scope token (webmasters, not webmasters.readonly).
     * A readonly token causes HTTP 403 "insufficient authentication scopes".
     */
    public function submitSitemap(GscSetting $setting, string $sitemapUrl): bool
    {
        $token    = $this->auth->getWriteAccessToken($setting);
        $siteUrl  = rawurlencode($setting->site_url);
        $feedPath = rawurlencode($sitemapUrl);

        // GSC PUT /sitemaps/{feedpath} must have NO request body.
        // Http::put($url) sends [] serialised as JSON by default → HTTP 400.
        // send('PUT', …) bypasses the bodyFormat/json pipeline entirely.
        $response = Http::withToken($token)
            ->timeout(15)
            ->send('PUT', self::BASE_URL . "/sites/{$siteUrl}/sitemaps/{$feedPath}");

        // GSC returns 204 No Content on success
        if ($response->status() === 204 || $response->successful()) {
            return true;
        }

        $error = $response->json('error.message') ?? $response->body();
        throw new \RuntimeException("GSC sitemap submit error: {$error} (HTTP {$response->status()})");
    }

    /**
     * Get the status of a previously submitted sitemap.
     */
    public function getSitemapStatus(GscSetting $setting, string $sitemapUrl): array
    {
        $token    = $this->auth->getAccessToken($setting);
        $siteUrl  = rawurlencode($setting->site_url);
        $feedPath = rawurlencode($sitemapUrl);

        $response = Http::withToken($token)
            ->timeout(15)
            ->get(self::BASE_URL . "/sites/{$siteUrl}/sitemaps/{$feedPath}");

        $this->assertSuccess($response, 'sitemaps/get');

        return $response->json() ?? [];
    }

    private function assertSuccess(Response $response, string $endpoint): void
    {
        if (!$response->successful()) {
            $error = $response->json('error.message') ?? $response->body();
            throw new \RuntimeException("GSC API error ({$endpoint}): {$error}");
        }
    }
}
