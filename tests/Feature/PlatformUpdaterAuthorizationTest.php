<?php

namespace Tests\Feature;

use Tests\TestCase;

class PlatformUpdaterAuthorizationTest extends TestCase
{
    public function test_updater_status_and_write_actions_require_authentication(): void
    {
        $this->getJson('/api/platform/updater')->assertUnauthorized();
        $this->postJson('/api/platform/updater/upload')->assertUnauthorized();
        $this->postJson('/api/platform/updater/download', ['url' => 'https://example.test/release.zip'])->assertUnauthorized();
        $this->postJson('/api/platform/updater/apply', [])->assertUnauthorized();
    }
}
