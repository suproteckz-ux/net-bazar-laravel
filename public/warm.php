<?php
declare(strict_types=1);

// One-shot OPcache flush, authenticated via IO_OFFERS_SHA256 from .env.
// POST h=<sha256(io05_raw_token)>  →  opcache_reset()  →  delete this file.
$env = __DIR__.'/../.env';
$expected = '';
if (is_readable($env)) {
    $src = file_get_contents($env);
    if (preg_match('/^IO_OFFERS_SHA256\s*=\s*([a-f0-9]{64})/m', $src, $m)) {
        $expected = $m[1];
    }
}
$provided = (string) ($_POST['h'] ?? '');
if (strlen($expected) !== 64 || !hash_equals($expected, $provided)) {
    http_response_code(403);
    exit;
}
$ok = function_exists('opcache_reset') && opcache_reset();
header('Content-Type: application/json');
echo json_encode(['ok' => $ok, 'ts' => time()]);
