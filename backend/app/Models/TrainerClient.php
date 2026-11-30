<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A trainer-client link (COACH-1). Status: pending | active | paused | revoked | declined. */
class TrainerClient extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'scopes' => 'array',
        'expires_at' => 'datetime',
        'accepted_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function trainer(): BelongsTo { return $this->belongsTo(User::class, 'trainer_id'); }

    public function client(): BelongsTo { return $this->belongsTo(User::class, 'client_id'); }

    public function isOpenInvite(): bool
    {
        return $this->status === 'pending' && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
