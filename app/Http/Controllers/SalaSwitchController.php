<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SalaSwitchController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'workspace_id' => ['required', 'integer'],
        ]);
        $workspace = $request->user()
            ->workspaces()
            ->whereKey($data['workspace_id'])
            ->firstOrFail();
        $request->session()->put('workspace_id', $workspace->id);

        return redirect()->route('app');
    }
}
