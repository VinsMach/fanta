<?php

namespace Tests;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function signIn(?User $user = null, ?Workspace $workspace = null): User
    {
        $user ??= User::factory()->create();
        $workspace ??= Workspace::factory()->create();
        if (! $workspace->hasMember($user)) {
            $workspace->members()->attach($user->id, ['role' => 'owner']);
        }
        $this->actingAs($user);
        $this->flushSession();
        $this->withSession(['workspace_id' => $workspace->id]);

        return $user;
    }

    protected function signInHost(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $user->forceFill(['is_host' => true])->save();
        $this->actingAs($user);

        return $user;
    }

    protected function becomeGuest(): void
    {
        Auth::logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
