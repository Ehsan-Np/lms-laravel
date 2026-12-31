<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\RedisQueueSmokeJob;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$id = (string) env('REDIS_SMOKE_ID', 'local');
$cacheKey = 'schoolyar:release-smoke:'.$id;
$sessionId = 'schoolyar-smoke-'.Str::random(32);

$ping = Redis::connection()->ping();
if (! $ping) {
    throw new RuntimeException('Redis ping did not return a successful response.');
}

Cache::store('redis')->put($cacheKey.':cache', 'connected', 120);
$session = app('session')->driver('redis');
$session->setId($sessionId);
$session->start();
$session->put('release_smoke', $cacheKey.':session-ok');
$session->save();

RedisQueueSmokeJob::dispatch($cacheKey.':job')
    ->onConnection('redis')
    ->onQueue('release-smoke');

file_put_contents(storage_path('framework/redis-smoke-'.$id.'.json'), json_encode([
    'cache_key' => $cacheKey,
    'session_id' => $sessionId,
], JSON_THROW_ON_ERROR));

echo "Redis connectivity, cache, session, and queue dispatch checks passed.\n";
