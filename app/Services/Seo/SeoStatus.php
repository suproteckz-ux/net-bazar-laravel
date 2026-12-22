<?php

namespace App\Services\Seo;

use App\Models\AiUsageLog;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Models\SeoAiSetting;
use App\Models\TechnicalSeoAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SeoStatus
{
    public const AUXILIARY = ['image', 'target'];

    public function blockers(): array
    {
        $s = AutopilotSetting::current();
        $ai = SeoAiSetting::current();
        $g = GscSetting::active();
        $issues = [];
        if ($ai->provider !== 'openai' || $ai->connection_status !== 'ok' || ! $ai->resolvedApiKey()) {
            $issues[] = 'Нет подтверждённого подключения AI';
        }
        if (! $g?->hasKey() || ! $g->last_sync_at || $g->last_sync_at->lt(now()->subDays(3))) {
            $issues[] = 'Проверьте авторизацию и свежесть GSC';
        }
        if (! $ai->auto_publish_categories_on_success || ! $s->primary_seo_auto_publish || ! $s->auto_publish) {
            $issues[] = 'Сначала согласуйте настройки автопубликации товаров и категорий';
        }
        if ($s->daily_primary_limit <= 0 || $s->max_pages_per_day <= 0 || $s->daily_budget_usd <= 0 || $s->monthly_budget_usd <= 0 || $s->max_cost_per_optimization <= 0
         || AiUsageLog::todayCostUsd() >= min($s->daily_budget_usd, $ai->daily_limit_usd > 0 ? $ai->daily_limit_usd : INF)
         || AiUsageLog::monthCostUsd() >= min($s->monthly_budget_usd, $ai->monthly_limit_usd > 0 ? $ai->monthly_limit_usd : INF)) {
            $issues[] = 'Проверьте остаток бюджета и квоты';
        }
        if (! Cache::has('seo-scheduler-seen')) {
            $issues[] = 'Нет сигнала планировщика за 15 минут';
        }
        if (! Cache::has('seo-worker-seen') || config('queue.default') === 'sync') {
            $issues[] = 'Нет подтверждения фоновой очереди';
        }
        $audit = TechnicalSeoAudit::query()->latest('id')->first();
        if (! $audit || $audit->status !== 'completed' || $audit->checks_failed || ! $audit->completed_at || $audit->completed_at->lt(now()->subDays(2))) {
            $issues[] = 'Нужен свежий технический аудит без ошибок';
        }
        if (Cache::has('seo-http-backoff')) {
            $issues[] = 'Активна защитная пауза обхода URL';
        }
        $latest = DB::table('seo_crawls')->latest('id')->first();
        $full = DB::table('seo_crawls')->where('full', true)->latest('id')->first();
        foreach (collect([$latest, $full ?? $latest])->unique('id') as $crawl) {
            if (! $crawl) {
                $issues[] = 'Нет результатов обхода URL';
            } else {
                $counts = DB::table('seo_checks')->where('crawl_id', $crawl->id)
                    ->whereNotIn('kind', self::AUXILIARY)
                    ->selectRaw('kind, state, COUNT(*) as n')->groupBy('kind', 'state')->get();
                $pending = $counts->where('state', 'queued')->sum('n');
                $errors = $counts->whereNotIn('state', ['queued', 'PASS', 'WARNING'])->sum('n');
                $pages = $counts->whereIn('kind', ['page', 'product', 'category', 'manual_category'])->sum('n');
                $complete = $pages > 0 && (! $crawl->full || $pages === (int) $crawl->total)
                    && $counts->contains('kind', 'robots') && $counts->contains('kind', 'map');
                if (! in_array($crawl->state, ['running', 'completed'], true) || $pending || $errors || ! $complete) {
                    $issues[] = "Обход URL №{$crawl->id} · {$crawl->state} · ожидают {$pending} · ошибок {$errors}";
                }
            }
        }

        return $issues;
    }

    public function rows(): array
    {
        $s = AutopilotSetting::current();
        $ai = SeoAiSetting::current();
        $rows = [];
        $date = fn ($value) => $value ? CarbonImmutable::parse($value)->timezone('Asia/Almaty')->format('d.m H:i') : '—';
        $next = function ($time, $day = null) use ($date) {
            if (! $time || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d/', $time)) {
                return 'По событию';
            }
            $d = CarbonImmutable::today()->setTimeFromTimeString($time);
            if ($d <= now()) {
                $d = $d->addDay();
            }
            if ($day) {
                for ($i = 0; $i < 7 && strtolower($d->format('l')) !== strtolower($day); $i++) {
                    $d = $d->addDay();
                }
            }

            return $date($d);
        };
        $log = function ($name, $enabled, $time, $table, $count, $type = null, $day = null, $success = 'completed', $end = 'completed_at') use (&$rows, $next, $date) {
            $q = DB::table($table)->when($type, fn ($q) => $q->where('type', $type))->latest('id');
            $last = (clone $q)->first();
            $ok = (clone $q)->where('status', $success)->first();
            $state = match ($last->status ?? null) {
                'completed','submitted','ready' => 'Успех','failed' => 'Ошибка','running' => 'В работе','queued','pending' => 'Ожидает',default => 'Нет данных'
            };
            $rows[] = [$name, $enabled, $state, $date($last->started_at ?? $last->created_at ?? null), $date($ok->$end ?? null), $enabled ? $next($time, $day) : '—', $last->$count ?? '—', mb_substr($last->error_message ?? ($state === 'Ошибка' ? 'См. журнал' : '—'), 0, 120)];
        };
        $signal = function ($name, $enabled, $key, $next, $value) use (&$rows, $date) {
            $stamp = Cache::get($key);
            $rows[] = [$name, $enabled, $stamp ? 'Получен сигнал' : 'Нет сигнала', $date($stamp), $date($stamp), $next, $value, '—'];
        };
        $log('Синхронизация GSC', (bool) GscSetting::active()?->hasKey(), '02:00', 'gsc_sync_logs', 'rows_imported');
        $log('Первичное SEO', $s->primary_seo_enabled, '00:30', 'primary_seo_discovery_runs', 'dispatched', 'catalog');
        $log('Новые товары', $s->new_products_enabled, now()->addHour()->format('H:00'), 'primary_seo_discovery_runs', 'dispatched', 'new_products');
        $log('Ручные категории', $s->manual_cat_seo_enabled, '00:45', 'primary_seo_discovery_runs', 'dispatched', 'manual_categories');
        $log('Kaspi-категории', $s->kaspi_cat_seo_enabled, '00:55', 'primary_seo_discovery_runs', 'dispatched', 'kaspi_categories');
        $log('Автопубликация GSC', $s->is_enabled && $s->auto_publish, $s->run_time, 'autopilot_runs', 'pages_published', 'cycle');
        $log('GSC-оптимизация', $s->is_enabled, $s->run_time, 'autopilot_runs', 'pages_optimized', 'cycle');
        $log('Контроль повторов', $s->is_enabled, $s->run_time, 'autopilot_runs', 'pages_analyzed', 'cycle');
        $rows[] = ['Бюджет и квоты', true, 'Расход, USD', '—', '—', 'При генерации', sprintf('%.4f / %.4f', AiUsageLog::todayCostUsd(), AiUsageLog::monthCostUsd()), 'день / месяц'];
        $signal('Очередь', config('queue.default') !== 'sync', 'seo-worker-seen', 'Каждую минуту', DB::table('jobs')->where('queue', 'default')->count());
        $signal('Обновление Sitemap', true, 'seo-sitemap-seen', $next($s->sitemap_update_time), '—');
        $log('Отправка Sitemap', $s->sitemap_auto_submit, $s->sitemap_submit_time, 'sitemap_submission_logs', 'http_code', null, $s->sitemap_submit_day, 'submitted', 'submitted_at');
        $log('Технический аудит',true,$s->tech_audit_time,'technical_seo_audits','checks_passed');
        $log('Еженедельный отчёт',$s->is_enabled && $s->weekly_report_enabled,$s->weekly_report_time,'autopilot_reports','id',null,$s->weekly_report_day,'ready','generated_at');

        return $rows;
    }
}
