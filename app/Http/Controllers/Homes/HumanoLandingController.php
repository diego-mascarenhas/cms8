<?php

namespace App\Http\Controllers\Homes;

use App\Http\Controllers\Controller;
use App\Services\HumanoPricingPlanResolver;
use App\Support\HumanoGuidePresentations;
use App\Support\PublicHome;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class HumanoLandingController extends Controller
{
    public function index(): View|RedirectResponse
    {
        return $this->landing('humano', '/inicio', 'homes.humano.landing');
    }

    public function growhit(): View|RedirectResponse
    {
        return $this->landing('growhit', '/growhit', 'homes.growhit.landing');
    }

    public function slash(): View|RedirectResponse
    {
        return $this->landing('slash', '/slash', 'homes.slash.landing');
    }

    public function chatWhatsappEmbed(): View
    {
        return view('homes.humano.presentations.embed.chat-whatsapp');
    }

    private function landing(string $routeName, string $path, string $view): View|RedirectResponse
    {
        if (auth()->check())
        {
            return redirect()->route('dashboard');
        }

        if (! PublicHome::matches($routeName, $path))
        {
            abort(404);
        }

        return view($view, [
            'pageConfigs' => ['myLayout' => 'front'],
            'guidePresentations' => HumanoGuidePresentations::all(),
            'landingPlans' => app(HumanoPricingPlanResolver::class)->plansForPublicDisplay(),
        ]);
    }
}
