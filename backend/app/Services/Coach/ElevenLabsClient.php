<?php

namespace App\Services\Coach;

use App\Support\ApiException;
use Illuminate\Support\Facades\Http;

/**
 * VOICE-COACH-1: the only place that talks to ElevenLabs.
 *
 * Private agents need a signed URL for the WebSocket transport and a short-lived
 * conversation token for the React Native SDK's default WebRTC transport. The API key
 * stays on the server and is never included in an API response.
 */
class ElevenLabsClient
{
    public function __construct(
        private ?string $apiKey,
        private ?string $agentId,
        private string $baseUrl = 'https://api.elevenlabs.io',
        private int $signedUrlTtlSeconds = 900,
    ) {}

    /**
     * @return array{signed_url:string, expires_at:string}
     */
    public function signedUrl(?string $agentId = null): array
    {
        $agent = $this->requireAgent($agentId);
        $response = $this->request('/v1/convai/conversation/get-signed-url', ['agent_id' => $agent]);
        $signedUrl = $response['signed_url'] ?? null;

        if (! is_string($signedUrl) || $signedUrl === '') {
            throw new ApiException('ELEVENLABS_UNAVAILABLE', 'ElevenLabs did not return a signed URL.', 502);
        }

        return [
            'signed_url' => $signedUrl,
            'expires_at' => now()->addSeconds($this->signedUrlTtlSeconds)->toIso8601String(),
        ];
    }

    /**
     * WebRTC clients (including the React Native SDK) use a conversation token
     * instead of the WebSocket signed URL.
     *
     * @return array{conversation_token:string}
     */
    public function conversationToken(?string $agentId = null): array
    {
        $agent = $this->requireAgent($agentId);
        $response = $this->request('/v1/convai/conversation/token', ['agent_id' => $agent]);
        $token = $response['token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new ApiException('ELEVENLABS_UNAVAILABLE', 'ElevenLabs did not return a conversation token.', 502);
        }

        return ['conversation_token' => $token];
    }

    /** Fetch a finished conversation for phase 3 (summary/transcript ingestion). */
    public function conversation(string $conversationId): array
    {
        if (! $this->apiKey) {
            throw new ApiException(
                'VOICE_COACH_NOT_CONFIGURED',
                'The voice coach is not configured on this server.',
                503,
            );
        }

        return $this->request('/v1/convai/conversations/'.rawurlencode($conversationId));
    }

    private function requireAgent(?string $agentId): string
    {
        $agent = $agentId ?: $this->agentId;

        if (! $this->apiKey || ! $agent) {
            throw new ApiException(
                'VOICE_COACH_NOT_CONFIGURED',
                'The voice coach is not configured on this server.',
                503,
            );
        }

        return $agent;
    }

    private function request(string $path, array $query = []): array
    {
        $response = Http::withHeaders(['xi-api-key' => $this->apiKey])
            ->acceptJson()
            ->timeout(15)
            ->get(rtrim($this->baseUrl, '/').$path, $query);

        if (! $response->successful()) {
            throw new ApiException(
                'ELEVENLABS_UNAVAILABLE',
                'The voice provider is unavailable.',
                502,
                ['status' => $response->status()],
            );
        }

        return $response->json() ?? [];
    }
}
