<?php

namespace App\Jobs;

use App\Models\CoachPreference;
use App\Services\Coach\CallSlotCalculator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * VOICE-COACH-2: scan enabled coach preferences and queue one job per due slot.
 *
 * The scan is cheap; the context snapshot and push are built in
 * CreateScheduledVoiceCall so one slow user cannot hold up the scheduler.
 */
class ScheduleVoiceCalls implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(CallSlotCalculator $slots): void
    {
        $now = now();

        CoachPreference::query()
            ->where('enabled', true)
            ->whereNotNull('call_time')
            ->with('user')
            ->chunkById(200, function ($preferences) use ($slots, $now) {
                foreach ($preferences as $preference) {
                    if (! $preference->user) {
                        continue;
                    }

                    $slot = $slots->forPreference($preference, $now);
                    if ($slot === null) {
                        continue;
                    }

                    CreateScheduledVoiceCall::dispatch(
                        $preference->user_id,
                        $slot['slot_key'],
                        $slot['scheduled_for']->toIso8601String(),
                    );
                }
            });
    }
}
