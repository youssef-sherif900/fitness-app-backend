<?php

namespace Tests\Feature;

use App\Models\User;

class CoachInviteTest extends ApiTestCase
{
    private function trainer(): User
    {
        return $this->client(['is_trainer' => true]);
    }

    private function invite(User $trainer, ?array $scopes = null): array
    {
        return $this->as($trainer)
            ->postJson('/api/v1/trainer/invites', $scopes === null ? [] : ['scopes' => $scopes])
            ->assertCreated()
            ->json('data');
    }

    public function test_trainer_creates_an_invite_and_client_accepts_it(): void
    {
        $trainer = $this->trainer();
        $client = $this->client();
        $inv = $this->invite($trainer, ['nutrition', 'workouts', 'body']);

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $inv['code']);
        $this->assertSame("fitness://invite/{$inv['code']}", $inv['link']);
        $this->as($trainer)->getJson('/api/v1/trainer/invites')->assertOk()->assertJsonCount(1, 'data');

        $this->as($client)->getJson('/api/v1/invites/'.strtolower($inv['code']))->assertOk()
            ->assertJsonPath('data.trainer.id', $trainer->id)
            ->assertJsonPath('data.scopes', ['nutrition', 'workouts', 'body']);

        // The client may grant less than asked; scopes not offered are ignored.
        $link = $this->as($client)->postJson("/api/v1/invites/{$inv['code']}/accept", ['scopes' => ['nutrition', 'body', 'photos']])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.scopes', ['nutrition', 'body'])
            ->json('data');
        $this->assertNotNull($link['conversation_id']);
        $this->assertDatabaseHas('conversations', ['link_id' => $link['id']]);
        $this->assertDatabaseHas('access_audit', ['client_id' => $client->id, 'action' => 'link.accepted']);

        // The link shows on both sides; the invite is no longer open.
        $this->as($client)->getJson('/api/v1/me/trainers')->assertOk()->assertJsonPath('data.0.trainer.id', $trainer->id);
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertOk()->assertJsonPath('data.0.id', $client->id);
        $this->as($trainer)->getJson('/api/v1/trainer/invites')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->client())->postJson("/api/v1/invites/{$inv['code']}/accept")->assertStatus(410)
            ->assertJsonPath('error.code', 'INVITE_UNAVAILABLE');
    }

    public function test_only_trainers_can_create_invites(): void
    {
        $this->as($this->client())->postJson('/api/v1/trainer/invites')->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_A_TRAINER');
        $this->as($this->trainer())->postJson('/api/v1/trainer/invites', ['scopes' => ['everything']])->assertUnprocessable();
    }

    public function test_expired_cancelled_and_unknown_invites_cannot_be_used(): void
    {
        $trainer = $this->trainer();
        $client = $this->client();

        $expired = $this->invite($trainer);
        $this->travel(config('fitness.coaching.invite_ttl_days') + 1)->days();
        $this->as($client)->getJson("/api/v1/invites/{$expired['code']}")->assertStatus(410);
        $this->travelBack();

        $cancelled = $this->invite($trainer);
        $this->as($this->trainer())->deleteJson("/api/v1/trainer/invites/{$cancelled['id']}")->assertNotFound(); // not theirs
        $this->as($trainer)->deleteJson("/api/v1/trainer/invites/{$cancelled['id']}")->assertNoContent();
        $this->as($client)->postJson("/api/v1/invites/{$cancelled['code']}/accept")->assertStatus(410);

        $this->as($client)->getJson('/api/v1/invites/NOPE2345')->assertStatus(410);
    }

    public function test_a_trainer_cannot_accept_their_own_invite(): void
    {
        $trainer = $this->trainer();
        $inv = $this->invite($trainer);

        $this->as($trainer)->postJson("/api/v1/invites/{$inv['code']}/accept")->assertUnprocessable()
            ->assertJsonPath('error.code', 'CANNOT_COACH_SELF');
    }

    public function test_a_client_has_one_coach_at_a_time(): void
    {
        $client = $this->client();
        $first = $this->invite($this->trainer());
        $second = $this->invite($this->trainer());

        $link = $this->as($client)->postJson("/api/v1/invites/{$first['code']}/accept")->assertOk()->json('data');
        $this->as($client)->postJson("/api/v1/invites/{$second['code']}/accept")->assertStatus(409)
            ->assertJsonPath('error.code', 'ALREADY_COACHED');

        // After ending the first coaching, the second invite works.
        $this->as($client)->postJson("/api/v1/me/trainers/{$link['id']}/revoke")->assertOk();
        $this->as($client)->postJson("/api/v1/invites/{$second['code']}/accept")->assertOk();
    }

    public function test_client_declines_an_invite(): void
    {
        $trainer = $this->trainer();
        $client = $this->client();
        $inv = $this->invite($trainer);

        $this->as($client)->postJson("/api/v1/invites/{$inv['code']}/decline")->assertNoContent();
        $this->as($client)->postJson("/api/v1/invites/{$inv['code']}/accept")->assertStatus(410);
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_pauses_resumes_changes_scopes_and_revokes(): void
    {
        $trainer = $this->trainer();
        $client = $this->client();
        $inv = $this->invite($trainer);
        $id = $this->as($client)->postJson("/api/v1/invites/{$inv['code']}/accept")->assertOk()->json('data.id');

        $this->as($client)->postJson("/api/v1/me/trainers/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->as($client)->postJson("/api/v1/me/trainers/{$id}/pause")->assertStatus(409);
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertOk()->assertJsonCount(0, 'data');
        $this->as($client)->postJson("/api/v1/me/trainers/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'active');

        $this->as($client)->patchJson("/api/v1/me/trainers/{$id}", ['scopes' => ['nutrition']])->assertOk()
            ->assertJsonPath('data.scopes', ['nutrition']);
        $this->as($client)->patchJson("/api/v1/me/trainers/{$id}", ['scopes' => ['bogus']])->assertUnprocessable();

        // Only the client manages the link.
        $this->as($trainer)->postJson("/api/v1/me/trainers/{$id}/revoke")->assertNotFound();
        $this->as($client)->postJson("/api/v1/me/trainers/{$id}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->as($client)->getJson('/api/v1/me/trainers')->assertOk()->assertJsonCount(0, 'data');
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame(
            ['link.accepted', 'link.paused', 'link.resumed', 'link.scopes_changed', 'link.revoked'],
            \DB::table('access_audit')->where('client_id', $client->id)->orderBy('id')->pluck('action')->all(),
        );
    }
}
