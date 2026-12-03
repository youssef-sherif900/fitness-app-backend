<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VOICE-COACH-1: per-user settings for the AI voice coach.
 *
 * The model owns the defaults so both the preferences endpoint and the "call me now"
 * endpoint create the same row when the app has not saved settings yet.
 */
class CoachPreference extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'roast_intensity' => 'integer',
            'call_days' => 'array',
            'off_limits_topics' => 'array',
            'consent_roasting_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Return the user's preferences, creating the documented defaults on first use.
     * `timezone` starts from the account timezone so a call scheduled before the app
     * saves preferences still uses the correct local time.
     */
    public static function forUser(User $user): self
    {
        return static::firstOrCreate(
            ['user_id' => $user->id],
            [
                'enabled' => false,
                'persona' => config('voice_coach.defaults.persona', 'supportive'),
                'roast_intensity' => 0,
                'dialect' => config('voice_coach.defaults.dialect', 'egyptian'),
                'call_days' => [],
                'call_time' => null,
                'timezone' => $user->timezone ?: config('app.timezone', 'UTC'),
                'voice_id' => null,
                'off_limits_topics' => [],
                'consent_roasting_at' => null,
            ],
        );
    }
}
