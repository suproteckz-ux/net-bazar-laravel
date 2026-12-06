<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotReport;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class WeeklyReportExporter
{
    private Carbon $periodFrom;
    private Carbon $periodTo;
    private string $tmpDir;

    /** Row counts tracked during export (for manifest). */
    private array $rowCounts = [];

    public function generate(AutopilotReport $report): void
    {
        $this->periodFrom = Carbon::parse($report->period_from);
        $this->periodTo   = Carbon::parse($report->period_to);
        $this->tmpDir     = sys_get_temp_dir() . '/autopilot_report_' . $report->id . '_' . uniqid();

        if (!mkdir($this->tmpDir, 0755, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException("Cannot create temp dir: {$this->tmpDir}");
        }

        try {
            $fileNames = $this->writeAllFiles();
            $zipPath   = $this->buildZip($fileNames, $report->id);
            $stored    = $this->storeZip($zipPath, $report->id);

            $bytes           = Storage::size($stored);
            $recommendations = $this->buildRecommendations();
            $report->markReady($stored, $bytes, $recommendations);
        } finally {
            $this->cleanup();
        }
    }

    // ─── Orchestration ─────────────────────────────────────────────────

    /**
     * Write all report files to $tmpDir. Returns the list of file names.
     */
    private function writeAllFiles(): array
    {
        $gscId = GscSetting::active()?->id;

        $fileNames = [
            'SUMMARY.md', 'ANALYSIS_PROMPT.md', 'SETTINGS.json',
            'GSC_DAILY.csv', 'GSC_PAGES.csv', 'GSC_QUERIES.csv',
            'GSC_COUNTRIES.csv', 'GSC_DEVICES.csv', 'GSC_LOGS.csv',
            'SEO_PRODUCTS.csv', 'SEO_CATEGORIES.csv', 'SEO_REVISIONS.csv',
            'SEO_BATCHES.csv', 'SEO_PAGES.csv',
            'AI_USAGE.csv', 'ERRORS.csv',
        ];

        // ── String-based (small) ───────────────────────────────────────
        $this->writeString('SUMMARY.md',       $this->buildSummary());
        $this->writeString('SETTINGS.json',    $this->exportSettings());
        $this->writeString('ANALYSIS_PROMPT.md', $this->exportAnalysisPrompt());

        // ── CSV small (load into memory — bounded size) ────────────────
        $this->writeString('GSC_DAILY.csv',    $this->exportGscDailyStr($gscId));
        $this->writeString('GSC_COUNTRIES.csv',$this->exportGscCountriesStr($gscId));
        $this->writeString('GSC_DEVICES.csv',  $this->exportGscDevicesStr($gscId));
        $this->writeString('GSC_LOGS.csv',     $this->exportGscLogsStr($gscId));
        $this->writeString('SEO_PAGES.csv',    $this->exportSeoPagesStr());
        $this->writeString('AI_USAGE.csv',     $this->exportAiUsageStr());
        $this->writeString('ERRORS.csv',       $this->exportErrorsStr());

        // ── CSV lazy (stream large datasets) ──────────────────────────
        $this->exportGscPages($gscId);
        $this->exportGscQueries($gscId);
        $this->exportSeoProducts();
        $this->exportSeoCategories();
        $this->exportSeoRevisions();
        $this->exportSeoBatches();

        // ── Manifest (computed from files already on disk) ─────────────
        $this->writeString('MANIFEST.json', $this->buildManifest($fileNames));
        $fileNames[] = 'MANIFEST.json';

        return $fileNames;
    }

    // ─── File helpers ──────────────────────────────────────────────────

    private function writeString(string $filename, string $content): void
    {
        file_put_contents($this->tmpDir . '/' . $filename, $content);
        $this->rowCounts[$filename] = max(0, substr_count($content, "\n") - 1);
    }

    /**
     * Stream an iterable of rows directly to a CSV file (UTF-8 BOM, ';' delimiter).
     * Avoids loading large result sets into memory.
     */
    private function writeLazyCsv(string $filename, array $headers, iterable $rows): void
    {
        $path = $this->tmpDir . '/' . $filename;
        $fh   = fopen($path, 'w');
        fputs($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        fputcsv($fh, $headers, ';');
        $count = 0;
        foreach ($rows as $row) {
            fputcsv($fh, is_array($row) ? array_values($row) : array_values((array) $row), ';');
            $count++;
        }
        fclose($fh);
        $this->rowCounts[$filename] = $count;
    }

    // ─── Summary + meta ───────────────────────────────────────────────

    private function buildSummary(): string
    {
        $from = $this->periodFrom->format('d.m.Y');
        $to   = $this->periodTo->format('d.m.Y');
        $gen  = now()->format('d.m.Y H:i');

        $stats      = $this->weeklyOptimizationStats();
        $gscStats   = $this->weeklyGscStats();
        $aiStats    = $this->weeklyAiStats();
        $monitoring = $this->weeklyMonitoringStats();

        $lines = [
            "# Еженедельный отчёт SEO Автопилота",
            "",
            "**Период:** {$from} — {$to}",
            "**Сформирован:** {$gen}",
            "",
            "## Оптимизации",
            "- Всего: {$stats['total']}",
            "- Опубликовано: {$stats['published']}",
            "- Отклонено: {$stats['rejected']}",
            "- AI пропустил (уже оптимально): {$stats['skipped_by_ai']}",
            "",
            "## AI расходы",
            "- Автопилот: \${$aiStats['autopilot_cost']}",
            "- Общие AI: \${$aiStats['total_cost']}",
            "- Запросов: {$aiStats['requests']}",
            "",
            "## GSC (сайт за период)",
            "- Клики: {$gscStats['clicks']}",
            "- Показы: {$gscStats['impressions']}",
            "- CTR: {$gscStats['ctr']}%",
            "- Ср. позиция: {$gscStats['position']}",
            "",
            "## Мониторинг эффективности",
            "- Всего на контроле: {$monitoring['total']}",
            "- Положительная динамика: {$monitoring['positive']}",
            "- Нейтральная: {$monitoring['neutral']}",
            "- Отрицательная: {$monitoring['negative']}",
            "- Нет данных: {$monitoring['insufficient']}",
            "",
        ];

        $recs = (new EffectivenessMonitor())->buildScalingRecommendations();
        $lines[] = "## Рекомендации по масштабированию";
        foreach ($recs as $r) {
            $lines[] = "- {$r}";
        }

        return implode("\n", $lines);
    }

    private function exportSettings(): string
    {
        try {
            $s = AutopilotSetting::current()->toArray();
            unset($s['system_prompt_autopilot']);
        } catch (\Throwable) {
            $s = [];
        }
        return json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function exportAnalysisPrompt(): string
    {
        try {
            $s      = AutopilotSetting::current();
            $prompt = $s->system_prompt_autopilot ?? '(использован встроенный промпт AutopilotAiOptimizer::defaultSystemPrompt)';
        } catch (\Throwable) {
            $prompt = '(настройки недоступны)';
        }

        return "# Autopilot Analysis Prompt\n\n**Версия:** " . AutopilotAiOptimizer::PROMPT_VERSION . "\n\n" . $prompt;
    }

    // ─── GSC exports (small — string) ─────────────────────────────────

    private function exportGscDailyStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->orderBy('date')
            ->get(['date', 'clicks', 'impressions', 'ctr', 'position'])
            ->toArray() : [];

        return $this->toCsv(['Дата', 'Клики', 'Показы', 'CTR', 'Позиция'], $rows);
    }

    private function exportGscCountriesStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_country_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('country')
            ->selectRaw('country, SUM(clicks) as clicks, SUM(impressions) as impressions')
            ->orderByDesc('clicks')
            ->get()
            ->toArray() : [];

        return $this->toCsv(['Страна', 'Клики', 'Показы'], $rows);
    }

    private function exportGscDevicesStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_device_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('device')
            ->selectRaw('device, SUM(clicks) as clicks, SUM(impressions) as impressions')
            ->orderByDesc('clicks')
            ->get()
            ->toArray() : [];

        return $this->toCsv(['Устройство', 'Клики', 'Показы'], $rows);
    }

    private function exportGscLogsStr(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_sync_logs')
            ->where('gsc_setting_id', $gscId)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['type', 'status', 'date_from', 'date_to', 'rows_imported', 'started_at', 'completed_at'])
            ->toArray() : [];

        return $this->toCsv(['Тип', 'Статус', 'От', 'До', 'Строк', 'Начало', 'Конец'], $rows);
    }

    private function exportSeoPagesStr(): string
    {
        try {
            $rows = DB::table('seo_page_settings')
                ->get(['page_key', 'seo_title', 'meta_description', 'h1', 'updated_at'])
                ->toArray();
        } catch (\Throwable) {
            $rows = [];
        }

        return $this->toCsv(['Страница', 'SEO Title', 'Meta Description', 'H1', 'Обновлено'], $rows);
    }

    private function exportAiUsageStr(): string
    {
        $rows = DB::table('ai_usage_logs')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->where('status', 'success')
            ->orderByDesc('created_at')
            ->get(['entity_type', 'entity_id', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'prompt_version', 'duration_ms', 'created_at'])
            ->toArray();

        return $this->toCsv(['Тип сущности', 'ID', 'Модель', 'Вход. токены', 'Исх. токены', 'Стоимость', 'Версия промпта', 'Длительность ms', 'Дата'], $rows);
    }

    private function exportErrorsStr(): string
    {
        $runs = DB::table('autopilot_runs')
            ->where('status', 'failed')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->get(['type', 'error_message', 'created_at'])
            ->toArray();

        $opts = DB::table('autopilot_optimizations')
            ->where('status', 'rejected')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->get(['entity_type', 'entity_id', 'rejection_reason', 'created_at'])
            ->toArray();

        $mapped = array_merge(
            array_map(fn ($r) => (object)[
                'source'  => 'цикл:' . ($r->type ?? ''),
                'entity'  => '',
                'message' => $r->error_message,
                'date'    => $r->created_at,
            ], $runs),
            array_map(fn ($o) => (object)[
                'source'  => 'оптимизация',
                'entity'  => "{$o->entity_type}:{$o->entity_id}",
                'message' => $o->rejection_reason,
                'date'    => $o->created_at,
            ], $opts)
        );

        return $this->toCsv(['Источник', 'Сущность', 'Сообщение', 'Дата'], $mapped);
    }

    // ─── Large exports (lazy streaming) ───────────────────────────────

    private function exportGscPages(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('page', 'entity_type', 'entity_id')
            ->selectRaw('page, entity_type, entity_id,
                SUM(clicks) as clicks, SUM(impressions) as impressions,
                SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
            ->orderByDesc('impressions')
            ->lazy() : [];

        $this->writeLazyCsv('GSC_PAGES.csv', ['URL', 'Тип', 'ID сущности', 'Клики', 'Показы', 'CTR%', 'Позиция'], $rows);
    }

    private function exportGscQueries(?int $gscId): void
    {
        $rows = $gscId ? DB::table('gsc_query_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('query')
            ->selectRaw('query,
                SUM(clicks) as clicks, SUM(impressions) as impressions,
                SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
            ->orderByDesc('impressions')
            ->lazy() : [];

        $this->writeLazyCsv('GSC_QUERIES.csv', ['Запрос', 'Клики', 'Показы', 'CTR%', 'Позиция'], $rows);
    }

    private function exportSeoProducts(): void
    {
        $rows = DB::table('product_seo_overrides as pso')
            ->join('products as p', 'p.sku', '=', 'pso.sku')
            ->select('pso.sku', 'p.name', 'pso.status', 'pso.seo_title', 'pso.meta_description', 'pso.h1', 'pso.updated_at')
            ->orderByDesc('pso.updated_at')
            ->lazy();

        $this->writeLazyCsv('SEO_PRODUCTS.csv', ['SKU', 'Название', 'Статус', 'SEO Title', 'Meta Description', 'H1', 'Обновлено'], $rows);
    }

    private function exportSeoCategories(): void
    {
        $rows = DB::table('kaspi_category_overrides as kco')
            ->join('kaspi_categories as kc', 'kc.id', '=', 'kco.category_id')
            ->select('kco.category_id', 'kc.name', 'kco.seo_status', 'kco.seo_title', 'kco.meta_description', 'kco.updated_at')
            ->orderByDesc('kco.updated_at')
            ->lazy();

        $this->writeLazyCsv('SEO_CATEGORIES.csv', ['ID', 'Название', 'Статус', 'SEO Title', 'Meta Description', 'Обновлено'], $rows);
    }

    private function exportSeoRevisions(): void
    {
        $rows = DB::table('seo_revisions')
            ->select(['entity_type', 'entity_id', 'field', 'source', 'ai_model', 'status', 'created_at'])
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->orderByDesc('created_at')
            ->lazy();

        $this->writeLazyCsv('SEO_REVISIONS.csv', ['Тип', 'ID', 'Поле', 'Источник', 'AI модель', 'Статус', 'Дата'], $rows);
    }

    private function exportSeoBatches(): void
    {
        // Actual columns: id, type, status, total_items, success_count, error_count,
        //                 filter_description, actual_cost_usd, created_at
        // Note: there is no 'name' or 'total' column.
        $rows = DB::table('seo_generation_batches')
            ->select(['id', 'filter_description', 'type', 'status', 'total_items', 'success_count', 'error_count', 'actual_cost_usd', 'created_at'])
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->orderByDesc('created_at')
            ->lazy();

        $this->writeLazyCsv('SEO_BATCHES.csv', ['ID', 'Описание', 'Тип', 'Статус', 'Всего', 'Успех', 'Ошибок', 'Стоимость', 'Дата'], $rows);
    }

    // ─── Manifest ─────────────────────────────────────────────────────

    private function buildManifest(array $fileNames): string
    {
        $entries = [];
        foreach ($fileNames as $name) {
            $path = $this->tmpDir . '/' . $name;
            if (!file_exists($path)) continue;

            $entries[$name] = [
                'size'   => filesize($path),
                'sha256' => hash_file('sha256', $path),
                'rows'   => $this->rowCounts[$name] ?? 0,
            ];
        }

        return json_encode([
            'generated_at' => now()->toIso8601String(),
            'period_from'  => $this->periodFrom->toDateString(),
            'period_to'    => $this->periodTo->toDateString(),
            'files'        => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    // ─── ZIP + storage ─────────────────────────────────────────────────

    private function buildZip(array $fileNames, int $reportId): string
    {
        $zipPath = $this->tmpDir . "/autopilot_report_{$reportId}.zip";
        $zip     = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new \RuntimeException("Cannot create ZIP: {$zipPath}");
        }

        foreach ($fileNames as $name) {
            $path = $this->tmpDir . '/' . $name;
            if (file_exists($path)) {
                $zip->addFile($path, $name);
            }
        }

        $zip->close();
        return $zipPath;
    }

    private function storeZip(string $zipPath, int $reportId): string
    {
        $storagePath = "autopilot_reports/report_{$reportId}_" . $this->periodFrom->format('Y-m-d') . '.zip';
        Storage::put($storagePath, file_get_contents($zipPath));
        return $storagePath;
    }

    private function cleanup(): void
    {
        try {
            if (is_dir($this->tmpDir)) {
                array_map('unlink', glob($this->tmpDir . '/*') ?: []);
                rmdir($this->tmpDir);
            }
        } catch (\Throwable) {}
    }

    // ─── Stats helpers ─────────────────────────────────────────────────

    private function weeklyOptimizationStats(): array
    {
        $opts = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        $aiSkipped = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->where('status', 'rejected')
            ->whereNotNull('rejection_reason')
            ->where('rejection_reason', 'like', 'AI счёл%')
            ->count();

        return [
            'total'         => array_sum($opts),
            'published'     => $opts['published'] ?? 0,
            'rejected'      => $opts['rejected'] ?? 0,
            'skipped_by_ai' => $aiSkipped,
        ];
    }

    private function weeklyGscStats(): array
    {
        $gscId = GscSetting::where('is_active', true)->value('id');
        if (!$gscId) return ['clicks' => 0, 'impressions' => 0, 'ctr' => '0.00', 'position' => '0.00'];

        try {
            $row = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gscId)
                ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
                ->first();

            return [
                'clicks'      => (int)   ($row?->clicks ?? 0),
                'impressions' => (int)   ($row?->impressions ?? 0),
                'ctr'         => number_format((float) ($row?->ctr ?? 0), 2),
                'position'    => number_format((float) ($row?->position ?? 0), 2),
            ];
        } catch (\Throwable) {
            return ['clicks' => 0, 'impressions' => 0, 'ctr' => '0.00', 'position' => '0.00'];
        }
    }

    private function weeklyAiStats(): array
    {
        $autopilotCost = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->sum('cost_usd');

        $totalCost = DB::table('ai_usage_logs')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->sum('cost_usd');

        $requests = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->copy()->endOfDay()])
            ->count();

        return [
            'autopilot_cost' => number_format((float) $autopilotCost, 4),
            'total_cost'     => number_format((float) $totalCost, 4),
            'requests'       => $requests,
        ];
    }

    private function weeklyMonitoringStats(): array
    {
        $counts = DB::table('autopilot_monitoring')
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        return [
            'total'       => array_sum($counts),
            'positive'    => $counts['positive'] ?? 0,
            'neutral'     => $counts['neutral'] ?? 0,
            'negative'    => $counts['negative'] ?? 0,
            'insufficient'=> $counts['insufficient_data'] ?? 0,
        ];
    }

    private function buildRecommendations(): array
    {
        return (new EffectivenessMonitor())->buildScalingRecommendations();
    }

    // ─── CSV helper (small datasets) ──────────────────────────────────

    private function toCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fprintf($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

        fputcsv($handle, $headers, ';');

        foreach ($rows as $row) {
            $arr = is_array($row) ? array_values($row) : array_values((array) $row);
            fputcsv($handle, $arr, ';');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }
}
