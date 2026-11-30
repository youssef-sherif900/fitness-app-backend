<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// COACH-1: invites expire, and the link records when it started and ended. Status gains `declined`.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trainer_clients', function (Blueprint $t) {
            $t->timestamp('expires_at')->nullable();   // pending invites only; null for links created before this column
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('ended_at')->nullable();     // set when revoked or declined
        });
    }

    public function down(): void
    {
        Schema::table('trainer_clients', function (Blueprint $t) {
            $t->dropColumn(['expires_at', 'accepted_at', 'ended_at']);
        });
    }
};
