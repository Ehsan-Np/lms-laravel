<?php

namespace Tests\Feature;

use Tests\TestCase;

class ReadinessEndpointTest extends TestCase
{
    public function test_readiness_does_not_require_redis_when_database_services_are_not_using_it(): void
    {
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'database',
        ]);

        $this->getJson('/ready')->assertOk()->assertJson(['status' => 'ready']);
    }
}
