<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IoPhotosPublish extends Command
{
    protected $signature = 'io:photos:publish
        {--only= : Comma-separated original SHA-256 hashes to publish (default: all confident)}
        {--dry-run : Show what would be published without writing}
        {--max-residual=0.08 : Max allowed residual score}';

    protected $description = 'Publish IO watermark-removed photos (copies clean PNGs, inserts tracking rows)';

    public function handle(): int
    {
        $reviewDir = storage_path('app/private/io-photo-review');
        $batchFile = $reviewDir.'/batch.json';

        if (! file_exists($batchFile)) {
            $this->error('batch.json not found. Run: IO_PHOTOS_APPROVED=io5 node tools/io-photos.cjs batch');

            return 1;
        }

        // Merge batch + sample records; fall back to deploy-manifest.json (for production use)
        $byKey = [];
        $sources = ['batch.json', 'sample.json', 'deploy-manifest.json'];
        foreach ($sources as $fname) {
            $f = $reviewDir.'/'.$fname;
            if (! file_exists($f)) {
                continue;
            }
            $data = json_decode(file_get_contents($f), true);
            foreach ($data['records'] ?? [] as $r) {
                $byKey[$r['key']] = $r;
            }
        }
        $records = array_values($byKey);
        $maxResidual = (float) $this->option('max-residual');
        $only = $this->option('only') ? explode(',', $this->option('only')) : null;
        $isDry = $this->option('dry-run');

        $cleanDir = storage_path('app/private/io-clean');
        if (! $isDry) {
            @mkdir($cleanDir, 0755, true);
        }

        $published = 0;
        $skipped = 0;
        $errors = 0;
        $doubtful = [];

        foreach ($records as $rec) {
            if (! ($rec['marked'] ?? false)) {
                continue;
            }
            $key = $rec['key'];
            if ($only && ! in_array($key, $only, true)) {
                continue;
            }

            $score = $rec['score'] ?? 0;
            $residual = $rec['residual'] ?? null;
            $output = $rec['output'] ?? null;

            if ($residual === null || $output === null) {
                $this->warn("SKIP $key — no output (processing error)");
                $skipped++;
                continue;
            }

            if (abs($residual) > $maxResidual) {
                $doubtful[] = ['key' => $key, 'score' => $score, 'residual' => $residual, 'ids' => $rec['ids'] ?? ''];
                $this->warn("DOUBTFUL $key residual=".round($residual, 4).' (> '.$maxResidual.')');
                $skipped++;
                continue;
            }

            $src = $reviewDir.'/io5-'.$key.'.png';
            if (! file_exists($src)) {
                $this->warn("SKIP $key — png missing at $src");
                $skipped++;
                continue;
            }

            $dest = $cleanDir.'/'.$key.'.png';

            if (DB::table('supplier_media_io_clean')->where('original_sha256', $key)->exists()) {
                $this->line("ALREADY $key");
                $skipped++;
                continue;
            }

            if ($isDry) {
                $this->line("WOULD PUBLISH $key score=$score residual=$residual");
                $published++;
                continue;
            }

            if (! copy($src, $dest)) {
                $this->error("COPY FAILED $key");
                $errors++;
                continue;
            }

            DB::table('supplier_media_io_clean')->insertOrIgnore([
                'original_sha256' => $key,
                'output_sha256' => $output,
                'score' => $score,
                'residual' => $residual,
            ]);

            $this->line("PUBLISHED $key");
            $published++;
        }

        $this->newLine();
        $this->info("Published: $published  Skipped: $skipped  Errors: $errors");

        if ($doubtful) {
            $this->newLine();
            $this->warn(count($doubtful).' doubtful results (residual > '.$maxResidual.') — review manually:');
            foreach ($doubtful as $d) {
                $this->line("  {$d['key']}  score={$d['score']}  residual={$d['residual']}  ids={$d['ids']}");
            }
        }

        return $errors > 0 ? 1 : 0;
    }
}
