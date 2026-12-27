<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Throwable;

class StripeInvoiceDraftFinalizeService
{
    public function __construct(
        private readonly StripeInvoiceDraftDiscardService $discardService,
        private readonly StripeInvoiceSyncUpserter $syncUpserter,
        private readonly StripeInvoiceCoreImportService $importService,
    ) {}

    public function canFinalize(User $user, Invoice $invoice): bool
    {
        return $this->discardService->canDiscard($user, $invoice);
    }

    /**
     * Finalize a Stripe draft, attempt collection, and sync the local invoice.
     *
     * @throws ValidationException
     */
    public function finalize(User $user, Invoice $invoice): Invoice
    {
        if (! $this->canFinalize($user, $invoice))
        {
            throw ValidationException::withMessages([
                'invoice' => [__('Only the team owner can create invoices from Stripe drafts.')],
            ]);
        }

        $stripeInvoiceId = $this->discardService->stripeInvoiceId($invoice);
        if ($stripeInvoiceId === null)
        {
            throw ValidationException::withMessages([
                'invoice' => [__('This invoice is not a Stripe draft.')],
            ]);
        }

        $client = $this->stripeClientFor($invoice, $stripeInvoiceId);

        try
        {
            $stripeInvoice = $client->invoices->retrieve($stripeInvoiceId, [
                'expand' => ['customer', 'subscription'],
            ]);

            if ((string) ($stripeInvoice->status ?? '') === 'draft')
            {
                $stripeInvoice = $client->invoices->finalizeInvoice($stripeInvoiceId);
            }

            if ((string) ($stripeInvoice->status ?? '') !== 'paid')
            {
                try
                {
                    $stripeInvoice = $client->invoices->pay($stripeInvoiceId);
                } catch (ApiErrorException $payError)
                {
                    Log::warning('Stripe draft finalized but automatic charge failed', [
                        'invoice_id' => $invoice->id,
                        'stripe_invoice_id' => $stripeInvoiceId,
                        'message' => $payError->getMessage(),
                    ]);

                    $stripeInvoice = $client->invoices->retrieve($stripeInvoiceId, [
                        'expand' => ['customer', 'subscription'],
                    ]);
                }
            }
        } catch (ValidationException $exception)
        {
            throw $exception;
        } catch (ApiErrorException $exception)
        {
            throw ValidationException::withMessages([
                'invoice' => [__('Could not create the invoice from the draft: :message', [
                    'message' => $exception->getMessage(),
                ])],
            ]);
        } catch (Throwable $exception)
        {
            throw ValidationException::withMessages([
                'invoice' => [__('Could not create the invoice from the draft: :message', [
                    'message' => $exception->getMessage(),
                ])],
            ]);
        }

        $payload = $this->payloadFromStripeInvoice($stripeInvoice);
        $sync = $this->syncUpserter->upsertFromPayload((int) $invoice->team_id, $payload);

        if ($sync instanceof InvoiceSync)
        {
            $imported = $this->importService->importFromSyncRow(
                $sync,
                forceEnterpriseId: $invoice->enterprise_id ? (int) $invoice->enterprise_id : null,
            );

            if ($imported instanceof Invoice)
            {
                $invoice = $imported;
            }
        }

        TeamUsageInvoice::query()
            ->where('stripe_invoice_id', $stripeInvoiceId)
            ->update([
                'status' => $this->statusFromStripeInvoice($stripeInvoice),
            ]);

        return $invoice->fresh(['enterprise', 'currency', 'stripeInvoiceSync', 'items']) ?? $invoice;
    }

    private function stripeClientFor(Invoice $invoice, string $stripeInvoiceId): StripeClient
    {
        $secret = $this->isUsageDraft($stripeInvoiceId)
            ? trim((string) config('cashier.secret'))
            : $this->resolveStripeSecret($invoice);

        if ($secret === '')
        {
            throw ValidationException::withMessages([
                'invoice' => [__('Stripe is not configured for this team.')],
            ]);
        }

        return $this->makeClient($secret);
    }

    private function isUsageDraft(string $stripeInvoiceId): bool
    {
        try
        {
            return TeamUsageInvoice::query()
                ->where('stripe_invoice_id', $stripeInvoiceId)
                ->exists();
        } catch (Throwable)
        {
            return false;
        }
    }

    private function resolveStripeSecret(Invoice $invoice): string
    {
        $team = Team::query()->find($invoice->team_id);
        if ($team instanceof Team)
        {
            $teamSecret = trim((string) $team->getSetting('stripe_secret'));
            if ($teamSecret !== '')
            {
                return $teamSecret;
            }
        }

        return trim((string) config('cashier.secret'));
    }

    protected function makeClient(string $secret): StripeClient
    {
        return new StripeClient($secret);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFromStripeInvoice(object $stripeInvoice): array
    {
        if (method_exists($stripeInvoice, 'toArray'))
        {
            /** @var array<string, mixed> $payload */
            $payload = $stripeInvoice->toArray();

            return $payload;
        }

        return (array) $stripeInvoice;
    }

    private function statusFromStripeInvoice(object $stripeInvoice): string
    {
        return match ((string) ($stripeInvoice->status ?? ''))
        {
            'paid' => TeamUsageInvoice::STATUS_PAID,
            'uncollectible' => TeamUsageInvoice::STATUS_UNCOLLECTIBLE,
            'open' => TeamUsageInvoice::STATUS_OPEN,
            default => TeamUsageInvoice::STATUS_DRAFT,
        };
    }
}
