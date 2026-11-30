<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainerClient;
use App\Models\User;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** COACH-1: a trainer invites a client by code or link; the client previews, then accepts (granting scopes) or declines. */
class CoachInviteController extends Controller
{
    // No 0/O or 1/I, so codes read aloud or typed from a screenshot do not get mistaken.
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function store(Request $request): JsonResponse
    {
        $trainer = $this->trainer($request);
        $d = $request->validate([
            'scopes' => 'sometimes|array',
            'scopes.*' => ['string', 'distinct', Rule::in(config('fitness.coaching.scopes'))],
        ]);

        $invite = TrainerClient::create([
            'trainer_id' => $trainer->id,
            'invite_code' => $this->newCode(),
            'status' => 'pending',
            'scopes' => array_values($d['scopes'] ?? config('fitness.coaching.scopes')),
            'expires_at' => now()->addDays(config('fitness.coaching.invite_ttl_days')),
        ]);

        return response()->json(['data' => $this->invitePayload($invite)], 201);
    }

    /** The trainer's open (pending, unexpired) invites. */
    public function index(Request $request): JsonResponse
    {
        $trainer = $this->trainer($request);
        $invites = TrainerClient::where('trainer_id', $trainer->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->get();

        return response()->json(['data' => $invites->map(fn ($i) => $this->invitePayload($i))->values()]);
    }

    /** Cancel an invite nobody has used yet. */
    public function destroy(Request $request, string $invite): JsonResponse
    {
        $trainer = $this->trainer($request);
        $i = TrainerClient::where('trainer_id', $trainer->id)->where('status', 'pending')->findOrFail($invite);
        $i->update(['status' => 'revoked', 'ended_at' => now()]);

        return response()->json(null, 204);
    }

    /** What the client sees before accepting: who invites them and what they ask to see. */
    public function show(string $code): JsonResponse
    {
        $i = $this->openInvite($code);

        return response()->json(['data' => [
            'code' => $i->invite_code,
            'trainer' => ['id' => $i->trainer->id, 'name' => $i->trainer->name],
            'scopes' => $i->scopes ?? [],
            'expires_at' => $i->expires_at?->toIso8601String(),
        ]]);
    }

    public function accept(Request $request, string $code): JsonResponse
    {
        $client = $request->user();
        $d = $request->validate([
            'scopes' => 'sometimes|array',
            'scopes.*' => ['string', 'distinct', Rule::in(config('fitness.coaching.scopes'))],
        ]);

        $link = DB::transaction(function () use ($client, $code, $d) {
            // Lock the client row so two invites accepted at once cannot both succeed.
            User::whereKey($client->id)->lockForUpdate()->first();
            $i = TrainerClient::where('invite_code', strtoupper($code))->lockForUpdate()->first();
            if (! $i || ! $i->isOpenInvite()) {
                throw new ApiException('INVITE_UNAVAILABLE', 'This invite has expired or was already used.', 410);
            }
            if ($i->trainer_id === $client->id) {
                throw new ApiException('CANNOT_COACH_SELF', 'You cannot accept your own invite.', 422);
            }
            if (TrainerClient::where('client_id', $client->id)->whereIn('status', ['active', 'paused'])->exists()) {
                throw new ApiException('ALREADY_COACHED', 'End your current coaching before accepting a new invite.', 409);
            }

            $offered = $i->scopes ?? [];
            $granted = array_key_exists('scopes', $d) ? array_values(array_intersect($offered, $d['scopes'])) : $offered;

            $i->update(['client_id' => $client->id, 'status' => 'active', 'scopes' => $granted, 'accepted_at' => now()]);
            if (! DB::table('conversations')->where('link_id', $i->id)->exists()) {
                DB::table('conversations')->insert(['id' => (string) Str::uuid(), 'link_id' => $i->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            CoachLinkController::audit($client->id, $client->id, 'link.accepted', $i);

            return $i;
        });

        return response()->json(['data' => CoachLinkController::linkPayload($link->fresh('trainer'))]);
    }

    public function decline(Request $request, string $code): JsonResponse
    {
        $i = $this->openInvite($code);
        if ($i->trainer_id === $request->user()->id) {
            throw new ApiException('CANNOT_COACH_SELF', 'You cannot decline your own invite.', 422);
        }
        $i->update(['status' => 'declined', 'ended_at' => now()]);

        return response()->json(null, 204);
    }

    private function openInvite(string $code): TrainerClient
    {
        $i = TrainerClient::with('trainer')->where('invite_code', strtoupper($code))->first();
        if (! $i || ! $i->isOpenInvite()) {
            throw new ApiException('INVITE_UNAVAILABLE', 'This invite has expired or was already used.', 410);
        }

        return $i;
    }

    private function trainer(Request $request): User
    {
        $u = $request->user();
        if (! $u->is_trainer) {
            throw new ApiException('NOT_A_TRAINER', 'Only trainers can manage invites.', 403);
        }

        return $u;
    }

    private function newCode(): string
    {
        do {
            $code = '';
            for ($n = 0; $n < 8; $n++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (TrainerClient::where('invite_code', $code)->exists());

        return $code;
    }

    private function invitePayload(TrainerClient $i): array
    {
        return [
            'id' => $i->id,
            'code' => $i->invite_code,
            'link' => "fitness://invite/{$i->invite_code}",
            'scopes' => $i->scopes ?? [],
            'expires_at' => $i->expires_at?->toIso8601String(),
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }
}
