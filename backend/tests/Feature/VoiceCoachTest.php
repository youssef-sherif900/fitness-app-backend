<?php

namespace Tests\Feature;

use App\Models\CoachPreference;
use App\Models\VoiceCall;
use Illuminate\Support\Facades\Http;

/**
 * VOICE-COACH-1 feature coverage: preferences/consent, on-demand call creation,
 * rate limiting, ownership, history shape and the ElevenLabs session bootstrap.
 */
class VoiceCoachTest extends ApiTestCase
{
    private function enableCoach($user, array $overrides = []): void
    {
        $this->as($user)->putJson('/api/v1/coach/preferences', array_merge([
            'enabled' => true,
            'persona' => 'supportive',
            'dialect' => 'egyptian',
            'roast_intensity' => 0,
            'consent_roasting' => true,
            'timezone' => 'UTC',
        ], $overrides))->assertOk();
    }

    public function test_preferences_defaults_and_consent_validation(): void
    {
        $user = $this->client(['name' => 'Alice', 'timezone' => 'Africa/Cairo']);

        $this->as($user)->getJson('/api/v1/coach/preferences')->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.persona', 'supportive')
            ->assertJsonPath('data.roast_intensity', 0)
            ->assertJsonPath('data.dialect', 'egyptian')
            ->assertJsonPath('data.timezone', 'Africa/Cairo')
            ->assertJsonPath('data.consent_roasting', false);

        $this->as($user)->putJson('/api/v1/coach/preferences', ['timezone' => 'Mars/Olympus'])
            ->assertUnprocessable();
        $this->as($user)->putJson('/api/v1/coach/preferences', ['persona' => 'bogus'])
            ->assertUnprocessable();
        $this->as($user)->putJson('/api/v1/coach/preferences', ['call_days' => [1, 1]])
            ->assertUnprocessable();

        // Intensity above 0 is rejected until consent is explicit.
        $this->as($user)->putJson('/api/v1/coach/preferences', ['roast_intensity' => 2])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ROAST_CONSENT_REQUIRED');

        $this->as($user)->putJson('/api/v1/coach/preferences', [
            'enabled' => true,
            'persona' => 'drill_sergeant',
            'dialect' => 'gulf',
            'roast_intensity' => 2,
            'consent_roasting' => true,
            'call_days' => [1, 3, 5],
            'call_time' => '07:30:00',
            'off_limits_topics' => ['my job'],
        ])->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.persona', 'drill_sergeant')
            ->assertJsonPath('data.dialect', 'gulf')
            ->assertJsonPath('data.roast_intensity', 2)
            ->assertJsonPath('data.call_days', [1, 3, 5])
            ->assertJsonPath('data.call_time', '07:30')
            ->assertJsonPath('data.consent_roasting', true)
            ->assertJsonPath('data.off_limits_topics', ['my job']);

        $this->assertNotNull(CoachPreference::where('user_id', $user->id)->value('consent_roasting_at'));

        // Revoking consent turns roasting off and clears the timestamp.
        $this->as($user)->putJson('/api/v1/coach/preferences', ['consent_roasting' => false])
            ->assertOk()
            ->assertJsonPath('data.consent_roasting', false)
            ->assertJsonPath('data.roast_intensity', 0);

        $this->assertNull(CoachPreference::where('user_id', $user->id)->value('consent_roasting_at'));
    }

    public function test_call_me_now_requires_an_enabled_coach_and_roast_consent(): void
    {
        $user = $this->client();

        $this->as($user)->postJson('/api/v1/voice-calls/now')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'COACH_DISABLED');

        $preferences = CoachPreference::forUser($user);
        $preferences->update(['enabled' => true, 'roast_intensity' => 2]);

        $this->as($user)->postJson('/api/v1/voice-calls/now')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ROAST_CONSENT_REQUIRED');
    }

    public function test_call_me_now_reuses_a_live_call_instead_of_creating_a_second(): void
    {
        $user = $this->client(['name' => 'Alice']);
        $this->enableCoach($user);

        $first = $this->as($user)->postJson('/api/v1/voice-calls/now')->assertCreated()->json('data');
        $this->assertSame('scheduled', $first['status']);
        $this->assertSame(0, $first['roast_level']);
        $this->assertDatabaseCount('voice_calls', 1);

        $second = $this->as($user)->postJson('/api/v1/voice-calls/now')->assertOk()->json('data');
        $this->assertSame($first['id'], $second['id']);
        $this->assertTrue($second['reused']);
        $this->assertDatabaseCount('voice_calls', 1);
    }

    public function test_call_me_now_is_rate_limited_per_user(): void
    {
        config(['voice_coach.call_rate_limit_per_day' => 1]);

        $user = $this->client();
        $this->enableCoach($user);

        $this->as($user)->postJson('/api/v1/voice-calls/now')->assertCreated();
        $this->as($user)->postJson('/api/v1/voice-calls/now')
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_session_checks_ownership_and_call_status(): void
    {
        $owner = $this->client();
        $other = $this->client();
        $this->enableCoach($owner);
        $call = $this->as($owner)->postJson('/api/v1/voice-calls/now')->assertCreated()->json('data');

        $this->as($other)->postJson("/api/v1/voice-calls/{$call['id']}/session")->assertNotFound();

        VoiceCall::whereKey($call['id'])->update(['status' => 'completed']);
        $this->as($owner)->postJson("/api/v1/voice-calls/{$call['id']}/session")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CALL_NOT_AVAILABLE');
    }

    public function test_session_returns_elevenlabs_credentials_and_prompt_overrides(): void
    {
        config([
            'voice_coach.api_key' => 'test-key',
            'voice_coach.agent_id' => 'agent-1',
            'voice_coach.tts.voice_id' => 'voice-1',
        ]);

        Http::fake([
            'https://api.elevenlabs.io/v1/convai/conversation/get-signed-url*' => Http::response([
                'signed_url' => 'wss://api.elevenlabs.io/v1/convai/conversation?agent_id=agent-1',
            ]),
            'https://api.elevenlabs.io/v1/convai/conversation/token*' => Http::response([
                'token' => 'conversation-token-123',
            ]),
        ]);

        $user = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);
        $this->enableCoach($user);
        $call = $this->as($user)->postJson('/api/v1/voice-calls/now')->assertCreated()->json('data');

        $session = $this->as($user)->postJson("/api/v1/voice-calls/{$call['id']}/session")->assertOk()->json('data');

        $this->assertSame($call['id'], $session['call_id']);
        $this->assertSame('ringing', $session['status']);
        $this->assertSame('wss://api.elevenlabs.io/v1/convai/conversation?agent_id=agent-1', $session['signed_url']);
        $this->assertSame('conversation-token-123', $session['conversation_token']);
        $this->assertNotNull($session['expires_at']);
        $this->assertSame('Alice', $session['dynamic_variables']['user_name']);
        $this->assertSame('supportive', $session['dynamic_variables']['persona']);
        $this->assertSame('ar', $session['overrides']['agent']['language']);
        $this->assertSame('voice-1', $session['overrides']['tts']['voiceId']);
        $this->assertStringContainsString('Alice', $session['overrides']['agent']['prompt']['prompt']);
        $this->assertStringContainsString('Alice', $session['overrides']['agent']['firstMessage']);
        $this->assertStringNotContainsString('test-key', json_encode($session));

        $this->assertDatabaseHas('voice_calls', [
            'id' => $call['id'],
            'status' => 'ringing',
        ]);
        $this->assertNotNull(VoiceCall::find($call['id'])->started_at);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/get-signed-url')
            && str_contains($request->url(), 'agent_id=agent-1')
            && $request->hasHeader('xi-api-key', 'test-key'));
    }

    public function test_history_excludes_transcripts_and_context_snapshots(): void
    {
        $user = $this->client();
        $other = $this->client();

        VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'completed',
            'scheduled_for' => now(),
            'started_at' => now()->subMinutes(10),
            'ended_at' => now(),
            'duration_s' => 600,
            'adherence_score' => 82,
            'roast_level' => 1,
            'summary' => 'Good call about protein.',
            'transcript' => [['role' => 'agent', 'text' => 'Hello']],
            'context_snapshot' => ['profile' => ['name' => 'Alice']],
        ]);
        VoiceCall::create(['user_id' => $other->id, 'status' => 'completed']);

        $row = $this->as($user)->getJson('/api/v1/voice-calls')->assertOk()->json('data.0');

        $this->assertSame('completed', $row['status']);
        $this->assertSame(82, $row['adherence_score']);
        $this->assertSame('Good call about protein.', $row['summary']);
        $this->assertArrayNotHasKey('transcript', $row);
        $this->assertArrayNotHasKey('context_snapshot', $row);

        $this->as($user)->getJson('/api/v1/voice-calls')->assertOk()->assertJsonCount(1, 'data');
    }
}
