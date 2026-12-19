<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class IoStatus extends Command
{
    protected $signature = 'io:status';

    protected $description = 'Read-only deployment and XML checks for the Import Oils pilot';

    public function handle(): int
    {
        $this->line('IO runtime '.PHP_VERSION.' post='.ini_get('post_max_size').' memory='.ini_get('memory_limit'));
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->line('IO database '.DB::scalar('SELECT VERSION()').' packet='.DB::scalar('SELECT @@max_allowed_packet'));
        }
        $this->line('IO mode='.config('suppliers.io.mode', 'off').' tables='.collect(['supplier_categories', 'supplier_products', 'supplier_media', 'supplier_product_media', 'supplier_operations'])->filter(fn ($t) => Schema::hasTable($t))->count());
        foreach (['products', 'orders', 'manual_categories', 'product_seo_overrides', 'kaspi_work_queue'] as $table) {
            $this->line('IO '.$table.'='.DB::table($table)->count());
        }
        $run = DB::table('catalog_sync_runs')->orderByDesc('time')->first();
        if ($run) {
            $this->line('IO XML '.$run->time.' '.(json_decode($run->report_json, true)['result'] ?? 'unknown').' count='.$run->offer_count);
        }
        if (Schema::hasTable('supplier_products')) {
            $keys = DB::table('supplier_products')->where('supplier_code', 'io')->pluck('sku');
            $this->line('IO products='.$keys->count().' categories='.DB::table('supplier_categories')->where('supplier_code', 'io')->count().' queue='.DB::table('kaspi_work_queue')->whereIn('sku', $keys)->count());
            foreach (DB::table('products as p')->join('stock_pp3 as s', 'p.sku', '=', 's.sku')->whereIn('p.sku', $keys)->orderBy('p.sku')->limit(5)->get(['p.sku', 'p.quantity', 'p.price_kzt', 's.quantity as stock', 'p.present', 'p.url_slug']) as $item) {
                $this->line('IO row '.implode(' ', (array) $item));
            }
        }

        return self::SUCCESS;
    }
}
