<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;

/**
 * VOICE-COACH-0 spike: the temporary signed-URL endpoint used to prove the app can
 * open the private Arabic agent before phase 1 creates persisted calls.
 */
class VoiceCoachSpikeTest extends ApiTestCase
{
    private function configureElevenLabs(): void
    {
        config([
            'voice_coach.api_key' => 'test-key',
            'voice_coach.agent_id' => 'agent-1',
            'voice_coach.signed_url_ttl_seconds' => 900,
        ]);
    }

    public function test_spike_session_returns_a_signed_url(): void
    {
        $this->configureElevenLabs();
        Http::fake([
            'https://api.elevenlabs.io/v1/convai/conversation/get-signed-url*' => Http::response([
                'signed_url' => 'wss://api.elevenlabs.io/v1/convai/conversation?agent_id=agent-1',
            ]),
        ]);

        $response = $this->as($this->client())
            ->postJson('/api/v1/voice-calls/spike-session')
            ->assertOk()
            ->assertJsonStructure(['data' => ['signed_url', 'expires_at']])
            ->assertJsonPath(
                'data.signed_url',
                'wss://api.elevenlabs.io/v1/convai/conversation?agent_id=agent-1',
            );

        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertStringNotContainsString('test-key', $response->getContent());

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/convai/conversation/get-signed-url')
            && str_contains($request->url(), 'agent_id=agent-1')
            && $request->hasHeader('xi-api-key', 'test-key'));
    }

    public function test_spike_session_requires_authentication(): void
    {
        Http::fake();

        $this->postJson('/api/v1/voice-calls/spike-session')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');

        Http::assertNothingSent();
    }

    public function test_spike_session_maps_upstream_errors_to_the_api_envelope(): void
    {
        $this->configureElevenLabs();
        Http::fake([
            'https://api.elevenlabs.io/*' => Http::response(['detail' => 'boom'], 500),
        ]);

        $this->as($this->client())
            ->postJson('/api/v1/voice-calls/spike-session')
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'ELEVENLABS_UNAVAILABLE')
            ->assertJsonPath('error.details.status', 500);
    }

    public function test_spike_session_returns_503_when_elevenlabs_is_not_configured(): void
    {
        config([
            'voice_coach.api_key' => null,
            'voice_coach.agent_id' => null,
        ]);
        Http::fake();

        $this->as($this->client())
            ->postJson('/api/v1/voice-calls/spike-session')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'VOICE_COACH_NOT_CONFIGURED');

        Http::assertNothingSent();
    }
}
