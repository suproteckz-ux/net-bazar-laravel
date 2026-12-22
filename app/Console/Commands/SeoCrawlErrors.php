<?php

namespace App\Console\Commands;

use App\Jobs\CheckSeoPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SeoCrawlErrors extends Command
{
    protected $signature = 'seo:crawl-errors {--retry= : ID последнего полного обхода}';

    protected $description = 'Показать ошибки полного обхода или вернуть только ERROR в очередь';

    public function handle(): int
    {
        $run = DB::table('seo_crawls')->where('full', true)->latest('id')->first();
        if (! $run) {
            $this->error('Полный обход не найден');

            return self::FAILURE;
        }
        $checks = DB::table('seo_checks')->where('crawl_id', $run->id);
        $pending = (clone $checks)->where('state', 'queued')->count();
        $failed = (clone $checks)->where('state', 'ERROR');
        $this->info("#{$run->id} {$run->state} · ожидают {$pending} · ERROR ".$failed->count());
        foreach ((clone $failed)->orderBy('id')->cursor() as $check) {
            $this->line($check->kind.' '.$check->url.' '.implode(' ', json_decode($check->issues ?? '[]', true)));
        }
        foreach (['supplier_products' => ['products', 'sku', 'sku', 'present'],
            'supplier_categories' => ['manual_categories', 'manual_category_id', 'id', 'is_active']] as $source => [$table, $key, $id, $active]) {
            $groups = DB::table($source.' as s')->join($table.' as t', 's.'.$key, '=', 't.'.$id)
                ->where('t.'.$active, 1)->groupBy('s.supplier_code', 's.indexable')
                ->selectRaw('s.supplier_code, s.indexable, COUNT(*) as n')->get();
            foreach ($groups as $group) {
                $this->line("{$table} {$group->supplier_code} indexable={$group->indexable} · {$group->n}");
            }
        }
        if ($this->option('retry') === null) {
            return self::SUCCESS;
        }
        if ((string) $run->id !== $this->option('retry') || config('queue.default') === 'sync'
            || Cache::has('seo-http-backoff') || ! Cache::lock('seo-crawl-worker', 180)->get(function () use ($run, $failed) {
                return DB::transaction(function () use ($run, $failed) {
                    $latest = DB::table('seo_crawls')->where('full', true)->latest('id')->lockForUpdate()->first();
                    if ($latest->id !== $run->id || ! $failed->update(['state' => 'queued'])) {
                        return false;
                    }
                    DB::table('seo_crawls')->where('id', $run->id)->update(['state' => 'running', 'updated_at' => now()]);

                    return true;
                });
            })) {
            $this->error('Проверьте ID, наличие ошибок, занятость обработчика и паузу нагрузки');

            return self::FAILURE;
        }
        CheckSeoPages::dispatch($run->id);
        $this->info('Ошибки возвращены в очередь');

        return self::SUCCESS;
    }
}
