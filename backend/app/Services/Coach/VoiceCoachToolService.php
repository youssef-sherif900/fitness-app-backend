<?php

namespace App\Services\Coach;

use App\Models\FoodLog;
use App\Models\Target;
use App\Models\User;
use App\Models\VoiceCall;
use App\Models\Workout;
use App\Support\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * VOICE-COACH-3: live ElevenLabs server tools.
 *
 * Every tool resolves its user through the conversation-to-call mapping; the
 * request never supplies a user id. Queries are scoped to that user and return a
 * small, JSON-safe subset of data so the agent can use it during the call.
 */
class VoiceCoachToolService
{
    public function handle(string $tool, array $payload): array
    {
        $call = $this->call($payload);
        $user = $call->user;
        if (! $user) {
            throw new ApiException('CONVERSATION_NOT_FOUND', 'No voice call matches this conversation.', 404);
        }

        $parameters = $this->parameters($payload);

        return match ($tool) {
            'get_today_meals' => $this->todayMeals($user),
            'get_last_workout' => $this->lastWorkout($user),
            'save_promise' => $this->savePromise($call, $parameters),
            default => throw new ApiException('UNKNOWN_TOOL', 'Unknown voice coach tool.', 404),
        };
    }

    private function call(array $payload): VoiceCall
    {
        $conversationId = trim((string) (
            $payload['conversation_id']
                ?? $payload['conversationId']
                ?? data_get($payload, 'data.conversation_id')
                ?? data_get($payload, 'metadata.conversation_id')
                ?? ''
        ));

        if ($conversationId === '') {
            throw new ApiException('INVALID_TOOL_REQUEST', 'conversation_id is required.', 422);
        }

        $call = VoiceCall::where('el_conversation_id', $conversationId)->first();
        if (! $call) {
            throw new ApiException('CONVERSATION_NOT_FOUND', 'No voice call matches this conversation.', 404);
        }

        return $call;
    }

    private function parameters(array $payload): array
    {
        $raw = $payload['parameters']
            ?? $payload['params']
            ?? $payload['arguments']
            ?? $payload['args']
            ?? $payload['input']
            ?? [];

        if (is_string($raw)) {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $raw = is_array($decoded) ? $decoded : [];
            } catch (Throwable) {
                $raw = [];
            }
        }

        if (! is_array($raw) && is_array($payload['parameters'] ?? null)) {
            $raw = $payload['parameters'];
        }

        return is_array($raw) ? $raw : [];
    }

    private function todayMeals(User $user): array
    {
        $timezone = $user->timezone ?: config('app.timezone', 'UTC');
        try {
            $today = CarbonImmutable::now($timezone)->toDateString();
        } catch (Throwable) {
            $today = CarbonImmutable::now()->toDateString();
        }

        $logs = FoodLog::where('user_id', $user->id)
            ->whereDate('logged_on', $today)
            ->orderBy('logged_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $items = $logs->map(fn (FoodLog $log) => [
            'meal' => $log->meal,
            'name' => Str::limit((string) $log->name, 120, ''),
            'qty' => $this->number($log->qty),
            'kcal' => $this->number($log->kcal),
            'protein_g' => $this->number($log->protein_g),
            'carbs_g' => $this->number($log->carbs_g),
            'fat_g' => $this->number($log->fat_g),
        ])->values()->all();

        $sum = fn (string $column) => $this->number($logs->sum($column));
        $target = Target::where('user_id', $user->id)
            ->where('effective_from', '<=', $today)
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->first();

        return [
            'date' => $today,
            'items' => $items,
            'totals' => [
                'kcal' => $sum('kcal'),
                'protein_g' => $sum('protein_g'),
                'carbs_g' => $sum('carbs_g'),
                'fat_g' => $sum('fat_g'),
            ],
            'target' => $target ? [
                'kcal' => (int) $target->kcal,
                'protein_g' => (int) $target->protein_g,
                'carbs_g' => (int) $target->carbs_g,
                'fat_g' => (int) $target->fat_g,
            ] : null,
        ];
    }

    private function lastWorkout(User $user): array
    {
        $workout = Workout::with(['exercises.exercise:id,name', 'exercises.sets'])
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->orderByDesc('finished_at')
            ->orderByDesc('performed_on')
            ->orderByDesc('created_at')
            ->first();

        if (! $workout) {
            return ['workout' => null];
        }

        $exercises = $workout->exercises->take(15)->map(function ($exercise) {
            $sets = $exercise->sets->take(12)->map(fn ($set) => array_filter([
                'set' => $set->set_number,
                'weight_kg' => $set->weight_kg !== null ? $this->number($set->weight_kg) : null,
                'reps' => $set->reps,
                'rpe' => $set->rpe !== null ? $this->number($set->rpe) : null,
            ], fn ($value) => $value !== null))->values()->all();

            return [
                'exercise' => $exercise->exercise?->name ?? 'Exercise',
                'sets' => $sets,
            ];
        })->values()->all();

        $performedOn = $workout->performed_on;
        if ($performedOn instanceof \DateTimeInterface) {
            $performedOn = $performedOn->format('Y-m-d');
        } elseif (is_string($performedOn) && $performedOn !== '') {
            $performedOn = substr($performedOn, 0, 10);
        } else {
            $performedOn = null;
        }

        return [
            'workout' => [
                'id' => $workout->id,
                'date' => $performedOn
                    ?? $workout->finished_at?->toDateString()
                    ?? $workout->created_at?->toDateString(),
                'finished_at' => $workout->finished_at?->toIso8601String(),
                'duration_minutes' => $workout->duration_seconds
                    ? (int) round($workout->duration_seconds / 60)
                    : null,
                'exercises' => $exercises,
            ],
        ];
    }

    private function savePromise(VoiceCall $call, array $parameters): array
    {
        if (! in_array($call->status, ['scheduled', 'ringing', 'in_progress'], true)) {
            throw new ApiException('CALL_NOT_ACTIVE', 'Promises can only be saved during an active call.', 409);
        }

        $raw = $parameters['promise']
            ?? $parameters['text']
            ?? $parameters['description']
            ?? $parameters['value']
            ?? $parameters['title']
            ?? null;
        $promise = is_string($raw) ? trim($raw) : '';
        if ($promise === '') {
            throw new ApiException('INVALID_TOOL_ARGUMENTS', 'A non-empty promise is required.', 422);
        }
        $promise = Str::limit($promise, 300, '');

        $extracted = is_array($call->extracted) ? $call->extracted : [];
        $promises = $extracted['promises'] ?? [];
        if (! is_array($promises)) {
            $promises = is_string($promises) ? [$promises] : [];
        }
        $promises = array_values(array_filter(array_map('strval', $promises)));
        if (! in_array($promise, $promises, true)) {
            $promises[] = $promise;
        }
        $extracted['promises'] = $promises;
        $call->extracted = $extracted;
        $call->save();

        return [
            'saved' => true,
            'promise' => $promise,
            'call_id' => $call->id,
        ];
    }

    private function number(mixed $value): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        $number = (float) $value;

        return floor($number) == $number ? (int) $number : round($number, 1);
    }
}
