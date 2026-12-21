<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class IoPhotosAuto extends Command
{
    protected $signature = 'io:photos:auto
        {--max-residual=0.06 : Max residual for auto-publish (conservative)}
        {--dry-run : Process but do not publish}';

    protected $description = 'Process new IO photos (new mode) and auto-publish confident results';

    public function handle(): int
    {
        $reviewDir = storage_path('app/private/io-photo-review');
        $cleanDir = storage_path('app/private/io-clean');
        $toolPath = base_path('tools/io-photos.cjs');

        if (! file_exists($reviewDir.'/io5-existing.json')) {
            $this->error('Baseline missing. Run dry-run first: node tools/io-photos.cjs dry-run');

            return 1;
        }

        $this->info('Running io-photos new mode…');

        $nodePath = env('IO_NODE_PATH', '');
        $env = array_merge($_ENV, [
            'IO_PHOTOS_APPROVED' => 'io5',
            'NODE_PATH' => $nodePath ?: '',
        ]);

        $proc = new Process(['node', $toolPath, 'new'], base_path(), $env, null, 300);
        $proc->run(function ($type, $buf) {
            $this->line(trim($buf));
        });

        if (! $proc->isSuccessful()) {
            $this->error('Node process failed: '.$proc->getErrorOutput());

            return 1;
        }

        $newFile = $reviewDir.'/new.json';
        if (! file_exists($newFile)) {
            $this->info('No new photos to process.');

            return 0;
        }

        $batch = json_decode(file_get_contents($newFile), true);
        $records = $batch['records'] ?? [];
        $maxResidual = (float) $this->option('max-residual');
        $isDry = $this->option('dry-run');

        @mkdir($cleanDir, 0755, true);
        $published = 0;
        $skipped = 0;

        foreach ($records as $rec) {
            if (! ($rec['marked'] ?? false)) {
                continue;
            }
            $key = $rec['key'];
            $residual = $rec['residual'] ?? null;
            $output = $rec['output'] ?? null;
            $score = $rec['score'] ?? 0;

            if ($residual === null || $output === null || abs($residual) > $maxResidual) {
                $this->warn("SKIP $key (residual=".($residual ?? 'null').' > '.$maxResidual.')');
                $skipped++;
                continue;
            }

            $src = $reviewDir.'/io5-'.$key.'.png';
            if (! file_exists($src)) {
                $skipped++;
                continue;
            }

            if ($isDry) {
                $this->line("WOULD AUTO-PUBLISH $key score=$score residual=$residual");
                $published++;
                continue;
            }

            $dest = $cleanDir.'/'.$key.'.png';
            if (! copy($src, $dest)) {
                $this->warn("Copy failed: $key");
                $skipped++;
                continue;
            }

            DB::table('supplier_media_io_clean')->insertOrIgnore([
                'original_sha256' => $key,
                'output_sha256' => $output,
                'score' => $score,
                'residual' => $residual,
            ]);

            $this->line("AUTO-PUBLISHED $key");
            $published++;
        }

        $this->newLine();
        $this->info("Auto-published: $published  Skipped: $skipped");

        return 0;
    }
}
