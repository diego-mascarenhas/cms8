<?php

namespace App\Models;

use App\Policies\InvoicePolicy;
use App\Services\Finance\InvoiceSummaryService;
use App\Traits\HasReviewPins;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use HasFactory, HasReviewPins, SoftDeletes;

    protected $fillable = [
        'team_id',
        'enterprise_id',
        'billing_id',
        'type_id',
        'operation',
        'number',
        'date',
        'due_date',
        'gross_amount',
        'discount',
        'total_amount',
        'balance',
        'status',
        'currency_id',
        'source_provider',
        'source_reference_id',
        'source_synced_at',
    ];

    protected static function booted()
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where(
                    $builder->qualifyColumn('team_id'),
                    auth()->user()->currentTeam->id,
                );
            }
        });

        static::addGlobalScope('clientOwnership', function (Builder $builder)
        {
            if (! auth()->check() || ! auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
            {
                return;
            }

            $enterpriseIds = InvoicePolicy::clientEnterpriseIds(auth()->user());
            if ($enterpriseIds === [])
            {
                $builder->whereRaw('1 = 0');

                return;
            }

            $builder->whereIn($builder->qualifyColumn('enterprise_id'), $enterpriseIds)
                ->where($builder->qualifyColumn('operation'), 'sell')
                ->where($builder->qualifyColumn('status'), '!=', InvoiceSummaryService::DRAFT_STATUS);
        });
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function enterprise()
    {
        return $this->belongsTo(Enterprise::class, 'enterprise_id');
    }

    public function type()
    {
        return $this->belongsTo(InvoiceType::class);
    }

    public function billingAddress()
    {
        return $this->belongsTo(EnterpriseBillingAddress::class, 'billing_id');
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function stripeInvoiceSync(): HasOne
    {
        return $this->hasOne(InvoiceSync::class, 'external_id', 'source_reference_id')
            ->where('invoice_syncs.provider', 'stripe');
    }

    public function fiscalExports(): HasMany
    {
        return $this->hasMany(FiscalExport::class);
    }

    public function fiscalExport(string $platform): ?FiscalExport
    {
        return $this->fiscalExports()->where('platform', $platform)->first();
    }

    public function stripeHostedInvoiceUrl(): ?string
    {
        $sync = $this->relationLoaded('stripeInvoiceSync')
            ? $this->stripeInvoiceSync
            : $this->stripeInvoiceSync()->first();

        if (! $sync instanceof InvoiceSync)
        {
            return null;
        }

        $url = trim((string) ($sync->hosted_invoice_url ?? ''));

        if ($url !== '')
        {
            return $url;
        }

        $payloadUrl = trim((string) data_get($sync->raw_payload, 'hosted_invoice_url', ''));
        if ($payloadUrl !== '')
        {
            return $payloadUrl;
        }

        // Stripe credit notes only expose a PDF — reuse it for the print action.
        if ($this->isCreditNote())
        {
            return $this->stripeInvoicePdfUrl();
        }

        return null;
    }

    public function stripeInvoicePdfUrl(): ?string
    {
        $sync = $this->relationLoaded('stripeInvoiceSync')
            ? $this->stripeInvoiceSync
            : $this->stripeInvoiceSync()->first();

        if (! $sync instanceof InvoiceSync)
        {
            return null;
        }

        $url = trim((string) ($sync->invoice_pdf ?? ''));

        if ($url !== '')
        {
            return $url;
        }

        foreach (['invoice_pdf', 'pdf', 'pdf_url'] as $key)
        {
            $payloadUrl = trim((string) data_get($sync->raw_payload, $key, ''));
            if ($payloadUrl !== '')
            {
                return $payloadUrl;
            }
        }

        return null;
    }

    public function stripeDashboardUrl(): ?string
    {
        if (strtolower((string) $this->source_provider) !== 'stripe')
        {
            return null;
        }

        $externalId = trim((string) $this->source_reference_id);
        if ($externalId === '')
        {
            return null;
        }

        $resource = match (true)
        {
            str_starts_with($externalId, 'in_') => 'invoices',
            str_starts_with($externalId, 'cn_') => 'credit_notes',
            default => null,
        };

        if ($resource === null)
        {
            return null;
        }

        $sync = $this->relationLoaded('stripeInvoiceSync')
            ? $this->stripeInvoiceSync
            : $this->stripeInvoiceSync()->first();

        $livemode = $sync instanceof InvoiceSync
            ? data_get($sync->raw_payload, 'livemode')
            : null;

        $base = $livemode === false
            ? 'https://dashboard.stripe.com/test/'
            : 'https://dashboard.stripe.com/';

        return $base.$resource.'/'.$externalId;
    }

    /** @var array<int, float> */
    private static array $preloadedCreditNoteTotals = [];

    private ?float $relatedCreditNoteTotalCache = null;

    public function getStatusLabelAttribute(): string
    {
        if ($this->isFullyCreditedOriginal())
        {
            return 'Bonificada (Nota de Crédito)';
        }

        return match ((int) $this->status)
        {
            3 => 'Anulada',
            4 => 'Nota de Crédito',
            5 => 'Bonificada',
            6 => 'Bonificada (Nota de Crédito)',
            7 => 'Incobrable',
            8 => 'Emitiendo',
            9 => 'Borrador',
            default => $this->collectionStatusLabel(),
        };
    }

    public function isCreditNote(): bool
    {
        if ((int) $this->type_id === 2)
        {
            return true;
        }

        if (str_starts_with((string) $this->source_reference_id, 'cn_'))
        {
            return true;
        }

        return (int) $this->status === 4;
    }

    public function isFullyCreditedOriginal(): bool
    {
        if ($this->isCreditNote())
        {
            return false;
        }

        if ((int) $this->status === 6)
        {
            return true;
        }

        $total = round((float) $this->total_amount, 2);
        if ($total <= 0)
        {
            return false;
        }

        return $this->relatedCreditNoteTotal() + 0.009 >= $total;
    }

    public function collectionBalance(): float
    {
        if ($this->isFullyCreditedOriginal() || (int) $this->status === 6)
        {
            return 0.0;
        }

        return round((float) $this->balance, 2);
    }

    /**
     * @param  iterable<int, self>  $invoices
     */
    public static function preloadRelatedCreditNoteTotals(iterable $invoices): void
    {
        $originals = [];
        foreach ($invoices as $invoice)
        {
            if (! $invoice instanceof self || $invoice->isCreditNote())
            {
                continue;
            }

            $externalId = trim((string) $invoice->source_reference_id);
            if ($externalId === '' || ! str_starts_with($externalId, 'in_'))
            {
                continue;
            }

            $originals[$invoice->team_id.'|'.$externalId] = $invoice;
        }

        if ($originals === [])
        {
            return;
        }

        $teamIds = [];
        $externalIds = [];
        foreach ($originals as $invoice)
        {
            $teamIds[] = (int) $invoice->team_id;
            $externalIds[] = (string) $invoice->source_reference_id;
        }

        $syncRows = InvoiceSync::query()
            ->whereIn('team_id', array_values(array_unique($teamIds)))
            ->where('provider', 'stripe')
            ->where('external_id', 'like', 'cn_%')
            ->get(['team_id', 'external_id', 'raw_payload']);

        $creditNoteIdsByOriginal = [];
        $creditNoteExternalIds = [];
        foreach ($syncRows as $sync)
        {
            $invoiceField = data_get($sync->raw_payload, 'invoice');
            if (is_array($invoiceField))
            {
                $invoiceField = data_get($invoiceField, 'id');
            }

            $originalExternalId = trim((string) $invoiceField);
            $key = $sync->team_id.'|'.$originalExternalId;
            if (! isset($originals[$key]))
            {
                continue;
            }

            $creditNoteIdsByOriginal[$key][] = (string) $sync->external_id;
            $creditNoteExternalIds[] = (string) $sync->external_id;
        }

        $creditNoteTotals = [];
        if ($creditNoteExternalIds !== [])
        {
            $notes = static::withoutGlobalScopes()
                ->whereIn('team_id', array_values(array_unique($teamIds)))
                ->whereIn('source_reference_id', array_values(array_unique($creditNoteExternalIds)))
                ->where('status', '!=', 3)
                ->get(['team_id', 'source_reference_id', 'total_amount']);

            foreach ($notes as $note)
            {
                $creditNoteTotals[$note->team_id.'|'.$note->source_reference_id] = round((float) $note->total_amount, 2);
            }
        }

        foreach ($originals as $key => $invoice)
        {
            $total = 0.0;
            foreach ($creditNoteIdsByOriginal[$key] ?? [] as $creditNoteExternalId)
            {
                $total += $creditNoteTotals[$invoice->team_id.'|'.$creditNoteExternalId] ?? 0.0;
            }

            $rounded = round($total, 2);
            self::$preloadedCreditNoteTotals[(int) $invoice->id] = $rounded;
            $invoice->relatedCreditNoteTotalCache = $rounded;
        }
    }

    public function relatedCreditNoteTotal(): float
    {
        if ($this->relatedCreditNoteTotalCache !== null)
        {
            return $this->relatedCreditNoteTotalCache;
        }

        if ($this->id && array_key_exists((int) $this->id, self::$preloadedCreditNoteTotals))
        {
            $this->relatedCreditNoteTotalCache = self::$preloadedCreditNoteTotals[(int) $this->id];

            return $this->relatedCreditNoteTotalCache;
        }

        $total = 0.0;
        foreach ($this->relatedCreditNotes() as $creditNote)
        {
            if ((int) $creditNote->status === 3)
            {
                continue;
            }

            $total += (float) $creditNote->total_amount;
        }

        $this->relatedCreditNoteTotalCache = round($total, 2);

        return $this->relatedCreditNoteTotalCache;
    }

    public function isBuyOperation(): bool
    {
        return strtolower(trim((string) $this->operation)) === 'buy';
    }

    /**
     * Exclude credit notes from cash-flow / category analytics (they are not inflow).
     */
    public function scopeWithoutCreditNotes(Builder $query): Builder
    {
        return $query
            ->whereNotIn($query->qualifyColumn('status'), [4, 6])
            ->where($query->qualifyColumn('type_id'), '!=', 2)
            ->where(function (Builder $regular) use ($query): void
            {
                $regular->whereNull($query->qualifyColumn('source_reference_id'))
                    ->orWhere($query->qualifyColumn('source_reference_id'), 'not like', 'cn_%');
            });
    }

    /**
     * Provider-facing document number (e.g. Stripe CN number), kept on invoice_syncs.
     */
    public function providerNumber(): ?string
    {
        $sync = $this->relationLoaded('stripeInvoiceSync')
            ? $this->stripeInvoiceSync
            : $this->stripeInvoiceSync()->first();

        if ($sync instanceof InvoiceSync)
        {
            $fromSync = trim((string) ($sync->number ?? ''));
            if ($fromSync !== '')
            {
                return $fromSync;
            }

            $fromPayload = trim((string) data_get($sync->raw_payload, 'number', ''));
            if ($fromPayload !== '')
            {
                return $fromPayload;
            }
        }

        return null;
    }

    /**
     * Stripe invoice id this credit note was issued against (from invoice_syncs.raw_payload).
     */
    public function stripeOriginalInvoiceExternalId(): ?string
    {
        if (! $this->isCreditNote())
        {
            return null;
        }

        $sync = $this->relationLoaded('stripeInvoiceSync')
            ? $this->stripeInvoiceSync
            : $this->stripeInvoiceSync()->first();

        if (! $sync instanceof InvoiceSync)
        {
            return null;
        }

        $invoiceField = data_get($sync->raw_payload, 'invoice');
        if (is_array($invoiceField))
        {
            $invoiceField = data_get($invoiceField, 'id');
        }

        $externalId = trim((string) $invoiceField);

        return str_starts_with($externalId, 'in_') ? $externalId : null;
    }

    /**
     * Local invoice document that this credit note rectifies.
     */
    public function originalInvoice(): ?self
    {
        $externalId = $this->stripeOriginalInvoiceExternalId();
        if ($externalId === null)
        {
            return null;
        }

        return static::withoutGlobalScopes()
            ->where('team_id', $this->team_id)
            ->where('source_provider', 'stripe')
            ->where('source_reference_id', $externalId)
            ->first();
    }

    /**
     * Local credit-note documents issued against this Stripe invoice.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function relatedCreditNotes()
    {
        $externalId = trim((string) $this->source_reference_id);
        if ($externalId === '' || ! str_starts_with($externalId, 'in_'))
        {
            return collect();
        }

        $creditNoteExternalIds = InvoiceSync::query()
            ->where('team_id', $this->team_id)
            ->where('provider', 'stripe')
            ->where('external_id', 'like', 'cn_%')
            ->where('raw_payload->invoice', $externalId)
            ->pluck('external_id');

        if ($creditNoteExternalIds->isEmpty())
        {
            return collect();
        }

        return static::withoutGlobalScopes()
            ->where('team_id', $this->team_id)
            ->whereIn('source_reference_id', $creditNoteExternalIds)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Most recent related credit note, if any.
     */
    public function existingCreditNote(): ?self
    {
        $related = $this->relatedCreditNotes();

        return $related->first();
    }

    public function isOverdue(): bool
    {
        if ($this->isFullyCreditedOriginal() || in_array((int) $this->status, [3, 4, 5, 6, 7, 9], true))
        {
            return false;
        }

        if ($this->due_date === null || $this->collectionBalance() <= 0)
        {
            return false;
        }

        return Carbon::parse($this->due_date)->startOfDay()->lt(Carbon::now()->startOfDay());
    }

    /**
     * Same priority as the invoice list status column:
     * overdue, pending, issuing, draft, collected, then the closed statuses.
     */
    public function listStatusSortPriority(): int
    {
        $status = $this->isFullyCreditedOriginal() ? 6 : (int) $this->status;
        $balance = $this->collectionBalance();
        $closedStatuses = [3, 4, 5, 6, 7, 9];
        $dueBeforeToday = $this->due_date !== null
            && Carbon::parse($this->due_date)->startOfDay()->lt(Carbon::now()->startOfDay());

        if (! in_array($status, $closedStatuses, true) && $balance > 0 && $dueBeforeToday)
        {
            return 1;
        }

        if (! in_array($status, [3, 4, 5, 6, 7, 8, 9], true) && $balance > 0)
        {
            return 2;
        }

        if ($status === 8)
        {
            return 3;
        }

        if ($status === 9)
        {
            return 4;
        }

        if (! in_array($status, $closedStatuses, true) && $balance <= 0)
        {
            return 5;
        }

        return match ($status)
        {
            5 => 6,
            4 => 7,
            6 => 8,
            7 => 9,
            3 => 10,
            default => 99,
        };
    }

    public function getStatusBadgeAttribute(): string
    {
        $label = $this->status_label;
        $color = match ($label)
        {
            'Vencida' => 'danger',
            'Pendiente', 'Emitiendo' => 'warning',
            'Cobrada', 'Pagada', 'Bonificada', 'Bonificada (Nota de Crédito)' => 'success',
            'Anulada' => 'danger',
            'Incobrable' => 'warning',
            'Nota de Crédito' => 'info',
            'Borrador' => 'secondary',
            default => 'secondary',
        };

        return '<span class="badge rounded-pill bg-label-'.$color.'">'.$label.'</span>';
    }

    private function collectionStatusLabel(): string
    {
        if ($this->collectionBalance() <= 0)
        {
            return $this->isBuyOperation() ? 'Pagada' : 'Cobrada';
        }

        if ($this->isOverdue())
        {
            return 'Vencida';
        }

        return 'Pendiente';
    }

    public function getCurrencyCodeAttribute(): string
    {
        if ($this->relationLoaded('currency'))
        {
            $currency = $this->getRelation('currency');
            if ($currency instanceof Currency)
            {
                return strtoupper((string) $currency->code);
            }
        }

        if ($this->currency_id)
        {
            $code = Currency::query()->whereKey($this->currency_id)->value('code');
            if (filled($code))
            {
                return strtoupper((string) $code);
            }
        }

        return strtoupper((string) config('verifactu.default_currency', 'EUR'));
    }

    /**
     * Convert invoice amount to different currency
     */
    public function convertTo(string $targetCurrency, string $field = 'total_amount'): ?float
    {
        $baseCurrency = $this->currency_code;
        $amount = $this->$field ?? 0;

        if ($baseCurrency === $targetCurrency)
        {
            return $amount;
        }

        return ExchangeRate::convert($amount, $baseCurrency, $targetCurrency);
    }

    /**
     * Get invoice amount in multiple currencies
     */
    public function getMultiCurrencyAttribute()
    {
        $baseCurrency = $this->currency_code;
        $currencies = ['USD', 'EUR', 'ARS'];
        $amounts = [];

        foreach ($currencies as $currency)
        {
            if ($currency === $baseCurrency)
            {
                $amounts[$currency] = $this->total_amount;
            } else
            {
                $amounts[$currency] = $this->convertTo($currency, 'total_amount');
            }
        }

        return $amounts;
    }
}
