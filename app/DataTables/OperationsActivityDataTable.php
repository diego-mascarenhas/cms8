<?php

namespace App\DataTables;

use App\Services\OperationsActivityFeed;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Yajra\DataTables\CollectionDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class OperationsActivityDataTable extends DataTable
{
    private const DETAIL_LIMIT = 140;

    public function dataTable(Collection $query): CollectionDataTable
    {
        return (new CollectionDataTable($query))
            ->editColumn('occurred_label', function (array $row): string
            {
                return '<span title="'.e($row['occurred_at']).'">'.e($row['occurred_label']).'</span>';
            })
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
            ->editColumn('detail', function (array $row): string
            {
                return $this->detailCell($row);
            })
            ->editColumn('actor', function (array $row): string
            {
                if ($row['actor'] === '')
                {
                    return '<span class="text-muted">—</span>';
                }

                return e($row['actor']);
            })
            ->rawColumns(['occurred_label', 'person', 'channel', 'detail', 'actor'])
            ->setRowId('id');
    }

    public function query(OperationsActivityFeed $feed): Collection
    {
        $team = auth()->user()?->currentTeam;
        abort_unless($team !== null, 403);

        $rows = $feed->forTeam($team);
        $channel = trim((string) request()->input('channel_filter', ''));
        $funnel = trim((string) request()->input('funnel_filter', ''));

        if ($channel !== '' && $channel !== 'all')
        {
            $rows = $rows->where('channel', $channel);
        }

        if ($funnel !== '' && $funnel !== 'all')
        {
            $rows = $rows->where('funnel', $funnel);
        }

        return $rows->values();
    }

    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->setTableId('activity-table')
            ->columns($this->getColumns())
            ->minifiedAjax(
                '',
                "data.channel_filter = document.getElementById('activity-channel-filter')?.value || 'all'; data.funnel_filter = document.getElementById('activity-funnel-filter')?.value || 'all';",
            )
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
            Column::make('detail')->title(__('Qué pasó'))->name('detail')->addClass('activity-detail'),
            Column::make('actor')->title(__('De nuestro equipo'))->name('actor'),
        ];
    }

    protected function filename(): string
    {
        return 'Activity_'.date('YmdHis');
    }

    /**
     * @param  array{detail: string, activity_url: string|null}  $row
     */
    private function detailCell(array $row): string
    {
        $detail = $row['detail'];
        $visible = Str::limit($detail, self::DETAIL_LIMIT);
        $html = '<span class="activity-detail-text">'.e($visible).'</span>';

        if ($row['activity_url'] && mb_strlen($detail) > self::DETAIL_LIMIT)
        {
            $html .= ' <a href="'.e($row['activity_url']).'">'.e(__('Ver actividad')).'</a>';
        }

        return $html;
    }
}
