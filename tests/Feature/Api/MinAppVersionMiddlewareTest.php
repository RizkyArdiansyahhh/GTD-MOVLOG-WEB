<?php

namespace Tests\Feature\Api;

use Tests\TestCase;

class MinAppVersionMiddlewareTest extends TestCase
{
    public function test_missing_header_allowed_when_enforce_is_false(): void
    {
        config(['app.min_mobile_version' => '2.0.0', 'app.min_mobile_version_enforce' => false]);

        $res = $this->postJson('/api/v1/auth/login', []);
        $this->assertNotSame(426, $res->status());
    }

    public function test_missing_header_rejected_426_when_enforce_is_true(): void
    {
        config(['app.min_mobile_version' => '2.0.0', 'app.min_mobile_version_enforce' => true]);

        $res = $this->postJson('/api/v1/auth/login', []);
        $res->assertStatus(426)
            ->assertJsonPath('error_code', 'APP_UPDATE_REQUIRED');
    }

    public function test_outdated_version_rejected_426_when_enforce_is_true(): void
    {
        config(['app.min_mobile_version' => '2.0.0', 'app.min_mobile_version_enforce' => true]);

        $res = $this->withHeaders(['X-App-Version' => '1.5.0'])->postJson('/api/v1/auth/login', []);
        $res->assertStatus(426)
            ->assertJsonPath('error_code', 'APP_UPDATE_REQUIRED');
    }

    public function test_supported_version_allowed_when_enforce_is_true(): void
    {
        config(['app.min_mobile_version' => '2.0.0', 'app.min_mobile_version_enforce' => true]);

        $res = $this->withHeaders(['X-App-Version' => '2.0.0'])->postJson('/api/v1/auth/login', []);
        $this->assertNotSame(426, $res->status());
    }
}
