<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

class SupplierParts
{
    public static function directory(): string
    {
        return storage_path('app/private/io-parts');
    }

    public static function put(string $hash, string $data): void
    {
        abort_unless(config('suppliers.io.mode') === 'bulk', 403);
        abort_unless(strlen($data) > 0 && strlen($data) <= 700000 && hash_equals($hash, hash('sha256', $data)), 422);
        File::ensureDirectoryExists(self::directory());
        File::replace(self::directory().'/'.$hash, $data, 0600);
    }

    public static function read(array $parts, int $length): string
    {
        abort_unless(config('suppliers.io.mode') === 'bulk' && array_is_list($parts) && count($parts) > 0 && count($parts) <= 128, 422);
        $bytes = '';
        foreach ($parts as $hash) {
            abort_unless(is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash), 422);
            $path = self::directory().'/'.$hash;
            abort_unless(is_file($path), 409);
            $chunk = File::get($path);
            abort_unless(hash_equals($hash, hash('sha256', $chunk)) && strlen($chunk) + strlen($bytes) <= $length, 422);
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
