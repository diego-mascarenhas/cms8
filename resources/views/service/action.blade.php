<div class="d-flex justify-content-center align-items-center gap-2">
    <span class="d-inline-flex justify-content-center align-items-center" style="width:1.25rem">
        @if (! empty($enterpriseId))
            <a href="{{ route('client.show', $enterpriseId) }}" class="text-body" title="{{ $enterpriseName }}">
                <i class="ti ti-building ti-sm"></i>
            </a>
        @endif
    </span>
    @role('admin|collaborator|client')
        <a href="{{ route('service.show', $id) }}" class="text-body"><i class="ti ti-eye ti-sm"></i></a>
    @endrole
    @role('admin|collaborator')
        @if (! empty($subscription_id) && empty($subscriptionAlreadyLinked))
            <a
                href="{{ route('subscription.stripe-link-client', ['stripeSubscription' => $subscription_id]) }}"
                class="text-primary"
                title="{{ __('stripe_subscription.link.title') }}"
            >
                <i class="ti ti-link ti-sm"></i>
            </a>
        @endif
        @if (empty($subscription_id))
            <a href="{{ route('service.edit', $id) }}" class="text-body"><i class="ti ti-edit ti-sm"></i></a>
        @endif
    @endrole
    {{-- @role('admin')
    <a href="#" class="text-danger" onclick="deleteRecord({{ $id }}, this)"><i class="ti ti-trash ti-sm"></i></a>
    @endrole --}}
</div>
