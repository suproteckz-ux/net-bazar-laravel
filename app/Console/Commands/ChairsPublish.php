<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ChairsPublish extends Command
{
    protected $signature   = 'chairs:publish';
    protected $description = 'Make all imported chairs products publicly visible (set present=1)';

    public function handle(): int
    {
        $count = DB::table('products')->where('source', 'chairs')->where('present', 0)->count();
        if ($count === 0) {
            $this->info('No staged chairs products to publish.');
            return 0;
        }
        DB::table('products')->where('source', 'chairs')->where('present', 0)->update(['present' => 1]);
        $this->info("Published {$count} chairs product(s).");
        return 0;
    }
}
