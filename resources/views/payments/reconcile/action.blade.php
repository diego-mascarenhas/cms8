@php
    /** @var \App\Models\PaymentSync $sync */
    /** @var array<string, mixed>|null $suggestion */
    /** @var \App\Models\Payment|null $payment */
    /** @var \App\Models\BankStatementLine|null $statementLine */
    $canAcceptSuggestion = $status === 'suggestion' && is_array($suggestion);
    $isMismatch = $status === 'mismatch';
    $canAssignManually = in_array($status, ['pending', 'suggestion', 'mismatch'], true);
@endphp
<div class="d-inline-flex flex-nowrap justify-content-center align-items-center gap-2">
    <span class="w-px-20 flex-shrink-0">
        @if ($canAcceptSuggestion)
            <form method="POST" action="{{ route('payments.reconcile.accept') }}" class="d-inline">
                @csrf
                <input type="hidden" name="sync_id" value="{{ $sync->id }}">
                <input type="hidden" name="enterprise_id" value="{{ $suggestion['enterprise_id'] ?? '' }}">
                @foreach (($suggestion['invoice_ids'] ?? []) as $invoiceId)
                    <input type="hidden" name="invoice_ids[]" value="{{ $invoiceId }}">
                @endforeach
                <button type="submit" class="btn btn-link text-success p-0" title="{{ __('payment_sync.reconcile.accept') }}">
                    <i class="ti ti-check ti-sm"></i>
                </button>
            </form>
        @elseif ($isMismatch)
            <form method="POST" action="{{ route('payments.reconcile.dismiss') }}" class="d-inline">
                @csrf
                <input type="hidden" name="sync_id" value="{{ $sync->id }}">
                <input type="hidden" name="statement_line_id" value="{{ $statementLine?->id }}">
                <button type="submit" class="btn btn-link text-success p-0" title="{{ __('payment_sync.reconcile.dismiss') }}">
                    <i class="ti ti-check ti-sm"></i>
                </button>
            </form>
        @endif
    </span>

    <span class="w-px-20 flex-shrink-0">
        @if ($isMismatch)
            <form method="POST" action="{{ route('payments.reconcile.undo') }}" class="d-inline">
                @csrf
                <input type="hidden" name="sync_id" value="{{ $sync->id }}">
                <button type="submit" class="btn btn-link text-danger p-0" title="{{ __('payment_sync.reconcile.undo') }}">
                    <i class="ti ti-arrow-back-up ti-sm"></i>
                </button>
            </form>
        @endif
    </span>

    <span class="w-px-20 flex-shrink-0">
        @if ($canAssignManually)
            <a
                href="{{ route('payments.syncs.mercadopago.assign', ['sync' => $sync->id, 'enterprise_id' => $suggestion['enterprise_id'] ?? $payment?->enterprise_id]) }}"
                class="text-body"
                title="{{ __('payment_sync.reconcile.open_manual') }}"
            >
                <i class="ti ti-edit ti-sm"></i>
            </a>
        @endif
    </span>

    <span class="w-px-20 flex-shrink-0">
        @if ($payment?->invoice_id)
            <a
                href="{{ route('invoice.show', $payment->invoice_id) }}"
                class="text-body"
                title="{{ __('payment_sync.mercadopago.auto_assign.view_invoice') }}"
            >
                <i class="ti ti-file-invoice ti-sm"></i>
            </a>
        @endif
    </span>
</div>
