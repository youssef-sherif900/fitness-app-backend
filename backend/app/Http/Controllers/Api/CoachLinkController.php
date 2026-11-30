<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainerClient;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** COACH-1: the client controls the link: see their coach, change what is shared, pause, resume or end it. */
class CoachLinkController extends Controller
{
    /** The client's current coaching link(s), active or paused. */
    public function index(Request $request): JsonResponse
    {
        $links = TrainerClient::with('trainer')->where('client_id', $request->user()->id)
            ->whereIn('status', ['active', 'paused'])->orderByDesc('accepted_at')->get();

        return response()->json(['data' => $links->map(fn ($l) => self::linkPayload($l))->values()]);
    }

    public function update(Request $request, string $link): JsonResponse
    {
        $d = $request->validate([
            'scopes' => 'present|array',
            'scopes.*' => ['string', 'distinct', Rule::in(config('fitness.coaching.scopes'))],
        ]);
        $l = $this->open($request, $link);
        $l->update(['scopes' => array_values($d['scopes'])]);
        self::audit($request->user()->id, $l->client_id, 'link.scopes_changed', $l);

        return response()->json(['data' => self::linkPayload($l)]);
    }

    public function pause(Request $request, string $link): JsonResponse
    {
        return $this->transition($request, $link, 'active', 'paused', 'link.paused');
    }

    public function resume(Request $request, string $link): JsonResponse
    {
        return $this->transition($request, $link, 'paused', 'active', 'link.resumed');
    }

    /** Ending coaching is final; the trainer loses access (including chat) immediately. */
    public function revoke(Request $request, string $link): JsonResponse
    {
        $l = $this->open($request, $link);
        $l->update(['status' => 'revoked', 'ended_at' => now()]);
        self::audit($request->user()->id, $l->client_id, 'link.revoked', $l);

        return response()->json(['data' => self::linkPayload($l)]);
    }

    private function transition(Request $request, string $link, string $from, string $to, string $action): JsonResponse
    {
        $l = $this->open($request, $link);
        if ($l->status !== $from) {
            throw new ApiException('INVALID_STATE', "This coaching link is not {$from}.", 409);
        }
        $l->update(['status' => $to]);
        self::audit($request->user()->id, $l->client_id, $action, $l);

        return response()->json(['data' => self::linkPayload($l)]);
    }

    private function open(Request $request, string $link): TrainerClient
    {
        return TrainerClient::with('trainer')->where('client_id', $request->user()->id)
            ->whereIn('status', ['active', 'paused'])->findOrFail($link);
    }

    public static function linkPayload(TrainerClient $l): array
    {
        return [
            'id' => $l->id,
            'status' => $l->status,
            'scopes' => $l->scopes ?? [],
            'trainer' => ['id' => $l->trainer->id, 'name' => $l->trainer->name],
            'conversation_id' => DB::table('conversations')->where('link_id', $l->id)->value('id'),
            'accepted_at' => $l->accepted_at?->toIso8601String(),
            'ended_at' => $l->ended_at?->toIso8601String(),
        ];
    }

    /** COACH-5 groundwork: every change to a link is written to access_audit for the client to review later. */
    public static function audit(string $actorId, string $clientId, string $action, TrainerClient $l): void
    {
        DB::table('access_audit')->insert([
            'actor_id' => $actorId, 'client_id' => $clientId, 'action' => $action,
            'resource' => "trainer_link:{$l->id}", 'at' => now(),
        ]);
    }
}
