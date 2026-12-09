<?php

namespace Tests\Unit;

use App\DataTables\PromptDataTable;
use ReflectionMethod;
use Tests\TestCase;

class PromptDataTableColumnsTest extends TestCase
{
    public function test_module_column_is_centered(): void
    {
        $columns = (new ReflectionMethod(PromptDataTable::class, 'getColumns'))
            ->invoke(new PromptDataTable);

        $module = collect($columns)->first(fn ($column) => $column->data === 'module_name');

        $this->assertNotNull($module);
        $this->assertSame('text-center', $module->className);
    }
}
