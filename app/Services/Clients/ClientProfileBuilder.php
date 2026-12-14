<?php

namespace App\Services\Clients;

use App\Helpers\PhoneHelper;
use App\Models\Contact;
use App\Models\Country;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Services\InboxContactAccessService;
use App\Services\Stripe\CustomerInvoiceDisputeReader;
use App\Services\Stripe\CustomerPaymentMethodReader;
use App\Services\Stripe\SubscriptionScheduleReader;
use App\Support\ClientHeadlineMetrics;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ClientProfileBuilder
{
    public function __construct(
        private CustomerPaymentMethodReader $paymentMethods,
        private SubscriptionScheduleReader $schedules,
        private CustomerInvoiceDisputeReader $disputes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Enterprise $client): array
    {
        $client->load([
            'enterpriseBillingAddresses.taxStatusType',
            'contacts',
            'projects.responsible',
            'projects.status',
            'services.currency',
            'services.category',
            'invoices.currency',
            'invoices.stripeInvoiceSync',
        ]);

        $subscriptions = $this->subscriptions($client);
        $services = $client->services
            ->filter(fn (Service $service): bool => $service->subscription_id === null)
            ->sortBy('id')
            ->values();
        $invoices = $client->invoices->sort(function (Invoice $left, Invoice $right): int
        {
            $byPriority = $left->listStatusSortPriority() <=> $right->listStatusSortPriority();
            if ($byPriority !== 0)
            {
                return $byPriority;
            }

            $byDate = strcmp((string) ($right->date ?? ''), (string) ($left->date ?? ''));
            if ($byDate !== 0)
            {
                return $byDate;
            }

            return $right->id <=> $left->id;
        })->values();
        $paymentCard = $this->paymentMethods->forCustomer($client->team, (string) $client->code);
        $disputes = $this->disputes->forCustomer($client->team, (string) $client->code);
        $closed = ProjectStatus::closedStatusIds();
        $activeProjects = $client->projects
            ->filter(fn (Project $project): bool => ! in_array($project->status_id, $closed, true))
            ->sortByDesc('id')
            ->values();
        $pastProjects = $client->projects
            ->filter(fn (Project $project): bool => in_array($project->status_id, $closed, true))
            ->sortByDesc('id')
            ->values();

        return [
            'id' => $client->id,
            'name' => $client->name,
            'style_guide' => trim((string) data_get($client->data, 'style_guide')),
            'archived' => $client->trashed(),
            'headline' => ClientHeadlineMetrics::cards($invoices, $subscriptions, $paymentCard),
            'billing' => $this->billingRows($client, $subscriptions),
            'contacts' => $client->contacts->sortBy('name')->values()->map(function (Contact $contact) use ($client): array
            {
                $role = trim((string) ($contact->pivot->position ?? ''));
                $phone = PhoneHelper::formatForDisplayReadable($contact->phone);

                return [
                    'id' => $contact->id,
                    'name' => trim($contact->name.' '.($contact->surname ?? '')),
                    'role' => $role !== '' ? $role : null,
                    'email' => (string) ($contact->email ?? ''),
                    'phone' => $phone ?? '',
                    'avatar_url' => $contact->avatarUrl(40),
                    'access' => app(InboxContactAccessService::class)->presentForContact($client->team, $contact),
                ];
            })->all(),
            'subscriptions' => $subscriptions->map(fn (ServiceSync $sync): array => $this->subscriptionRow($sync))->all(),
            'services' => $services->map(fn (Service $service): array => $this->serviceRow($service))->all(),
            'invoices' => $invoices->map(fn (Invoice $invoice): array => $this->invoiceRow($invoice, $disputes))->all(),
            'invoice_balance' => number_format((float) $client->invoices->sum('balance'), 2, ',', '.'),
            'projects' => [
                'active' => $activeProjects->map(fn (Project $project): array => $this->projectRow($project, false))->all(),
                'past' => $pastProjects->take(6)->map(fn (Project $project): array => $this->projectRow($project, true))->all(),
                'past_total' => $pastProjects->count(),
            ],
        ];
    }

    /**
     * @return Collection<int, ServiceSync>
     */
    private function subscriptions(Enterprise $client): Collection
    {
        if (! filled($client->code))
        {
            return collect();
        }

        return $client->serviceSyncs()->get()
            ->concat($this->schedules->upcomingForCustomer($client->team, (string) $client->code))
            ->unique('stripe_id')
            ->sortBy(function (ServiceSync $sync): array
            {
                $rank = [
                    'past_due' => 1,
                    'unpaid' => 2,
                    'incomplete' => 3,
                    'incomplete_expired' => 4,
                    'trialing' => 5,
                    'active' => 6,
                    'not_started' => 7,
                    'paused' => 8,
                    'canceled' => 9,
                ];

                return [
                    $rank[strtolower(trim((string) $sync->status))] ?? 99,
                    $sync->clientFacingName(),
                ];
            })
            ->values();
    }

    /**
     * @param  Collection<int, ServiceSync>  $subscriptions
     * @return list<array{name: string, email: string, phone: string, tax_id: string, tax_status: string, country: string, active: bool}>
     */
    private function billingRows(Enterprise $client, Collection $subscriptions): array
    {
        $fallback = trim((string) $client->country);
        if ($fallback === '')
        {
            $fallback = $subscriptions
                ->map(fn (ServiceSync $sync): string => trim((string) $sync->customer_country))
                ->first(fn (string $code): bool => $code !== '') ?? '';
        }

        $rows = $client->enterpriseBillingAddresses
            ->sortByDesc('status')
            ->values()
            ->map(fn (EnterpriseBillingAddress $billing): array => [
                'name' => (string) $billing->name,
                'email' => '',
                'phone' => '',
                'tax_id' => (string) ($billing->identification_number ?? ''),
                'tax_status' => (string) ($billing->taxStatusType?->label() ?? ''),
                'country' => $billing->countryLabel($fallback),
                'active' => (int) $billing->status === 1,
            ])
            ->all();

        if ($rows !== [])
        {
            return $rows;
        }

        $configured = $this->stripeCustomerBilling($client);

        return $configured === null ? [] : [$configured];
    }

    /**
     * Stripe customer details already stored on the subscription sync.
     *
     * @return array{name: string, email: string, phone: string, tax_id: string, tax_status: string, country: string, active: bool}|null
     */
    private function stripeCustomerBilling(Enterprise $client): ?array
    {
        if (! filled($client->code))
        {
            return null;
        }

        $sync = $client->serviceSyncs()->orderByDesc('last_synced_at')->orderByDesc('id')->first();
        if (! $sync)
        {
            return null;
        }

        $payload = is_array($sync->raw_payload) ? $sync->raw_payload : [];
        $name = trim((string) $sync->customer_name);
        $email = trim((string) $sync->customer_email);
        $taxId = trim((string) $sync->customer_tax_id);
        $phone = trim((string) (data_get($payload, 'customer.phone') ?: data_get($payload, 'latest_invoice.customer_phone')));
        $countryCode = trim((string) ($sync->customer_country ?: data_get($payload, 'customer.address.country')));
        $exempt = strtolower(trim((string) (data_get($payload, 'customer.tax_exempt') ?: data_get($payload, 'latest_invoice.customer_tax_exempt'))));

        if ($name === '' && $email === '' && $taxId === '' && $phone === '' && $countryCode === '')
        {
            return null;
        }

        $taxStatus = match ($exempt)
        {
            'exempt' => __('tax_status.Exempt from tax'),
            'reverse' => 'Inversión del sujeto pasivo',
            default => '',
        };

        return [
            'name' => $name,
            'email' => $email,
            'phone' => PhoneHelper::formatForDisplayReadable($phone) ?? '',
            'tax_id' => $taxId,
            'tax_status' => $taxStatus === 'tax_status.Exempt from tax' ? 'Exento de impuestos' : $taxStatus,
            'country' => $this->countryName($countryCode),
            'active' => true,
        ];
    }

    private function countryName(string $code): string
    {
        $code = trim($code);
        if ($code === '')
        {
            return '';
        }

        $match = Country::query()
            ->whereIn('code', array_unique([$code, strtoupper($code), strtolower($code)]))
            ->value('name');

        return is_string($match) && $match !== '' ? $match : $code;
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionRow(ServiceSync $sync): array
    {
        $status = $this->badgeParts($sync->status_badge);
        $next = $sync->current_period_end;

        return [
            'id' => $sync->id,
            'name' => $sync->clientFacingName(),
            'amount' => $sync->amount_total !== null
                ? number_format((float) $sync->amount_total, 2, ',', '.').' '.strtoupper((string) $sync->price_currency)
                : '',
            'discount' => $sync->clientDiscountLabel(),
            'frequency' => $sync->clientFrequencyLabel(),
            'next' => $next instanceof Carbon ? $next->timezone('Europe/Madrid')->format('d/m/Y') : '',
            'payment_method' => $sync->clientPaymentMethodLabel(),
            'status' => $status['label'],
            'status_tone' => $status['tone'],
            'hosting' => $this->cpanelHosting($sync->clientFacingName()),
        ];
    }

    /**
     * cPanel account behind a hosting plan. Both Axis and the client portal open this detail.
     *
     * @return array{id: int, domain: string, control_panel: string}|null
     */
    private function cpanelHosting(string $name): ?array
    {
        if (preg_match('/\b((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,})\b/i', $name, $matches) !== 1)
        {
            return null;
        }

        $domain = Domain::query()
            ->with('server')
            ->whereRaw('LOWER(domain) = ?', [strtolower($matches[1])])
            ->first();

        if ($domain?->server?->control_panel !== 'cpanel')
        {
            return null;
        }

        return [
            'id' => (int) $domain->id,
            'domain' => (string) $domain->domain,
            'control_panel' => 'cpanel',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceRow(Service $service): array
    {
        $status = $this->badgeParts((string) $service->status_label);
        $frequency = (int) ($service->frequency ?? 1);
        $currency = $service->currency;
        $code = (string) ($currency?->code ?? $currency?->symbol ?? '');
        $next = $service->next_billing;

        return [
            'id' => $service->id,
            'description' => (string) ($service->description ?: ($service->service_name ?? '')),
            'plan' => (string) ($service->category?->name ?? ''),
            'amount' => $service->price !== null && (float) $service->price !== 0.0
                ? number_format((float) $service->price, 2, ',', '.').' '.$code
                : '',
            'frequency' => match ($frequency)
            {
                1 => 'Mensual',
                3 => 'Trimestral',
                6 => 'Semestral',
                12 => 'Anual',
                default => $frequency > 0 ? $frequency.' mes(es)' : '',
            },
            'next' => $next ? Carbon::parse($next)->format('d/m/Y') : '',
            'status' => $status['label'],
            'status_tone' => $status['tone'],
            'hosting' => $this->cpanelHosting(trim((string) ($service->description ?: $service->category?->name ?: ''))),
        ];
    }

    /**
     * @param  array<string, string>  $disputes
     * @return array<string, mixed>
     */
    private function invoiceRow(Invoice $invoice, array $disputes = []): array
    {
        $status = $this->badgeParts($invoice->status_badge);
        $externalId = trim((string) $invoice->source_reference_id);

        return [
            'id' => $invoice->id,
            'number' => (string) ($invoice->number ?? ''),
            'date' => $invoice->date ? Carbon::parse($invoice->date)->format('d/m/Y') : '',
            'due' => $invoice->due_date ? Carbon::parse($invoice->due_date)->format('d/m/Y') : '',
            'total' => number_format((float) ($invoice->total_amount ?? 0), 2, ',', '.').' '.$invoice->currency_code,
            'balance' => number_format((float) ($invoice->balance ?? 0), 2, ',', '.').' '.$invoice->currency_code,
            'status' => $status['label'],
            'status_tone' => $status['tone'],
            'dispute' => $externalId !== '' ? ($disputes[$externalId] ?? null) : null,
            'url' => $this->hostedInvoiceUrl($invoice),
        ];
    }

    private function hostedInvoiceUrl(Invoice $invoice): ?string
    {
        $url = trim((string) $invoice->stripeHostedInvoiceUrl());

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function projectRow(Project $project, bool $past): array
    {
        $from = $project->date_start
            ? Carbon::parse($project->date_start)
            : ($project->created_at ? Carbon::parse($project->created_at) : null);
        $to = $past
            ? ($project->date_end ? Carbon::parse($project->date_end) : ($project->updated_at ? Carbon::parse($project->updated_at) : null))
            : null;

        return [
            'id' => $project->id,
            'name' => (string) $project->name,
            'elapsed' => $from ? $from->locale('es')->diffForHumans($to ?? now(), ['syntax' => Carbon::DIFF_ABSOLUTE]) : '',
            'responsible' => (string) ($project->responsible?->name ?? ''),
            'end' => $project->date_end ? Carbon::parse($project->date_end)->format('d/m/Y') : '',
            'status' => (string) ($project->status->translated_name ?? ''),
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function badgeParts(string $html): array
    {
        $tone = 'secondary';
        if (preg_match('/bg-label-([a-z]+)/', $html, $match) === 1)
        {
            $tone = $match[1];
        }

        return [
            'label' => trim(html_entity_decode(strip_tags($html))),
            'tone' => $tone,
        ];
    }
}
