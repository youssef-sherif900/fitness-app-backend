<?php

namespace App\Services\Coach;

use App\Models\FoodLog;
use App\Models\Goal;
use App\Models\ProgramAssignment;
use App\Models\Target;
use App\Models\User;
use App\Models\Workout;
use Carbon\CarbonImmutable;

/**
 * VOICE-COACH-1: a 0-100 adherence score used by the prompt and the call history.
 *
 * The score is intentionally simple and explainable:
 *   - 50% workouts completed vs the active program's planned sessions
 *   - 35% calorie + protein closeness to the current target (goal-direction aware)
 *   - 15% logging consistency (days with at least one food log)
 *
 * Missing workout/nutrition data is treated as neutral (0.5) rather than zero so a
 * new user is not greeted with "0/100" before they have had a chance to log anything;
 * logging consistency is measured directly (no logs in the window = 0). The breakdown
 * is returned as well, which makes the number debuggable and lets phase 3 compare it
 * with what the agent said on the call.
 */
class AdherenceCalculator
{
    public function __construct(private array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('voice_coach.adherence', []));
    }

    public function calculate(User $user, ?CarbonImmutable $asOf = null): array
    {
        $timezone = $user->timezone ?: config('app.timezone', 'UTC');
        $asOf = $asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now($timezone);
        $window = max(1, (int) ($this->config['window_days'] ?? 14));
        $from = $asOf->subDays($window - 1)->startOfDay();
        $to = $asOf->endOfDay();

        [$done, $planned] = $this->workoutCounts($user, $from, $to, $window);
        $workoutRatio = $planned > 0 ? min(1.0, $done / $planned) : 0.5;

        // The goal direction decides whether slightly under (lose) or slightly over
        // (gain) the calorie target counts as on-plan.
        $goal = Goal::where('user_id', $user->id)->where('is_active', true)->latest('created_at')->first();
        [$loggedDays, $calorieScore, $proteinScore] = $this->nutritionScores($user, $from, $to, $goal?->type);
        $hasNutrition = $loggedDays > 0 && $calorieScore !== null && $proteinScore !== null;
        $nutritionRatio = $hasNutrition ? (($calorieScore + $proteinScore) / 2) : 0.5;
        $loggingRatio = min(1.0, $loggedDays / $window);

        $score = (int) round((
            $workoutRatio * (float) ($this->config['workout_weight'] ?? 0.50)
            + $nutritionRatio * (float) ($this->config['nutrition_weight'] ?? 0.35)
            + $loggingRatio * (float) ($this->config['logging_weight'] ?? 0.15)
        ) * 100);

        return [
            'score' => max(0, min(100, $score)),
            'goal' => $goal?->type,
            'window_days' => $window,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'workouts' => [
                'completed' => $done,
                'planned' => $planned,
                'ratio' => round($workoutRatio, 2),
            ],
            'nutrition' => [
                'logged_days' => $loggedDays,
                'calorie_score' => $calorieScore === null ? null : round($calorieScore, 2),
                'protein_score' => $proteinScore === null ? null : round($proteinScore, 2),
                'ratio' => round($nutritionRatio, 2),
            ],
            'logging' => [
                'days' => $loggedDays,
                'ratio' => round($loggingRatio, 2),
            ],
        ];
    }

    /**
     * Count completed workouts and the number the active assignment planned for the
     * same window. `WorkoutController::complete()` may leave `performed_on` null, so
     * completed sessions fall back to `finished_at`.
     *
     * @return array{0:int,1:int}
     */
    private function workoutCounts(User $user, CarbonImmutable $from, CarbonImmutable $to, int $window): array
    {
        $assignment = ProgramAssignment::with('program:id,name,days_per_week')
            ->where('client_id', $user->id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $to->toDateString()))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from->toDateString()))
            ->orderByDesc('starts_on')
            ->first();

        $daysPerWeek = (int) ($assignment?->program?->days_per_week ?? 0);
        $planned = (int) round($daysPerWeek * ($window / 7));

        $done = Workout::where('user_id', $user->id)
            ->where('status', 'completed')
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('performed_on', [$from->toDateString(), $to->toDateString()])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('performed_on')->whereBetween('finished_at', [$from, $to]);
                    });
            })
            ->count();

        return [(int) $done, max(0, $planned)];
    }

    /**
     * Compare each logged day with the current calorie and protein target.
     * Days without a log are not included here; they are penalised by the logging
     * consistency component instead of being counted as 0-calorie days.
     *
     * @return array{0:int,1:?float,2:?float}
     */
    private function nutritionScores(User $user, CarbonImmutable $from, CarbonImmutable $to, ?string $goalType = null): array
    {
        $target = Target::where('user_id', $user->id)
            ->where('effective_from', '<=', $to->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->first();

        $rows = FoodLog::where('user_id', $user->id)
            ->whereBetween('logged_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('logged_on, sum(kcal) as kcal, sum(protein_g) as protein_g')
            ->groupBy('logged_on')
            ->get();

        if (! $target || $rows->isEmpty()) {
            return [$rows->count(), null, null];
        }

        $calorieScores = [];
        $proteinScores = [];

        foreach ($rows as $row) {
            $calorieScores[] = $this->calorieScore((float) $row->kcal, (float) $target->kcal, $goalType);
            $proteinScores[] = $this->proteinScore((float) $row->protein_g, (float) $target->protein_g);
        }

        return [
            $rows->count(),
            array_sum($calorieScores) / count($calorieScores),
            array_sum($proteinScores) / count($proteinScores),
        ];
    }

    /**
     * Within 10% of the calorie target is full credit; within 25% is partial.
     * For a loss goal, being slightly under target is on-plan; for a gain goal,
     * being slightly over is on-plan. Both still have to stay inside the tolerance.
     */
    private function calorieScore(float $actual, float $target, ?string $goalType = null): float
    {
        if ($target <= 0) {
            return 0.5;
        }

        $deviation = abs($actual - $target) / $target;
        $good = (float) ($this->config['calorie_good_pct'] ?? 0.10);
        $ok = (float) ($this->config['calorie_ok_pct'] ?? 0.25);

        if ($goalType === 'lose' && $actual <= $target && $deviation <= $ok) {
            return 1.0;
        }

        if ($goalType === 'gain' && $actual >= $target && $deviation <= $ok) {
            return 1.0;
        }

        if ($deviation <= $good) {
            return 1.0;
        }

        if ($deviation <= $ok) {
            return 0.6;
        }

        return 0.2;
    }

    /** Hitting protein is good; 80% is acceptable; below 60% is poor. */
    private function proteinScore(float $actual, float $target): float
    {
        if ($target <= 0) {
            return 0.5;
        }

        $ratio = $actual / $target;

        if ($ratio >= (float) ($this->config['protein_good_ratio'] ?? 1.0)) {
            return 1.0;
        }

        if ($ratio >= (float) ($this->config['protein_ok_ratio'] ?? 0.8)) {
            return 0.7;
        }

        if ($ratio >= 0.6) {
            return 0.4;
        }

        return 0.15;
    }
}
