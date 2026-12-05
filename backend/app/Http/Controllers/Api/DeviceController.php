<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * VOICE-COACH-2: register/refresh and unregister a push destination.
 *
 * The app may call POST /devices repeatedly (sign-in, token refresh, quiet-hours
 * change). Upserting by `(user_id, push_token)` keeps one row per install and
 * preserves reminders when a request only refreshes the token.
 */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'push_token' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'max:10'],
            'token_type' => ['sometimes', 'string', 'in:fcm,apns,expo'],
            'voip_token' => ['nullable', 'string', 'max:512'],
            'reminders' => ['sometimes', 'nullable', 'array'],
            'reminders.quiet_hours' => ['sometimes', 'nullable', 'array'],
            'reminders.quiet_hours.start' => ['nullable', 'date_format:H:i'],
            'reminders.quiet_hours.end' => ['nullable', 'date_format:H:i'],
        ]);

        $device = Device::firstOrNew([
            'user_id' => $request->user()->id,
            'push_token' => $data['push_token'],
        ]);

        $device->platform = $data['platform'];
        $device->token_type = $data['token_type'] ?? $device->token_type ?? 'fcm';

        if (array_key_exists('voip_token', $data)) {
            $device->voip_token = $data['voip_token'];
        }
        if (array_key_exists('reminders', $data)) {
            $device->reminders = $data['reminders'];
        }

        $device->save();

        return ApiResponse::one($this->present($device), $device->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $id): Response
    {
        $device = Device::where('user_id', $request->user()->id)->findOrFail($id);
        $device->delete();

        return response()->noContent();
    }

    private function present(Device $device): array
    {
        return [
            'id' => $device->id,
            'push_token' => $device->push_token,
            'platform' => $device->platform,
            'token_type' => $device->token_type,
            'voip_token' => $device->voip_token,
            'reminders' => $device->reminders ?? [],
            'created_at' => $device->created_at?->toIso8601String(),
            'updated_at' => $device->updated_at?->toIso8601String(),
        ];
    }
}
