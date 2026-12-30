<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_returns_minimal_json(): void
    {
        $response = $this->getJson('/health');

        $response->assertOk();
        $response->assertExactJson(['status' => 'ok']);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }
}
