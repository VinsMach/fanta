<?php

namespace App\Sale;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Validator;

class SalaManager
{
    public function invite(Workspace $workspace, string $name, string $email, ?string $password = null, string $role = 'member'): User
    {
        $existing = User::query()->where('email', $email)->first();

        $data = Validator::make(
            [
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role' => $role,
            ],
            [
                'name' => ['required', 'string', 'max:80'],
                'email' => ['required', 'email', 'max:120'],
                'password' => [$existing ? 'nullable' : 'required', 'string', 'min:8'],
                'role' => ['required', 'in:owner,member'],
            ],
            [
                'name.required' => 'Inserisci il nome.',
                'email.required' => 'Inserisci l\'email.',
                'email.email' => 'Inserisci un\'email valida.',
                'password.required' => 'Scegli una password di almeno 8 caratteri.',
                'password.min' => 'La password deve avere almeno 8 caratteri.',
            ],
        )->validate();

        $user = $existing ?? User::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'email_verified_at' => now(),
        ]);

        if (! $workspace->hasMember($user)) {
            $workspace->members()->attach($user->id, ['role' => $data['role']]);
        }

        return $user;
    }
}
