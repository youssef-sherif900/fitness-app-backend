<?php

namespace App\Jobs;

use App\Models\CoachPreference;
use App\Models\User;
use App\Models\VoiceCall;
use App\Services\Coach\CoachContextBuilder;
use App\Services\Coach\PushSender;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * VOICE-COACH-2: create one scheduled call for a due slot and push it.
 *
 * `slot_key` is unique, so a duplicate job (scheduler rerun, overlapping workers)
 * returns the existing call and does not send a second notification.
 */
class CreateScheduledVoiceCall implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public string $userId,
        public string $slotKey,
        public string $scheduledFor,
    ) {
        $this->onQueue('default');
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(CoachContextBuilder $context, PushSender $push): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $preference = CoachPreference::forUser($user);
        if (! $preference->enabled) {
            return;
        }

        try {
            $scheduledFor = CarbonImmutable::parse($this->scheduledFor)
                ->setTimezone($user->timezone ?: config('app.timezone', 'UTC'));
        } catch (Throwable) {
            // A legacy/invalid timezone must not block delivery; keep the UTC slot.
            $scheduledFor = CarbonImmutable::parse($this->scheduledFor);
        }

        $snapshot = $context->build($user, $scheduledFor);

        $call = VoiceCall::firstOrCreate(
            ['slot_key' => $this->slotKey],
            [
                'user_id' => $user->id,
                'status' => 'scheduled',
                'scheduled_for' => $scheduledFor->utc(),
                'adherence_score' => $snapshot['adherence']['score'] ?? null,
                'roast_level' => $preference->consent_roasting_at !== null ? (int) $preference->roast_intensity : 0,
                'context_snapshot' => $snapshot,
                'safety_flag' => false,
            ],
        );

        if (! $call->wasRecentlyCreated) {
            return;
        }

        $expiresAt = $scheduledFor->addMinutes(max(1, (int) config('voice_coach.schedule.missed_after_minutes', 15)));
        $push->sendCoachCall($call, $expiresAt);
    }
}
