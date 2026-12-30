<?php

namespace App\Services\Coach;

use App\Support\ApiException;
use Illuminate\Http\Request;

/**
 * VOICE-COACH-3: authenticate public ElevenLabs webhook/tool requests without a
 * user session.
 *
 * Post-call webhooks use ElevenLabs' `ElevenLabs-Signature: t=<unix>,v1=<hex>`
 * scheme (HMAC-SHA256 over `<timestamp>.<raw body>`). Server tools use a shared
 * secret sent in a header (or, for manual testing, the `secret` query/body field).
 */
class ElevenLabsWebhookVerifier
{
    public function __construct(
        private ?string $webhookSecret,
        private ?string $toolsSecret,
        private int $toleranceSeconds = 300,
    ) {}

    public function verifyPostCall(Request $request): void
    {
        if (! $this->webhookSecret) {
            throw new ApiException(
                'WEBHOOK_NOT_CONFIGURED',
                'The ElevenLabs webhook secret is not configured on this server.',
                503,
            );
        }

        $header = $this->firstHeader($request, [
            'ElevenLabs-Signature',
            'X-ElevenLabs-Signature',
            'X-Webhook-Signature',
        ]);

        if (! $header) {
            throw new ApiException('INVALID_SIGNATURE', 'Missing ElevenLabs signature.', 401);
        }

        $body = $request->getContent();
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }

            [$key, $value] = [trim($pair[0]), trim($pair[1])];
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        // A raw hex HMAC of the body is accepted for simple relay/test setups.
        if (! $signatures && preg_match('/^[a-f0-9]{64}$/i', trim($header))) {
            $signatures[] = trim($header);
        }

        if (! $signatures) {
            throw new ApiException('INVALID_SIGNATURE', 'Invalid ElevenLabs signature.', 401);
        }

        if ($timestamp !== null) {
            if (! ctype_digit($timestamp)) {
                throw new ApiException('INVALID_SIGNATURE', 'Invalid ElevenLabs signature timestamp.', 401);
            }

            if ($this->toleranceSeconds > 0 && abs(now()->timestamp - (int) $timestamp) > $this->toleranceSeconds) {
                throw new ApiException('INVALID_SIGNATURE', 'ElevenLabs signature has expired.', 401);
            }
        }

        $payload = $timestamp !== null ? $timestamp.'.'.$body : $body;
        $expected = hash_hmac('sha256', $payload, $this->webhookSecret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                return;
            }
        }

        throw new ApiException('INVALID_SIGNATURE', 'Invalid ElevenLabs signature.', 401);
    }

    public function verifyTool(Request $request): void
    {
        if (! $this->toolsSecret) {
            throw new ApiException(
                'TOOLS_NOT_CONFIGURED',
                'The ElevenLabs tools secret is not configured on this server.',
                503,
            );
        }

        $candidate = $this->firstHeader($request, [
            'X-Coach-Tool-Secret',
            'X-ElevenLabs-Tool-Secret',
            'X-Webhook-Secret',
        ]);

        if (! $candidate) {
            $authorization = (string) $request->header('Authorization', '');
            if (stripos($authorization, 'Bearer ') === 0) {
                $candidate = trim(substr($authorization, 7));
            }
        }

        $candidate ??= $request->query('secret');
        if (! is_string($candidate) || $candidate === '') {
            $candidate = $request->input('secret');
        }

        if (! is_string($candidate) || $candidate === '' || ! hash_equals($this->toolsSecret, $candidate)) {
            throw new ApiException('INVALID_TOOL_SECRET', 'Invalid tool secret.', 401);
        }
    }

    private function firstHeader(Request $request, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $request->header($name);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
