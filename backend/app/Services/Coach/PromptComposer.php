<?php

namespace App\Services\Coach;

use App\Models\CoachPreference;
use App\Models\User;

/**
 * VOICE-COACH-1: turn the stored settings + compact context into ElevenLabs
 * `dynamic_variables` and conversation `overrides`.
 *
 * The prompt lives in config/voice_coach.php so tone changes do not require an app
 * release. The server is the only place that knows how persona, roast consent and
 * dialect map to the agent prompt, first message and language.
 */
class PromptComposer
{
    public function __construct(private array $config) {}

    public function compose(User $user, array $context, ?CoachPreference $preferences = null): array
    {
        $personaKey = $preferences?->persona ?: ($this->config['defaults']['persona'] ?? 'supportive');
        $persona = $this->config['personas'][$personaKey] ?? $this->config['personas']['supportive'];

        $dialectKey = $preferences?->dialect ?: ($this->config['defaults']['dialect'] ?? 'egyptian');
        $dialect = $this->config['dialects'][$dialectKey] ?? $this->config['dialects']['egyptian'];

        $intensity = (int) ($preferences?->roast_intensity ?? 0);
        $consented = $preferences?->consent_roasting_at !== null;
        $roast = ($intensity > 0 && $consented)
            ? ($this->config['roast_levels'][$intensity] ?? $this->config['roast_levels'][0])
            : $this->config['roast_levels'][0];

        $offLimits = $preferences?->off_limits_topics ?? [];
        $name = $user->name ?: 'the client';
        $adherenceScore = (int) ($context['adherence']['score'] ?? 0);
        $callDate = now($user->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $contextJson = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        $guardrails = implode("\n", array_map(
            fn (string $line) => '- '.$line,
            $this->config['guardrails'] ?? [],
        ));

        $systemPrompt = strtr($this->config['prompt']['base'], [
            '{name}' => $name,
            '{date}' => $callDate,
            '{persona}' => $persona['prompt'],
            '{roast}' => $roast,
            '{dialect}' => $dialect['instruction'],
            '{guardrails}' => $guardrails,
            '{context}' => $contextJson,
        ]);

        $firstMessage = strtr(
            $this->config['first_message'][$personaKey] ?? $this->config['first_message']['supportive'],
            ['{name}' => $name],
        );

        $voiceId = $preferences?->voice_id ?: ($this->config['tts']['voice_id'] ?? null);

        $overrides = [
            'agent' => [
                'prompt' => ['prompt' => $systemPrompt],
                'language' => $dialect['language'],
            ],
        ];

        // ElevenLabs' Free plan rejects the first_message override at connect time
        // ("Override for field 'first_message' is not allowed by config"). The agent's
        // default first message uses the {{user_name}} dynamic variable instead, so the
        // greeting is still personalised without sending this override.
        if ($this->config['overrides']['first_message'] ?? false) {
            $overrides['agent']['firstMessage'] = $firstMessage;
        }

        // Only send a TTS override when a voice is configured; otherwise the agent's
        // own voice stays in place.
        if ($voiceId) {
            $overrides['tts'] = ['voiceId' => $voiceId];
        }

        // ElevenLabs dynamic variables are strings, so every value is cast here.
        return [
            'dynamic_variables' => [
                'user_name' => $name,
                'persona' => $personaKey,
                'persona_description' => $persona['prompt'],
                'roast_intensity' => (string) ($consented ? $intensity : 0),
                'dialect' => $dialectKey,
                'language' => $dialect['language'],
                'adherence_score' => (string) $adherenceScore,
                'call_date' => $callDate,
                'off_limits_topics' => implode(', ', array_map('strval', $offLimits)),
                'context_json' => $contextJson,
            ],
            'overrides' => $overrides,
        ];
    }
}
