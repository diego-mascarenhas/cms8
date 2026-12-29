<?php

namespace App\Http\Controllers;

use App\Services\SentryIssues;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use UnexpectedValueException;

class SentryIssueController extends Controller
{
    public function index(Request $request): Response
    {
        $sentry = SentryIssues::forTeam($request->user()->currentTeam);
        $data = ['issues' => [], 'cursors' => [], 'error' => null];
        if (! $sentry)
        {
            $data['error'] = 'Falta configurar la organización y el token en los ajustes del equipo.';
        } else
        {
            try
            {
                $cursor = $request->query('cursor');
                $data = $sentry->openIssues(is_string($cursor) ? $cursor : null) + $data;
            } catch (ConnectionException|UnexpectedValueException)
            {
                $data['error'] = 'No se pudo consultar Sentry. Revisá la conexión y el permiso event:read.';
            }
        }

        return response()->view('dev.issues', $data)->header('Cache-Control', 'private, no-store');
    }

    public function resolve(Request $request, string $issue): RedirectResponse
    {
        $sentry = SentryIssues::forTeam($request->user()->currentTeam);
        if (! $sentry)
        {
            return redirect()->route('dev.issues.index');
        }

        try
        {
            $sentry->resolve($issue);
        } catch (ConnectionException|UnexpectedValueException $exception)
        {
            return back()->with('issueError', $exception->getCode() === 403
                ? 'No se pudo resolver la incidencia. Revisa el permiso event:write del token.'
                : 'No se pudo confirmar la resolución de la incidencia. Actualiza la lista e inténtalo de nuevo.');
        }

        return back()->with('issueSuccess', 'Incidencia marcada como resuelta.');
    }

    public function show(Request $request, string $issue): Response|RedirectResponse
    {
        return $this->report($request, $issue, false);
    }

    public function download(Request $request, string $issue): Response|RedirectResponse
    {
        return $this->report($request, $issue, true);
    }

    private function report(Request $request, string $issue, bool $download): Response|RedirectResponse
    {
        $sentry = SentryIssues::forTeam($request->user()->currentTeam);
        if (! $sentry)
        {
            return redirect()->route('dev.issues.index');
        }

        try
        {
            $markdown = $sentry->markdown($issue);
            if (! $download)
            {
                return response()->view('dev.show', compact('markdown'))->header('Cache-Control', 'private, no-store');
            }

            return response($markdown, 200, [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="sentry-'.$issue.'.md"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (ConnectionException|UnexpectedValueException)
        {
            return redirect()->route('dev.issues.index')->with('issueError', 'No se pudo obtener el informe. Inténtalo de nuevo.');
        }
    }
}
