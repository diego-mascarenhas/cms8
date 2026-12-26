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
                if ($server->provider === 'forge' && $server->external_id)
                {
                    return e($server->name).' <span class="badge bg-label-secondary">Forge</span>';
                }

                return DataTableFormatter::showLink($server, 'server.show', $server->name, 'view', [$server->id]);
            })
            ->editColumn('status_id', function ($server)
            {
                $statusClass = $server->status_id->color();
                $statusText = $server->status_id->name();

                return '<div class="text-center"><span class="badge bg-label-'.$statusClass.'">'.$statusText.'</span></div>';
            })
            ->rawColumns(['name', 'status_id', 'action']);
    }

    public function query(): QueryBuilder
    {
        $user = auth()->user();
        $query = Server::withoutGlobalScope('team')
            ->select(['id', 'name', 'ip', 'server_url', 'username', 'status_id', 'provider', 'external_id']);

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
            Column::make('ip')->title('Dirección IP'),
            Column::make('server_url')->title('URL'),
            Column::make('username')->title('Usuario'),
            Column::make('status_id')->title('Estado')->addClass('text-center'),
            Column::computed('action')
                ->title('Acciones')
                ->exportable(false)
                ->printable(false)
                ->width(60)
                ->addClass('text-center'),
        ];
    }

    protected function filename(): string
    {
        return 'Server_'.date('YmdHis');
    }
}
