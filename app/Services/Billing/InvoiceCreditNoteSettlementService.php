<?php

namespace App\Services\Billing;

use App\Models\Invoice;

class InvoiceCreditNoteSettlementService
{
    /**
     * Apply related credit notes to the original invoice collection state.
     * Issued number, date, totals, and lines stay unchanged.
     */
    public function settleOriginal(Invoice $original): Invoice
    {
        if ($original->isCreditNote())
        {
            return $original;
        }

        if (in_array((int) $original->status, [3, 7, 9], true))
        {
            return $original;
        }

        $credited = $original->relatedCreditNoteTotal();
        if ($credited <= 0)
        {
            return $original;
        }

        $total = round((float) $original->total_amount, 2);
        $currentBalance = round((float) $original->balance, 2);

        if ($total > 0 && $credited + 0.009 >= $total)
        {
            if ((int) $original->status !== 6 || $currentBalance > 0)
            {
                $original->status = 6;
                $original->balance = 0;
                $original->save();
            }

            return $original->fresh() ?? $original;
        }

        $unpaidAndUnsettled = $currentBalance > 0 && abs($currentBalance - $total) < 0.01;
        if (! $unpaidAndUnsettled || (int) $original->status === 6)
        {
            return $original;
        }

        $original->balance = max(0, round($total - $credited, 2));
        $original->save();

        return $original->fresh() ?? $original;
    }

    /**
     * @return array{matched: int, updated: int}
     */
    public function settleExisting(?int $teamId = null, bool $dryRun = false): array
    {
        $matched = 0;
        $updated = 0;

        $creditNotes = Invoice::withoutGlobalScopes()
            ->where(function ($query): void
            {
                $query->where('type_id', 2)
                    ->orWhere('source_reference_id', 'like', 'cn_%')
                    ->orWhere('status', 4);
            })
            ->when($teamId, fn ($query) => $query->where('team_id', $teamId))
            ->orderBy('id')
            ->get();

        $originals = [];

        foreach ($creditNotes as $creditNote)
        {
            if (! $creditNote instanceof Invoice)
            {
                continue;
            }

            $original = $creditNote->originalInvoice();
            if (! $original instanceof Invoice)
            {
                continue;
            }

            $originals[$original->id] = $original;
        }

        foreach ($originals as $original)
        {
            $beforeStatus = (int) $original->status;
            $beforeBalance = round((float) $original->balance, 2);
            $matched++;

            if ($dryRun)
            {
                $credited = $original->relatedCreditNoteTotal();
                $total = round((float) $original->total_amount, 2);
                $wouldFullyCredit = $credited > 0 && $total > 0 && $credited + 0.009 >= $total
                    && ($beforeStatus !== 6 || $beforeBalance > 0);
                $wouldReduceBalance = $credited > 0
                    && $credited + 0.009 < $total
                    && $beforeBalance > 0
                    && abs($beforeBalance - $total) < 0.01;
                if ($wouldFullyCredit || $wouldReduceBalance)
                {
                    $updated++;
                }

                continue;
            }

            $settled = $this->settleOriginal($original);
            if ((int) $settled->status !== $beforeStatus || round((float) $settled->balance, 2) !== $beforeBalance)
            {
                $updated++;
            }
        }

        return [
            'matched' => $matched,
            'updated' => $updated,
        ];
    }
}
