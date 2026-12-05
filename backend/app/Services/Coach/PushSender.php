<?php

namespace App\Services\Coach;

use App\Models\Device;
use App\Models\VoiceCall;
use Carbon\CarbonInterface;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * VOICE-COACH-2: deliver the "coach is calling" push.
 *
 * FCM HTTP v1 is used for `fcm`/`apns` tokens (the app registers the FCM registration
 * token on iOS in this phase) and Expo's push service for `expo` tokens. The data
 * payload is deliberately limited to the four fields the app needs; health/context data
 * never leaves the database through a notification.
 *
 * Invalid tokens are deleted from `devices` so a stale install stops receiving calls.
 */
class PushSender
{
    private ?array $account = null;

    public function __construct(private array $config = []) {}

    /** @return int number of pushes accepted by the provider */
    public function sendCoachCall(VoiceCall $call, CarbonInterface $expiresAt): int
    {
        $user = $call->user;
        if (! $user) {
            return 0;
        }

        $data = [
            'type' => 'coach_call',
            'call_id' => (string) $call->id,
            'caller_name' => (string) ($this->config['caller_name'] ?? 'Roast Coach'),
            'expires_at' => $expiresAt->toIso8601String(),
        ];

        try {
            $localNow = now($user->timezone ?: config('app.timezone', 'UTC'));
        } catch (Throwable) {
            $localNow = now();
        }

        $sent = 0;

        $user->devices()->whereNotNull('push_token')->each(function (Device $device) use ($data, $localNow, &$sent) {
            if ($device->isQuietAt($localNow)) {
                return;
            }

            $result = $device->token_type === 'expo'
                ? $this->sendExpo($device->push_token, $data)
                : $this->sendFcm($device->push_token, $data);

            if ($result === 'invalid') {
                $device->delete();
            } elseif ($result === 'sent') {
                $sent++;
            }
        });

        return $sent;
    }

    private function sendFcm(string $token, array $data): string
    {
        $projectId = $this->projectId();
        $accessToken = $this->accessToken();

        if (! $projectId || ! $accessToken) {
            Log::warning('FCM push skipped: credentials are not configured.');

            return 'failed';
        }

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(10)
            ->post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($projectId).'/messages:send', [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => 'Coach call',
                        'body' => 'Tap to answer',
                    ],
                    'data' => $data,
                    'android' => [
                        'priority' => 'high',
                        'notification' => ['channel_id' => 'coach_calls'],
                    ],
                    'apns' => [
                        'headers' => ['apns-priority' => '10'],
                        'payload' => ['aps' => ['sound' => 'default']],
                    ],
                ],
            ]);

        if ($response->successful()) {
            return 'sent';
        }

        if ($this->isInvalidFcmToken($response)) {
            return 'invalid';
        }

        Log::warning('FCM push failed.', [
            'status' => $response->status(),
            'body' => $response->json(),
        ]);

        return 'failed';
    }

    private function sendExpo(string $token, array $data): string
    {
        $endpoint = (string) ($this->config['expo_endpoint'] ?? 'https://exp.host/--/api/v2/push/send');

        $response = Http::acceptJson()
            ->timeout(10)
            ->post($endpoint, [
                'to' => $token,
                'title' => 'Coach call',
                'body' => 'Tap to answer',
                'data' => $data,
                'sound' => 'default',
                'priority' => 'high',
                'channelId' => 'coach_calls',
            ]);

        if (! $response->successful()) {
            Log::warning('Expo push failed.', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return 'failed';
        }

        // Expo returns an object for a single message and an array for a batch.
        $ticket = $response->json('data');
        if (is_array($ticket) && array_is_list($ticket)) {
            $ticket = $ticket[0] ?? null;
        }

        if (is_array($ticket)
            && ($ticket['status'] ?? null) === 'error'
            && ($ticket['details']['error'] ?? null) === 'DeviceNotRegistered') {
            return 'invalid';
        }

        return 'sent';
    }

    private function isInvalidFcmToken(Response $response): bool
    {
        $body = $response->json() ?? [];
        $errorStatus = strtoupper((string) data_get($body, 'error.status', ''));
        $message = strtolower((string) data_get($body, 'error.message', ''));
        $reasons = collect(data_get($body, 'error.details', []))
            ->pluck('reason')
            ->filter()
            ->map(fn ($reason) => strtoupper((string) $reason))
            ->all();

        return $errorStatus === 'NOT_FOUND'
            || in_array('UNREGISTERED', $reasons, true)
            || str_contains($message, 'not a valid fcm registration token')
            || str_contains($message, 'registration token is not valid');
    }

    private function projectId(): ?string
    {
        $configured = $this->config['project_id'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return $this->account()['project_id'] ?? null;
    }

    private function accessToken(): ?string
    {
        if (! empty($this->config['access_token'])) {
            return (string) $this->config['access_token'];
        }

        $credentials = $this->config['credentials'] ?? null;
        if (! is_string($credentials) || $credentials === '') {
            return null;
        }

        return Cache::remember('fcm:access_token:'.sha1($credentials), now()->addMinutes(55), function () {
            $account = $this->account();
            if (! $account || empty($account['client_email']) || empty($account['private_key'])) {
                return null;
            }

            $now = time();
            $tokenUri = $account['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $jwt = JWT::encode([
                'iss' => $account['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $account['private_key'], 'RS256');

            $response = Http::asForm()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if (! $response->successful()) {
                Log::warning('FCM OAuth token request failed.', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return null;
            }

            return $response->json('access_token');
        });
    }

    private function account(): ?array
    {
        if ($this->account !== null) {
            return $this->account;
        }

        $credentials = $this->config['credentials'] ?? null;
        if (! is_string($credentials) || $credentials === '') {
            return null;
        }

        try {
            $json = str_starts_with(ltrim($credentials), '{')
                ? $credentials
                : file_get_contents($credentials);

            $decoded = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;

            return $this->account = is_array($decoded) ? $decoded : null;
        } catch (Throwable $e) {
            Log::error('FCM service-account credentials could not be read.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
