<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Coach\ElevenLabsWebhookVerifier;
use App\Services\Coach\VoiceCoachToolService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * VOICE-COACH-3: live server tools called by the ElevenLabs agent.
 *
 * `/tools/{tool}` is authenticated with the shared tools secret. The tool
 * service maps `conversation_id` to the owning call and user; no user id is
 * accepted from the request.
 */
class ElevenLabsToolController extends Controller
{
    public function __construct(
        private ElevenLabsWebhookVerifier $verifier,
        private VoiceCoachToolService $tools,
    ) {}

    public function __invoke(Request $request, string $tool): JsonResponse
    {
        $this->verifier->verifyTool($request);

        $payload = $request->json()->all();
        if (! is_array($payload) || $payload === []) {
            $payload = $request->all();
        }
        // ElevenLabs webhook tools can pass the built-in conversation id as a
        // query parameter configured on the tool URL.
        if (empty($payload['conversation_id']) && is_string($request->query('conversation_id'))) {
            $payload['conversation_id'] = $request->query('conversation_id');
        }
        unset($payload['secret']);

        return ApiResponse::one($this->tools->handle($tool, $payload));
    }
}
