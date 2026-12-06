<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotOptimization;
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

    public function generate(AutopilotReport $report): void
    {
        $this->periodFrom = Carbon::parse($report->period_from);
        $this->periodTo   = Carbon::parse($report->period_to);
        $this->tmpDir     = sys_get_temp_dir() . '/autopilot_report_' . $report->id . '_' . uniqid();

        if (!mkdir($this->tmpDir, 0755, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException("Cannot create temp dir: {$this->tmpDir}");
        }

        try {
            $files    = $this->buildFiles();
            $zipPath  = $this->buildZip($files, $report->id);
            $stored   = $this->storeZip($zipPath, $report->id);

            $bytes = filesize(Storage::path($stored));
            $recommendations = $this->buildRecommendations();
            $report->markReady($stored, $bytes, $recommendations);
        } finally {
            $this->cleanup();
        }
    }

    private function buildFiles(): array
    {
        $files = [];
        $gsc   = GscSetting::active();
        $gscId = $gsc?->id;

        // 1. SUMMARY.md
        $files['SUMMARY.md'] = $this->buildSummary();

        // 2-7. GSC CSV exports
        $files['GSC_DAILY.csv']    = $this->exportGscDaily($gscId);
        $files['GSC_PAGES.csv']    = $this->exportGscPages($gscId);
        $files['GSC_QUERIES.csv']  = $this->exportGscQueries($gscId);
        $files['GSC_COUNTRIES.csv']= $this->exportGscCountries($gscId);
        $files['GSC_DEVICES.csv']  = $this->exportGscDevices($gscId);
        $files['GSC_LOGS.csv']     = $this->exportGscLogs($gscId);

        // 8-12. SEO CSV exports
        $files['SEO_PRODUCTS.csv']   = $this->exportSeoProducts();
        $files['SEO_CATEGORIES.csv'] = $this->exportSeoCategories();
        $files['SEO_REVISIONS.csv']  = $this->exportSeoRevisions();
        $files['SEO_BATCHES.csv']    = $this->exportSeoBatches();
        $files['SEO_PAGES.csv']      = $this->exportSeoPages();

        // 13. AI usage
        $files['AI_USAGE.csv'] = $this->exportAiUsage();

        // 14. Errors log
        $files['ERRORS.csv'] = $this->exportErrors();

        // 15. Settings snapshot
        $files['SETTINGS.json'] = $this->exportSettings();

        // Analysis prompt
        $files['ANALYSIS_PROMPT.md'] = $this->exportAnalysisPrompt();

        // Write all files to tmpDir
        foreach ($files as $name => $content) {
            file_put_contents($this->tmpDir . '/' . $name, $content);
        }

        // Build manifest last (needs file checksums)
        $manifest = $this->buildManifest($files);
        file_put_contents($this->tmpDir . '/MANIFEST.json', $manifest);

        return array_keys($files) + ['MANIFEST.json'];
    }

    private function buildSummary(): string
    {
        $from = $this->periodFrom->format('d.m.Y');
        $to   = $this->periodTo->format('d.m.Y');
        $gen  = now()->format('d.m.Y H:i');

        $stats = $this->weeklyOptimizationStats();
        $gscStats = $this->weeklyGscStats();
        $aiStats  = $this->weeklyAiStats();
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

    private function exportGscDaily(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->orderBy('date')
            ->get(['date', 'clicks', 'impressions', 'ctr', 'position'])
            ->toArray() : [];

        return $this->toCsv(['Дата', 'Клики', 'Показы', 'CTR', 'Позиция'], $rows);
    }

    private function exportGscPages(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('page', 'entity_type', 'entity_id')
            ->selectRaw('page, entity_type, entity_id, SUM(clicks) as clicks, SUM(impressions) as impressions,
                SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
            ->orderByDesc('impressions')
            ->limit(1000)
            ->get()
            ->toArray() : [];

        return $this->toCsv(['URL', 'Тип', 'ID сущности', 'Клики', 'Показы', 'CTR%', 'Позиция'], $rows);
    }

    private function exportGscQueries(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_query_stats')
            ->where('gsc_setting_id', $gscId)
            ->whereBetween('date', [$this->periodFrom->toDateString(), $this->periodTo->toDateString()])
            ->groupBy('query')
            ->selectRaw('query, SUM(clicks) as clicks, SUM(impressions) as impressions,
                SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
            ->orderByDesc('impressions')
            ->limit(2000)
            ->get()
            ->toArray() : [];

        return $this->toCsv(['Запрос', 'Клики', 'Показы', 'CTR%', 'Позиция'], $rows);
    }

    private function exportGscCountries(?int $gscId): string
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

    private function exportGscDevices(?int $gscId): string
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

    private function exportGscLogs(?int $gscId): string
    {
        $rows = $gscId ? DB::table('gsc_sync_logs')
            ->where('gsc_setting_id', $gscId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['type', 'status', 'date_from', 'date_to', 'rows_imported', 'started_at', 'completed_at'])
            ->toArray() : [];

        return $this->toCsv(['Тип', 'Статус', 'От', 'До', 'Строк', 'Начало', 'Конец'], $rows);
    }

    private function exportSeoProducts(): string
    {
        $rows = DB::table('product_seo_overrides as pso')
            ->join('products as p', 'p.sku', '=', 'pso.sku')
            ->select('pso.sku', 'p.name', 'pso.status', 'pso.seo_title', 'pso.meta_description', 'pso.h1', 'pso.updated_at')
            ->orderByDesc('pso.updated_at')
            ->limit(2000)
            ->get()
            ->toArray();

        return $this->toCsv(['SKU', 'Название', 'Статус', 'SEO Title', 'Meta Description', 'H1', 'Обновлено'], $rows);
    }

    private function exportSeoCategories(): string
    {
        $rows = DB::table('kaspi_category_overrides as kco')
            ->join('kaspi_categories as kc', 'kc.id', '=', 'kco.category_id')
            ->select('kco.category_id', 'kc.name', 'kco.seo_status', 'kco.seo_title', 'kco.meta_description', 'kco.updated_at')
            ->orderByDesc('kco.updated_at')
            ->limit(1000)
            ->get()
            ->toArray();

        return $this->toCsv(['ID', 'Название', 'Статус', 'SEO Title', 'Meta Description', 'Обновлено'], $rows);
    }

    private function exportSeoRevisions(): string
    {
        $rows = DB::table('seo_revisions')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->orderByDesc('created_at')
            ->limit(1000)
            ->get(['entity_type', 'entity_id', 'field', 'source', 'ai_model', 'status', 'created_at'])
            ->toArray();

        return $this->toCsv(['Тип', 'ID', 'Поле', 'Источник', 'AI модель', 'Статус', 'Дата'], $rows);
    }

    private function exportSeoBatches(): string
    {
        $rows = DB::table('seo_generation_batches')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'name', 'entity_type', 'status', 'total', 'success_count', 'error_count', 'actual_cost_usd', 'created_at'])
            ->toArray();

        return $this->toCsv(['ID', 'Название', 'Тип', 'Статус', 'Всего', 'Успех', 'Ошибок', 'Стоимость', 'Дата'], $rows);
    }

    private function exportSeoPages(): string
    {
        $rows = DB::table('seo_page_settings')
            ->get(['page_key', 'seo_title', 'meta_description', 'h1', 'updated_at'])
            ->toArray();

        return $this->toCsv(['Страница', 'SEO Title', 'Meta Description', 'H1', 'Обновлено'], $rows);
    }

    private function exportAiUsage(): string
    {
        $rows = DB::table('ai_usage_logs')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->where('status', 'success')
            ->orderByDesc('created_at')
            ->get(['entity_type', 'entity_id', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'prompt_version', 'duration_ms', 'created_at'])
            ->toArray();

        return $this->toCsv(['Тип сущности', 'ID', 'Модель', 'Вход. токены', 'Исх. токены', 'Стоимость', 'Версия промпта', 'Длительность ms', 'Дата'], $rows);
    }

    private function exportErrors(): string
    {
        $runs = DB::table('autopilot_runs')
            ->where('status', 'failed')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->get(['type', 'error_message', 'created_at'])
            ->toArray();

        $opts = DB::table('autopilot_optimizations')
            ->where('status', 'rejected')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->get(['entity_type', 'entity_id', 'rejection_reason', 'created_at'])
            ->toArray();

        $allRows = array_merge(
            array_map(fn ($r) => [(object)['source' => 'run:' . $r->type, 'entity' => '', 'message' => $r->error_message, 'date' => $r->created_at]], $runs),
            array_map(fn ($o) => [(object)['source' => 'opt', 'entity' => "{$o->entity_type}:{$o->entity_id}", 'message' => $o->rejection_reason, 'date' => $o->created_at]], $opts)
        );

        $flatRows = [];
        foreach (array_merge($runs, $opts) as $row) {
            $flatRows[] = $row;
        }

        return $this->toCsv(['Источник', 'Сущность', 'Сообщение', 'Дата'], $flatRows);
    }

    private function exportSettings(): string
    {
        try {
            $s = AutopilotSetting::current()->toArray();
            unset($s['system_prompt_autopilot']); // exclude potentially large prompt
        } catch (\Throwable) {
            $s = [];
        }
        return json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function exportAnalysisPrompt(): string
    {
        try {
            $s = AutopilotSetting::current();
            $prompt = $s->system_prompt_autopilot ?? '(использован встроенный промпт AutopilotAiOptimizer::defaultSystemPrompt)';
        } catch (\Throwable) {
            $prompt = '(настройки недоступны)';
        }

        return "# Autopilot Analysis Prompt\n\n**Версия:** " . AutopilotAiOptimizer::PROMPT_VERSION . "\n\n" . $prompt;
    }

    private function buildManifest(array $files): string
    {
        $entries = [];
        foreach ($files as $name => $content) {
            if (is_string($content)) {
                $entries[$name] = [
                    'size'   => strlen($content),
                    'sha256' => hash('sha256', $content),
                    'rows'   => substr_count($content, "\n"),
                ];
            }
        }

        return json_encode([
            'generated_at' => now()->toIso8601String(),
            'period_from'  => $this->periodFrom->toDateString(),
            'period_to'    => $this->periodTo->toDateString(),
            'files'        => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function buildZip(array $fileList, int $reportId): string
    {
        $zipPath = $this->tmpDir . "/autopilot_report_{$reportId}.zip";
        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new \RuntimeException("Cannot create ZIP: {$zipPath}");
        }

        // All files are already written to tmpDir
        foreach (['SUMMARY.md', 'MANIFEST.json', 'ANALYSIS_PROMPT.md',
                  'GSC_DAILY.csv', 'GSC_PAGES.csv', 'GSC_QUERIES.csv', 'GSC_COUNTRIES.csv', 'GSC_DEVICES.csv', 'GSC_LOGS.csv',
                  'SEO_PRODUCTS.csv', 'SEO_CATEGORIES.csv', 'SEO_REVISIONS.csv', 'SEO_BATCHES.csv', 'SEO_PAGES.csv',
                  'AI_USAGE.csv', 'ERRORS.csv', 'SETTINGS.json'] as $name) {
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
                array_map('unlink', glob($this->tmpDir . '/*'));
                rmdir($this->tmpDir);
            }
        } catch (\Throwable) {}
    }

    // ─── Stats helpers ─────────────────────────────────────────────────

    private function weeklyOptimizationStats(): array
    {
        $opts = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        $aiSkipped = DB::table('autopilot_optimizations')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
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
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->sum('cost_usd');

        $totalCost = DB::table('ai_usage_logs')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
            ->sum('cost_usd');

        $requests = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->where('status', 'success')
            ->whereBetween('created_at', [$this->periodFrom, $this->periodTo->endOfDay()])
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

    // ─── CSV helper ────────────────────────────────────────────────────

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
