<?php

namespace App\Http\Controllers;

use App\Services\AuthorizationMatrixService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PermissionMatrixController extends Controller
{
    public function index(Request $request, AuthorizationMatrixService $matrix): View
    {
        $user = $request->user();
        $team = $user?->currentTeam;
        abort_unless($user !== null && $team !== null, 403);
        abort_unless($user->canManageTeam($team) || $user->hasRole('root'), 403);

        $viewMode = (string) $request->query('view', 'policies');
        $search = (string) $request->query('q', '');

        $data = $matrix->forTeam($team, $viewMode, $search);

        return view('content.permissions.matrix', [
            'matrix' => $data,
            'viewMode' => $viewMode,
        ]);
    }

    public function json(Request $request, AuthorizationMatrixService $matrix): JsonResponse
    {
        $user = $request->user();
        $team = $user?->currentTeam;
        abort_unless($user !== null && $team !== null, 403);
        abort_unless($user->canManageTeam($team) || $user->hasRole('root'), 403);

        $mode = (string) $request->query('view', 'all');
        $search = (string) $request->query('q', '');

        return response()->json($matrix->forTeam($team, $mode, $search));
    }

    public function exportCsv(Request $request, AuthorizationMatrixService $matrix): StreamedResponse
    {
        $user = $request->user();
        $team = $user?->currentTeam;
        abort_unless($user !== null && $team !== null, 403);
        abort_unless($user->canManageTeam($team) || $user->hasRole('root'), 403);

        $mode = (string) $request->query('view', 'policies');
        $search = (string) $request->query('q', '');
        $data = $matrix->forTeam($team, $mode, $search);
        $filename = 'permissions-'.$team->id.'-'.$mode.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($data, $mode)
        {
            $out = fopen('php://output', 'w');
            if ($out === false)
            {
                return;
            }

            $isUserScope = ($data['meta']['scope'] ?? 'roles') === 'user';

            if ($mode === 'tools_staff' || $mode === 'tools_whatsapp' || $mode === 'tools_catalog')
            {
                $headers = $isUserScope
                    ? ['User', 'Email', 'Spatie roles', 'Team role', 'Owner', 'Full tool access', 'Customer prompts']
                    : ['Role', 'Members', 'Spatie roles', 'Team role', 'Owner', 'Full tool access', 'Customer prompts'];
                foreach ($data['tool_columns'] as $column)
                {
                    $headers[] = $column['name'];
                }
                fputcsv($out, $headers);

                $bucket = match ($mode)
                {
                    'tools_whatsapp' => 'tools_whatsapp_customer',
                    'tools_catalog' => 'tools_catalog',
                    default => 'tools_staff',
                };

                foreach ($data['users'] as $row)
                {
                    $line = $isUserScope
                        ? [
                            $row['name'],
                            $row['email'] ?? '',
                            implode('|', $row['spatie_roles']),
                            $row['team_pivot_role'] ?? '',
                            $row['is_owner'] ? 'yes' : 'no',
                            $row['has_full_tool_access'] ? 'yes' : 'no',
                            $row['uses_customer_prompts'] ? 'yes' : 'no',
                        ]
                        : [
                            $row['name'],
                            (string) ($row['member_count'] ?? 0),
                            implode('|', $row['spatie_roles']),
                            $row['team_pivot_role'] ?? '',
                            $row['is_owner'] ? 'yes' : 'no',
                            $row['has_full_tool_access'] ? 'yes' : 'no',
                            $row['uses_customer_prompts'] ? 'yes' : 'no',
                        ];
                    foreach ($data['tool_columns'] as $column)
                    {
                        $cell = $row[$bucket][$column['name']] ?? ['allowed' => false];
                        $line[] = $cell['allowed'] ? 'yes' : 'no';
                    }
                    fputcsv($out, $line);
                }
            } else
            {
                $headers = $isUserScope
                    ? ['User', 'Email', 'Spatie roles', 'Team role', 'Owner', 'Full tool access', 'Customer prompts']
                    : ['Role', 'Members', 'Spatie roles', 'Team role', 'Owner', 'Full tool access', 'Customer prompts'];
                foreach ($data['policy_columns'] as $column)
                {
                    $headers[] = $column['key'];
                }
                fputcsv($out, $headers);

                foreach ($data['users'] as $row)
                {
                    $line = $isUserScope
                        ? [
                            $row['name'],
                            $row['email'] ?? '',
                            implode('|', $row['spatie_roles']),
                            $row['team_pivot_role'] ?? '',
                            $row['is_owner'] ? 'yes' : 'no',
                            $row['has_full_tool_access'] ? 'yes' : 'no',
                            $row['uses_customer_prompts'] ? 'yes' : 'no',
                        ]
                        : [
                            $row['name'],
                            (string) ($row['member_count'] ?? 0),
                            implode('|', $row['spatie_roles']),
                            $row['team_pivot_role'] ?? '',
                            $row['is_owner'] ? 'yes' : 'no',
                            $row['has_full_tool_access'] ? 'yes' : 'no',
                            $row['uses_customer_prompts'] ? 'yes' : 'no',
                        ];
                    foreach ($data['policy_columns'] as $column)
                    {
                        $cell = $row['policies'][$column['key']] ?? ['allowed' => false];
                        $line[] = $cell['allowed'] ? 'yes' : 'no';
                    }
                    fputcsv($out, $line);
                }
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
