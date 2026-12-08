<?php

namespace App\DataTables;

use App\Services\OperationsActivityFeed;
use Illuminate\Support\Collection;
use Yajra\DataTables\CollectionDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class OperationsActivityDataTable extends DataTable
{
    public function dataTable(Collection $query): CollectionDataTable
    {
        return (new CollectionDataTable($query))
            ->editColumn('person', function (array $row): string
            {
                if ($row['person_url'])
                {
                    return '<a href="'.e($row['person_url']).'" class="text-body">'.e($row['person']).'</a>';
                }

                return '<span class="text-muted">'.e($row['person']).'</span>';
            })
            ->editColumn('channel', function (array $row): string
            {
                return '<span class="badge bg-label-primary">'.e($row['channel']).'</span>';
            })
            ->editColumn('actor', function (array $row): string
            {
                if ($row['actor'] === '')
                {
                    return '<span class="text-muted">—</span>';
                }

                return e($row['actor']);
            })
            ->rawColumns(['person', 'channel', 'actor'])
            ->setRowId('id');
    }

    public function query(OperationsActivityFeed $feed): Collection
    {
        $team = auth()->user()?->currentTeam;
        abort_unless($team !== null, 403);

        return $feed->forTeam($team);
    }

    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->setTableId('activity-table')
            ->columns($this->getColumns())
            ->minifiedAjax()
            ->dom('frtip')
            ->orderBy(0, 'desc')
            ->responsive(true)
            ->processing(true)
            ->serverSide(true)
            ->pageLength(25)
            ->language(['url' => '/js/datatables/'.strtolower(substr((string) session()->get('locale', app()->getLocale()), 0, 2)).'.json'])
            ->parameters([
                'select' => false,
                'autoWidth' => false,
            ]);
    }

    /**
     * @return list<Column>
     */
    protected function getColumns(): array
    {
        return [
            Column::make('occurred_at')->title(__('Fecha'))->hidden()->searchable(false),
            Column::make('occurred_label')->title(__('Fecha'))->name('occurred_label')->orderable(false),
            Column::make('person')->title(__('Persona'))->name('person'),
            Column::make('channel')->title(__('Canal'))->name('channel'),
            Column::make('detail')->title(__('Qué pasó'))->name('detail'),
            Column::make('actor')->title(__('De nuestro equipo'))->name('actor'),
        ];
    }

    protected function filename(): string
    {
        return 'Activity_'.date('YmdHis');
    }
}
