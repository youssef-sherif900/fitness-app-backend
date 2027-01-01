<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CoachPreference;
use App\Models\User;
use App\Models\VoiceCall;
use App\Services\Coach\CoachContextBuilder;
use App\Services\Coach\ElevenLabsClient;
use App\Services\Coach\PromptComposer;
use App\Support\ApiException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * VOICE-COACH-1: on-demand call creation, history, and the session bootstrap.
 *
 * Lifecycle in phase 1:
 *   POST /voice-calls/now          -> scheduled (or the existing live call)
 *   POST /voice-calls/{id}/session -> ringing + started_at + ElevenLabs credentials
 *
 * Push/scheduling, post-call memory and safety review are later phases. This
 * controller only returns a short-lived signed URL/token and never the API key.
 */
class VoiceCallController extends Controller
{
    public function __construct(
        private CoachContextBuilder $context,
        private PromptComposer $prompts,
        private ElevenLabsClient $elevenLabs,
    ) {}

    /**
     * VOICE-COACH-0 spike: mint a signed URL without creating a call.
     *
     * Temporary endpoint used to prove the app can open the private agent. Phase 1
     * replaces it with `POST /voice-calls/{id}/session`; remove it after the spike.
     */
    public function spikeSession(): JsonResponse
    {
        return ApiResponse::one($this->elevenLabs->signedUrl());
    }

    /** Cursor-paginated history. Transcripts are deliberately excluded from the list. */
    public function index(Request $request): JsonResponse
    {
        $page = VoiceCall::where('user_id', $request->user()->id)
            ->select([
                'id', 'status', 'scheduled_for', 'started_at', 'ended_at', 'duration_s',
                'el_conversation_id', 'adherence_score', 'roast_level', 'summary',
                'safety_flag', 'created_at', 'updated_at',
            ])
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->cursorPaginate(ApiResponse::perPage($request));

        return ApiResponse::page($page->through(fn (VoiceCall $call) => $this->presentList($call)));
    }

    /** VOICE-COACH-3: full call detail for the history summary screen. */
    public function show(Request $request, string $id): JsonResponse
    {
        $call = VoiceCall::where('user_id', $request->user()->id)->findOrFail($id);

        return ApiResponse::one($this->presentDetail($call));
    }

    /**
     * VOICE-COACH-3: the app binds the ElevenLabs conversation id as soon as the
     * SDK connects, so server tools can map the conversation to its owner before
     * the post-call webhook arrives.
     */
    public function bindConversation(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'string', 'max:128'],
        ]);
        $conversationId = trim($data['conversation_id']);

        $call = VoiceCall::where('user_id', $request->user()->id)->findOrFail($id);

        if (! in_array($call->status, ['scheduled', 'ringing', 'in_progress'], true)) {
            throw new ApiException('CALL_NOT_ACTIVE', 'This call is no longer active.', 409);
        }

        if ($call->el_conversation_id !== null && $call->el_conversation_id !== $conversationId) {
            throw new ApiException(
                'CONVERSATION_ALREADY_BOUND',
                'This call is already linked to a different conversation.',
                409,
            );
        }

        $claimed = VoiceCall::where('el_conversation_id', $conversationId)
            ->where('id', '!=', $call->id)
            ->exists();
        if ($claimed) {
            throw new ApiException(
                'CONVERSATION_ALREADY_BOUND',
                'This conversation is already linked to another call.',
                409,
            );
        }

        $call->forceFill([
            'el_conversation_id' => $conversationId,
            'status' => $call->status === 'scheduled' || $call->status === 'ringing' ? 'in_progress' : $call->status,
            'started_at' => $call->started_at ?: now(),
        ])->save();

        return ApiResponse::one($this->present($call));
    }

    /**
     * "Call me now". Reuses a live call so a double tap cannot create two sessions,
     * then snapshots adherence and context for the agent.
     */
    public function storeNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $preferences = $this->enabledPreferences($user);

        $live = VoiceCall::where('user_id', $user->id)
            ->whereIn('status', config('voice_coach.live_statuses', ['scheduled', 'ringing', 'in_progress']))
            ->latest('created_at')
            ->first();

        if ($live) {
            return ApiResponse::one($this->present($live) + ['reused' => true]);
        }

        // The context builder already includes the adherence breakdown, so reuse it
        // instead of scoring the same window twice.
        $context = $this->context->build($user);

        $call = VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'scheduled',
            'scheduled_for' => now(),
            'adherence_score' => $context['adherence']['score'] ?? null,
            'roast_level' => $this->roastLevel($preferences),
            'context_snapshot' => $context,
            'safety_flag' => false,
        ]);

        return ApiResponse::one($this->present($call) + ['reused' => false], 201);
    }

    /**
     * Start a call. Only `scheduled`/`ringing` calls can be started; completed or
     * missed calls return 409 so the app asks the user to place a new call.
     */
    public function session(Request $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Ownership is part of the lookup: another user's call is a 404, not a 403.
        $call = VoiceCall::where('user_id', $user->id)->findOrFail($id);

        if (! in_array($call->status, ['scheduled', 'ringing'], true)) {
            throw new ApiException('CALL_NOT_AVAILABLE', 'This call can no longer be started.', 409);
        }

        $preferences = $this->enabledPreferences($user);
        $context = $call->context_snapshot ?: $this->context->build($user);
        $prompt = $this->prompts->compose($user, $context, $preferences);

        // Both credentials are returned because the SDK uses WebRTC (token) while
        // the WebSocket transport uses the signed URL. The API key never leaves here.
        $signed = $this->elevenLabs->signedUrl();
        $token = $this->elevenLabs->conversationToken();

        $call->forceFill([
            'status' => 'ringing',
            'started_at' => $call->started_at ?: now(),
            'context_snapshot' => $context,
            'adherence_score' => $call->adherence_score ?? ($context['adherence']['score'] ?? null),
            'roast_level' => $this->roastLevel($preferences),
        ])->save();

        return ApiResponse::one([
            'call_id' => $call->id,
            'status' => $call->status,
            'signed_url' => $signed['signed_url'],
            'conversation_token' => $token['conversation_token'],
            'dynamic_variables' => $prompt['dynamic_variables'],
            'overrides' => $prompt['overrides'],
            'expires_at' => $signed['expires_at'],
        ]);
    }

    /**
     * VOICE-COACH-2: the user rejected an incoming call. Ownership is part of the
     * lookup, and only a call that is still actionable can be declined.
     */
    public function decline(Request $request, string $id): JsonResponse
    {
        $call = VoiceCall::where('user_id', $request->user()->id)->findOrFail($id);

        if (! in_array($call->status, ['scheduled', 'ringing'], true)) {
            throw new ApiException('CALL_NOT_AVAILABLE', 'This call can no longer be declined.', 409);
        }

        $call->forceFill([
            'status' => 'declined',
            'ended_at' => now(),
        ])->save();

        return ApiResponse::one($this->present($call));
    }

    /**
     * A call needs an enabled coach and, if roasting is on, explicit consent.
     * Re-checked at session time in case the user disabled the coach between
     * creating the call and opening the microphone.
     */
    private function enabledPreferences(User $user): CoachPreference
    {
        $preferences = CoachPreference::forUser($user);

        if (! $preferences->enabled) {
            throw new ApiException('COACH_DISABLED', 'Enable the voice coach before starting a call.', 409);
        }

        if ((int) $preferences->roast_intensity > 0 && $preferences->consent_roasting_at === null) {
            throw new ApiException('ROAST_CONSENT_REQUIRED', 'Consent must be granted before roast intensity can be above 0.', 409);
        }

        return $preferences;
    }

    private function roastLevel(CoachPreference $preferences): int
    {
        return $preferences->consent_roasting_at !== null ? (int) $preferences->roast_intensity : 0;
    }

    private function present(VoiceCall $call): array
    {
        return [
            'id' => $call->id,
            'status' => $call->status,
            'scheduled_for' => $call->scheduled_for?->toIso8601String(),
            'started_at' => $call->started_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_s' => $call->duration_s,
            'el_conversation_id' => $call->el_conversation_id,
            'adherence_score' => $call->adherence_score,
            'roast_level' => $call->roast_level,
            'safety_flag' => (bool) $call->safety_flag,
            'created_at' => $call->created_at?->toIso8601String(),
        ];
    }

    /** VOICE-COACH-3 detail shape: list fields plus summary, transcript, and memory. */
    private function presentDetail(VoiceCall $call): array
    {
        $extracted = is_array($call->extracted) ? $call->extracted : [];

        return $this->presentList($call) + [
            'transcript' => is_array($call->transcript) ? $call->transcript : [],
            'extracted' => [
                'promises' => is_array($extracted['promises'] ?? null) ? array_values($extracted['promises']) : [],
                'excuses' => is_array($extracted['excuses'] ?? null) ? array_values($extracted['excuses']) : [],
                'mood' => is_string($extracted['mood'] ?? null) ? $extracted['mood'] : null,
                'next_goal' => is_string($extracted['next_goal'] ?? null) ? $extracted['next_goal'] : null,
            ],
        ];
    }

    /** Same shape as `present` but without context/transcript fields. */
    private function presentList(VoiceCall $call): array
    {
        return [
            'id' => $call->id,
            'status' => $call->status,
            'scheduled_for' => $call->scheduled_for?->toIso8601String(),
            'started_at' => $call->started_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_s' => $call->duration_s,
            'el_conversation_id' => $call->el_conversation_id,
            'adherence_score' => $call->adherence_score,
            'roast_level' => $call->roast_level,
            'summary' => $call->summary,
            'safety_flag' => (bool) $call->safety_flag,
            'created_at' => $call->created_at?->toIso8601String(),
        ];
    }
}
