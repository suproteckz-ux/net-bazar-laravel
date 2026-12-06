<?php

namespace App\Services\Gsc;

use App\Models\GscSetting;
use App\Models\GscSyncLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Imports Search Console data for a configured property.
 * Supports initial import (up to 16 months) and incremental (last N days).
 */
class GscSyncService
{
    private const GSC_MAX_MONTHS  = 16;
    private const INCREMENTAL_DAYS = 5;
    private const ROW_LIMIT        = 25000;
    private const LOCK_TTL         = 7200; // 2 hours

    public function __construct(
        private GscApiClient $api,
        private GscUrlResolver $urlResolver,
    ) {}

    public function runInitialSync(GscSetting $setting, int $months = self::GSC_MAX_MONTHS): GscSyncLog
    {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subMonths($months)->toDateString();

        return $this->runSync($setting, $dateFrom, $dateTo, 'initial');
    }

    public function runIncrementalSync(GscSetting $setting): GscSyncLog
    {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subDays(self::INCREMENTAL_DAYS)->toDateString();

        return $this->runSync($setting, $dateFrom, $dateTo, 'incremental');
    }

    /**
     * Standalone page+query sync for data recovery.
     * Called by GscSyncPageQueries artisan command.
     */
    public function runPageQuerySync(GscSetting $setting, int $months = self::GSC_MAX_MONTHS): GscSyncLog
    {
        $dateTo   = Carbon::today()->subDays(2)->toDateString();
        $dateFrom = Carbon::today()->subMonths($months)->toDateString();

        $lock = Cache::lock('gsc_pq_sync_' . $setting->id, self::LOCK_TTL);
        if (!$lock->get()) {
            return GscSyncLog::create([
                'gsc_setting_id' => $setting->id,
                'type'           => 'page_query',
                'status'         => 'failed',
                'date_from'      => $dateFrom,
                'date_to'        => $dateTo,
                'started_at'     => now(),
                'completed_at'   => now(),
                'error_message'  => 'page+query sync already running',
            ]);
        }

        $log = GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => 'page_query',
            'status'         => 'running',
            'date_from'      => $dateFrom,
            'date_to'        => $dateTo,
            'started_at'     => now(),
        ]);

        try {
            $rows = $this->syncPageQueries($setting, $dateFrom, $dateTo);
            $log->update(['status' => 'completed', 'rows_imported' => $rows, 'completed_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('GSC page+query sync failed', ['error' => $e->getMessage()]);
            $log->update(['status' => 'failed', 'error_message' => $e->getMessage(), 'completed_at' => now()]);
        } finally {
            $lock->release();
        }

        return $log->fresh();
    }

    private function runSync(GscSetting $setting, string $dateFrom, string $dateTo, string $type): GscSyncLog
    {
        $lock = Cache::lock('gsc_sync_' . $setting->id, self::LOCK_TTL);

        if (!$lock->get()) {
            return GscSyncLog::create([
                'gsc_setting_id' => $setting->id,
                'type'           => $type,
                'status'         => 'failed',
                'date_from'      => $dateFrom,
                'date_to'        => $dateTo,
                'started_at'     => now(),
                'completed_at'   => now(),
                'error_message'  => 'Синхронизация уже выполняется для этого GSC-ресурса',
            ]);
        }

        $log = GscSyncLog::create([
            'gsc_setting_id' => $setting->id,
            'type'           => $type,
            'status'         => 'running',
            'date_from'      => $dateFrom,
            'date_to'        => $dateTo,
            'started_at'     => now(),
        ]);

        try {
            $rows = 0;
            $rows += $this->syncDaily($setting, $dateFrom, $dateTo);
            $rows += $this->syncPages($setting, $dateFrom, $dateTo);
            $rows += $this->syncQueries($setting, $dateFrom, $dateTo);
            $rows += $this->syncCountries($setting, $dateFrom, $dateTo);
            $rows += $this->syncDevices($setting, $dateFrom, $dateTo);
            $rows += $this->syncPageQueries($setting, $dateFrom, $dateTo);

            $log->update([
                'status'        => 'completed',
                'rows_imported' => $rows,
                'completed_at'  => now(),
            ]);

            $setting->update(['last_sync_at' => now()]);

        } catch (\Throwable $e) {
            Log::error('GSC sync failed', ['setting_id' => $setting->id, 'error' => $e->getMessage()]);
            $log->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at'  => now(),
            ]);
        } finally {
            $lock->release();
        }

        return $log->fresh();
    }

    /**
     * Paginates through all GSC API rows using startRow.
     * GSC returns fewer than ROW_LIMIT rows on the last page, terminating the loop.
     */
    private function fetchAllRows(GscSetting $setting, array $payload): array
    {
        $allRows  = [];
        $startRow = 0;
        do {
            $result = $this->api->querySearchAnalytics($setting, [
                ...$payload,
                'startRow' => $startRow,
            ]);
            $rows      = $result['rows'] ?? [];
            $allRows   = array_merge($allRows, $rows);
            $startRow += count($rows);
        } while (count($rows) === self::ROW_LIMIT);

        return $allRows;
    }

    private function syncDaily(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            DB::table('gsc_daily_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $row['keys'][0],
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    private function syncPages(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'page'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $page] = $row['keys'];
            try {
                $entity = $this->urlResolver->resolve($page);
            } catch (\Throwable) {
                $entity = ['entity_type' => null, 'entity_id' => null];
            }

            $pageKey = substr($page, 0, 700);

            DB::table('gsc_page_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'page'           => $pageKey,
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'entity_type'    => $entity['entity_type'],
                'entity_id'      => $entity['entity_id'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'page'], ['clicks', 'impressions', 'ctr', 'position', 'entity_type', 'entity_id', 'updated_at']);
            $count++;
        }
        return $count;
    }

    private function syncQueries(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'query'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $query] = $row['keys'];
            $queryKey = substr($query, 0, 700);

            DB::table('gsc_query_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'query'          => $queryKey,
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'query'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    private function syncCountries(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'country'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $country] = $row['keys'];

            DB::table('gsc_country_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'country'        => $country,
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'country'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    private function syncDevices(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'device'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $device] = $row['keys'];

            DB::table('gsc_device_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'device'         => strtolower($device),
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'device'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }

    /**
     * Imports page × query granularity into gsc_page_query_stats.
     * Page is truncated to 400 chars and query to 200 chars to fit the MySQL unique index
     * key size limit (BIGINT 8 + DATE 3 + VARCHAR(400)×4 + VARCHAR(200)×4 = 2411 ≤ 3072).
     * Rows with fewer than 1 impression are still stored (no click filter).
     */
    private function syncPageQueries(GscSetting $setting, string $dateFrom, string $dateTo): int
    {
        $rows = $this->fetchAllRows($setting, [
            'startDate'  => $dateFrom,
            'endDate'    => $dateTo,
            'dimensions' => ['date', 'page', 'query'],
            'rowLimit'   => self::ROW_LIMIT,
        ]);

        $count = 0;
        foreach ($rows as $row) {
            [$date, $page, $query] = $row['keys'];

            DB::table('gsc_page_query_stats')->upsert([
                'gsc_setting_id' => $setting->id,
                'date'           => $date,
                'page'           => substr($page, 0, 400),
                'query'          => substr($query, 0, 200),
                'clicks'         => (int) $row['clicks'],
                'impressions'    => (int) $row['impressions'],
                'ctr'            => (float) $row['ctr'],
                'position'       => (float) $row['position'],
                'created_at'     => now(),
                'updated_at'     => now(),
            ], ['gsc_setting_id', 'date', 'page', 'query'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $count++;
        }
        return $count;
    }
}
