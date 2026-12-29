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

    public function download(Request $request, string $issue): Response|RedirectResponse
    {
        $sentry = SentryIssues::forTeam($request->user()->currentTeam);
        if (! $sentry)
        {
            return redirect()->route('dev.issues.index');
        }

        try
        {
            return response($sentry->markdown($issue), 200, [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="sentry-'.$issue.'.md"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (ConnectionException|UnexpectedValueException)
        {
            return redirect()->route('dev.issues.index')->with('downloadError', 'No se pudo descargar el informe de Sentry. Volvé a intentarlo.');
        }
    }
}
