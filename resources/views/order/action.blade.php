{{-- Action column template for DataTables --}}
<div class="d-flex justify-content-center align-items-center gap-2">
	@can('order.show')
		<a href="{{ route('order.show', $order->id) }}" class="text-body">
			<i class="ti ti-eye ti-sm"></i>
		</a>
	@endcan

	@if ($order->contact && $order->contact->chatIndexUrl() && (auth()->user()->can('chat.list') || auth()->user()->hasAnyRole(['admin', 'collaborator', 'developer', 'technical'])))
		<a href="{{ $order->contact->chatIndexUrl() }}" class="text-body" title="{{ __('Chat') }}">
			<i class="ti ti-message-chatbot ti-sm"></i>
		</a>
	@endif
	
	@can('order.edit')
		<a href="{{ route('order.edit', $order->id) }}" class="text-body">
			<i class="ti ti-edit ti-sm"></i>
		</a>
	@endcan

	@isset($order->has_review_pin)
		<x-review-pin :target="$order" :pinned="$order->has_review_pin" />
	@endisset

	@can('order.destroy')
		<a href="#" class="text-danger" onclick="deleteOrder({{ $order->id }}, this)">
			<i class="ti ti-trash ti-sm"></i>
		</a>
	@endcan
</div>

