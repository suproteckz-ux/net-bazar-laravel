<?php

namespace App\Console\Commands;

use App\Http\Controllers\SitemapController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class VividIndex extends Command
{
    protected $signature = 'vivid:index {products} {categories} {--apply}';

    protected $description = 'Проверить публичные страницы Vivid и разрешить индексацию пригодных';

    public function handle(): int
    {
        $ok = DB::transaction(function () {
            $products = DB::table('supplier_products as s')->join('products as p', 'p.sku', '=', 's.sku')
                ->where('s.supplier_code', 'vivid')->where('p.source', 'vivid')->where('p.present', 1)
                ->orderBy('p.sku')->lockForUpdate()->get(['p.sku', 'p.url_slug', 'p.name', 'p.brand', 's.article', 's.indexable']);
            $categories = DB::table('supplier_categories as s')->join('manual_categories as c', 'c.id', '=', 's.manual_category_id')
                ->where('s.supplier_code', 'vivid')->where('c.is_active', 1)->lockForUpdate()->get(['c.id', 'c.slug', 'c.name', 's.indexable']);
            if (! $products->count() || ! $categories->count() || $products->count() !== (int) $this->argument('products')
                || $categories->count() !== (int) $this->argument('categories')) {
                $this->error("Число активных записей изменилось · {$products->count()} / {$categories->count()}");

                return false;
            }
            $valid = $products->filter(fn ($p) => filled($p->name) && filled($p->brand) && filled($p->article)
                && preg_match('/^[a-z0-9-]+$/D', (string) $p->url_slug));
            $groups = $categories->filter(fn ($c) => filled($c->name) && preg_match('/^auto-[a-f0-9]{18}$/D', (string) $c->slug));
            $links = DB::table('product_manual_categories')->whereIn('sku', $valid->pluck('sku'))
                ->whereIn('manual_category_id', $groups->pluck('id'))->get(['sku', 'manual_category_id']);
            $skus = $links->pluck('sku')->unique()->values();
            $ids = $links->pluck('manual_category_id')->unique()->values();
            $this->info("Пригодны товары {$skus->count()}/{$products->count()} · категории {$ids->count()}/{$categories->count()}");
            if ($this->option('apply')) {
                $p = DB::table('supplier_products')->where('supplier_code', 'vivid')->where('indexable', false)
                    ->whereIn('sku', $skus)->update(['indexable' => true]);
                $c = DB::table('supplier_categories')->where('supplier_code', 'vivid')->where('indexable', false)
                    ->whereIn('manual_category_id', $ids)->update(['indexable' => true]);
                $this->info("Открыто товаров {$p} · категорий {$c}");
            }

            return true;
        });
        if ($ok && $this->option('apply')) {
            SitemapController::forgetProductCache();
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
