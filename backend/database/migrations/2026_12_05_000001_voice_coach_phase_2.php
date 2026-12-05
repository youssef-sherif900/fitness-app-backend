<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VOICE-COACH-2: device push metadata and stable scheduled-call slots.
 *
 * `devices` already existed for future notifications. Phase 2 adds the token type,
 * the optional VoIP token (reserved for 2b), and a per-user uniqueness rule so the
 * app can register/refresh the same token repeatedly without creating duplicates.
 *
 * `voice_calls.slot_key` is the idempotency key for scheduled calls. It is built from
 * the user, the user's local date and the configured local time, so rerunning the
 * scheduler on the same day cannot create a second call for the same slot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            $t->string('token_type', 8)->default('fcm')->after('push_token'); // fcm | apns | expo
            $t->text('voip_token')->nullable()->after('token_type');          // phase 2b
            $t->unique(['user_id', 'push_token']);
        });

        Schema::table('voice_calls', function (Blueprint $t) {
            $t->string('slot_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('voice_calls', function (Blueprint $t) {
            $t->dropUnique(['slot_key']);
            $t->dropColumn('slot_key');
        });

        Schema::table('devices', function (Blueprint $t) {
            $t->dropUnique(['user_id', 'push_token']);
            $t->dropColumn(['token_type', 'voip_token']);
        });
    }
};
