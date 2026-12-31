<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$id = (string) env('REDIS_SMOKE_ID', 'local');
$manifest = storage_path('framework/redis-smoke-'.$id.'.json');
if (! is_file($manifest)) {
    throw new RuntimeException('Redis smoke manifest was not created.');
}
$data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$cacheKey = (string) ($data['cache_key'] ?? '');
$sessionId = (string) ($data['session_id'] ?? '');
if ($cacheKey === '' || $sessionId === '') {
    throw new RuntimeException('Redis smoke manifest is incomplete.');
}

if (Cache::store('redis')->get($cacheKey.':cache') !== 'connected') {
    throw new RuntimeException('Redis cache round-trip failed.');
}
if (Cache::store('redis')->get($cacheKey.':job') !== 'processed-by-redis-worker') {
    throw new RuntimeException('Redis queue worker did not process its smoke job.');
}

$session = app('session')->driver('redis');
$session->setId($sessionId);
$session->start();
if ($session->get('release_smoke') !== $cacheKey.':session-ok') {
    throw new RuntimeException('Redis-backed session round-trip failed.');
}

Cache::store('redis')->forget($cacheKey.':cache');
Cache::store('redis')->forget($cacheKey.':job');
$session->flush();
$session->save();
unlink($manifest);

echo "Redis cache, session, and worker round-trips passed.\n";
