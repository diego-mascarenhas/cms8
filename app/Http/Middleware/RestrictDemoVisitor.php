<?php

namespace App\Http\Middleware;

use App\Support\DemoVisitor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictDemoVisitor
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! DemoVisitor::active($request) || $this->allows($request))
        {
            return $next($request);
        }

        if ($this->wantsLockJson($request))
        {
            return response()->json([
                'message' => DemoVisitor::LOCK_MESSAGE,
                'demo_locked' => true,
            ], 403);
        }

        return redirect()
            ->back(fallback: route('dashboard'))
            ->with('demo_locked', DemoVisitor::LOCK_MESSAGE);
    }

    private function allows(Request $request): bool
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true))
        {
            return true;
        }

        if ($request->is('logout') || $request->is('api/auth/logout') || $request->routeIs('logout'))
        {
            return true;
        }

        if ($request->has('draw'))
        {
            return true;
        }

        if ($this->isLivewireUpdate($request))
        {
            return $this->allowsLivewireRead($request);
        }

        $routeName = (string) $request->route()?->getName();
        if ($routeName !== '' && preg_match('/(index|list|datatable|search|filter|show)$/i', $routeName) === 1)
        {
            return true;
        }

        return false;
    }

    private function allowsLivewireRead(Request $request): bool
    {
        $components = $request->input('components', []);
        if (! is_array($components))
        {
            return false;
        }

        foreach ($components as $component)
        {
            if (! is_array($component))
            {
                return false;
            }

            foreach ($component['calls'] ?? [] as $call)
            {
                $method = (string) ($call['method'] ?? '');
                if (! $this->isReadOnlyLivewireMethod($method))
                {
                    return false;
                }
            }
        }

        return true;
    }

    private function wantsLockJson(Request $request): bool
    {
        return $request->expectsJson()
            || $request->ajax()
            || $request->wantsJson()
            || $request->headers->has('X-Livewire');
    }

    private function isLivewireUpdate(Request $request): bool
    {
        return $request->is('livewire-*/update')
            || $request->routeIs('default-livewire.update')
            || $request->headers->has('X-Livewire');
    }

    private function isReadOnlyLivewireMethod(string $method): bool
    {
        if ($method === '' || str_starts_with($method, '$'))
        {
            return true;
        }

        return (bool) preg_match('/^(refresh|load|fetch|check|search|filter|sort|get|list|render|paginate|gotoPage|previousPage|nextPage|setPage)/i', $method);
    }
}
