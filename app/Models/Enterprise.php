<?php

namespace App\Models;

use App\Services\Finance\InvoiceSummaryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Enterprise extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'team_id',
        'name',
        'code',
        'source_provider',
        'source_reference_id',
        'type_id',
        'referred_by',
        'address',
        'postal_code',
        'locality',
        'province',
        'country',
        'phone',
        'whatsapp',
        'email',
        'website',
        'data',
        'payment_type_id',
        'invoice_type_id',
        'status_id',
        'creator_id',
        'responsible_id',
    ];

    protected $casts = [
        'data' => 'object',
    ];

    protected static function booted()
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            // Check if the user is authenticated before accessing currentTeam
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });

        static::addGlobalScope('clientOwnership', function (Builder $builder)
        {
            if (! auth()->check() || ! auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
            {
                return;
            }

            $contactId = auth()->user()->contact?->id;
            if (! $contactId)
            {
                $builder->whereRaw('1 = 0');

                return;
            }

            $builder->whereIn('enterprises.id', function ($query) use ($contactId)
            {
                $query->select('enterprise_id')
                    ->from('contact_enterprise')
                    ->where('contact_id', $contactId);
            });
        });
    }

    public function scopeClients($query)
    {
        return $query->where('type_id', 1);
    }

    public function scopeSuppliers($query)
    {
        return $query->where('type_id', 2);
    }

    /**
     * Enterprises linked to a Stripe customer (code stored as cus_…).
     */
    public function scopeWithStripeCustomerCode($query)
    {
        return $query->where('code', 'like', 'cus_%');
    }

    /**
     * Enterprises that currently owe something: local sell invoices with balance,
     * or open/unpaid Stripe invoice_syncs for their customer code.
     */
    public function scopeWithOutstandingBalance($query)
    {
        return $query->where(function ($outer): void
        {
            $outer->whereHas('invoices', function ($invoices): void
            {
                $this->constrainCollectibleSellInvoices($invoices);
            })->orWhereExists(function ($sub): void
            {
                $this->constrainOpenStripeInvoiceSyncs($sub);
            });
        });
    }

    /**
     * Stripe clients for Mercado Pago assignment: unpaid local/Stripe invoices billed
     * via send_invoice (no automatic card charge). Ignores credit notes, locally
     * settled Stripe invoices, and open syncs already covered by a credit note.
     */
    public function scopeWithMercadoPagoAssignableInvoices($query)
    {
        return $query->where(function ($outer): void
        {
            $outer->whereHas('invoices', function ($invoices): void
            {
                $this->constrainCollectibleSellInvoices($invoices);
            })->orWhereExists(function ($sub): void
            {
                $this->constrainOpenStripeInvoiceSyncs($sub);
                $sub->where(function ($collection): void
                {
                    $collection->whereRaw("(invoice_syncs.raw_payload->>'collection_method') = 'send_invoice'")
                        ->orWhereRaw("(invoice_syncs.raw_payload->>'collection_method') IS NULL")
                        ->orWhereRaw("TRIM(COALESCE(invoice_syncs.raw_payload->>'collection_method', '')) = ''");
                });
            });
        });
    }

    /**
     * Local sell invoices that still need collection (excludes credit notes / bonified).
     */
    protected function constrainCollectibleSellInvoices($invoices): void
    {
        $invoices->where('operation', 'sell')
            ->where('balance', '>', 0)
            ->whereNotIn('status', InvoiceSummaryService::UNPAID_EXCLUDED_STATUSES)
            ->where(function ($type): void
            {
                $type->whereNull('type_id')
                    ->orWhere('type_id', '!=', 2);
            })
            ->where(function ($source): void
            {
                $source->whereNull('source_reference_id')
                    ->orWhere('source_reference_id', 'not like', 'cn_%');
            });
    }

    /**
     * Open Stripe invoice_syncs that are still collectible: not settled locally and
     * not fully covered by an associated credit note.
     */
    protected function constrainOpenStripeInvoiceSyncs($sub): void
    {
        $sub->selectRaw('1')
            ->from('invoice_syncs')
            ->whereColumn('invoice_syncs.customer_id', 'enterprises.code')
            ->whereColumn('invoice_syncs.team_id', 'enterprises.team_id')
            ->where('invoice_syncs.provider', 'stripe')
            ->where(function ($status): void
            {
                $status->whereIn('invoice_syncs.status', ['open', 'uncollectible'])
                    ->orWhere(function ($unpaid): void
                    {
                        $unpaid->where('invoice_syncs.paid', false)
                            ->where('invoice_syncs.amount_remaining', '>', 0);
                    });
            })
            ->whereNotExists(function ($local): void
            {
                $local->selectRaw('1')
                    ->from('invoices')
                    ->whereColumn('invoices.source_reference_id', 'invoice_syncs.external_id')
                    ->whereColumn('invoices.team_id', 'invoice_syncs.team_id')
                    ->where('invoices.source_provider', 'stripe')
                    ->where(function ($settled): void
                    {
                        $settled->where('invoices.balance', '<=', 0)
                            ->orWhereIn('invoices.status', InvoiceSummaryService::UNPAID_EXCLUDED_STATUSES);
                    });
            })
            ->whereRaw('(
                SELECT COALESCE(SUM(ABS(credit_notes.total)), 0)
                FROM invoice_syncs AS credit_notes
                WHERE credit_notes.provider = \'stripe\'
                  AND credit_notes.team_id = invoice_syncs.team_id
                  AND credit_notes.external_id LIKE \'cn_%\'
                  AND credit_notes.raw_payload->>\'invoice\' = invoice_syncs.external_id
            ) < invoice_syncs.amount_remaining');
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function responsible()
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function type()
    {
        return $this->belongsTo(EnterpriseType::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function enterpriseBillingAddresses()
    {
        return $this->hasMany(EnterpriseBillingAddress::class);
    }

    public function enterpriseBillingAddress()
    {
        return $this->enterpriseBillingAddresses()
            ->where('status', 1)
            ->latest()
            ->first();
    }

    public function status()
    {
        return $this->belongsTo(EnterpriseStatus::class);
    }

    public function projects()
    {
        return $this->hasMany(Project::class, 'enterprise_id');
    }

    public function services()
    {
        return $this->hasMany(Service::class, 'enterprise_id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'enterprise_id');
    }

    /**
     * Stripe subscriptions staged in service_syncs for this client's customer id.
     */
    public function serviceSyncs(): HasMany
    {
        return $this->hasMany(ServiceSync::class, 'customer_id', 'code')
            ->where('service_syncs.team_id', $this->team_id);
    }

    /**
     * Usage invoices (tokens, WhatsApp, email, storage) billed apart from the plan.
     */
    public function usageInvoiceSyncs(): HasMany
    {
        return $this->hasMany(InvoiceSync::class, 'customer_id', 'code')
            ->where('invoice_syncs.team_id', $this->team_id)
            ->where('billing_reason', 'manual');
    }

    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'contact_enterprise')
            ->withPivot(['position', 'department_id', 'superior_id'])
            ->withTimestamps();
    }

    /**
     * Preferred client-side contact for quotes and outreach (not the internal account owner).
     */
    public function quoteContact(): ?Contact
    {
        $this->loadMissing('contacts');

        $withEmail = $this->contacts
            ->filter(function (Contact $contact): bool
            {
                $email = trim((string) ($contact->email ?? ''));

                return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
            })
            ->sortBy(function (Contact $contact): string
            {
                return mb_strtolower(trim($contact->name.' '.(string) ($contact->surname ?? '')));
            })
            ->values();

        return $withEmail->first();
    }

    /**
     * Company administrator contact for this enterprise (Administrador role).
     */
    public function administrativeContact(): ?Contact
    {
        $this->loadMissing('contacts');

        $admins = $this->contacts
            ->filter(function (Contact $contact): bool
            {
                $position = trim((string) ($contact->pivot->position ?? ''));

                return strcasecmp($position, ContactEnterprise::ROLES[0]) === 0;
            })
            ->values();

        if ($admins->isEmpty())
        {
            return null;
        }

        $current = $admins->filter(function (Contact $contact): bool
        {
            return (int) $contact->current_enterprise_id === (int) $this->id;
        })->values();

        if ($current->count() === 1)
        {
            return $current->first();
        }

        return $admins->count() === 1 ? $admins->first() : null;
    }

    /**
     * Email of the company administrator for this enterprise (cPanel contact, notices).
     */
    public function administrativeContactEmail(): ?string
    {
        $chosen = $this->administrativeContact();
        $email = trim((string) ($chosen?->email ?? ''));

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))
        {
            return $email;
        }

        $adminsWithEmail = $this->contacts
            ->filter(function (Contact $contact): bool
            {
                $position = trim((string) ($contact->pivot->position ?? ''));
                $adminEmail = trim((string) ($contact->email ?? ''));

                return strcasecmp($position, ContactEnterprise::ROLES[0]) === 0
                    && $adminEmail !== ''
                    && filter_var($adminEmail, FILTER_VALIDATE_EMAIL);
            })
            ->values();

        if ($adminsWithEmail->isNotEmpty())
        {
            $current = $adminsWithEmail->filter(function (Contact $contact): bool
            {
                return (int) $contact->current_enterprise_id === (int) $this->id;
            })->values();

            $fallback = $current->count() === 1 ? $current->first() : $adminsWithEmail->first();
            $adminEmail = trim((string) ($fallback?->email ?? ''));

            if ($adminEmail !== '')
            {
                return $adminEmail;
            }
        }

        $enterpriseEmail = trim((string) ($this->email ?? ''));

        return $enterpriseEmail !== '' && filter_var($enterpriseEmail, FILTER_VALIDATE_EMAIL)
            ? $enterpriseEmail
            : null;
    }

    public function getStatusLabelAttribute()
    {
        if ($this->status)
        {
            return '<span class="badge rounded-pill '.$this->status->label_class.'">'.$this->status->name.'</span>';
        }

        return '<span class="badge rounded-pill bg-label-secondary">Unknown</span>';
    }

    public static function getContactStats($teamId)
    {
        $statusLabels = [
            1 => 'Leads',
            2 => 'FollowUp',
            6 => 'Clients',
            7 => 'Finished',
        ];

        // Optimize: Use database aggregation instead of loading all records
        $contactStats = self::where('team_id', $teamId)
            ->whereIn('status_id', array_keys($statusLabels))
            ->selectRaw('status_id, COUNT(*) as count')
            ->groupBy('status_id')
            ->pluck('count', 'status_id');

        $totalContacts = $contactStats->sum();

        $data = ['totalContacts' => $totalContacts];
        foreach ($statusLabels as $statusId => $label)
        {
            $count = $contactStats[$statusId] ?? 0;
            $percentage = $totalContacts > 0 ? round(($count / $totalContacts) * 100, 2) : 0;
            $data["total$label"] = $count;
            $data[lcfirst($label).'Percentage'] = $percentage;
        }

        $defaultData = [
            'totalContacts' => 0,
            'totalLeads' => 0,
            'leadsPercentage' => 0,
            'totalClients' => 0,
            'clientsPercentage' => 0,
            'totalFollowUp' => 0,
            'followUpPercentage' => 0,
            'totalFinished' => 0,
            'finishedPercentage' => 0,
        ];

        $finalData = array_merge($defaultData, $data);

        return $finalData;
    }

    /**
     * Get the Stripe customer ID
     */
    public function getStripeCustomerId()
    {
        if ($this->code_type === 'stripe_customer' && filled($this->code))
        {
            return $this->code;
        }

        // Legacy rows / schemas without code_type store cus_* in code.
        if (is_string($this->code) && str_starts_with($this->code, 'cus_'))
        {
            return $this->code;
        }

        return null;
    }

    /**
     * Set the Stripe customer ID
     */
    public function setStripeCustomerId($customerId)
    {
        $this->code = $customerId;
        if (\Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'code_type'))
        {
            $this->code_type = 'stripe_customer';
        }

        return $this;
    }

    public function scopeActiveClients($query)
    {
        return $query->where('status_id', 2);
    }

    /**
     * Bank-statement concept aliases used to match extract lines without AI.
     * Stored in data.bank_aliases as a list of strings (e.g. "tj-web*network solutions").
     *
     * @return list<string>
     */
    public function bankAliases(): array
    {
        $raw = data_get($this->data, 'bank_aliases', []);

        if (is_string($raw))
        {
            $raw = preg_split('/[\n,;]+/', $raw) ?: [];
        }

        if (! is_array($raw) && ! $raw instanceof \Traversable)
        {
            return [];
        }

        $aliases = [];

        foreach ($raw as $alias)
        {
            $value = trim((string) $alias);

            if ($value !== '')
            {
                $aliases[] = $value;
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * Preferred payment remarks when linking a bank statement line to this enterprise.
     */
    public function bankRemarks(): ?string
    {
        $value = trim((string) data_get($this->data, 'bank_remarks', ''));

        return $value !== '' ? $value : null;
    }
}
