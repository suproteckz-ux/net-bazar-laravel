<?php

namespace App\Console\Commands;

use App\Http\Controllers\SitemapController;
use App\Services\SupplierAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class IoIndex extends Command
{
    protected $signature = 'io:index {products} {categories}';

    protected $description = 'Release verified Import Oils cards and populated categories to the sitemap';

    public function handle(): int
    {
        $report = SupplierAudit::report();
        $eligible = $report['products']->filter(fn ($p) => $p->source === 'io' && $p->present && $p->url_slug && $p->brand && $p->name && $p->article && $p->price_kzt > 0 && $p->stock == $p->quantity && count($p->groups) >= 2);
        $active = $report['categories']->where('is_active', 1);
        if ($eligible->count() !== (int) $this->argument('products') || $eligible->count() !== $report['products']->count() || $active->count() !== (int) $this->argument('categories') || $report['queue'] || ! $eligible->count()) {
            $this->error('Supplier counts or eligibility mismatch');

            return self::FAILURE;
        }
        DB::transaction(function () use ($eligible, $active) {
            DB::table('supplier_products')->where('supplier_code', 'io')->whereIn('sku', $eligible->pluck('sku'))->update(['indexable' => true]);
            DB::table('supplier_categories')->where('supplier_code', 'io')->whereIn('manual_category_id', $active->pluck('id'))->update(['indexable' => true]);
        });
        SitemapController::forgetProductCache();
        $host = parse_url(config('netbazar.contact.site_url'), PHP_URL_HOST) ?: 'default';
        Cache::forget("sitemap.$host:manual-categories");
        $this->info("Indexed eligibility products={$eligible->count()} categories={$active->count()}");

        return self::SUCCESS;
    }
}
