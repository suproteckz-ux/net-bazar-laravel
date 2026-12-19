<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use App\Models\SitemapSubmissionLog;
use Illuminate\Support\Facades\Log;

class SitemapSubmissionService
{
    public function __construct(private GscApiClient $client) {}

    /**
     * Submit the main sitemap index to Google Search Console.
     * Records the result in sitemap_submission_logs.
     */
    public function submitIndex(bool $isAuto = false): SitemapSubmissionLog
    {
        $sitemapUrl = rtrim(config('netbazar.contact.site_url'), '/') . '/sitemap.xml';

        return $this->submitUrl($sitemapUrl, $isAuto);
    }

    /**
     * Submit a specific sitemap URL.
     */
    public function submitUrl(string $sitemapUrl, bool $isAuto = false): SitemapSubmissionLog
    {
        $log = SitemapSubmissionLog::create([
            'sitemap_url' => $sitemapUrl,
            'status'      => 'pending',
            'is_auto'     => $isAuto,
        ]);

        $gsc = GscSetting::active();

        if (!$gsc) {
            $log->update([
                'status'           => 'failed',
                'http_code'        => null,
                'response_message' => 'GSC не настроен — нет активного подключения.',
                'submitted_at'     => now(),
            ]);
            return $log;
        }

        try {
            $this->client->submitSitemap($gsc, $sitemapUrl);

            $log->update([
                'status'           => 'submitted',
                'http_code'        => 204,
                'response_message' => 'Sitemap успешно отправлен в Google Search Console.',
                'submitted_at'     => now(),
            ]);

            Log::info('Sitemap submitted to GSC', ['url' => $sitemapUrl, 'auto' => $isAuto]);

        } catch (\RuntimeException $e) {
            $msg  = $e->getMessage();
            $code = null;
            if (preg_match('/HTTP (\d+)/', $msg, $m)) {
                $code = (int) $m[1];
            }

            $log->update([
                'status'           => 'failed',
                'http_code'        => $code,
                'response_message' => mb_substr($msg, 0, 500),
                'submitted_at'     => now(),
            ]);

            Log::warning('Sitemap submission to GSC failed', ['url' => $sitemapUrl, 'error' => $msg]);
        }

        return $log;
    }

    /**
     * Get the latest submission log entry.
     */
    public static function latestLog(): ?SitemapSubmissionLog
    {
        return SitemapSubmissionLog::orderByDesc('id')->first();
    }
}
