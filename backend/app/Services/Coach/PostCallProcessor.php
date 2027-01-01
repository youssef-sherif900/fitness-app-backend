<?php

namespace App\Services\Coach;

use App\Models\VoiceCall;
use App\Support\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * VOICE-COACH-3: ingest an ElevenLabs post-call webhook into `voice_calls`.
 *
 * The webhook is delivered at least once, so processing is keyed by
 * `conversation_id` and updates the same call row. Provider payloads vary between
 * agent versions; this normaliser accepts both the documented `data` envelope and
 * flatter legacy payloads.
 */
class PostCallProcessor
{
    public function handle(array $payload): VoiceCall
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $conversationId = $this->stringValue(
            $data['conversation_id']
                ?? $data['conversationId']
                ?? $payload['conversation_id']
                ?? $payload['conversationId']
                ?? null
        );

        if (! $conversationId) {
            throw new ApiException('INVALID_WEBHOOK', 'The webhook payload has no conversation_id.', 422);
        }

        $call = VoiceCall::where('el_conversation_id', $conversationId)->first();

        // Some agents include our dynamic `call_id` in the initiation payload. Use
        // it only to bind a call that has not been linked yet, never to reassign a
        // conversation that already belongs to another call.
        if (! $call) {
            $callId = $this->stringValue(
                $this->firstValue($payload, [
                    'call_id',
                    'data.call_id',
                    'data.metadata.call_id',
                    'data.conversation_initiation_client_data.dynamic_variables.call_id',
                    'conversation_initiation_client_data.dynamic_variables.call_id',
                ])
            );

            if ($callId) {
                $candidate = VoiceCall::find($callId);
                if ($candidate && ($candidate->el_conversation_id === null || $candidate->el_conversation_id === $conversationId)) {
                    $call = $candidate;
                }
            }
        }

        if (! $call) {
            throw new ApiException('CONVERSATION_NOT_FOUND', 'No voice call matches this conversation.', 404);
        }

        return DB::transaction(function () use ($call, $conversationId, $payload, $data) {
            $call = VoiceCall::whereKey($call->id)->lockForUpdate()->firstOrFail();

            $transcript = $this->transcript($data['transcript'] ?? $payload['transcript'] ?? []);
            $summary = $this->summary($data, $payload);
            $extracted = $this->extracted($data, $payload);
            $existing = is_array($call->extracted) ? $call->extracted : [];

            // Promises saved live through the server tool are additive with the
            // post-call analysis, so a model that omits one does not erase it.
            $promises = array_values(array_unique(array_merge(
                $this->listValue($existing['promises'] ?? []),
                $extracted['promises'],
            )));
            $extracted['promises'] = $promises;
            $call->extracted = array_merge($existing, $extracted);

            $startedAt = $call->started_at ?? $this->dateValue(
                $this->firstValue($payload, [
                    'data.metadata.start_time_unix_secs',
                    'metadata.start_time_unix_secs',
                    'data.started_at',
                    'started_at',
                ])
            );
            $endedAt = $this->dateValue(
                $this->firstValue($payload, [
                    'data.metadata.end_time_unix_secs',
                    'metadata.end_time_unix_secs',
                    'data.ended_at',
                    'ended_at',
                ])
            ) ?? CarbonImmutable::now();

            $duration = $this->duration($data, $payload);
            if ($duration === null && $startedAt) {
                $duration = max(0, (int) max(0, $endedAt->getTimestamp() - $startedAt->getTimestamp()));
            }

            $providedSafety = $this->booleanValue($this->firstValue($payload, [
                'data.safety_flag',
                'safety_flag',
                'data.analysis.safety_flag',
                'analysis.safety_flag',
                'data.analysis.data_collection_results.safety_flag.value',
                'analysis.data_collection_results.safety_flag.value',
                'data.extracted.safety_flag',
                'extracted.safety_flag',
            ]));

            $call->forceFill([
                'el_conversation_id' => $conversationId,
                'status' => 'completed',
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'duration_s' => $duration,
                'summary' => $summary,
                'transcript' => $transcript,
                'safety_flag' => (bool) $call->safety_flag || $providedSafety === true,
            ])->save();

            return $call->refresh();
        });
    }

    private function transcript(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach (array_slice($raw, 0, 2000) as $entry) {
            if (is_string($entry)) {
                $out[] = ['role' => 'unknown', 'text' => Str::limit($entry, 4000, '')];
                continue;
            }
            if (! is_array($entry)) {
                continue;
            }

            $role = strtolower((string) ($entry['role'] ?? $entry['speaker'] ?? 'unknown'));
            $role = match ($role) {
                'assistant', 'ai', 'agent', 'coach' => 'agent',
                'human', 'client', 'customer' => 'user',
                default => $role ?: 'unknown',
            };

            $text = $this->stringValue($entry['message'] ?? $entry['text'] ?? $entry['content'] ?? null);
            if ($text === null || $text === '') {
                continue;
            }

            $row = ['role' => $role, 'text' => Str::limit($text, 4000, '')];
            $time = $entry['time_in_call_secs'] ?? $entry['time'] ?? null;
            if (is_numeric($time)) {
                $row['time_in_call_secs'] = max(0, (int) $time);
            }
            $out[] = $row;
        }

        return $out;
    }

    private function summary(array $data, array $payload): ?string
    {
        $summary = $this->stringValue($this->firstValue($payload, [
            'data.analysis.transcript_summary',
            'data.analysis.summary',
            'analysis.transcript_summary',
            'analysis.summary',
            'data.summary',
            'summary',
        ]));

        return $summary !== null ? Str::limit($summary, 5000, '') : null;
    }

    /**
     * @return array{promises:array<int,string>,excuses:array<int,string>,mood:?string,next_goal:?string}
     */
    private function extracted(array $data, array $payload): array
    {
        $provided = $this->firstValue($payload, ['data.extracted', 'extracted']);
        if (! is_array($provided)) {
            $provided = [];
        }

        $analysis = $this->firstValue($payload, ['data.analysis', 'analysis']);
        if (is_array($analysis)) {
            $fromAnalysis = $analysis['extracted'] ?? null;
            if (is_array($fromAnalysis)) {
                $provided = array_merge($fromAnalysis, $provided);
            }
        }

        $collected = $this->firstValue($payload, [
            'data.analysis.data_collection_results',
            'analysis.data_collection_results',
            'data.analysis.extracted_data',
            'analysis.extracted_data',
        ]);
        if (is_array($collected)) {
            foreach ($collected as $key => $value) {
                $normalizedKey = strtolower((string) $key);
                $value = is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
                if (array_key_exists($normalizedKey, $provided)) {
                    continue;
                }
                if (str_contains($normalizedKey, 'promise') || str_contains($normalizedKey, 'commitment')) {
                    $provided['promises'] = $value;
                } elseif (str_contains($normalizedKey, 'excuse')) {
                    $provided['excuses'] = $value;
                } elseif (str_contains($normalizedKey, 'mood')) {
                    $provided['mood'] = $value;
                } elseif (str_contains($normalizedKey, 'goal') || str_contains($normalizedKey, 'next_step')) {
                    $provided['next_goal'] = $value;
                }
            }
        }

        return [
            'promises' => $this->listValue($provided['promises'] ?? $provided['promise'] ?? []),
            'excuses' => $this->listValue($provided['excuses'] ?? $provided['excuse'] ?? []),
            'mood' => $this->nullableLimitedString($provided['mood'] ?? null, 120),
            'next_goal' => $this->nullableLimitedString(
                $provided['next_goal'] ?? $provided['nextGoal'] ?? $provided['goal'] ?? null,
                300,
            ),
        ];
    }

    private function duration(array $data, array $payload): ?int
    {
        $value = $this->firstValue($payload, [
            'data.metadata.call_duration_secs',
            'metadata.call_duration_secs',
            'data.metadata.duration_secs',
            'data.duration_s',
            'duration_s',
            'data.duration_seconds',
            'duration_seconds',
        ]);

        return is_numeric($value) ? max(0, (int) round((float) $value)) : null;
    }

    private function listValue(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            $value = [$value];
        } elseif (array_key_exists('value', $value) && ! array_is_list($value)) {
            $value = $value['value'];
            $value = is_array($value) ? $value : [$value];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $item = $item['text'] ?? $item['promise'] ?? $item['value'] ?? $item['title'] ?? null;
            }
            $text = $this->nullableLimitedString($item, 300);
            if ($text !== null && ! in_array($text, $out, true)) {
                $out[] = $text;
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }

    private function nullableLimitedString(mixed $value, int $limit): ?string
    {
        $text = $this->stringValue($value);

        return $text !== null && $text !== '' ? Str::limit($text, $limit, '') : null;
    }

    private function stringValue(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value) && array_key_exists('value', $value)) {
            return $this->stringValue($value['value']);
        }

        return null;
    }

    private function booleanValue(mixed $value): ?bool
    {
        if (is_array($value) && array_key_exists('value', $value)) {
            return $this->booleanValue($value['value']);
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (bool) (int) $value;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'y', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'n', 'off', ''], true)) {
                return false;
            }
        }

        return null;
    }

    private function dateValue(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                $number = (float) $value;
                if ($number > 100000000000) {
                    $number /= 1000; // tolerate milliseconds
                }

                return CarbonImmutable::createFromTimestamp((int) $number);
            }
            if ($value instanceof \DateTimeInterface) {
                return CarbonImmutable::instance($value);
            }
            if (is_string($value)) {
                return CarbonImmutable::parse($value);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function firstValue(array $payload, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
