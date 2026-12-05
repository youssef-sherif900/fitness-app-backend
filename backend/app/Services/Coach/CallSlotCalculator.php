<?php

namespace App\Services\Coach;

use App\Models\CoachPreference;
use Carbon\CarbonInterface;
use Throwable;

/**
 * VOICE-COACH-2: decide whether a preference has a due scheduled-call slot.
 *
 * The scheduler runs every five minutes. A slot is due from its jittered start time
 * until a short grace window closes, which tolerates a late scheduler run without
 * creating duplicates: `voice_calls.slot_key` is unique per user/local day/time.
 *
 * Jitter is deterministic (derived from the slot key), so reruns of the same slot
 * produce the same `scheduled_for` instead of moving the call around.
 */
class CallSlotCalculator
{
    public function __construct(
        private int $jitterSeconds = 120,
        private int $windowMinutes = 10,
    ) {}

    /**
     * @return array{slot_key:string, scheduled_for:CarbonInterface}|null
     */
    public function forPreference(CoachPreference $preference, CarbonInterface $now): ?array
    {
        if (! $preference->enabled || ! $preference->call_time) {
            return null;
        }

        $days = array_map('intval', (array) ($preference->call_days ?? []));
        if ($days === []) {
            return null;
        }

        $timezone = $preference->timezone ?: config('app.timezone', 'UTC');

        try {
            $localNow = $now->copy()->setTimezone($timezone);
        } catch (Throwable) {
            return null;
        }

        if (! in_array($localNow->isoWeekday(), $days, true)) {
            return null;
        }

        $time = substr((string) $preference->call_time, 0, 5);
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $matches)) {
            return null;
        }

        // Build the slot in the user's timezone, then convert once to UTC. This keeps
        // the wall-clock time stable across DST changes and gives the unique key a
        // local-date component rather than a UTC one.
        $slotLocal = $localNow->copy()->setTime((int) $matches[1], (int) $matches[2], 0);
        $slotKey = $preference->user_id.':'.$slotLocal->format('Y-m-d').':'.$time;

        $scheduledFor = $slotLocal->copy()
            ->addSeconds($this->jitterFor($slotKey))
            ->utc();

        $windowEnd = $scheduledFor->copy()->addMinutes(max(0, $this->windowMinutes));

        if ($now->lt($scheduledFor) || $now->gt($windowEnd)) {
            return null;
        }

        return [
            'slot_key' => $slotKey,
            'scheduled_for' => $scheduledFor,
        ];
    }

    /** Deterministic offset in [-jitter, +jitter] seconds. */
    private function jitterFor(string $slotKey): int
    {
        $range = max(0, $this->jitterSeconds);
        if ($range === 0) {
            return 0;
        }

        $hash = (int) sprintf('%u', crc32($slotKey));

        return ($hash % ($range * 2 + 1)) - $range;
    }
}
