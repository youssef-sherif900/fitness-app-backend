<?php

namespace App\Jobs;

use App\Models\VoiceCall;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * VOICE-COACH-2: close calls that were never answered.
 *
 * A call becomes `missed` when it has been ringing for longer than the configured
 * timeout, or when a scheduled push was never accepted. `ended_at` records the
 * transition so the history list can show a duration/finished time.
 */
class MarkMissedCalls implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $minutes = max(1, (int) config('voice_coach.schedule.missed_after_minutes', 15));
        $cutoff = now()->subMinutes($minutes);

        VoiceCall::query()
            ->where('status', 'ringing')
            ->whereNotNull('started_at')
            ->where('started_at', '<', $cutoff)
            ->update(['status' => 'missed', 'ended_at' => now()]);

        VoiceCall::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<', $cutoff)
            ->update(['status' => 'missed', 'ended_at' => now()]);
    }
}
