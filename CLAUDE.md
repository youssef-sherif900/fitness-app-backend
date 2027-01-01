# CLAUDE.md - Fitness Backend

> **Standing rule:** record every change made to this project in the Change log
> below before finishing a task (date, area, files, verification). Never record
> secret values (API keys, DB passwords, tokens); only env variable names and safe
> metadata such as a key suffix.

## Project overview

- Laravel API + Postgres + Redis + SeaweedFS, Docker Compose project `fitness`.
- This folder (`fitness-backend-1`) is the repository source used for the Docker
  image. Keep its working tree aligned with the voice-coach code that is actually
  serving.
- Local serving currently uses a temporary Compose override to bind-mount the
  phase-1 voice worktree (same containers and volumes, `WS_PORT=8082`):
  - worktree: `C:\Users\CompuFast\AppData\Local\Temp\opencode\fitness-backend-voice`
  - override: `C:\Users\CompuFast\AppData\Local\Temp\opencode\voice-backend.override.yml`
  - recreate: `$env:WS_PORT='8082'; docker compose -p fitness -f docker-compose.yml -f C:\Users\CompuFast\AppData\Local\Temp\opencode\voice-backend.override.yml up -d --no-deps --force-recreate app queue scheduler`
- `docker-compose.yml` builds `fitness-app:dev` from `.`; `.env` and
  `docker-compose.override.yml` are local/ignored.
- Health check: `GET http://127.0.0.1:8080/api/v1/health` -> 200.

## ElevenLabs voice coach

- Account: `youssefsherif468j@gmail.com` (Free plan, 10,000 credits/month).
- `.env` (ignored) holds `ELEVENLABS_API_KEY` (new key named
  `fitness-coach-backend`, suffix `820c`), `ELEVENLABS_AGENT_ID`, and the other
  `VOICE_COACH_*` settings. The same values are in the active temp worktree `.env`.
- Agent: `agent_2701masdsarfed68rreb4aw7wbxz`, name `Fitness Coach - Voice`,
  language `ar`, voice `L10lEremDiJfPicq5CPh` (Yasmine, Egyptian Arabic female),
  authentication enabled.
- Agent default first message:
  `أهلاً يا {{user_name}}، أنا الكوتش بتاعك. أخبار آخر كام يوم إيه؟`
  with dynamic variable placeholder `user_name` (among others).
- ElevenLabs Free rejects the `first_message` override at connect time:
  `Override for field 'first_message' is not allowed by config.` Keep
  `VOICE_COACH_FIRST_MESSAGE_OVERRIDE` unset/false; `PromptComposer` then sends
  only `agent.prompt.prompt`, `agent.language`, and optional `tts.voiceId`. The
  greeting is still personalised through `dynamic_variables.user_name`.
- On-demand call limit: `voice-calls` limiter, 3 per user per day (`AppServiceProvider`).
  Redis DB1 keys look like `fitness-api-database-fitness-api-cache-<hash>` (+ `:timer`);
  delete with `docker exec fitness-redis-1 redis-cli -n 1 DEL <key>` only when a
  retry is blocked by the limiter.
- Live call reuse: `POST /api/v1/voice-calls/now` reuses a `scheduled`, `ringing`,
  or `in_progress` call. The backend does not yet receive webhook status updates,
  so test calls can remain `ringing` after hangup.
- Auth API login requires `device_id`; the phone keeps its own session. Avoid CLI
  `/auth/login` calls for the same account while testing the phone, as they can
  invalidate the phone session.

## Tests

Run only the voice tests (the full suite currently fails while loading
`tests/Feature/TrainingTest.php:11` with `Call to undefined function it()`):

```powershell
docker compose -p fitness -f docker-compose.yml -f C:\Users\CompuFast\AppData\Local\Temp\opencode\voice-backend.override.yml --profile test run --rm --no-deps tests php artisan test tests/Feature/VoiceCoachTest.php tests/Feature/VoiceCoachServicesTest.php
```

## Current state (2026-12-31)

- Repository working tree is on `feat/voice-coach-phase-3` (branched from `main`
  at `138ad0a`) for VOICE-COACH-3 post-call processing and server tools.
- `main` includes the `first_message` fix (`63f485e`), Postman collection docs,
  phase 0/1/2 voice work, and this `CLAUDE.md`; `origin/main` before PR #15 was
  `e8a10f4`.
- Local `sync/voice-coach-phase-1` and the temp voice worktree
  `feat/voice-coach-phase-1` remain available; the temp worktree is still what
  the temporary Compose override bind-mounts for active serving (phase 1 code
  until the phase 3 branch is merged/deployed).

## Change log

### 2026-12-31 - VOICE-COACH-3 post-call processing and server tools

- Branch `feat/voice-coach-phase-3` created from `main` (`138ad0a`).
- Added public ElevenLabs endpoints in `backend/routes/api.php`:
  `POST /api/v1/webhooks/elevenlabs/post-call` and
  `POST /api/v1/webhooks/elevenlabs/tools/{tool}` (outside `auth:sanctum`;
  webhook uses HMAC signature + timestamp tolerance, tools use shared secret).
- Added authenticated `GET /api/v1/voice-calls/{id}` (owner-only detail with
  `summary`, `transcript`, `extracted`, `safety_flag`) and
  `POST /api/v1/voice-calls/{id}/conversation` (bind live conversation id,
  `scheduled`/`ringing` -> `in_progress`).
- Files: `backend/app/Http/Controllers/Api/ElevenLabsWebhookController.php`,
  `backend/app/Http/Controllers/Api/ElevenLabsToolController.php`,
  `backend/app/Http/Controllers/Api/VoiceCallController.php`,
  `backend/app/Services/Coach/ElevenLabsWebhookVerifier.php`,
  `backend/app/Services/Coach/PostCallProcessor.php`,
  `backend/app/Services/Coach/VoiceCoachToolService.php`,
  `backend/app/Services/Coach/CoachContextBuilder.php`,
  `backend/app/Providers/AppServiceProvider.php`, `backend/config/voice_coach.php`,
  `.env.example`, `backend/routes/api.php`,
  `backend/tests/Feature/VoiceCoachPhase3Test.php`,
  `docs/voice-coach.md`, `docs/api-endpoints.md`, `docs/CHANGELOG.md`.
- New env variable names only (no values recorded here):
  `ELEVENLABS_WEBHOOK_SECRET`, `ELEVENLABS_TOOLS_SECRET` (falls back to webhook
  secret), `ELEVENLABS_WEBHOOK_TOLERANCE` (default 300s).
- Behaviour: idempotent transaction/lock post-call ingestion keyed by
  `conversation_id` (stores transcript/summary/memory, sticky `safety_flag`,
  merges live `save_promise`), tools resolve the user only through the bound
  conversation, and `CoachContextBuilder` carries the last call's `mood` and
  `next_goal` into the next call.
- Verification: `VoiceCoachPhase3Test` passed (6 tests, 105 assertions); combined
  voice test run (`VoiceCoachTest`, `VoiceCoachServicesTest`,
  `VoiceCoachPhase2Test`, `VoiceCoachPhase3Test`) passed (25 tests, 258
  assertions) using the base-repo test override
  `C:\Users\CompuFast\AppData\Local\Temp\opencode\voice-tests-base.override.yml`.
- Next: add `ELEVENLABS_WEBHOOK_SECRET` / `ELEVENLABS_TOOLS_SECRET` to ignored
  `.env` and the ElevenLabs dashboard, then exercise the live webhook/tools after
  deploying this branch; update the active temp worktree when phase 3 should be
  served locally.

### 2026-12-28 - pushed CLAUDE.md and merged PR #15

- Committed `CLAUDE.md` and pushed it to `feat/voice-coach-phase-1`.
- Merged PR #15 (`docs(postman): add voice coach collection`, including fix
  `63f485e`) into `main`, then checked out `main` in this repository.
- Issue check: backend issue #9 (voice coach phase 2) was still open even though
  PR #17 had already implemented and merged it; closed #9 with a reference to PR
  #17. Voice-coach phase 1 issue #8 was already closed, and no open issue matched
  the `first_message` bug fix itself (tracked in phase 1, already closed).

### 2026-12-27 - new ElevenLabs credentials and call fix

- Updated `.env` (ignored) in this repo and
  `C:\Users\CompuFast\AppData\Local\Temp\opencode\fitness-backend-voice\.env`
  with the new `ELEVENLABS_API_KEY` and `ELEVENLABS_AGENT_ID`
  (`agent_2701masdsarfed68rreb4aw7wbxz`). No secrets were written to tracked files.
- Created/updated the ElevenLabs agent via API: prompt/language/voice, auth, and
  `first_message` changed to use `{{user_name}}` with dynamic placeholders so the
  Free plan no longer needs a `first_message` override.
- Commit `63f485e` on `feat/voice-coach-phase-1` (pushed; updates PR #15):
  - `backend/app/Services/Coach/PromptComposer.php`: only include
    `overrides.agent.firstMessage` when `voice_coach.overrides.first_message` is
    enabled.
  - `backend/config/voice_coach.php`: added `overrides.first_message` from
    `VOICE_COACH_FIRST_MESSAGE_OVERRIDE` (default `false`).
  - `.env.example`: documented `VOICE_COACH_FIRST_MESSAGE_OVERRIDE`.
  - `backend/tests/Feature/VoiceCoachTest.php` and
    `backend/tests/Feature/VoiceCoachServicesTest.php`: assert no first-message
    override by default and cover the opt-in path.
- Verification: voice tests passed (10 tests, 102 assertions); backend health OK.
  On the Oppo phone, call `01a2b2e2-5c80-7bca-a619-a3c2ff517324` connected to the
  new agent; ElevenLabs conversation `conv_2501mawqp6ewe3k88btejayvq4ke` completed
  `done` after 57s with a personalised Egyptian Arabic greeting and 5 transcript
  entries. Earlier failed call `01a2b1ff-b339-7ce9-8200-69f4e7960807` was marked
  `failed` while debugging; Redis limiter keys were cleared for retries.
- Fixed stale worktree `.git` gitdir paths (`fitness docs` -> `fitness-docs`) for
  the temp worktrees `fitness-backend-voice`, `fitness-backend-phase0`, and
  `fitness-backend-phase2`.
- Repo sync: checked out local branch `sync/voice-coach-phase-1` at `63f485e` so
  the repo tree matches the fix in the serving worktree.

### 2026-12-27 - added CLAUDE.md change tracking

- Created this `CLAUDE.md` so every backend change is recorded here.
