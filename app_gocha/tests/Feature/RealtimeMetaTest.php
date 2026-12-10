<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * GET /api/meta tells the apps where the realtime socket is. The apps keep
 * realtime off (and poll) unless this is published, so it must stay null
 * until the socket server is really in use.
 */
class RealtimeMetaTest extends TestCase
{
    public function test_realtime_is_off_by_default(): void
    {
        $this->getJson('/api/meta')->assertOk()->assertJsonPath('realtime', null);
    }

    public function test_realtime_stays_off_until_driver_key_and_public_host_are_all_set(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'local-key',
            'gocha.realtime.client_host' => null,
        ]);
        $this->getJson('/api/meta')->assertJsonPath('realtime', null);

        config([
            'broadcasting.default' => 'null',
            'gocha.realtime.client_host' => 'app.gocha.ai',
        ]);
        $this->getJson('/api/meta')->assertJsonPath('realtime', null);

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => '',
        ]);
        $this->getJson('/api/meta')->assertJsonPath('realtime', null);
    }

    public function test_realtime_publishes_the_public_socket_address_and_never_the_secret(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'local-key',
            'broadcasting.connections.reverb.secret' => 'local-secret',
            'gocha.realtime.client_host' => 'app.gocha.ai',
            'gocha.realtime.client_port' => 443,
            'gocha.realtime.client_scheme' => 'https',
            'gocha.realtime.client_path' => '/ws',
        ]);

        $response = $this->getJson('/api/meta')->assertOk();

        $response->assertJsonPath('realtime', [
            'key' => 'local-key',
            'host' => 'app.gocha.ai',
            'port' => 443,
            'scheme' => 'https',
            'path' => '/ws',
        ]);
        $this->assertStringNotContainsString('local-secret', $response->getContent());
    }
}
