<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VOICE-COACH-2: one push destination for a user.
 *
 * `reminders` is free-form JSON owned by the app. Phase 2 reads
 * `reminders.quiet_hours.{start,end}` in the user's timezone before sending a push;
 * the rest of the object is preserved untouched for later notification work.
 */
class Device extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reminders' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * True when the local time falls inside the configured quiet window.
     * Supports windows that cross midnight (for example 22:00-07:00).
     */
    public function isQuietAt(CarbonInterface $localNow): bool
    {
        $quiet = $this->reminders['quiet_hours'] ?? null;
        if (! is_array($quiet) || ($quiet['enabled'] ?? true) === false) {
            return false;
        }

        $start = $this->minutes($quiet['start'] ?? $quiet['from'] ?? null);
        $end = $this->minutes($quiet['end'] ?? $quiet['to'] ?? null);
        if ($start === null || $end === null || $start === $end) {
            return false;
        }

        $now = $localNow->hour * 60 + $localNow->minute;

        return $start < $end
            ? $now >= $start && $now < $end
            : $now >= $start || $now < $end;
    }

    private function minutes(mixed $value): ?int
    {
        if (! is_string($value) || ! preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $value, $m)) {
            return null;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
