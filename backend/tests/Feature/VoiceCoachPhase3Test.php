<?php

namespace Tests\Feature;

use App\Models\CoachPreference;
use App\Models\Exercise;
use App\Models\FoodLog;
use App\Models\Target;
use App\Models\User;
use App\Models\VoiceCall;
use App\Models\Workout;
use App\Models\WorkoutExercise;
use App\Models\WorkoutSet;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * VOICE-COACH-3: signed post-call webhook, idempotent ingestion, live server
 * tools with owner scoping, conversation binding, and the call detail endpoint.
 */
class VoiceCoachPhase3Test extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'test-webhook-secret';
    private const TOOLS_SECRET = 'test-tools-secret';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-31 10:00:00');
        config([
            'voice_coach.webhook_secret' => self::WEBHOOK_SECRET,
            'voice_coach.tools_secret' => self::TOOLS_SECRET,
            'voice_coach.webhook_tolerance_seconds' => 300,
            'voice_coach.api_key' => 'test-key',
            'voice_coach.agent_id' => 'agent-1',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function enableCoach(User $user): void
    {
        CoachPreference::forUser($user)->update([
            'enabled' => true,
            'roast_intensity' => 0,
            'consent_roasting_at' => null,
        ]);
    }

    private function liveCall(User $user, string $conversationId = 'conv-1'): VoiceCall
    {
        $this->enableCoach($user);
        $id = $this->as($user)->postJson('/api/v1/voice-calls/now')->assertCreated()->json('data.id');

        $this->as($user)->postJson("/api/v1/voice-calls/{$id}/conversation", [
            'conversation_id' => $conversationId,
        ])->assertOk()
            ->assertJsonPath('data.el_conversation_id', $conversationId)
            ->assertJsonPath('data.status', 'in_progress');

        return VoiceCall::findOrFail($id);
    }

    private function postWebhook(
        array $payload,
        ?string $signature = null,
        ?int $timestamp = null,
        ?string $secret = self::WEBHOOK_SECRET,
    ): TestResponse {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ts = $timestamp ?? now()->timestamp;

        if ($signature === null && $secret !== null) {
            $signature = 't='.$ts.',v1='.hash_hmac('sha256', $ts.'.'.$body, $secret);
        }

        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($signature !== null) {
            $server['HTTP_ELEVENLABS_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/v1/webhooks/elevenlabs/post-call', [], [], [], $server, $body);
    }

    private function tool(User $user, string $tool, array $body, ?string $secret = self::TOOLS_SECRET): TestResponse
    {
        $headers = $secret !== null ? ['X-Coach-Tool-Secret' => $secret] : [];

        return $this->postJson("/api/v1/webhooks/elevenlabs/tools/{$tool}", $body, $headers);
    }

    private function webhookPayload(string $conversationId, array $overrides = []): array
    {
        return array_replace_recursive([
            'type' => 'post_call_transcription',
            'event_timestamp' => now()->timestamp,
            'data' => [
                'agent_id' => 'agent-1',
                'conversation_id' => $conversationId,
                'status' => 'done',
                'transcript' => [
                    ['role' => 'agent', 'message' => 'Did you train today?', 'time_in_call_secs' => 0],
                    ['role' => 'user', 'message' => 'Not yet, I will go at 6pm.', 'time_in_call_secs' => 4],
                ],
                'metadata' => [
                    'start_time_unix_secs' => now()->timestamp - 75,
                    'call_duration_secs' => 75,
                ],
                'analysis' => [
                    'transcript_summary' => 'Coach checked in and the user promised a 6pm workout.',
                    'data_collection_results' => [
                        'promises' => ['value' => ['work out at 6pm']],
                        'excuses' => ['value' => ['busy morning']],
                        'mood' => ['value' => 'motivated'],
                    ],
                    'safety_flag' => ['value' => false],
                ],
            ],
        ], $overrides);
    }

    public function test_webhook_signature_is_required_and_timestamp_checked(): void
    {
        $owner = $this->client();
        $this->liveCall($owner);
        $payload = $this->webhookPayload('conv-1');

        $this->postWebhook($payload, signature: null, secret: null)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_SIGNATURE');

        $this->postWebhook($payload, signature: 't='.now()->timestamp.',v1='.str_repeat('0', 64))
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_SIGNATURE');

        // A correctly signed body with a stale timestamp is still rejected.
        $this->postWebhook($payload, timestamp: now()->timestamp - 3600)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_SIGNATURE');

        $this->assertDatabaseHas('voice_calls', ['status' => 'in_progress', 'summary' => null]);
    }

    public function test_webhook_stores_post_call_data_and_is_idempotent(): void
    {
        $owner = $this->client();
        $call = $this->liveCall($owner);

        $this->postWebhook($this->webhookPayload('conv-1'))
            ->assertOk()
            ->assertJsonPath('data.id', $call->id)
            ->assertJsonPath('data.status', 'completed');

        $call->refresh();
        $this->assertSame('completed', $call->status);
        $this->assertSame(75, $call->duration_s);
        $this->assertNotNull($call->ended_at);
        $this->assertSame('Coach checked in and the user promised a 6pm workout.', $call->summary);
        $this->assertCount(2, $call->transcript);
        $this->assertSame('agent', $call->transcript[0]['role']);
        $this->assertSame(['work out at 6pm'], $call->extracted['promises']);
        $this->assertSame(['busy morning'], $call->extracted['excuses']);
        $this->assertSame('motivated', $call->extracted['mood']);
        $this->assertFalse($call->safety_flag);

        // Redelivery updates the same row instead of creating a duplicate.
        $updated = $this->webhookPayload('conv-1', [
            'data' => ['analysis' => [
                'transcript_summary' => 'Updated summary.',
                'data_collection_results' => ['promises' => ['value' => ['work out at 6pm', 'log dinner']]],
            ]],
        ]);
        $this->postWebhook($updated)->assertOk();

        $this->assertDatabaseCount('voice_calls', 1);
        $call->refresh();
        $this->assertSame('Updated summary.', $call->summary);
        $this->assertSame(['work out at 6pm', 'log dinner'], $call->extracted['promises']);
    }

    public function test_webhook_safety_flag_and_dynamic_call_id_mapping(): void
    {
        $owner = $this->client();
        $call = $this->liveCall($owner, 'conv-live');
        // Simulate a call that never bound the conversation before the webhook.
        $call->forceFill(['el_conversation_id' => null])->save();

        $payload = $this->webhookPayload('conv-orphan', [
            'data' => [
                'conversation_initiation_client_data' => [
                    'dynamic_variables' => ['call_id' => $call->id],
                ],
                'analysis' => ['safety_flag' => ['value' => true]],
            ],
        ]);

        $this->postWebhook($payload)->assertOk()->assertJsonPath('data.id', $call->id);

        $call->refresh();
        $this->assertSame('conv-orphan', $call->el_conversation_id);
        $this->assertTrue($call->safety_flag);

        // Unknown conversations cannot overwrite anything.
        $this->postWebhook($this->webhookPayload('conv-unknown'))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'CONVERSATION_NOT_FOUND');
    }

    public function test_next_call_context_includes_last_call_promises_and_excuses(): void
    {
        $owner = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);
        $call = $this->liveCall($owner);
        $this->postWebhook($this->webhookPayload('conv-1'))->assertOk();

        $this->enableCoach($owner);
        $next = $this->as($owner)->postJson('/api/v1/voice-calls/now')->assertCreated()->json('data');
        $row = VoiceCall::findOrFail($next['id']);

        $last = $row->context_snapshot['last_call'] ?? null;
        $this->assertIsArray($last);
        $this->assertSame(['work out at 6pm'], $last['promises']);
        $this->assertSame(['busy morning'], $last['excuses']);
        $this->assertSame('motivated', $last['mood']);
        $this->assertStringContainsString('6pm workout', $last['summary']);
        $this->assertNotSame($call->id, $next['id']);
    }

    public function test_tools_require_shared_secret_and_scope_queries_to_the_call_owner(): void
    {
        $owner = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);
        $other = $this->client(['name' => 'Bob', 'timezone' => 'UTC']);
        $call = $this->liveCall($owner, 'conv-owner');

        $this->tool($owner, 'get_today_meals', ['conversation_id' => 'conv-owner'], secret: null)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_TOOL_SECRET');
        $this->tool($owner, 'get_today_meals', ['conversation_id' => 'conv-owner'], secret: 'wrong')
            ->assertStatus(401);
        $this->tool($owner, 'get_today_meals', ['conversation_id' => 'conv-missing'])
            ->assertNotFound();
        $this->tool($owner, 'does_not_exist', ['conversation_id' => 'conv-owner'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'UNKNOWN_TOOL');

        FoodLog::create([
            'user_id' => $owner->id, 'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Oats', 'qty' => 1, 'meal' => 'breakfast',
            'logged_on' => now()->toDateString(), 'logged_at' => now(),
            'kcal' => 350, 'protein_g' => 15, 'carbs_g' => 55, 'fat_g' => 8,
        ]);
        FoodLog::create([
            'user_id' => $other->id, 'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Secret cake', 'qty' => 1, 'meal' => 'snack',
            'logged_on' => now()->toDateString(), 'logged_at' => now(),
            'kcal' => 900, 'protein_g' => 5, 'carbs_g' => 100, 'fat_g' => 40,
        ]);
        Target::create([
            'user_id' => $owner->id, 'kcal' => 2000, 'protein_g' => 150,
            'carbs_g' => 200, 'fat_g' => 70, 'source' => 'auto',
            'effective_from' => now()->toDateString(),
        ]);

        $meals = $this->tool($owner, 'get_today_meals', ['conversation_id' => 'conv-owner'])
            ->assertOk()
            ->json('data');
        $this->assertSame('2026-12-31', $meals['date']);
        $this->assertCount(1, $meals['items']);
        $this->assertSame('Oats', $meals['items'][0]['name']);
        $this->assertSame(350, $meals['totals']['kcal']);
        $this->assertSame(2000, $meals['target']['kcal']);

        $exercise = Exercise::create(['name' => 'Back Squat', 'is_public' => true]);
        $workout = Workout::create([
            'user_id' => $owner->id, 'status' => 'completed',
            'started_at' => now()->subHour(), 'finished_at' => now(),
            'duration_seconds' => 2700, 'performed_on' => now()->toDateString(),
        ]);
        $workoutExercise = WorkoutExercise::create([
            'workout_id' => $workout->id, 'exercise_id' => $exercise->id, 'position' => 1,
        ]);
        WorkoutSet::create([
            'workout_id' => $workout->id, 'workout_exercise_id' => $workoutExercise->id,
            'user_id' => $owner->id, 'exercise_id' => $exercise->id,
            'set_number' => 1, 'weight_kg' => 80, 'reps' => 5, 'rpe' => 8,
        ]);
        $otherWorkout = Workout::create([
            'user_id' => $other->id, 'status' => 'completed',
            'started_at' => now()->subHour(), 'finished_at' => now(),
            'performed_on' => now()->toDateString(),
        ]);
        $this->assertNotSame($workout->id, $otherWorkout->id);

        $lastWorkout = $this->tool($owner, 'get_last_workout', ['conversation_id' => 'conv-owner'])
            ->assertOk()
            ->json('data.workout');
        $this->assertSame($workout->id, $lastWorkout['id']);
        $this->assertSame('2026-12-31', $lastWorkout['date']);
        $this->assertSame(45, $lastWorkout['duration_minutes']);
        $this->assertSame('Back Squat', $lastWorkout['exercises'][0]['exercise']);
        $this->assertSame(80, $lastWorkout['exercises'][0]['sets'][0]['weight_kg']);

        // Saving a promise is attached to the active call and survives post-call.
        $this->tool($owner, 'save_promise', [
            'conversation_id' => 'conv-owner',
            'parameters' => ['promise' => 'Walk 8k steps tomorrow'],
        ])->assertOk()->assertJsonPath('data.saved', true);
        $this->assertSame(['Walk 8k steps tomorrow'], $call->refresh()->extracted['promises']);

        $this->tool($owner, 'save_promise', [
            'conversation_id' => 'conv-owner',
            'parameters' => [],
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_TOOL_ARGUMENTS');

        $call->forceFill(['status' => 'completed'])->save();
        $this->tool($owner, 'save_promise', [
            'conversation_id' => 'conv-owner',
            'parameters' => ['promise' => 'Late promise'],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CALL_NOT_ACTIVE');
    }

    public function test_call_detail_is_owner_only_and_conversation_binding_is_guarded(): void
    {
        $owner = $this->client();
        $other = $this->client();
        $call = $this->liveCall($owner, 'conv-1');

        // Binding a second conversation to the same call is rejected.
        $this->as($owner)->postJson("/api/v1/voice-calls/{$call->id}/conversation", [
            'conversation_id' => 'conv-other',
        ])->assertStatus(409)->assertJsonPath('error.code', 'CONVERSATION_ALREADY_BOUND');

        // Two calls cannot claim the same conversation.
        $second = VoiceCall::create([
            'user_id' => $owner->id,
            'status' => 'scheduled',
            'scheduled_for' => now(),
            'safety_flag' => false,
        ]);
        $this->as($owner)->postJson("/api/v1/voice-calls/{$second->id}/conversation", [
            'conversation_id' => 'conv-1',
        ])->assertStatus(409)->assertJsonPath('error.code', 'CONVERSATION_ALREADY_BOUND');

        $this->postWebhook($this->webhookPayload('conv-1'))->assertOk();

        $detail = $this->as($owner)->getJson("/api/v1/voice-calls/{$call->id}")
            ->assertOk()
            ->json('data');
        $this->assertSame('completed', $detail['status']);
        $this->assertSame(75, $detail['duration_s']);
        $this->assertSame('Coach checked in and the user promised a 6pm workout.', $detail['summary']);
        $this->assertCount(2, $detail['transcript']);
        $this->assertSame(['work out at 6pm'], $detail['extracted']['promises']);
        $this->assertSame(['busy morning'], $detail['extracted']['excuses']);
        $this->assertSame('motivated', $detail['extracted']['mood']);

        $this->as($other)->getJson("/api/v1/voice-calls/{$call->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/voice-calls/{$call->id}")->assertUnauthorized();

        // A completed call can no longer be bound to a conversation.
        $this->as($owner)->postJson("/api/v1/voice-calls/{$call->id}/conversation", [
            'conversation_id' => 'conv-1',
        ])->assertStatus(409)->assertJsonPath('error.code', 'CALL_NOT_ACTIVE');
    }
}
