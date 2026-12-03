<?php

namespace App\DataTables;

use App\Models\AssistantCapabilityRequest;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class AssistantCapabilityRequestDataTable extends DataTable
{
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            ->editColumn('user_message', function (AssistantCapabilityRequest $row)
            {
                $text = e(\Illuminate\Support\Str::limit($row->user_message, 120));

                return '<a href="'.e(route('assistant-capability-request.show', $row)).'" class="text-body">'.$text.'</a>';
            })
            ->editColumn('status', function (AssistantCapabilityRequest $row)
            {
                return e($row->status?->label() ?? (string) $row->status?->value);
            })
            ->editColumn('source', function (AssistantCapabilityRequest $row)
            {
                return e($row->source?->label() ?? (string) $row->source?->value);
            })
            ->editColumn('category', function (AssistantCapabilityRequest $row)
            {
                return e($row->category?->label() ?? '—');
            })
            ->editColumn('team_id', function (AssistantCapabilityRequest $row)
            {
                return e($row->team?->name ?? '—');
            })
            ->editColumn('created_at', function (AssistantCapabilityRequest $row)
            {
                return $row->created_at?->format('d-m-Y H:i') ?? '';
            })
            ->addColumn('action', function (AssistantCapabilityRequest $row)
            {
                return view('assistant-capability-request.action', ['row' => $row])->render();
            })
            ->rawColumns(['user_message', 'action'])
            ->setRowId('id');
    }

    public function query(AssistantCapabilityRequest $model): QueryBuilder
    {
        $query = $model->newQuery()->with(['team:id,name', 'user:id,name']);

        $status = request()->input('status_filter');
        if (is_string($status) && $status !== '' && $status !== 'all')
        {
            $query->where('status', $status);
        }

        $category = request()->input('category_filter');
        if (is_string($category) && $category !== '' && $category !== 'all')
        {
            $query->where('category', $category);
        }

        return $query;
    }

    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->setTableId('assistant-capability-request-table')
            ->columns($this->getColumns())
            ->minifiedAjax('', 'data.status_filter = $("#acr-status-filter").val() || "all"; data.category_filter = $("#acr-category-filter").val() || "all";')
            ->dom('rtip')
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
            Column::make('id')->title('#')->width(60),
            Column::make('user_message')->title(__('Consulta'))->orderable(false),
            Column::make('status')->title(__('Estado')),
            Column::make('category')->title(__('Categoría')),
            Column::make('source')->title(__('Origen')),
            Column::make('occurrence_count')->title(__('Veces'))->className('text-center'),
            Column::make('team_id')->title(__('Team'))->orderable(false),
            Column::make('created_at')->title(__('Fecha')),
            Column::computed('action')
                ->title(__('Actions'))
                ->exportable(false)
                ->printable(false)
                ->addClass('text-center')
                ->width(60),
        ];
    }
}
