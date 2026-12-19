<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;

class IoPilot extends Command
{
    protected $signature = 'io:pilot {mode : validate, pilot or off} {verifier? : SHA-256 verifier only}';

    protected $description = 'Open a temporary Import Oils validation session, promote it or revoke it';

    public function handle(): int
    {
        $mode = $this->argument('mode');
        $path = storage_path('app/private/io-pilot.json');
        if ($mode === 'off') {
            if (is_file($path) && ! File::delete($path)) {
                return self::FAILURE;
            }
            $this->info('Pilot revoked');

            return self::SUCCESS;
        }
        if (config('suppliers.io.mode') !== 'off' || config('suppliers.io.token')) {
            $this->error('Existing supplier configuration. No change.');

            return self::FAILURE;
        }
        if ($mode === 'validate' && preg_match('/^[0-9a-f]{64}$/D', (string) $this->argument('verifier'))) {
            $grant = ['mode' => 'validate', 'expires' => time() + 1800, 'digest' => $this->argument('verifier')];
        } elseif ($mode === 'pilot' && is_file($path)) {
            $grant = Crypt::decryptString(File::get($path));
            $grant = json_decode($grant, true, flags: JSON_THROW_ON_ERROR);
            if ($grant['mode'] !== 'validate' || $grant['expires'] <= time()) {
                return self::FAILURE;
            }
            $grant['mode'] = 'pilot';
        } else {
            $this->error('Invalid mode, verifier or session.');

            return self::FAILURE;
        }
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, Crypt::encryptString(json_encode($grant, JSON_THROW_ON_ERROR)), 0600);
        $this->info('Temporary IO mode '.$mode.' until '.gmdate('H:i:s', $grant['expires']).' UTC');

        return self::SUCCESS;
    }
}
