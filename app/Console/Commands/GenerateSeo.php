<?php

namespace App\Console\Commands;

use App\Jobs\GenerateProductSeoJob;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateSeo extends Command
{
    protected $signature = 'seo:generate
                            {--sku= : Артикул конкретного товара}
                            {--batch=50 : Количество товаров в пакете (только без --sku)}
                            {--overwrite : Перезаписать существующее опубликованное SEO}
                            {--sync : Выполнить синхронно (без очереди)}
                            {--dry-run : Показать что будет сгенерировано, без сохранения}';

    protected $description = 'Генерация SEO для товаров через AI-провайдер';

    public function handle(SeoGenerationService $seoGen): int
    {
        $provider = config('seo.ai.provider', 'mock');
        $this->info("Провайдер: {$provider}");

        if ($provider === 'openai' && empty(config('seo.ai.api_key'))) {
            $this->error('OPENAI_API_KEY не задан. Добавьте в .env или установите SEO_AI_PROVIDER=mock для тестирования.');
            return 1;
        }

        $costLimit = (float) config('seo.cost_limit_usd', 0);
        if ($costLimit <= 0 && $provider === 'openai') {
            $this->warn('SEO_AI_COST_LIMIT_USD не установлен. Задайте лимит расходов в .env перед запуском на реальные данные.');
        }

        // Single SKU mode
        if ($sku = $this->option('sku')) {
            if ($this->option('dry-run')) {
                $this->info("[dry-run] Будет сгенерировано SEO для: {$sku}");
                return 0;
            }

            if ($this->option('sync')) {
                try {
                    $override = $seoGen->generateForSku($sku, (bool) $this->option('overwrite'));
                    $this->info("✓ SEO сгенерировано для {$sku} (статус: {$override->status})");
                    $this->line("  Title: {$override->seo_title}");
                    $this->line("  Desc:  " . substr($override->meta_description, 0, 80) . '...');
                } catch (\Throwable $e) {
                    $this->error("✗ Ошибка: " . $e->getMessage());
                    return 1;
                }
            } else {
                GenerateProductSeoJob::dispatch($sku, (bool) $this->option('overwrite'));
                $this->info("Задача поставлена в очередь: {$sku}");
            }

            return 0;
        }

        // Batch mode: select products without SEO overrides
        $batchSize = (int) $this->option('batch');
        $skus = DB::table('products')
            ->where('present', 1)
            ->whereDoesntHave('seoOverride') // Note: this won't work with Query Builder directly
            ->pluck('sku')
            ->take($batchSize)
            ->toArray();

        // Use raw query since we're in Query Builder context
        $skus = DB::table('products as p')
            ->leftJoin('product_seo_overrides as s', 's.sku', '=', 'p.sku')
            ->where('p.present', 1)
            ->whereNull('s.sku')
            ->limit($batchSize)
            ->pluck('p.sku')
            ->toArray();

        $count = count($skus);
        $this->info("Найдено {$count} товаров без SEO (пакет: {$batchSize})");

        if ($count === 0) {
            $this->info('Нет товаров для генерации.');
            return 0;
        }

        if ($this->option('dry-run')) {
            $this->info("[dry-run] Будет обработано: " . implode(', ', array_slice($skus, 0, 5)) . ($count > 5 ? '...' : ''));
            return 0;
        }

        if ($this->option('sync')) {
            $bar = $this->output->createProgressBar($count);
            $bar->start();

            $result = $seoGen->generateBatch($skus, (bool) $this->option('overwrite'));

            $bar->finish();
            $this->newLine();
            $this->info("Успешно: " . count($result['success']) . ", Ошибок: " . count($result['failed']));

            if (!empty($result['failed'])) {
                foreach ($result['failed'] as $failedSku => $error) {
                    $this->warn("  ✗ {$failedSku}: {$error}");
                }
            }
        } else {
            foreach ($skus as $sku) {
                GenerateProductSeoJob::dispatch($sku, (bool) $this->option('overwrite'));
            }
            $this->info("{$count} задач добавлено в очередь.");
        }

        return 0;
    }
}
