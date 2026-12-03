<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VOICE-COACH-1: one row per on-demand or scheduled call.
 *
 * `context_snapshot` is the exact compact payload the agent received. Keeping it on
 * the call makes prompt/debugging reproducible and gives phase 3 a place to compare
 * what the user promised with what actually happened.
 */
class VoiceCall extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_s' => 'integer',
            'adherence_score' => 'integer',
            'roast_level' => 'integer',
            'context_snapshot' => 'array',
            'transcript' => 'array',
            'extracted' => 'array',
            'safety_flag' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
