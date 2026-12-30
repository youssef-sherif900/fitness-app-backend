<?php

namespace App\Services\Coach;

use App\Models\Checkin;
use App\Models\CoachPreference;
use App\Models\FoodLog;
use App\Models\Goal;
use App\Models\PersonalRecord;
use App\Models\Profile;
use App\Models\ProgramAssignment;
use App\Models\Target;
use App\Models\User;
use App\Models\VoiceCall;
use App\Models\Weight;
use App\Models\Workout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * VOICE-COACH-1: build the compact payload the agent receives.
 *
 * The agent cannot query the database, so this is the only view it gets. Keep it
 * small (around 1.5k tokens) and factual: profile, goal, targets, recent nutrition,
 * training, latest check-in, a few PRs, the adherence breakdown, preferences and the
 * last call's promises/excuses. The result is stored in `voice_calls.context_snapshot`
 * so prompt problems can be reproduced later.
 */
class CoachContextBuilder
{
    public function __construct(
        private AdherenceCalculator $adherence,
        private array $config,
    ) {}

    public function build(User $user, ?CarbonImmutable $asOf = null): array
    {
        $timezone = $user->timezone ?: config('app.timezone', 'UTC');
        $asOf = $asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now($timezone);
        $to = $asOf->endOfDay();
        $window = max(1, (int) ($this->config['window_days'] ?? 14));
        $foodDays = max(1, (int) ($this->config['food_days'] ?? 7));
        $from = $asOf->subDays($window - 1)->startOfDay();
        $foodFrom = $asOf->subDays($foodDays - 1)->startOfDay();

        $profile = Profile::where('user_id', $user->id)->first();
        $goal = Goal::where('user_id', $user->id)->where('is_active', true)->latest('created_at')->first();
        $target = Target::where('user_id', $user->id)
            ->where('effective_from', '<=', $to->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->first();

        $latestWeight = Weight::where('user_id', $user->id)
            ->whereNotNull('measured_on')
            ->orderByDesc('measured_on')
            ->first();
        $oldestWeight = Weight::where('user_id', $user->id)
            ->whereNotNull('measured_on')
            ->whereBetween('measured_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('measured_on')
            ->first();

        $foodRows = FoodLog::where('user_id', $user->id)
            ->whereBetween('logged_on', [$foodFrom->toDateString(), $to->toDateString()])
            ->selectRaw('logged_on, sum(kcal) as kcal, sum(protein_g) as protein_g, count(*) as items')
            ->groupBy('logged_on')
            ->get();
        $foodLogCount = $foodRows->count();
        $avgKcal = $foodLogCount > 0 ? $foodRows->sum(fn ($r) => (float) $r->kcal) / $foodLogCount : null;
        $avgProtein = $foodLogCount > 0 ? $foodRows->sum(fn ($r) => (float) $r->protein_g) / $foodLogCount : null;

        $assignment = ProgramAssignment::with('program:id,name,days_per_week')
            ->where('client_id', $user->id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $to->toDateString()))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from->toDateString()))
            ->orderByDesc('starts_on')
            ->first();

        $workouts = Workout::where('user_id', $user->id)
            ->where('status', 'completed')
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('performed_on', [$from->toDateString(), $to->toDateString()])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('performed_on')->whereBetween('finished_at', [$from, $to]);
                    });
            })
            ->orderByDesc('finished_at')
            ->orderByDesc('created_at')
            ->get(['id', 'performed_on', 'finished_at', 'duration_seconds', 'program_day_id']);

        $lastWorkout = $workouts->first();
        $lastCheckin = Checkin::where('user_id', $user->id)->orderByDesc('checkin_date')->first();

        $records = PersonalRecord::with('exercise:id,name')
            ->where('user_id', $user->id)
            ->orderByDesc('achieved_at')
            ->limit(max(1, (int) ($this->config['max_personal_records'] ?? 5)))
            ->get();

        $preferences = CoachPreference::where('user_id', $user->id)->first();
        $lastCall = VoiceCall::where('user_id', $user->id)
            ->where('status', 'completed')
            ->orderByDesc('ended_at')
            ->orderByDesc('created_at')
            ->first();

        $noteLimit = max(40, (int) ($this->config['max_note_chars'] ?? 200));
        $listLimit = max(1, (int) ($this->config['max_last_call_items'] ?? 5));

        return [
            'generated_at' => $asOf->toIso8601String(),
            'profile' => [
                'name' => $user->name ?: 'Client',
                'sex' => $profile?->sex,
                'birth_date' => $this->date($profile?->birth_date),
                'height_cm' => $this->number($profile?->height_cm),
                'weight_kg' => $this->number($profile?->weight_kg),
                'activity_level' => $profile?->activity_level,
                'timezone' => $timezone,
                'units' => $user->units,
                'locale' => $user->locale,
            ],
            'goal' => $goal ? [
                'type' => $goal->type,
                'target_weight_kg' => $this->number($goal->target_weight_kg),
                'weekly_rate_kg' => $this->number($goal->weekly_rate_kg),
            ] : null,
            'targets' => $target ? [
                'kcal' => (int) $target->kcal,
                'protein_g' => (int) $target->protein_g,
                'carbs_g' => (int) $target->carbs_g,
                'fat_g' => (int) $target->fat_g,
                'effective_from' => $this->date($target->effective_from),
            ] : null,
            'weight' => [
                'latest_kg' => $this->number($latestWeight?->value_kg),
                'measured_on' => $this->date($latestWeight?->measured_on),
                'change_kg' => $this->weightChange($latestWeight, $oldestWeight),
            ],
            'nutrition' => [
                'window_days' => $foodDays,
                'logged_days' => $foodLogCount,
                'avg_kcal' => $avgKcal === null ? null : (int) round($avgKcal),
                'avg_protein_g' => $avgProtein === null ? null : (int) round($avgProtein),
            ],
            'training' => [
                'active_program' => $assignment?->program?->name,
                'days_per_week' => $assignment?->program?->days_per_week,
                'completed_workouts' => $workouts->count(),
                'last_workout' => $lastWorkout ? [
                    'date' => $this->date($lastWorkout->performed_on ?: $lastWorkout->finished_at),
                    'duration_minutes' => $lastWorkout->duration_seconds ? (int) round($lastWorkout->duration_seconds / 60) : null,
                ] : null,
            ],
            'checkin' => $lastCheckin ? [
                'date' => $this->date($lastCheckin->checkin_date),
                'weight_kg' => $this->number($lastCheckin->weight_kg),
                'waist_cm' => $this->number($lastCheckin->waist_cm),
                'body_fat_percentage' => $this->number($lastCheckin->body_fat_percentage),
                'notes' => $lastCheckin->notes ? Str::limit((string) $lastCheckin->notes, $noteLimit) : null,
            ] : null,
            'personal_records' => $records->map(fn (PersonalRecord $record) => [
                'exercise' => $record->exercise?->name,
                'type' => $record->record_type,
                'value' => $this->number($record->value),
                'achieved_at' => $this->date($record->achieved_at),
            ])->values()->all(),
            'adherence' => $this->adherence->calculate($user, $asOf),
            'preferences' => [
                'persona' => $preferences?->persona ?? config('voice_coach.defaults.persona', 'supportive'),
                'roast_intensity' => (int) ($preferences?->roast_intensity ?? 0),
                'dialect' => $preferences?->dialect ?? config('voice_coach.defaults.dialect', 'egyptian'),
                'call_time' => $preferences?->call_time ? substr((string) $preferences->call_time, 0, 5) : null,
                'off_limits_topics' => $preferences?->off_limits_topics ?? [],
            ],
            'last_call' => $lastCall ? [
                'ended_at' => $lastCall->ended_at?->toIso8601String(),
                'summary' => $lastCall->summary ? Str::limit((string) $lastCall->summary, $noteLimit) : null,
                'promises' => $this->extractedList($lastCall->extracted, ['promises', 'promise'], $listLimit),
                'excuses' => $this->extractedList($lastCall->extracted, ['excuses', 'excuse'], $listLimit),
                'mood' => $this->extractedText($lastCall->extracted, ['mood'], 60),
                'next_goal' => $this->extractedText($lastCall->extracted, ['next_goal', 'nextGoal', 'goal'], $noteLimit),
            ] : null,
        ];
    }

    private function extractedText(?array $extracted, array $keys, int $limit): ?string
    {
        foreach ($keys as $key) {
            $value = $extracted[$key] ?? null;
            if (is_string($value) || is_numeric($value)) {
                $text = trim((string) $value);

                return $text !== '' ? Str::limit($text, max(1, $limit)) : null;
            }
        }

        return null;
    }

    /**
     * Post-call memory is stored in `voice_calls.extracted` (phase 3); older tests
     * may also seed it directly.
     */
    private function extractedList(?array $extracted, array $keys, int $limit): array
    {
        foreach ($keys as $key) {
            $value = $extracted[$key] ?? null;
            if (! is_array($value)) {
                continue;
            }

            return array_slice(array_values(array_filter(array_map(function ($item) {
                if (is_string($item) || is_numeric($item)) {
                    return Str::limit((string) $item, 160);
                }

                if (is_array($item)) {
                    $text = $item['text'] ?? $item['promise'] ?? $item['excuse'] ?? null;
                    return $text ? Str::limit((string) $text, 160) : null;
                }

                return null;
            }, $value))), 0, $limit);
        }

        return [];
    }

    private function weightChange(?Weight $latest, ?Weight $oldest): ?float
    {
        if (! $latest || ! $oldest) {
            return null;
        }

        return round((float) $latest->value_kg - (float) $oldest->value_kg, 1);
    }

    private function number(mixed $value): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $number = (float) $value;

        return floor($number) == $number ? (int) $number : round($number, 1);
    }

    private function date(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->toDateString();
        }

        return (string) $value;
    }
}
