<?php

namespace App\DataTables;

use App\Models\Server;
use App\Support\DataTableFormatter;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class ServerDataTable extends DataTable
{
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            ->addColumn('action', function ($server)
            {
                return view('server.action', compact('server'))->render();
            })
            ->setRowId('id')
            ->editColumn('name', function ($server)
            {
                $name = DataTableFormatter::link(route('server.show', $server->id), $server->name);
                $type = Server::forgeTypeName(is_string($server->data['type'] ?? null) ? $server->data['type'] : null);
                if ($type === '')
                {
                    return $name;
                }

                return $name.'<small class="d-block text-muted">'.e($type).'</small>';
            })
            ->addColumn('forge', function ($server)
            {
                if ($server->provider !== 'forge' || ! $server->external_id)
                {
                    return '';
                }

                return '<span class="badge bg-label-secondary">Forge</span>';
            })
            ->editColumn('ip', function ($server)
            {
                return '<div class="text-end">'.e($server->ip).'</div>';
            })
            ->editColumn('status_id', function ($server)
            {
                $statusClass = $server->status_id->color();
                $statusText = $server->status_id->name();

                return '<div class="text-center"><span class="badge bg-label-'.$statusClass.'">'.$statusText.'</span></div>';
            })
            ->addColumn('alerts', function ($server)
            {
                $alerts = collect($server->data['monitors'] ?? [])
                    ->filter(fn ($monitor): bool => ($monitor['state'] ?? null) === 'ALERT')
                    ->map(fn ($monitor): string => match ($monitor['type'] ?? '')
                    {
                        'cpu_load' => 'CPU',
                        'used_memory' => 'Memoria',
                        'free_memory' => 'Memoria libre',
                        'disk' => 'Disco',
                        default => (string) ($monitor['type'] ?? 'Alerta'),
                    })
                    ->unique()
                    ->values();

                if ($alerts->isEmpty())
                {
                    return '';
                }

                return '<span class="badge bg-label-danger">'.e($alerts->implode(', ')).'</span>';
            })
            ->rawColumns(['name', 'forge', 'ip', 'status_id', 'alerts', 'action']);
    }

    public function query(): QueryBuilder
    {
        $user = auth()->user();
        $query = Server::withoutGlobalScope('team')
            ->select(['id', 'name', 'ip', 'server_url', 'status_id', 'provider', 'external_id', 'data']);

        return $query->where(function (QueryBuilder $visible) use ($user): void
        {
            $visible->whereNotNull('team_id')->where('team_id', $user->currentTeam?->id);
            if ($user->hasRole('root'))
            {
                $visible->orWhere(function (QueryBuilder $global): void
                {
                    $global->whereNull('team_id')->where('provider', 'forge')->whereNotNull('external_id');
                });
            }
        });
    }

    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->setTableId('server-table')
            ->columns($this->getColumns())
            ->minifiedAjax()
            ->dom('frtip')
            ->orderBy(1, 'asc')
            ->responsive(true)
            ->processing(true)
            ->serverSide(true)
            ->language([
                'url' => '/js/datatables/'.strtolower(substr((string) session()->get('locale', app()->getLocale()), 0, 2)).'.json',
            ]);
    }

    protected function getColumns(): array
    {
        return [
            Column::make('id')->hidden(),
            Column::make('name')->title('Nombre'),
            Column::computed('forge')->title('Forge')->addClass('text-center'),
            Column::make('ip')->title('Dirección IP')->addClass('text-end'),
            Column::make('server_url')->title('URL'),
            Column::make('status_id')->title('Estado')->addClass('text-center'),
            Column::computed('alerts')->title('Alertas')->addClass('text-center'),
            Column::computed('action')
                ->title('Acciones')
                ->exportable(false)
                ->printable(false)
                ->width(90)
                ->addClass('text-center'),
        ];
    }

    protected function filename(): string
    {
        return 'Server_'.date('YmdHis');
    }
}
