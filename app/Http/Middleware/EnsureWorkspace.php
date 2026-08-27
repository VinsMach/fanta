<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class EnsureWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        $workspaces = $user->workspaces()->get();
        $selectedId = $request->session()->get('workspace_id');
        $current = $workspaces->firstWhere('id', $selectedId) ?? $workspaces->first();

        if ($current === null) {
            if ($user->is_host) {
                return redirect('/admin');
            }
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => 'no_workspace',
                        'message' => 'Nessuna lega assegnata.',
                    ],
                ], 403);
            }

            return response()->view('sale.waiting');
        }

        if ($selectedId !== $current->id) {
            $request->session()->put('workspace_id', $current->id);
        }

        $request->attributes->set('workspace', $current);
        app()->instance('current.workspace', $current);
        View::share('currentWorkspace', $current);
        View::share('userWorkspaces', $workspaces);

        return $next($request);
    }
}
