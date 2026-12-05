# AI Voice Coach — Phase 1 (VOICE-COACH-1)

Phase 1 lets a client configure an AI coach, press **Call me now**, and start a
personalized ElevenLabs session built from their real profile, nutrition, training and
body data. Push reminders, scheduled calls, post-call memory, safety review and quotas
are later phases.

> Source of truth: `backend/routes/api.php`, `backend/config/voice_coach.php`,
> `backend/app/Services/Coach/`, `backend/app/Http/Controllers/Api/CoachPreferenceController.php`,
> `backend/app/Http/Controllers/Api/VoiceCallController.php` and
> `backend/database/migrations/2026_12_03_000001_voice_coach.php`.

## 1. Data model

### `coach_preferences` (one row per user)

| Column | Type | Notes |
|---|---|---|
| `user_id` | uuid, unique FK | cascade delete |
| `enabled` | boolean, default false | the coach tab switch |
| `persona` | string | `drill_sergeant`, `sarcastic_friend`, `supportive` |
| `roast_intensity` | 0–3, default 0 | only usable after consent |
| `dialect` | string | `egyptian`, `gulf`, `msa` |
| `call_days` | jsonb | ISO weekdays `1` (Mon) … `7` (Sun) |
| `call_time` | time | local time, `HH:MM` in the API |
| `timezone` | string | IANA timezone, validated by Laravel's `timezone` rule |
| `voice_id` | string, nullable | per-user ElevenLabs voice override |
| `off_limits_topics` | jsonb | topics the agent must avoid |
| `consent_roasting_at` | timestamp, nullable | set when consent is granted; cleared on revoke |

`CoachPreference::forUser()` creates the documented defaults on first use. The
preferences endpoint is therefore safe to call before the app has saved anything.

### `voice_calls`

| Column | Notes |
|---|---|
| `status` | `scheduled`, `ringing`, `in_progress`, `completed`, `missed`, `declined`, `failed` |
| `scheduled_for`, `started_at`, `ended_at`, `duration_s` | lifecycle timing |
| `el_conversation_id` | nullable unique ElevenLabs conversation id |
| `adherence_score`, `roast_level` | snapshot used for this call |
| `context_snapshot` | exact compact payload sent to the agent (debugging) |
| `summary`, `transcript`, `extracted`, `safety_flag` | phase 2/3 fields, already persisted |

Indexes: `(user_id, scheduled_for)` and `(user_id, status)`.

## 2. Endpoints

All routes are inside the authenticated `auth:sanctum` + `ability:access` +
`throttle:api` group.

| Method | Path | Body / query | Result |
|---|---|---|---|
| GET | `/coach/preferences` | — | current settings or defaults |
| PUT | `/coach/preferences` | any subset below | updated settings |
| GET | `/voice-calls` | `per_page?` (1–100) | cursor-paginated history; **no transcript/context** |
| POST | `/voice-calls/now` | — | `201` new scheduled call, or `200` the existing live call |
| POST | `/voice-calls/spike-session` | — | **Phase 0 spike only**: `{signed_url, expires_at}`; no call row; replaced by `{id}/session` |
| POST | `/voice-calls/{id}/session` | — | `200` ElevenLabs credentials + prompt overrides |

`POST /voice-calls/spike-session` exists only to prove the private Arabic agent can be
opened from the app before phase 1 persists calls. It returns a short-lived signed URL
without creating a `voice_calls` row and can be deleted once the spike is finished.

### Preferences body

```json
{
  "enabled": true,
  "persona": "drill_sergeant",
  "dialect": "egyptian",
  "roast_intensity": 2,
  "consent_roasting": true,
  "call_days": [1, 3, 5],
  "call_time": "07:30",
  "timezone": "Africa/Cairo",
  "voice_id": null,
  "off_limits_topics": ["my job"]
}
```

Rules:

- `persona` must be one of the configured personas; `dialect` one of the configured
  dialects.
- `call_days` is at most 7 distinct integers in `1..7`.
- `call_time` accepts `HH:MM` (the controller also normalises `HH:MM:SS`).
- `timezone` must be a valid IANA timezone.
- `roast_intensity > 0` requires `consent_roasting_at`. The write-only
  `consent_roasting` flag sets/clears that timestamp.
- Revoking consent (`consent_roasting: false`) forces `roast_intensity` to `0` and
  clears the timestamp. Sending `consent_roasting: false` with a positive intensity in
  the same request is rejected as contradictory.
- Defaults: `enabled=false`, `persona=supportive`, `roast_intensity=0`,
  `dialect=egyptian`, timezone from the account.

### `POST /voice-calls/now`

- Returns `409 COACH_DISABLED` when `enabled` is false.
- Returns `409 ROAST_CONSENT_REQUIRED` if intensity is above 0 without consent.
- Reuses an existing `scheduled`, `ringing` or `in_progress` call and returns
  `"reused": true` instead of creating a second one.
- Creates a `scheduled` call with `scheduled_for=now`, a fresh adherence score and a
  `context_snapshot`.
- Rate limited by the named `voice-calls` limiter (`VOICE_COACH_CALLS_PER_DAY`,
  default 3 per user per day). The limit is checked before the controller, so a
  request that would reuse a live call still consumes one attempt.

### `POST /voice-calls/{id}/session`

- `404` if the call belongs to another user.
- `409 CALL_NOT_AVAILABLE` unless the call is `scheduled` or `ringing`.
- Re-checks that the coach is enabled and roast consent is still valid.
- Marks the call `ringing`, sets `started_at`, and stores the context snapshot.
- Returns:

```json
{
  "data": {
    "call_id": "uuid",
    "status": "ringing",
    "signed_url": "wss://api.elevenlabs.io/v1/convai/conversation?...",
    "conversation_token": "short-lived-token",
    "dynamic_variables": {
      "user_name": "Alice",
      "persona": "supportive",
      "roast_intensity": "0",
      "dialect": "egyptian",
      "language": "ar",
      "adherence_score": "72",
      "context_json": "{...}"
    },
    "overrides": {
      "agent": {
        "prompt": { "prompt": "You are Alice's AI fitness coach..." },
        "firstMessage": "Hey Alice, it is your coach...",
        "language": "ar"
      },
      "tts": { "voiceId": "voice-id" }
    },
    "expires_at": "2026-12-03T12:15:00+00:00"
  }
}
```

Both credentials are returned because the React Native SDK uses WebRTC
(`conversation_token`) while the WebSocket transport uses `signed_url`. The API key is
never returned.

## 3. Adherence score

`App\Services\Coach\AdherenceCalculator` returns `0..100` plus a breakdown:

| Component | Weight | Calculation |
|---|---|---|
| Workouts | 50% | completed workouts in the window ÷ active program's `days_per_week × window/7` |
| Nutrition | 35% | average of calorie closeness and protein closeness across logged days |
| Logging | 15% | days with at least one food log ÷ window days |

- Default window: 14 days (`VOICE_COACH_ADHERENCE_DAYS`).
- Completed workouts use `performed_on`, falling back to `finished_at` when the
  completion endpoint left `performed_on` null.
- Calorie credit: within 10% of target = full, within 25% = partial, otherwise low.
  The active `Goal` direction matters: for `lose`, slightly under target is on-plan;
  for `gain`, slightly over target is on-plan (both still inside the 25% tolerance).
- Protein credit: 100% of target = full, 80% = acceptable, below 60% = poor.
- Missing workout/nutrition data is neutral (`0.5`) rather than zero, so a new user is
  not greeted with "0/100"; logging consistency is measured directly (no logs in the
  window = `0`). The breakdown exposes which component was neutral.
- No target/no logs still returns a valid score and a `null` nutrition sub-score.

## 4. Context payload

`CoachContextBuilder` builds a compact JSON object (target ≈1.5k tokens) from:

- `Profile` and `User` (name, sex, birth date, height, weight, activity, timezone, units)
- active `Goal` and current `Target`
- latest weight and weight change over the window
- 7-day nutrition averages and logged-day count
- active `ProgramAssignment`/`Program`, completed workouts, last workout
- latest `Checkin`
- up to 5 recent `PersonalRecord`s with exercise names
- the adherence breakdown
- coach preferences (persona, intensity, dialect, off-limits topics)
- the last completed call's `summary`, `promises` and `excuses` from `extracted`

The same object is stored in `voice_calls.context_snapshot`. It is not returned by the
history endpoint; it exists for debugging and for phase 3 memory.

## 5. Prompt composition and ElevenLabs

`PromptComposer` reads `config/voice_coach.php` and produces:

- `dynamic_variables` — all values are strings, as ElevenLabs expects.
- `overrides.agent.prompt.prompt` — base prompt + persona + roast level + dialect +
  guardrails + context JSON.
- `overrides.agent.firstMessage` — persona-specific opening line.
- `overrides.agent.language` — `ar` for all three Arabic dialects; the dialect
  instruction lives in the prompt.
- `overrides.tts.voiceId` — only when a voice is configured.

`ElevenLabsClient` wraps:

| Purpose | ElevenLabs endpoint |
|---|---|
| WebSocket signed URL | `GET /v1/convai/conversation/get-signed-url?agent_id=...` |
| WebRTC conversation token | `GET /v1/convai/conversation/token?agent_id=...` |
| Conversation fetch (phase 3) | `GET /v1/convai/conversations/{id}` |

Provider failures become `502 ELEVENLABS_UNAVAILABLE`; missing credentials become
`503 VOICE_COACH_NOT_CONFIGURED`. The API key stays in `xi-api-key` server-side.

## 6. Configuration

`config/voice_coach.php` is the single source for prompts, personas, roast levels,
dialects, guardrails, adherence weights and context limits. Environment overrides:

```dotenv
ELEVENLABS_API_KEY=
ELEVENLABS_AGENT_ID=
ELEVENLABS_WEBHOOK_SECRET=
ELEVENLABS_API_BASE=https://api.elevenlabs.io
ELEVENLABS_VOICE_ID=
VOICE_COACH_SIGNED_URL_TTL=900
VOICE_COACH_CALLS_PER_DAY=3
VOICE_COACH_ADHERENCE_DAYS=14
VOICE_COACH_CONTEXT_DAYS=14
VOICE_COACH_CONTEXT_FOOD_DAYS=7
```

Tone/copy changes only need a backend deploy; the mobile app only sends enum-like
values.

## 7. Errors

| Status | Code | When |
|---|---|---|
| 404 | `not_found` | call id does not belong to the user |
| 409 | `COACH_DISABLED` | call attempted while the coach is disabled |
| 409 | `ROAST_CONSENT_REQUIRED` | intensity above 0 without consent (or revoked at call time) |
| 409 | `CALL_NOT_AVAILABLE` | call is already completed/missed/failed |
| 422 | `ROAST_CONSENT_REQUIRED` | preferences update tries to enable roasting without consent |
| 422 | `validation_failed` | invalid persona/dialect/timezone/call days/time |
| 429 | `rate_limited` | daily "call me now" cap reached |
| 502 | `ELEVENLABS_UNAVAILABLE` | provider error or malformed provider response |
| 503 | `VOICE_COACH_NOT_CONFIGURED` | API key or agent id missing |

## 8. Tests

- `backend/tests/Feature/VoiceCoachTest.php` — defaults/validation, consent grant and
  revoke, disabled/consent call guards, live-call reuse, daily rate limit, ownership,
  startable status, session response shape and no API key leak, history without
  transcript/context.
- `backend/tests/Feature/VoiceCoachServicesTest.php` — deterministic 100/100 adherence
  fixture, context payload contents/size, prompt persona/dialect/roast/voice mapping.

### Postman collection

[`postman/voice-coach.postman_collection.json`](postman/voice-coach.postman_collection.json)
covers the preferences, call-now, session and history endpoints plus the main error
paths. Import it into Postman, set the `baseUrl` and `token` collection variables, then
run the folders in order; `callId` is saved automatically by **Call me now**.

## 9. Out of scope (later phases)

- Push notifications and scheduled calls (phase 2).
- Post-call summary/transcript ingestion and memory (phase 3).
- Safety policy review and `safety_flag` automation (phase 4).
- Quotas/billing (phase 5).
