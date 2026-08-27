<?php

namespace App\Console\Commands;

use App\Models\Workspace;

trait ResolvesWorkspaceOption
{
    private function workspace(): Workspace
    {
        $value = $this->option('workspace');
        if (is_string($value) && $value !== '') {
            $workspace = Workspace::query()
                ->when(
                    ctype_digit($value),
                    fn ($query) => $query->where('id', $value),
                    fn ($query) => $query->where('slug', $value),
                )
                ->first();
            if ($workspace === null) {
                $this->fail('Lega non trovata: '.$value);
            }

            return $workspace;
        }

        $count = Workspace::query()->count();
        if ($count === 1) {
            return Workspace::query()->firstOrFail();
        }
        if ($count === 0) {
            $this->fail('Nessuna lega. Crea una lega da /admin oppure esegui php artisan db:seed.');
        }

        $this->error('Più leghe presenti: passa --workspace=slug (oppure l\'id).');
        Workspace::query()->orderBy('id')->each(function (Workspace $workspace) {
            $this->line("  {$workspace->id}  {$workspace->slug}  {$workspace->name}");
        });
        $this->fail('Specifica la lega.');
    }
}
