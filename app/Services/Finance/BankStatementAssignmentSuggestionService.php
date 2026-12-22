<?php

namespace App\Services\Finance;

use App\Models\BankStatementLine;
use App\Models\PaymentAccount;
use App\Support\AiTasks;
use Illuminate\Support\Facades\Log;

use function Laravel\Ai\agent;

class BankStatementAssignmentSuggestionService
{
    private const AI_INSTRUCTIONS = <<<'PROMPT'
You match one bank-statement movement to the single best open invoice.
Prefer the enterprise name that appears in the transfer text, then the closest invoice date, then the amount.
Return ONLY valid JSON:
{"invoice_id": 123, "reason": "short explanation in Spanish"}
PROMPT;

    public function __construct(
        private readonly BankStatementInvoiceCandidateService $invoiceCandidateService,
    ) {}

    /**
     * @return array{
     *     operation: string,
     *     amount: float,
     *     suggested_invoice_id: int|null,
     *     suggested_invoice_number: string|null,
     *     suggested_remarks: string|null,
     *     suggested_kind: string|null,
     *     suggested_transfer_account_id: int|null,
     *     suggested_transfer_account_name: string|null,
     *     suggestion_reason: string|null,
     *     amount_exact: bool,
     *     preselect_invoice: bool,
     *     invoices: list<array<string, mixed>>
     * }
     */
    public function candidatesForLine(
        BankStatementLine $line,
        int $teamId,
        string $search = '',
        ?int $accountId = null,
        bool $persist = false,
        bool $force = false,
    ): array {
        if (! $force && $search === '' && $line->hasStoredSuggestion())
        {
            return $line->suggestion_payload;
        }

        $payload = $this->invoiceCandidateService->candidatesForLine($line, $teamId, $search);
        $payload['suggested_kind'] = $payload['suggested_invoice_id'] ? 'invoice' : null;
        $payload['suggested_transfer_account_id'] = null;
        $payload['suggested_transfer_account_name'] = null;
        $payload['suggestion_reason'] = $payload['interpretation']
            ?? ($payload['suggested_invoice_id'] ? __('Sugerido por empresa, importe o fecha.') : null);

        $transfer = $this->suggestProcessorTransfer($line, $teamId, $accountId);
        if ($transfer !== null)
        {
            $payload['suggested_invoice_id'] = null;
            $payload['suggested_kind'] = 'transfer';
            $payload['suggested_transfer_account_id'] = $transfer['account_id'];
            $payload['suggested_transfer_account_name'] = $transfer['account_name'];
            $payload['suggestion_reason'] = $transfer['reason'];
            $payload['preselect_invoice'] = false;
            $payload['amount_exact'] = false;

            return $this->persistSuggestion($line, $payload, $search, $persist);
        }

        if ($search === '' && $this->aiEnabled() && $payload['suggested_invoice_id'] === null)
        {
            $aiPick = $this->suggestInvoiceWithAi($line, $payload['invoices']);
            if ($aiPick !== null)
            {
                $payload['suggested_invoice_id'] = $aiPick['invoice_id'];
                $payload['suggested_kind'] = 'invoice';
                $payload['suggestion_reason'] = $aiPick['reason'];
                $payload['preselect_invoice'] = false;
            }
        }

        return $this->persistSuggestion($line, $payload, $search, $persist);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function persistSuggestion(BankStatementLine $line, array $payload, string $search, bool $persist): array
    {
        if (! $persist || $search !== '')
        {
            return $payload;
        }

        $line->forceFill([
            'suggestion_processed_at' => now(),
            'suggestion_payload' => $payload,
        ])->save();

        return $payload;
    }

    /**
     * @return array{account_id: int, account_name: string, reason: string}|null
     */
    private function suggestProcessorTransfer(BankStatementLine $line, int $teamId, ?int $accountId): ?array
    {
        if ((float) $line->amount <= 0)
        {
            return null;
        }

        $haystack = mb_strtolower(trim(implode(' ', array_filter([
            (string) $line->reference,
            (string) $line->description,
            (string) $line->payer_name,
        ]))));

        $processor = null;
        if (str_contains($haystack, 'stripe'))
        {
            $processor = 'stripe';
        } elseif (str_contains($haystack, 'mercado pago') || str_contains($haystack, 'mercadopago'))
        {
            $processor = 'mercado';
        }

        if ($processor === null)
        {
            return null;
        }

        $currentAccountId = $accountId ?? (int) ($line->payment_account_id ?? 0);
        $account = PaymentAccount::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('status', 1)
            ->when($currentAccountId > 0, fn ($query) => $query->where('id', '!=', $currentAccountId))
            ->orderBy('id')
            ->get(['id', 'name', 'code'])
            ->first(function (PaymentAccount $account) use ($processor): bool
            {
                $label = mb_strtolower(trim($account->name.' '.$account->code));

                return $processor === 'stripe'
                    ? str_contains($label, 'stripe')
                    : str_contains($label, 'mercado');
            });

        if (! $account instanceof PaymentAccount)
        {
            return null;
        }

        return [
            'account_id' => (int) $account->id,
            'account_name' => (string) $account->name,
            'reason' => __('Retiro de :processor hacia esta cuenta.', [
                'processor' => $processor === 'stripe' ? 'Stripe' : 'Mercado Pago',
            ]),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $invoices
     * @return array{invoice_id: int, reason: string}|null
     */
    private function suggestInvoiceWithAi(BankStatementLine $line, array $invoices): ?array
    {
        $candidates = collect($invoices)
            ->filter(fn (array $invoice): bool => (int) ($invoice['match_score'] ?? 0) > 0)
            ->take(6)
            ->values();

        if ($candidates->count() < 2)
        {
            return null;
        }

        try
        {
            $payload = [
                'movement' => [
                    'amount' => abs((float) $line->amount),
                    'currency' => strtoupper((string) $line->currency),
                    'date' => $line->occurred_at?->toDateString(),
                    'text' => trim(implode(' ', array_filter([
                        (string) $line->reference,
                        (string) $line->description,
                        (string) $line->payer_name,
                    ]))),
                ],
                'candidates' => $candidates->map(fn (array $invoice): array => [
                    'invoice_id' => (int) $invoice['id'],
                    'number' => (string) ($invoice['number'] ?? ''),
                    'enterprise' => (string) ($invoice['enterprise_name'] ?? ''),
                    'balance' => (float) ($invoice['balance'] ?? 0),
                    'date' => $invoice['date'] ?? null,
                ])->all(),
            ];

            $response = agent(
                instructions: self::AI_INSTRUCTIONS,
                messages: [],
                tools: [],
            )->prompt(
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                [],
                provider: AiTasks::provider('summary'),
                model: AiTasks::model('summary'),
            );

            $decoded = json_decode((string) ($response->text ?? ''), true);
            if (! is_array($decoded) && preg_match('/\{.*\}/s', (string) ($response->text ?? ''), $matches) === 1)
            {
                $decoded = json_decode($matches[0], true);
            }

            if (! is_array($decoded))
            {
                return null;
            }

            $invoiceId = (int) ($decoded['invoice_id'] ?? 0);
            $known = $candidates->contains(fn (array $invoice): bool => (int) $invoice['id'] === $invoiceId);
            if (! $known)
            {
                return null;
            }

            $reason = trim((string) ($decoded['reason'] ?? ''));

            return [
                'invoice_id' => $invoiceId,
                'reason' => $reason !== '' ? $reason : __('Sugerido por IA.'),
            ];
        } catch (\Throwable $exception)
        {
            Log::warning('Bank statement AI assignment suggestion failed', [
                'line_id' => $line->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function aiEnabled(): bool
    {
        return (bool) config('services.payment_assignment.ai_suggestions');
    }
}
