<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateTeamAiWalletRequest;
use App\Models\Team;
use App\Services\Billing\AiWallet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TeamAiWalletController extends Controller
{
    public function edit(Request $request, Team $team, AiWallet $wallet): View
    {
        abort_unless($request->user()->canSeeCrossTeamUsageBilling(), 403);

        return view('account.ai-wallet', [
            'team' => $team,
            'summary' => $wallet->summary($team->id),
            'reference' => (string) Str::uuid(),
        ]);
    }

    public function update(UpdateTeamAiWalletRequest $request, Team $team, AiWallet $wallet): RedirectResponse
    {
        $data = $request->validated();
        $wallet->configure(
            $team->id,
            $data['mode'],
            (int) ($data['bonus'] ?? 0),
            $request->user()->id,
            $data['reference'],
            (int) $data['monthly_free'],
        );

        return to_route('account.ai-wallet.edit', $team)->with('success', 'Configuración de créditos IA guardada.');
    }
}
