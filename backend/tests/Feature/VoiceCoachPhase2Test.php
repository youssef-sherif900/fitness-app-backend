<?php

namespace Tests\Feature;

use App\Jobs\CreateScheduledVoiceCall;
use App\Jobs\MarkMissedCalls;
use App\Jobs\ScheduleVoiceCalls;
use App\Models\CoachPreference;
use App\Models\Device;
use App\Models\User;
use App\Models\VoiceCall;
use App\Services\Coach\CallSlotCalculator;
use App\Services\Coach\CoachContextBuilder;
use App\Services\Coach\PushSender;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * VOICE-COACH-2: scheduled calls, push delivery, missed transitions and device
 * registration. Provider calls are faked; no real push is sent.
 */
class VoiceCoachPhase2Test extends ApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function coach(User $user, array $overrides = []): CoachPreference
    {
        $preference = CoachPreference::forUser($user);
        $preference->update(array_merge([
            'enabled' => true,
            'call_days' => [7],
            'call_time' => '07:30',
            'timezone' => 'Africa/Cairo',
            'roast_intensity' => 0,
            'consent_roasting_at' => null,
        ], $overrides));

        return $preference->refresh();
    }

    private function pushConfig(): void
    {
        config([
            'voice_coach.schedule.jitter_seconds' => 0,
            'voice_coach.schedule.window_minutes' => 5,
            'voice_coach.schedule.missed_after_minutes' => 15,
            'voice_coach.push.access_token' => 'test-access-token',
            'voice_coach.push.project_id' => 'test-project',
            'voice_coach.push.caller_name' => 'Roast Coach',
        ]);
    }

    public function test_slot_matching_uses_the_users_timezone_and_dst_offset(): void
    {
        $slots = new CallSlotCalculator(0, 5);

        $cairo = $this->client(['timezone' => 'Africa/Cairo']);
        $cairoPreference = $this->coach($cairo, [
            'call_days' => [7],
            'call_time' => '07:30',
            'timezone' => 'Africa/Cairo',
        ]);

        // Sunday 2026-12-06, 07:30 Cairo (UTC+2) is 05:30 UTC.
        $slot = $slots->forPreference($cairoPreference, CarbonImmutable::parse('2026-12-06 05:30:00', 'UTC'));
        $this->assertNotNull($slot);
        $this->assertSame($cairo->id.':2026-12-06:07:30', $slot['slot_key']);
        $this->assertSame('2026-12-06T05:30:00+00:00', $slot['scheduled_for']->toIso8601String());

        $this->assertNull($slots->forPreference($cairoPreference, CarbonImmutable::parse('2026-12-06 05:36:00', 'UTC')));
        $this->assertNull($slots->forPreference($cairoPreference, CarbonImmutable::parse('2026-12-07 05:30:00', 'UTC')));

        $newYork = $this->client(['timezone' => 'America/New_York']);
        $newYorkPreference = $this->coach($newYork, [
            'call_days' => [7],
            'call_time' => '07:30',
            'timezone' => 'America/New_York',
        ]);

        // Sunday before DST: 07:30 EST = 12:30 UTC. Sunday after spring-forward:
        // 07:30 EDT = 11:30 UTC. The same local wall-clock time must match both.
        $beforeDst = $slots->forPreference($newYorkPreference, CarbonImmutable::parse('2026-03-01 12:30:00', 'UTC'));
        $afterDst = $slots->forPreference($newYorkPreference, CarbonImmutable::parse('2026-03-08 11:30:00', 'UTC'));

        $this->assertNotNull($beforeDst);
        $this->assertNotNull($afterDst);
        $this->assertSame('2026-03-01T12:30:00+00:00', $beforeDst['scheduled_for']->toIso8601String());
        $this->assertSame('2026-03-08T11:30:00+00:00', $afterDst['scheduled_for']->toIso8601String());
    }

    public function test_devices_are_upserted_by_token_and_unregistered_owner_only(): void
    {
        $user = $this->client();
        $other = $this->client();

        $created = $this->as($user)->postJson('/api/v1/devices', [
            'push_token' => 'ExponentPushToken[abc]',
            'platform' => 'ios',
            'token_type' => 'expo',
            'voip_token' => 'voip-token',
            'reminders' => ['quiet_hours' => ['start' => '22:00', 'end' => '07:00']],
        ])->assertCreated()
            ->assertJsonPath('data.token_type', 'expo')
            ->assertJsonPath('data.reminders.quiet_hours.start', '22:00');

        $deviceId = $created->json('data.id');
        $this->assertDatabaseCount('devices', 1);

        // A token refresh updates the platform but keeps the reminders because the
        // request omitted them.
        $this->as($user)->postJson('/api/v1/devices', [
            'push_token' => 'ExponentPushToken[abc]',
            'platform' => 'android',
            'token_type' => 'fcm',
        ])->assertOk()
            ->assertJsonPath('data.platform', 'android')
            ->assertJsonPath('data.token_type', 'fcm')
            ->assertJsonPath('data.reminders.quiet_hours.end', '07:00');

        $this->assertDatabaseCount('devices', 1);

        $this->as($other)->deleteJson("/api/v1/devices/{$deviceId}")->assertNotFound();
        $this->as($user)->deleteJson("/api/v1/devices/{$deviceId}")->assertNoContent();
        $this->assertDatabaseMissing('devices', ['id' => $deviceId]);
    }

    public function test_scheduler_queues_only_due_slots(): void
    {
        Queue::fake();
        $this->pushConfig();
        Carbon::setTestNow('2026-12-06 05:30:00'); // Sunday 07:30 Cairo

        $due = $this->client(['timezone' => 'Africa/Cairo']);
        $this->coach($due);

        $notDue = $this->client(['timezone' => 'Africa/Cairo']);
        $this->coach($notDue, ['call_days' => [1]]);

        (new ScheduleVoiceCalls)->handle(app(CallSlotCalculator::class));

        Queue::assertPushed(CreateScheduledVoiceCall::class, 1);
        Queue::assertPushed(CreateScheduledVoiceCall::class, fn (CreateScheduledVoiceCall $job) => $job->userId === $due->id
            && $job->slotKey === $due->id.':2026-12-06:07:30');
    }

    public function test_scheduled_call_is_idempotent_and_pushes_minimal_payload(): void
    {
        $this->pushConfig();
        Carbon::setTestNow('2026-12-06 05:30:00');
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/test/messages/1']),
        ]);

        $user = $this->client(['name' => 'Alice', 'timezone' => 'Africa/Cairo']);
        $this->coach($user);
        Device::create([
            'user_id' => $user->id,
            'push_token' => 'fcm-token-1',
            'platform' => 'android',
            'token_type' => 'fcm',
        ]);

        $job = new CreateScheduledVoiceCall(
            $user->id,
            $user->id.':2026-12-06:07:30',
            '2026-12-06T05:30:00+00:00',
        );

        $job->handle(app(CoachContextBuilder::class), app(PushSender::class));
        $job->handle(app(CoachContextBuilder::class), app(PushSender::class));

        $this->assertDatabaseCount('voice_calls', 1);
        $call = VoiceCall::first();
        $this->assertSame($user->id.':2026-12-06:07:30', $call->slot_key);
        $this->assertSame('scheduled', $call->status);
        $this->assertNotNull($call->context_snapshot);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($call) {
            $body = $request->data();
            $data = $body['message']['data'];
            ksort($data);

            $this->assertSame('fcm-token-1', $body['message']['token']);
            $this->assertSame(['call_id', 'caller_name', 'expires_at', 'type'], array_keys($data));
            $this->assertSame('coach_call', $data['type']);
            $this->assertSame($call->id, $data['call_id']);
            $this->assertSame('Roast Coach', $data['caller_name']);
            $this->assertStringNotContainsString('adherence', json_encode($body));
            $this->assertStringNotContainsString('context', json_encode($data));

            return true;
        });
    }

    public function test_invalid_fcm_token_is_removed(): void
    {
        $this->pushConfig();
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response([
                'error' => [
                    'status' => 'NOT_FOUND',
                    'message' => 'Requested entity was not found.',
                    'details' => [['errorCode' => 'UNREGISTERED']],
                ],
            ], 404),
        ]);

        $user = $this->client(['timezone' => 'UTC']);
        $device = Device::create([
            'user_id' => $user->id,
            'push_token' => 'stale-token',
            'platform' => 'android',
            'token_type' => 'fcm',
        ]);
        $call = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'scheduled',
            'scheduled_for' => now(),
        ]);

        app(PushSender::class)->sendCoachCall($call, now()->addMinutes(15));

        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
    }

    public function test_invalid_expo_token_is_removed(): void
    {
        $this->pushConfig();
        Http::fake([
            'https://exp.host/*' => Http::response([
                'data' => ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
            ]),
        ]);

        $user = $this->client(['timezone' => 'UTC']);
        $device = Device::create([
            'user_id' => $user->id,
            'push_token' => 'ExponentPushToken[stale]',
            'platform' => 'ios',
            'token_type' => 'expo',
        ]);
        $call = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'scheduled',
            'scheduled_for' => now(),
        ]);

        app(PushSender::class)->sendCoachCall($call, now()->addMinutes(15));

        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
    }

    public function test_quiet_hours_suppress_the_push_without_deleting_the_device(): void
    {
        $this->pushConfig();
        Carbon::setTestNow('2026-12-06 23:00:00'); // 23:00 UTC
        Http::fake();

        $user = $this->client(['timezone' => 'UTC']);
        $device = Device::create([
            'user_id' => $user->id,
            'push_token' => 'quiet-token',
            'platform' => 'ios',
            'token_type' => 'fcm',
            'reminders' => ['quiet_hours' => ['start' => '22:00', 'end' => '07:00']],
        ]);
        $call = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'scheduled',
            'scheduled_for' => now(),
        ]);

        app(PushSender::class)->sendCoachCall($call, now()->addMinutes(15));

        Http::assertNothingSent();
        $this->assertDatabaseHas('devices', ['id' => $device->id]);
    }

    public function test_mark_missed_closes_old_ringing_and_scheduled_calls(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = $this->client();

        $oldRinging = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'ringing',
            'started_at' => now()->subMinutes(16),
        ]);
        $newRinging = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'ringing',
            'started_at' => now()->subMinutes(10),
        ]);
        $oldScheduled = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'scheduled',
            'scheduled_for' => now()->subMinutes(16),
        ]);

        app(MarkMissedCalls::class)->handle();

        $this->assertSame('missed', $oldRinging->fresh()->status);
        $this->assertNotNull($oldRinging->fresh()->ended_at);
        $this->assertSame('ringing', $newRinging->fresh()->status);
        $this->assertSame('missed', $oldScheduled->fresh()->status);
    }

    public function test_decline_is_owner_only_and_requires_an_actionable_call(): void
    {
        $owner = $this->client();
        $other = $this->client();

        $call = VoiceCall::create([
            'user_id' => $owner->id,
            'status' => 'ringing',
            'started_at' => now(),
        ]);

        $this->as($owner)->postJson("/api/v1/voice-calls/{$call->id}/decline")
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');
        $this->assertNotNull($call->fresh()->ended_at);

        $otherCall = VoiceCall::create([
            'user_id' => $owner->id,
            'status' => 'ringing',
            'started_at' => now(),
        ]);
        $this->as($other)->postJson("/api/v1/voice-calls/{$otherCall->id}/decline")
            ->assertNotFound();

        $completed = VoiceCall::create([
            'user_id' => $owner->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(5),
            'ended_at' => now(),
        ]);
        $this->as($owner)->postJson("/api/v1/voice-calls/{$completed->id}/decline")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CALL_NOT_AVAILABLE');
    }
}
