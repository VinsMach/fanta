<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    public function test_guests_can_view_the_home_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Astario')
            ->assertSee('Accedi')
            ->assertSee('Tutto quello che ti serve')
            ->assertSee('Asta live')
            ->assertSee('La tua lega resta la tua lega.');
        $this->get('/app')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Astario');
        $this->get('/sale')->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_api_requires_authentication(): void
    {
        $this->getJson('/api/default-profile')->assertUnauthorized();
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_users_can_log_in_and_out(): void
    {
        $user = User::factory()->create([
            'name' => 'Vincenzo',
            'email' => 'vincenzo@example.test',
            'password' => 'secret-pass',
        ]);
        $workspace = Workspace::factory()->create(['name' => 'Lega test']);
        $workspace->members()->attach($user->id, ['role' => 'owner']);

        $this->from('/login')->post('/login', [
            'email' => 'vincenzo@example.test',
            'password' => 'secret-pass',
        ])->assertRedirect('/app');

        $this->assertAuthenticatedAs($user);
        $this->get('/app')->assertOk()->assertSee('Lega test');
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'vincenzo@example.test')
            ->assertJsonPath('workspace.name', 'Lega test');

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_users_without_a_sala_see_a_waiting_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get('/app')->assertOk()->assertSee('Non sei ancora in una lega');
        $this->getJson('/api/me')->assertForbidden()->assertJsonPath('error.code', 'no_workspace');
    }

    public function test_host_without_a_sala_is_sent_to_the_admin_panel(): void
    {
        $this->signInHost();
        $this->get('/app')->assertRedirect('/admin');
        $this->get('/admin/leghe')->assertOk();
    }

    public function test_members_cannot_open_the_admin_panel(): void
    {
        $this->signIn();
        $this->get('/admin')->assertForbidden();
        $this->get('/admin/leghe')->assertForbidden();
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        User::factory()->create([
            'email' => 'vincenzo@example.test',
            'password' => 'secret-pass',
        ]);

        $this->from('/login')->post('/login', [
            'email' => 'vincenzo@example.test',
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->assertGuest();
    }
}
