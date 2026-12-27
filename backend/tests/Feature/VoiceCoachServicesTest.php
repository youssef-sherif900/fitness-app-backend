<?php

namespace Tests\Feature;

use App\Models\Checkin;
use App\Models\CoachPreference;
use App\Models\Exercise;
use App\Models\FoodLog;
use App\Models\Goal;
use App\Models\PersonalRecord;
use App\Models\Profile;
use App\Models\Program;
use App\Models\ProgramAssignment;
use App\Models\Target;
use App\Models\VoiceCall;
use App\Models\Weight;
use App\Models\Workout;
use App\Services\Coach\AdherenceCalculator;
use App\Services\Coach\CoachContextBuilder;
use App\Services\Coach\PromptComposer;
use Illuminate\Support\Str;

/**
 * VOICE-COACH-1 service coverage. These run through the real database because the
 * score and context are SQL-backed; they are kept out of `tests/Unit` for that reason.
 */
class VoiceCoachServicesTest extends ApiTestCase
{
    public function test_adherence_score_and_context_payload_use_real_user_data(): void
    {
        $user = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);

        Profile::create([
            'user_id' => $user->id,
            'birth_date' => '1996-01-15',
            'sex' => 'female',
            'height_cm' => 170,
            'weight_kg' => 70,
            'activity_level' => 'moderate',
        ]);
        Goal::create([
            'user_id' => $user->id,
            'type' => 'lose',
            'target_weight_kg' => 65,
            'weekly_rate_kg' => 0.5,
            'is_active' => true,
        ]);
        Target::create([
            'user_id' => $user->id,
            'kcal' => 2000,
            'protein_g' => 150,
            'carbs_g' => 200,
            'fat_g' => 60,
            'effective_from' => now()->subDays(30)->toDateString(),
        ]);

        $program = Program::create([
            'owner_id' => $user->id,
            'name' => 'Strength 4x',
            'days_per_week' => 4,
            'status' => 'published',
        ]);
        ProgramAssignment::create([
            'program_id' => $program->id,
            'trainer_id' => $user->id,
            'client_id' => $user->id,
            'status' => 'active',
            'starts_on' => now()->subDays(30)->toDateString(),
        ]);

        // 8 completed workouts against 4/week over a 14-day window = 50/50 points.
        for ($i = 0; $i < 8; $i++) {
            Workout::create([
                'user_id' => $user->id,
                'status' => 'completed',
                'performed_on' => now()->subDays($i)->toDateString(),
                'finished_at' => now()->subDays($i),
                'duration_seconds' => 3600,
            ]);
        }

        // 14 logged days at exactly the calorie/protein target = 35/35 + 15/15.
        for ($i = 0; $i < 14; $i++) {
            FoodLog::create([
                'user_id' => $user->id,
                'client_uuid' => (string) Str::uuid(),
                'name' => 'Test meal',
                'qty' => 1,
                'meal' => 'lunch',
                'logged_on' => now()->subDays($i)->toDateString(),
                'logged_at' => now()->subDays($i),
                'kcal' => 2000,
                'protein_g' => 150,
                'carbs_g' => 200,
                'fat_g' => 60,
            ]);
        }

        Weight::create([
            'user_id' => $user->id,
            'client_uuid' => (string) Str::uuid(),
            'value_kg' => 70,
            'measured_at' => now()->subDays(13),
            'measured_on' => now()->subDays(13)->toDateString(),
        ]);
        Weight::create([
            'user_id' => $user->id,
            'client_uuid' => (string) Str::uuid(),
            'value_kg' => 69,
            'measured_at' => now(),
            'measured_on' => now()->toDateString(),
        ]);
        Checkin::create([
            'user_id' => $user->id,
            'checkin_date' => now()->subDays(2)->toDateString(),
            'weight_kg' => 69.5,
            'waist_cm' => 78,
            'body_fat_percentage' => 24,
            'notes' => 'Feeling good and sleeping better.',
        ]);

        $exercise = Exercise::create(['owner_id' => $user->id, 'name' => 'Back Squat']);
        PersonalRecord::create([
            'user_id' => $user->id,
            'exercise_id' => $exercise->id,
            'record_type' => 'estimated_1rm',
            'value' => 100,
            'achieved_at' => now()->subDays(3),
        ]);

        VoiceCall::create([
            'user_id' => $user->id,
            'status' => 'completed',
            'ended_at' => now()->subDay(),
            'summary' => 'We agreed on a protein-first breakfast.',
            'extracted' => [
                'promises' => ['Log breakfast before 9am'],
                'excuses' => ['Work was busy'],
            ],
        ]);

        $calculator = new AdherenceCalculator(config('voice_coach.adherence'));
        $score = $calculator->calculate($user);

        $this->assertSame(100, $score['score']);
        $this->assertSame(8, $score['workouts']['completed']);
        $this->assertSame(8, $score['workouts']['planned']);
        $this->assertSame(14, $score['logging']['days']);

        $context = (new CoachContextBuilder($calculator, config('voice_coach.context')))->build($user);

        $this->assertSame('Alice', $context['profile']['name']);
        $this->assertSame('lose', $context['goal']['type']);
        $this->assertSame(2000, $context['targets']['kcal']);
        $this->assertSame(150, $context['targets']['protein_g']);
        $this->assertSame(-1.0, $context['weight']['change_kg']);
        $this->assertSame(8, $context['training']['completed_workouts']);
        $this->assertSame('Strength 4x', $context['training']['active_program']);
        $this->assertSame(100, $context['adherence']['score']);
        $this->assertSame('Back Squat', $context['personal_records'][0]['exercise']);
        $this->assertSame(['Log breakfast before 9am'], $context['last_call']['promises']);
        $this->assertSame(['Work was busy'], $context['last_call']['excuses']);
        $this->assertLessThan(8000, strlen((string) json_encode($context)));
    }

    public function test_prompt_composer_applies_persona_dialect_roast_and_voice(): void
    {
        $user = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);
        $preferences = CoachPreference::forUser($user);
        $preferences->update([
            'persona' => 'drill_sergeant',
            'dialect' => 'gulf',
            'roast_intensity' => 2,
            'consent_roasting_at' => now(),
            'off_limits_topics' => ['my job'],
            'voice_id' => 'voice-abc',
        ]);

        $context = [
            'adherence' => ['score' => 72],
            'profile' => ['name' => 'Alice'],
        ];

        $composed = (new PromptComposer(config('voice_coach')))->compose($user, $context, $preferences->fresh());

        $this->assertSame('drill_sergeant', $composed['dynamic_variables']['persona']);
        $this->assertSame('2', $composed['dynamic_variables']['roast_intensity']);
        $this->assertSame('gulf', $composed['dynamic_variables']['dialect']);
        $this->assertSame('ar', $composed['overrides']['agent']['language']);
        $this->assertSame('voice-abc', $composed['overrides']['tts']['voiceId']);
        $this->assertStringContainsString('my job', $composed['dynamic_variables']['off_limits_topics']);
        $this->assertStringContainsString('Alice', $composed['overrides']['agent']['prompt']['prompt']);
        $this->assertStringContainsString('direct', strtolower($composed['overrides']['agent']['prompt']['prompt']));
        $this->assertArrayNotHasKey('firstMessage', $composed['overrides']['agent']);
        $this->assertSame('Alice', $composed['dynamic_variables']['user_name']);
    }

    public function test_prompt_composer_only_sends_first_message_override_when_enabled(): void
    {
        $user = $this->client(['name' => 'Alice', 'timezone' => 'UTC']);

        $config = config('voice_coach');
        $config['overrides']['first_message'] = true;

        $composed = (new PromptComposer($config))->compose($user, ['adherence' => ['score' => 50]]);

        $this->assertStringContainsString('Alice', $composed['overrides']['agent']['firstMessage']);
    }
}
