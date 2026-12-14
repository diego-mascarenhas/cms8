<?php

namespace App\Services;

use App\Jobs\ProcessInvoiceImportItem;
use App\Models\EnterpriseDepartment;
use App\Models\Invoice;
use App\Models\InvoiceImport;
use App\Models\InvoiceImportItem;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\Finance\InvoiceSummaryService;
use App\Services\Finance\ManualInvoiceDocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class InvoiceImportService
{
    public function __construct(
        private readonly ExpenseDocumentDetectionService $detection,
        private readonly ExpenseSupplierService $suppliers,
        private readonly ManualInvoiceDocumentService $documents,
        private readonly TeamSnapshotService $snapshots,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function queue(Team $team, User $user, array $files, ?int $departmentId = null): InvoiceImport
    {
        abort_unless($user->can('create', \App\Models\Payment::class), 403);
        app(AiWallet::class)->assertCanSpend($team->id);

        $import = InvoiceImport::query()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'department_id' => $departmentId ?? $this->administrationDepartmentId($team),
            'status' => InvoiceImport::STATUS_QUEUED,
            'total' => count($files),
        ]);

        foreach ($files as $file)
        {
            $token = Str::lower(Str::random(40));
            $relative = 'invoice-imports/'.$team->id.'/'.$import->id.'/'.$token;
            $stored = $file->storeAs($relative, $this->safeName($file), 'local');
            if (! is_string($stored) || $stored === '')
            {
                throw new RuntimeException('No se pudo guardar el archivo subido.');
            }

            $item = InvoiceImportItem::query()->create([
                'import_id' => $import->id,
                'team_id' => $team->id,
                'original_name' => $file->getClientOriginalName(),
                'disk' => 'local',
                'path' => $stored,
                'mime' => $file->getMimeType(),
                'size' => (int) $file->getSize(),
                'status' => InvoiceImportItem::STATUS_QUEUED,
            ]);

            ProcessInvoiceImportItem::dispatch($item->id);
        }

        $import->update(['status' => InvoiceImport::STATUS_PROCESSING]);

        return $import->fresh('items') ?? $import;
    }

    public function processItem(InvoiceImportItem $item): void
    {
        if ($item->status !== InvoiceImportItem::STATUS_QUEUED)
        {
            return;
        }

        $item->update(['status' => InvoiceImportItem::STATUS_PROCESSING]);
        $absolute = Storage::disk($item->disk)->path($item->path);
        if (! is_file($absolute))
        {
            $this->failItem($item, 'No se encontró el archivo subido.');

            return;
        }

        try
        {
            app(AiWallet::class)->assertCanSpend((int) $item->team_id);
            $upload = new UploadedFile($absolute, $item->original_name, $item->mime, null, true);
            $detected = $this->detection->detectFromUploadedFile($upload, (int) $item->team_id);
            $detected = array_merge($detected, ExpenseDocumentDetectionService::documentKind(
                $detected,
                $item->original_name,
                $item->mime,
            ));

            $enterpriseId = $detected['enterprise_id'] ?? null;
            if (! is_numeric($enterpriseId) || (int) $enterpriseId < 1)
            {
                $supplier = is_array($detected['detected_supplier'] ?? null) ? $detected['detected_supplier'] : [];
                $name = trim((string) ($detected['enterprise_name'] ?? $supplier['legal_name'] ?? $supplier['brand_name'] ?? ''));
                if ($name === '')
                {
                    $name = 'Proveedor pendiente · '.Str::limit($item->original_name, 40, '…');
                }
                $enterprise = $this->suppliers->createSupplier((int) $item->team_id, array_filter([
                    'name' => $name,
                    'identification_number' => $supplier['identification_number'] ?? null,
                    'email' => $supplier['email'] ?? null,
                    'phone' => $supplier['phone'] ?? null,
                    'website' => $supplier['website'] ?? null,
                    'address' => $supplier['address'] ?? null,
                    'postal_code' => $supplier['postal_code'] ?? null,
                    'locality' => $supplier['locality'] ?? null,
                    'province' => $supplier['province'] ?? null,
                    'country' => $supplier['country'] ?? null,
                ], static fn ($value): bool => filled($value)));
                $enterpriseId = $enterprise->id;
            }

            $lines = is_array($detected['lines'] ?? null) ? $detected['lines'] : [];
            if ($lines === [])
            {
                $amount = is_numeric($detected['payment_amount'] ?? null) ? (float) $detected['payment_amount'] : 0.01;
                $lines = [[
                    'concept' => 'Importe detectado',
                    'base_amount' => max($amount, 0.01),
                    'vat_percent' => 0,
                    'retention_percent' => 0,
                    'allocation_percent' => 100,
                ]];
            }

            $date = $detected['date'] ?? now()->toDateString();
            $token = $this->documents->storePendingDocument($upload, (int) $item->team_id);
            $result = $this->documents->store([
                'document_type' => 'invoice',
                'enterprise_id' => (int) $enterpriseId,
                'date' => $date,
                'due_date' => $detected['due_date'] ?? $date,
                'document_number' => $detected['document_number'] ?? null,
                'currency_id' => $detected['currency_id'] ?? null,
                'lines' => $lines,
                'payments' => [],
                'remarks' => 'Factura importada · '.$item->original_name,
                'submit_action' => 'draft',
            ], (int) $item->team_id, null, 'buy', $token);

            /** @var Invoice $invoice */
            $invoice = $result['invoice'];
            $item->update([
                'status' => InvoiceImportItem::STATUS_READY,
                'invoice_id' => $invoice->id,
                'extraction' => $detected,
                'error' => null,
                'processed_at' => now(),
            ]);
            Storage::disk($item->disk)->delete($item->path);
        } catch (Throwable $error)
        {
            report($error);
            $this->failItem($item, $error->getMessage());
        }

        $this->refreshImport($item->import()->firstOrFail());
    }

    /**
     * @return array{import: array<string, mixed>, review: list<array<string, mixed>>}
     */
    public function status(Team $team, ?int $importId = null): array
    {
        $import = $importId
            ? InvoiceImport::query()->where('team_id', $team->id)->with('items')->findOrFail($importId)
            : InvoiceImport::query()->where('team_id', $team->id)->with('items')->latest('id')->first();

        $review = InvoiceImportItem::query()
            ->where('team_id', $team->id)
            ->where('status', InvoiceImportItem::STATUS_READY)
            ->whereNotNull('invoice_id')
            ->with('invoice:id,number,date,total_amount,enterprise_id,status')
            ->orderBy('id')
            ->get()
            ->map(fn (InvoiceImportItem $item): array => $this->presentItem($item))
            ->all();

        return [
            'import' => $import ? $this->presentImport($import) : null,
            'review' => $review,
            'pending' => count($review),
        ];
    }

    private function failItem(InvoiceImportItem $item, string $message): void
    {
        $item->update([
            'status' => InvoiceImportItem::STATUS_FAILED,
            'error' => Str::limit($message, 1000),
            'processed_at' => now(),
        ]);
    }

    private function refreshImport(InvoiceImport $import): void
    {
        $items = $import->items()->get();
        $processed = $items->whereIn('status', [
            InvoiceImportItem::STATUS_READY,
            InvoiceImportItem::STATUS_FAILED,
            InvoiceImportItem::STATUS_COMMITTED,
            InvoiceImportItem::STATUS_DISCARDED,
        ])->count();
        $failed = $items->where('status', InvoiceImportItem::STATUS_FAILED)->count();
        $ready = $items->where('status', InvoiceImportItem::STATUS_READY)->count();
        $finished = $processed >= (int) $import->total;

        $import->update([
            'processed' => $processed,
            'failed' => $failed,
            'ready' => $ready,
            'status' => $finished
                ? ($ready === 0 && $failed === (int) $import->total
                    ? InvoiceImport::STATUS_FAILED
                    : InvoiceImport::STATUS_DONE)
                : InvoiceImport::STATUS_PROCESSING,
            'completed_at' => $finished ? now() : null,
        ]);

        if ($finished && $ready > 0)
        {
            $this->alertDepartment($import->fresh('items') ?? $import);
        }
    }

    public function recount(InvoiceImport $import): void
    {
        $this->refreshImport($import);
    }

    private function alertDepartment(InvoiceImport $import): void
    {
        $departmentId = (int) ($import->department_id ?? 0);
        if ($departmentId < 1)
        {
            return;
        }

        $team = Team::query()->find($import->team_id);
        if (! $team)
        {
            return;
        }

        $departmentName = EnterpriseDepartment::query()->whereKey($departmentId)->value('name') ?? 'Administración';
        $ready = $import->items->where('status', InvoiceImportItem::STATUS_READY)->values();
        $lines = $ready->map(function (InvoiceImportItem $item, int $index): string
        {
            $invoice = $item->relationLoaded('invoice') ? $item->invoice : $item->invoice()->first();
            $label = $invoice?->number ?: $item->original_name;

            return ($index + 1).'. '.$label.' · '.route('expense.edit', $item->invoice_id);
        })->implode("\n");

        $payload = [
            'departmentId' => $departmentId,
            'department' => $departmentName,
            'version' => 1,
            'brief' => 'Revisar '.$ready->count().' factura(s) importada(s) en borrador',
            'author' => 'Growhit',
            'peerId' => null,
            'peer' => null,
            'state' => 'done',
            'stage' => 'invoice_review',
            'importId' => $import->id,
            'result' => "Hay {$ready->count()} factura(s) listas para revisar una a una en Administración.\n"
                ."Ajustá proveedor, importes, IVA y pagos antes de confirmar.\n\n"
                .$lines,
        ];

        $existing = TeamSnapshot::query()
            ->forTeam($team->id)
            ->ofType(TeamSnapshot::TYPE_GROWHIT_AGENT)
            ->withKey((string) $departmentId)
            ->first();

        if ($existing)
        {
            $version = (int) ($existing->payload['version'] ?? 0) + 1;
            $payload['version'] = $version;
            $existing->update(['payload' => $payload, 'captured_at' => now()]);

            return;
        }

        $this->snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_AGENT, $payload, (string) $departmentId);
    }

    private function administrationDepartmentId(Team $team): ?int
    {
        $departments = EnterpriseDepartment::query()
            ->where(function ($query) use ($team)
            {
                $query->where('team_id', $team->id)->orWhereNull('team_id');
            })
            ->orderByRaw('team_id is null')
            ->orderBy('id')
            ->get(['id', 'name']);

        $match = $departments->first(function (EnterpriseDepartment $department): bool
        {
            $name = Str::lower((string) $department->name);

            return str_contains($name, 'administr') || str_contains($name, 'finanz') || str_contains($name, 'contab');
        });

        return $match?->id ?? $departments->first()?->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentImport(InvoiceImport $import): array
    {
        return [
            'id' => $import->id,
            'status' => $import->status,
            'total' => $import->total,
            'processed' => $import->processed,
            'failed' => $import->failed,
            'ready' => $import->ready,
            'completed_at' => $import->completed_at?->toIso8601String(),
            'items' => $import->items->map(fn (InvoiceImportItem $item): array => $this->presentItem($item))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentItem(InvoiceImportItem $item): array
    {
        $invoice = $item->invoice;

        return [
            'id' => $item->id,
            'status' => $item->status,
            'original_name' => $item->original_name,
            'error' => $item->error,
            'invoice_id' => $item->invoice_id,
            'number' => $invoice?->number,
            'date' => $invoice?->date,
            'total_amount' => $invoice?->total_amount,
            'draft' => $invoice ? (int) $invoice->status === InvoiceSummaryService::DRAFT_STATUS : false,
            'review_url' => $item->invoice_id ? route('expense.edit', $item->invoice_id) : null,
        ];
    }

    private function safeName(UploadedFile $file): string
    {
        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'factura';
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');

        return Str::limit($base, 80, '').'.'.$ext;
    }
}
