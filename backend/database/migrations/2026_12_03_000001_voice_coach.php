<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VOICE-COACH-1: persistence for the phase 1 voice coach.
 *
 * `coach_preferences` is one row per user and stores everything the app can change
 * without a release (persona, tone, dialect, schedule, consent). `voice_calls` keeps
 * the lifecycle and the context/prompt snapshot used for each call so a call can be
 * audited and a later phase can build post-call memory from it.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('coach_preferences', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->string('persona', 32)->default('supportive');       // drill_sergeant | sarcastic_friend | supportive
            $t->unsignedTinyInteger('roast_intensity')->default(0); // 0 (off) .. 3
            $t->string('dialect', 16)->default('egyptian');         // egyptian | gulf | msa
            $t->jsonb('call_days')->nullable();                     // ISO weekdays 1 (Mon) .. 7 (Sun)
            $t->time('call_time')->nullable();
            $t->string('timezone', 64)->default('UTC');
            $t->string('voice_id', 64)->nullable();                 // per-user ElevenLabs voice override
            $t->jsonb('off_limits_topics')->nullable();
            $t->timestampTz('consent_roasting_at')->nullable();
            $t->timestamps();
        });

        Schema::create('voice_calls', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('status', 16)->default('scheduled'); // scheduled | ringing | in_progress | completed | missed | declined | failed
            $t->timestampTz('scheduled_for')->nullable();
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->unsignedInteger('duration_s')->nullable();
            $t->string('el_conversation_id', 128)->nullable()->unique();
            $t->unsignedTinyInteger('adherence_score')->nullable();
            $t->unsignedTinyInteger('roast_level')->default(0);
            $t->jsonb('context_snapshot')->nullable(); // debug copy of the compact payload sent to the agent
            $t->text('summary')->nullable();
            $t->jsonb('transcript')->nullable();
            $t->jsonb('extracted')->nullable();        // promises / excuses / follow-ups for later phases
            $t->boolean('safety_flag')->default(false);
            $t->timestamps();

            $t->index(['user_id', 'scheduled_for']);
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_calls');
        Schema::dropIfExists('coach_preferences');
    }
};
