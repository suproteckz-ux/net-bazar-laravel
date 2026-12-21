<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class IoPhotosRollback extends Command
{
    protected $signature = 'io:photos:rollback
        {sha256? : Original SHA-256 to roll back (omit for --all)}
        {--all : Roll back all published photos}
        {--dry-run : Show what would be removed}';

    protected $description = 'Roll back published IO clean photos (deletes clean PNGs + tracking rows)';

    public function handle(): int
    {
        $sha256 = $this->argument('sha256');
        $all = $this->option('all');
        $isDry = $this->option('dry-run');
        $cleanDir = storage_path('app/private/io-clean');

        if (! $sha256 && ! $all) {
            $this->error('Specify a sha256 or --all');

            return 1;
        }

        $query = DB::table('supplier_media_io_clean');
        if ($sha256) {
            $query->where('original_sha256', $sha256);
        }
        $rows = $query->get(['original_sha256']);

        if ($rows->isEmpty()) {
            $this->info('Nothing to roll back.');

            return 0;
        }

        foreach ($rows as $row) {
            $file = $cleanDir.'/'.$row->original_sha256.'.png';
            if ($isDry) {
                $this->line("WOULD REMOVE $row->original_sha256 (file ".($file && file_exists($file) ? 'exists' : 'missing').')');
                continue;
            }

            if (file_exists($file)) {
                unlink($file);
            }
            DB::table('supplier_media_io_clean')->where('original_sha256', $row->original_sha256)->delete();
            $this->line("REMOVED $row->original_sha256");
        }

        if (! $isDry) {
            $this->info(count($rows).' entries rolled back.');
        }

        return 0;
    }
}
