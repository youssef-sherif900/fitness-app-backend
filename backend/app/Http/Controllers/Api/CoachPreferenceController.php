<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CoachPreference;
use App\Models\User;
use App\Support\ApiException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * VOICE-COACH-1: read/update the settings behind the coach tab.
 *
 * `consent_roasting` is a write-only convenience flag. The server stores the actual
 * timestamp in `consent_roasting_at`, clears it when consent is revoked, and forces
 * roast intensity back to 0 on revoke so an old value cannot be used accidentally.
 */
class CoachPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::one($this->present(CoachPreference::forUser($request->user())));
    }

    public function update(Request $request): JsonResponse
    {
        // Accept both `H:i` and the `H:i:s` shape some clients get from a time picker.
        if (is_string($request->input('call_time')) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $request->input('call_time'))) {
            $request->merge(['call_time' => substr($request->input('call_time'), 0, 5)]);
        }

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'persona' => ['sometimes', 'string', Rule::in(array_keys(config('voice_coach.personas', [])))],
            'roast_intensity' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'dialect' => ['sometimes', 'string', Rule::in(array_keys(config('voice_coach.dialects', [])))],
            'call_days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'call_days.*' => ['integer', 'distinct', 'between:1,7'],
            'call_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'voice_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'off_limits_topics' => ['sometimes', 'nullable', 'array', 'max:20'],
            'off_limits_topics.*' => ['string', 'max:80'],
            'consent_roasting' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $preferences = CoachPreference::forUser($user);

        $consentProvided = array_key_exists('consent_roasting', $data);
        $requestedIntensity = array_key_exists('roast_intensity', $data) ? (int) $data['roast_intensity'] : null;

        if ($consentProvided && $data['consent_roasting'] === false) {
            // Revoking consent always disables roasting. Sending a positive intensity
            // in the same request is contradictory, so reject it instead of guessing.
            if ($requestedIntensity !== null && $requestedIntensity > 0) {
                throw new ApiException(
                    'ROAST_CONSENT_REQUIRED',
                    'Consent must be granted before roast intensity can be above 0.',
                    422,
                );
            }

            $preferences->consent_roasting_at = null;
            $intensity = 0;
        } else {
            if ($consentProvided && $data['consent_roasting'] === true) {
                $preferences->consent_roasting_at ??= now();
            }

            $intensity = $requestedIntensity ?? (int) $preferences->roast_intensity;

            if ($intensity > 0 && $preferences->consent_roasting_at === null) {
                throw new ApiException(
                    'ROAST_CONSENT_REQUIRED',
                    'Consent must be granted before roast intensity can be above 0.',
                    422,
                );
            }
        }

        // Only the documented columns are writable; the write-only consent flag is
        // translated into `consent_roasting_at` above.
        $preferences->fill(array_intersect_key($data, array_flip([
            'enabled',
            'persona',
            'dialect',
            'call_days',
            'call_time',
            'timezone',
            'voice_id',
            'off_limits_topics',
        ])));
        $preferences->roast_intensity = $intensity;
        $preferences->save();

        return ApiResponse::one($this->present($preferences->refresh()));
    }

    private function present(CoachPreference $preferences): array
    {
        return [
            'id' => $preferences->id,
            'enabled' => (bool) $preferences->enabled,
            'persona' => $preferences->persona,
            'roast_intensity' => (int) $preferences->roast_intensity,
            'dialect' => $preferences->dialect,
            'call_days' => $preferences->call_days ?? [],
            'call_time' => $preferences->call_time ? substr((string) $preferences->call_time, 0, 5) : null,
            'timezone' => $preferences->timezone,
            'voice_id' => $preferences->voice_id,
            'off_limits_topics' => $preferences->off_limits_topics ?? [],
            'consent_roasting' => $preferences->consent_roasting_at !== null,
            'consent_roasting_at' => $preferences->consent_roasting_at?->toIso8601String(),
            'updated_at' => $preferences->updated_at?->toIso8601String(),
        ];
    }
}
