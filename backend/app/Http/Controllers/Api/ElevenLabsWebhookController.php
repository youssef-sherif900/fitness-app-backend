<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Coach\ElevenLabsWebhookVerifier;
use App\Services\Coach\PostCallProcessor;
use App\Support\ApiException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * VOICE-COACH-3: public ElevenLabs post-call webhook.
 *
 * The signature is checked before the body is parsed, so forged payloads never
 * reach the database layer.
 */
class ElevenLabsWebhookController extends Controller
{
    public function __construct(
        private ElevenLabsWebhookVerifier $verifier,
        private PostCallProcessor $postCalls,
    ) {}

    public function postCall(Request $request): JsonResponse
    {
        $this->verifier->verifyPostCall($request);

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            throw new ApiException('INVALID_WEBHOOK', 'The webhook body must be valid JSON.', 422);
        }

        $call = $this->postCalls->handle($payload);

        return ApiResponse::one([
            'id' => $call->id,
            'status' => $call->status,
            'conversation_id' => $call->el_conversation_id,
            'ended_at' => $call->ended_at?->toIso8601String(),
        ]);
    }
}
