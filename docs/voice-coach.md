# AI Voice Coach — Phase 1 (VOICE-COACH-1)

Phase 1 lets a client configure an AI coach, press **Call me now**, and start a
personalized ElevenLabs session built from their real profile, nutrition, training and
body data. Phase 2 adds device registration, scheduled calls matched against the user's
local `call_days`/`call_time`/`timezone`, and a push that opens the incoming-call screen.
Phase 3 adds the ElevenLabs post-call webhook, live server tools, idempotent
summary/transcript/memory ingestion and the call detail/bind endpoints. Safety policy
review automation, quotas and native VoIP ringing (2b) are later phases.

> Source of truth: `backend/routes/api.php`, `backend/routes/console.php`,
> `backend/config/voice_coach.php`, `backend/app/Services/Coach/`,
> `backend/app/Jobs/ScheduleVoiceCalls.php`, `backend/app/Jobs/CreateScheduledVoiceCall.php`,
> `backend/app/Jobs/MarkMissedCalls.php`,
> `backend/app/Http/Controllers/Api/CoachPreferenceController.php`,
> `backend/app/Http/Controllers/Api/DeviceController.php`,
> `backend/app/Http/Controllers/Api/ElevenLabsWebhookController.php`,
> `backend/app/Http/Controllers/Api/ElevenLabsToolController.php`,
> `backend/app/Services/Coach/ElevenLabsWebhookVerifier.php`,
> `backend/app/Services/Coach/PostCallProcessor.php`,
> `backend/app/Services/Coach/VoiceCoachToolService.php`,
> `backend/app/Http/Controllers/Api/VoiceCallController.php` and the
> `2026_12_03_000001_voice_coach.php` / `2026_12_05_000001_voice_coach_phase_2.php`
> migrations.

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
| `slot_key` | nullable unique idempotency key for scheduled calls: `{user_id}:{local_date}:{HH:MM}` |
| `summary`, `transcript`, `extracted`, `safety_flag` | phase 2/3 fields, already persisted |

Indexes: `(user_id, scheduled_for)`, `(user_id, status)` and a unique `slot_key`.

### `devices` (one row per install/push token)

| Column | Type | Notes |
|---|---|---|
| `user_id` | uuid FK | cascade delete |
| `push_token` | string, nullable | FCM/APNs/Expo token |
| `token_type` | string, default `fcm` | `fcm`, `apns` or `expo` |
| `voip_token` | text, nullable | reserved for phase 2b (native VoIP ringing) |
| `platform` | string | `ios`, `android`, ... |
| `reminders` | jsonb, nullable | app-owned preferences; phase 2 reads `quiet_hours` |

Unique `(user_id, push_token)`: the app can register/refresh the same token repeatedly
without creating duplicates. Quiet hours use the shape
`{"quiet_hours": {"start": "22:00", "end": "07:00"}}` in the user's timezone and may
cross midnight. Any other `reminders` keys are preserved.

## 2. Endpoints

The app-facing routes are inside the authenticated `auth:sanctum` + `ability:access` +
`throttle:api` group. The ElevenLabs post-call webhook and live server tools are public
routes outside auth, authenticated by HMAC and a shared secret respectively (see the
phase 3 section below).

| Method | Path | Body / query | Result |
|---|---|---|---|
| GET | `/coach/preferences` | — | current settings or defaults |
| PUT | `/coach/preferences` | any subset below | updated settings |
| POST | `/devices` | `push_token`, `platform`, `token_type?`, `voip_token?`, `reminders?` | upsert by `(user, push_token)`; `201` new, `200` refresh |
| DELETE | `/devices/{id}` | — | unregister; `404` if the device is not the caller's |
| GET | `/voice-calls` | `per_page?` (1–100) | cursor-paginated history; **no transcript/context** |
| GET | `/voice-calls/{id}` | — | owner-only detail: list fields plus `summary`, `transcript`, `extracted` (`promises`, `excuses`, `mood`, `next_goal`) and `safety_flag` |
| POST | `/voice-calls/{id}/conversation` | `conversation_id` | links the live conversation; `scheduled`/`ringing` becomes `in_progress` |
| POST | `/webhooks/elevenlabs/post-call` | ElevenLabs post-call payload | public + HMAC; idempotent ingestion keyed by `conversation_id` |
| POST | `/webhooks/elevenlabs/tools/{tool}` | tool parameters + `conversation_id` | public + shared secret; `get_today_meals`, `get_last_workout`, `save_promise` |
| POST | `/voice-calls/now` | — | `201` new scheduled call, or `200` the existing live call |
| POST | `/voice-calls/spike-session` | — | **Phase 0 spike only**: `{signed_url, expires_at}`; no call row; replaced by `{id}/session` |
| POST | `/voice-calls/{id}/session` | — | `200` ElevenLabs credentials + prompt overrides |
| POST | `/voice-calls/{id}/decline` | — | owner only; `scheduled`/`ringing` become `declined` |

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

### `POST /devices` and `DELETE /devices/{id}`

The app registers after sign-in, refreshes on `addPushTokenListener`, and unregisters on
sign-out. Registration is an upsert keyed by `(user_id, push_token)`:

```json
{
  "push_token": "fcm-or-expo-token",
  "platform": "ios",
  "token_type": "fcm",
  "voip_token": null,
  "reminders": { "quiet_hours": { "start": "22:00", "end": "07:00" } }
}
```

- `token_type` defaults to `fcm`. `fcm` and `apns` tokens are delivered through FCM
  HTTP v1 in this phase (the app registers the FCM registration token on iOS); `expo`
  uses Expo's push service. Direct APNs delivery and VoIP are phase 2b.
- Omitting `reminders` (or `voip_token`) on a refresh preserves the stored value.
- The response includes the device `id`, which `DELETE /devices/{id}` uses. A device
  owned by another user is a `404`.
- Tokens that FCM reports as `UNREGISTERED`/`NOT_FOUND` are deleted server-side, so the
  app does not need to clean them up.

### `POST /voice-calls/{id}/decline`

Owner-only. `scheduled` and `ringing` calls become `declined` with `ended_at=now`;
other statuses return `409 CALL_NOT_AVAILABLE`. The scheduler's missed-call sweep is
independent, so a call the user never answers becomes `missed`.

### Phase 3: post-call processing, live tools and detail

#### `POST /voice-calls/{id}/conversation`

Owner-only and active-call only (`scheduled`, `ringing`, `in_progress`). Called by the
app as soon as the React Native SDK connects so server tools can resolve the owning
user before the post-call webhook arrives.

- Idempotent when the same `conversation_id` is sent again.
- `409 CALL_NOT_ACTIVE` for completed/missed/declined/failed calls.
- `409 CONVERSATION_ALREADY_BOUND` when the call already has a different conversation id
  or the conversation id is linked to another call.
- Moves `scheduled`/`ringing` to `in_progress` and sets `started_at` when missing.

#### `GET /voice-calls/{id}`

Owner-only detail used by the summary screen. Returns the list fields plus `summary`,
`transcript` (normalized speaker turns) and `extracted` with stable empty defaults
(`promises: []`, `excuses: []`, `mood: null`, `next_goal: null`). Other users' calls
return `404`.

#### `POST /webhooks/elevenlabs/post-call`

Public route verified before parsing the body:

- `ElevenLabs-Signature: t=<unix>,v1=<hex>` where the HMAC-SHA256 is computed over
  `<timestamp>.<raw body>` with `ELEVENLABS_WEBHOOK_SECRET`.
- A raw 64-character hex HMAC of the body is also accepted for simple relays/tests.
- Timestamps older/newer than `ELEVENLABS_WEBHOOK_TOLERANCE` seconds (default 300) are
  rejected. Missing/invalid signature returns `401 INVALID_SIGNATURE`; an unset secret
  returns `503 WEBHOOK_NOT_CONFIGURED`.

`PostCallProcessor` normalizes both the documented `data` envelope and flatter legacy
payloads:

1. Requires `conversation_id` (`422 INVALID_WEBHOOK` otherwise).
2. Finds the call by `el_conversation_id`; if unbound, it may use a trusted `call_id`
   from the payload's dynamic variables/metadata only when the call has no conversation
   yet. Unknown conversations return `404 CONVERSATION_NOT_FOUND`.
3. Runs in a transaction with `lockForUpdate`, so at-least-once webhook deliveries update
   the same row idempotently.
4. Marks the call `completed`, stores `started_at`, `ended_at`, `duration_s`, `summary`,
   normalized `transcript` (max 2000 turns, 4000 chars per turn), extracted memory
   (`promises`, `excuses`, `mood`, `next_goal`) and sticky `safety_flag` (once true it
   stays true across re-deliveries).
5. Merges promises saved live through `save_promise` with the post-call extraction so a
   model omission never erases a promise.
6. Returns `id`, `status`, `conversation_id` and `ended_at`.

#### `POST /webhooks/elevenlabs/tools/{tool}`

Public route authenticated with the tools shared secret. Accepted carriers:
`X-Coach-Tool-Secret` (preferred), `X-ElevenLabs-Tool-Secret`, `X-Webhook-Secret`,
`Authorization: Bearer <secret>`, or `secret` in query/body for manual testing.
`ELEVENLABS_TOOLS_SECRET` falls back to `ELEVENLABS_WEBHOOK_SECRET`; invalid or missing
secrets return `401 INVALID_TOOL_SECRET` / `503 TOOLS_NOT_CONFIGURED`.

Every tool requires `conversation_id` (payload or query parameter) and resolves the call
and owning user from it; the request never supplies a user id.

| Tool | Parameters | Returns |
|---|---|---|
| `get_today_meals` | — | today's food logs for the user's local date (`items`), macro `totals`, and the active `target` |
| `get_last_workout` | — | last completed workout with date, duration and up to 15 exercises/12 sets each, or `workout: null` |
| `save_promise` | `promise` (or `text`/`description`/`value`/`title`) | adds a non-empty promise (max 300 chars) to `extracted.promises`; only on `scheduled`/`ringing`/`in_progress` calls |

Unknown tools return `404 UNKNOWN_TOOL`; missing `conversation_id` returns
`422 INVALID_TOOL_REQUEST`.

`CoachContextBuilder` includes the last completed call's `mood` and `next_goal` along
with `summary`, `promises` and `excuses`, so the next call can follow up on them.

### Scheduled calls and push delivery

`routes/console.php` runs `voice-calls:schedule` every five minutes
(`withoutOverlapping()`). It queues `ScheduleVoiceCalls`, which scans enabled
`coach_preferences` and checks each one with `CallSlotCalculator`:

1. Convert `now()` to the preference timezone.
2. Skip unless the local ISO weekday is in `call_days`.
3. Build the slot at `call_time` on the local date and convert it to UTC.
4. Apply a deterministic jitter derived from the slot key (default ±120 s) so users do
   not all ring at once.
5. Accept the slot only inside `schedule.window_minutes` (default 10) after its
   jittered time.

Each due slot queues `CreateScheduledVoiceCall` with the stable key
`{user_id}:{local_date}:{HH:MM}`. `voice_calls.slot_key` is unique, so a scheduler
rerun or an overlapping worker returns the existing call instead of creating a second
one. The job builds the same compact context as phase 1 and sends the push.

`MarkMissedCalls` runs every five minutes and moves calls that have been `ringing`
longer than `schedule.missed_after_minutes` (default 15) to `missed`, setting
`ended_at`. It also closes `scheduled` calls whose slot is older than the same timeout
(push not answered / not delivered).

Push payloads are intentionally minimal and contain **no health data**:

```json
{
  "type": "coach_call",
  "call_id": "uuid",
  "caller_name": "Roast Coach",
  "expires_at": "2026-12-06T05:45:00+00:00"
}
```

`PushSender` sends `fcm`/`apns` tokens through FCM HTTP v1 and `expo` tokens through
Expo's push service. FCM auth uses the existing `firebase/php-jwt` package with a
service-account JSON (`FCM_CREDENTIALS` as a path or raw JSON) to mint an OAuth token;
`kreait/laravel-firebase` is not required. Before sending, `Device::isQuietAt()` checks
`reminders.quiet_hours` in the user's timezone and skips the device inside the window
(windows may cross midnight). Quiet hours suppress the notification only; the call row
still exists and becomes `missed` if unanswered.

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
ELEVENLABS_TOOLS_SECRET=
ELEVENLABS_WEBHOOK_TOLERANCE=300
ELEVENLABS_API_BASE=https://api.elevenlabs.io
ELEVENLABS_VOICE_ID=
VOICE_COACH_SIGNED_URL_TTL=900
VOICE_COACH_CALLS_PER_DAY=3
VOICE_COACH_ADHERENCE_DAYS=14
VOICE_COACH_CONTEXT_DAYS=14
VOICE_COACH_CONTEXT_FOOD_DAYS=7
# Scheduled calls + push (phase 2)
VOICE_COACH_SCHEDULE_WINDOW_MINUTES=10
VOICE_COACH_SCHEDULE_JITTER_SECONDS=120
VOICE_COACH_MISSED_AFTER_MINUTES=15
VOICE_COACH_CALLER_NAME="Roast Coach"
FCM_PROJECT_ID=
FCM_CREDENTIALS=
FCM_ACCESS_TOKEN=
EXPO_PUSH_ENDPOINT=https://exp.host/--/api/v2/push/send
```

Tone/copy changes only need a backend deploy; the mobile app only sends enum-like
values.

## 7. Errors

| Status | Code | When |
|---|---|---|
| 401 | `INVALID_SIGNATURE` | missing, invalid or stale ElevenLabs webhook signature |
| 401 | `INVALID_TOOL_SECRET` | missing or invalid server-tool secret |
| 404 | `not_found` | call id does not belong to the user |
| 404 | `CONVERSATION_NOT_FOUND` | webhook/tool conversation id has no linked call |
| 404 | `UNKNOWN_TOOL` | unsupported live server tool |
| 409 | `CALL_NOT_ACTIVE` | bind/promise on a call that is no longer active |
| 409 | `CONVERSATION_ALREADY_BOUND` | call/conversation already linked to a different id |
| 409 | `COACH_DISABLED` | call attempted while the coach is disabled |
| 409 | `ROAST_CONSENT_REQUIRED` | intensity above 0 without consent (or revoked at call time) |
| 409 | `CALL_NOT_AVAILABLE` | call is already completed/missed/failed |
| 422 | `ROAST_CONSENT_REQUIRED` | preferences update tries to enable roasting without consent |
| 422 | `validation_failed` | invalid persona/dialect/timezone/call days/time |
| 422 | `INVALID_WEBHOOK` | webhook body is not JSON or lacks `conversation_id` |
| 422 | `INVALID_TOOL_REQUEST` | tool call lacks `conversation_id` |
| 422 | `INVALID_TOOL_ARGUMENTS` | `save_promise` called without a promise |
| 429 | `rate_limited` | daily "call me now" cap reached |
| 502 | `ELEVENLABS_UNAVAILABLE` | provider error or malformed provider response |
| 503 | `VOICE_COACH_NOT_CONFIGURED` | API key or agent id missing |
| 503 | `WEBHOOK_NOT_CONFIGURED` | `ELEVENLABS_WEBHOOK_SECRET` is not set |
| 503 | `TOOLS_NOT_CONFIGURED` | tools secret is not set |

## 8. Tests

- `backend/tests/Feature/VoiceCoachTest.php` — defaults/validation, consent grant and
  revoke, disabled/consent call guards, live-call reuse, daily rate limit, ownership,
  startable status, session response shape and no API key leak, history without
  transcript/context.
- `backend/tests/Feature/VoiceCoachServicesTest.php` — deterministic 100/100 adherence
  fixture, context payload contents/size, prompt persona/dialect/roast/voice mapping.
- `backend/tests/Feature/VoiceCoachPhase2Test.php` — device upsert/ownership, slot
  matching across timezones and DST, scheduler due-slot filtering, idempotent reruns,
  minimal push payload, invalid-token cleanup, quiet hours, missed transition and
  decline authorization.
- `backend/tests/Feature/VoiceCoachPhase3Test.php` — webhook signature rejection/stale
  timestamps, idempotent ingestion, safety flag and dynamic `call_id` binding, next-call
  context promises/excuses/mood/next_goal, tool auth/scoping/`save_promise`, detail
  owner-only and conversation bind guards (6 tests, 105 assertions).

### Postman collection

[`postman/voice-coach.postman_collection.json`](postman/voice-coach.postman_collection.json)
covers the preferences, call-now, session and history endpoints plus the main error
paths. Import it into Postman, set the `baseUrl` and `token` collection variables, then
run the folders in order; `callId` is saved automatically by **Call me now**.

## 9. Out of scope (later phases)

- Native VoIP ringing (`voip_token` is stored but unused until phase 2b).
- Safety policy review automation (phase 4); the webhook `safety_flag` is persisted and
  surfaced in the app, but policy decisions are manual for now.
- Quotas/billing (phase 5).
