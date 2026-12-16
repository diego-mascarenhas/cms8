{{-- Action column template for Invoice DataTables --}}
<div class="d-flex justify-content-center align-items-center gap-2">
    @if ($invoice->enterprise)
        <a href="{{ route('client.show', $invoice->enterprise->id) }}" class="text-body" title="{{ $invoice->enterprise->name }}">
            <i class="ti ti-building ti-sm"></i>
        </a>
    @elseif(auth()->user()?->hasAnyRole(['admin', 'collaborator']))
        <a href="{{ route('invoice.link-enterprise', $invoice->id) }}" class="text-body" title="{{ __('invoice_enterprise.link.action_title') }}">
            <i class="ti ti-link ti-sm"></i>
        </a>
    @endif

    @role('admin')
        <a href="{{ route('invoice.show', $invoice->id) }}" class="text-body" title="{{ __('View details') }}">
            <i class="ti ti-eye ti-sm"></i>
        </a>
    @endrole
    @isset($invoice->has_review_pin)
        <x-review-pin :target="$invoice" :pinned="$invoice->has_review_pin" />
    @endisset
</div>
