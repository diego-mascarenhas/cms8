<div class="d-flex justify-content-center align-items-center gap-2">
	@can('view', $product)
		<a href="{{ route('product.show', $product->id) }}" class="text-body" title="{{ __('View') }}">
			<i class="ti ti-eye ti-sm"></i>
		</a>
	@endcan

	@can('update', $product)
		<a href="{{ route('product.edit', $product->id) }}" class="text-body" title="{{ __('Edit') }}">
			<i class="ti ti-edit ti-sm"></i>
		</a>
	@endcan

	@isset($product->has_review_pin)
		<x-review-pin :target="$product" :pinned="$product->has_review_pin" />
	@endisset

	@can('delete', $product)
		<a href="#" class="text-danger" title="{{ __('Delete') }}" onclick="deleteProduct({{ $product->id }}); return false;">
			<i class="ti ti-trash ti-sm"></i>
		</a>
	@endcan
</div>

