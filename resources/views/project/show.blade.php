@extends('layouts/layoutMaster')

@section('title', $project->name)

@section('vendor-style')
	<link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}" />
	<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}" />
	<link rel="stylesheet" href="{{ asset('assets/vendor/libs/flatpickr/flatpickr.css') }}" />
	<link rel="stylesheet" href="{{ asset('assets/vendor/libs/toastr/toastr.css') }}" />
@endsection

@section('page-style')
	<style>
		.timeline-center::before {
			left: 50%;
			transform: translateX(-50%);
		}
		.timeline-center .timeline-item:nth-child(odd) .timeline-event {
			text-align: right;
		}
		.timeline-center .timeline-item:nth-child(odd) .timeline-point {
			left: 50%;
			transform: translateX(-50%);
		}
		.timeline-center .timeline-item:nth-child(even) .timeline-point {
			left: 50%;
			transform: translateX(-50%);
		}
		.project-stats .card {
			border: none;
			box-shadow: 0 2px 6px 0 rgba(67, 89, 113, 0.12);
			transition: transform 0.2s;
		}
		.project-stats .card:hover {
			transform: translateY(-2px);
		}
		.timeline-card {
			max-height: 600px;
			overflow-y: auto;
		}
		#project-collaborator-proformas .select2-container {
			width: 100% !important;
		}
		#project-collaborator-proformas .select2-container .select2-selection--single {
			height: 31px;
			border-color: var(--bs-border-color);
		}
		#project-collaborator-proformas .select2-container .select2-selection--single .select2-selection__rendered {
			line-height: 29px;
			padding-left: 0.75rem;
		}
		#project-collaborator-proformas .select2-container .select2-selection--single .select2-selection__arrow {
			height: 29px;
		}
	</style>
@endsection

@section('vendor-script')
	<script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
	<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
	<script src="{{ asset('assets/vendor/libs/flatpickr/flatpickr.js') }}"></script>
	<script src="{{ asset('assets/vendor/libs/toastr/toastr.js') }}"></script>
@endsection

@section('content')
	@php
		$quoteBudget = app(\App\Services\ProjectBudgetSpecService::class);
		$quoteCurrency = $quoteBudget->quoteCurrency($project);
		$formatProjectMoney = fn ($amount) => $quoteBudget->formatQuoteMoney($amount, $quoteCurrency);
		$quoteCurrencyUnit = match ($quoteCurrency) {
			'USD' => 'US$',
			'ARS' => 'ARS',
			default => '€',
		};
	@endphp
	<!-- Header -->
	<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
		<div class="d-flex flex-column justify-content-center">
			<h4 class="mb-1 mt-3"><span class="text-muted fw-light">{{ __('Projects') }}/</span> {{ $project->real_name ?? $project->name }}</h4>
			<p class="text-muted">{{ __('Created on :date', ['date' => \Carbon\Carbon::parse($project->created_at)->locale(app()->getLocale())->isoFormat('LL')]) }}</p>
		</div>
		<div class="d-flex flex-wrap justify-content-end align-content-center gap-3 ms-md-auto">
			<x-review-pin :target="$project" header />
			@can('update', $project)
				<a href="{{ route('project.edit', $project->id) }}" class="btn btn-primary waves-effect waves-light">
					<i class="ti ti-edit me-1"></i>{{ __('Edit') }}
				</a>
				<button type="button" class="btn btn-success waves-effect waves-light" data-bs-toggle="modal" data-bs-target="#projectParticipantsModal">
					<i class="ti ti-users me-1"></i>{{ __('Collaborators') }}
				</button>
				@if ($project->isBudgetContentLocked() && (int) $project->status_id !== \App\Models\ProjectStatus::STATUS_INVOICED)
					<button type="button" class="btn btn-outline-primary waves-effect waves-light" data-bs-toggle="modal" data-bs-target="#projectStatusModal">
						<i class="ti ti-exchange me-1"></i>{{ __('Change status') }}
					</button>
				@endif
			@endcan
			@if ($project->enterprise_id)
			<a href="{{ route('client.show', $project->enterprise_id) }}" class="btn btn-outline-primary waves-effect waves-light">
				<i class="ti ti-building me-1"></i>{{ __('Enterprise') }}
			</a>
			@endif
			@unless (auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
			<a href="{{ route('task.index', ['view' => 'kanban', 'project_id' => $project->id]) }}" class="btn btn-info waves-effect waves-light">
				<i class="ti ti-layout-kanban me-1"></i>{{ __('Board') }}
			</a>
			@endunless
			@if(data_get($project->data, 'budget_preview_token') && auth()->user()->can('manageBudget', $project))
				<a href="{{ route('project.budget-preview', ['token' => data_get($project->data, 'budget_preview_token'), 'report' => 1]) }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary waves-effect waves-light">
					<i class="ti ti-file-invoice me-1"></i>{{ __('Preview') }}
				</a>
			@endif
			@php
				$quoteRecipient = $project->quoteRecipientSummary();
				$canAuthorizeBudget = auth()->user()->hasRole('admin')
					&& (int) $project->status_id === \App\Models\ProjectStatus::STATUS_BUDGETED
					&& data_get($project->data, 'budget_preview_token')
					&& data_get($project->data, 'budget_client_response.status') !== 'accepted'
					&& $quoteRecipient !== null;
				$authorizeConfirm = $quoteRecipient
					? __('Mark as authorized and email the quote to :name (:email)?', ['name' => $quoteRecipient['name'], 'email' => $quoteRecipient['email']])
					: __('Mark as authorized and email the quote to the enterprise contact?');
				$resendConfirm = $quoteRecipient
					? __('Resend the quote email to :name (:email)?', ['name' => $quoteRecipient['name'], 'email' => $quoteRecipient['email']])
					: __('Resend the quote email to the enterprise contact?');
			@endphp
			@can('update', $project)
				@if ($canAuthorizeBudget)
					<form action="{{ route('project.authorize-budget', $project->id) }}" method="POST" class="d-inline">
						@csrf
						<button type="submit" class="btn btn-success waves-effect waves-light"
							onclick="return confirm(@json($authorizeConfirm))">
							<i class="ti ti-mail-forward me-1"></i>{{ __('Authorize quote') }}
						</button>
					</form>
				@elseif (auth()->user()->hasRole('admin')
					&& (int) $project->status_id === \App\Models\ProjectStatus::STATUS_AUTHORIZED
					&& data_get($project->data, 'budget_preview_token')
					&& data_get($project->data, 'budget_client_response.status') !== 'accepted'
					&& $quoteRecipient !== null)
					<form action="{{ route('project.authorize-budget', $project->id) }}" method="POST" class="d-inline">
						@csrf
						<button type="submit" class="btn btn-outline-success waves-effect waves-light"
							onclick="return confirm(@json($resendConfirm))">
							<i class="ti ti-mail-forward me-1"></i>{{ __('Resend quote email') }}
						</button>
					</form>
				@endif
			@endcan
			@role('admin|collaborator|developer|editor|technical')
				<a href="{{ route('project-list') }}" class="btn btn-label-secondary waves-effect waves-light"><i class="ti ti-arrow-left me-1"></i>{{ __('Back') }}</a>
			@endrole
		</div>
	</div>

@if (session('success'))
	<div class="alert alert-success alert-dismissible d-flex align-items-center" role="alert">
		<span class="alert-icon text-success me-2">
			<i class="ti ti-check ti-xs"></i>
		</span>
		{{ session('success') }}
		<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
	</div>
@endif
@if (session('error'))
	<div class="alert alert-danger alert-dismissible d-flex align-items-center" role="alert">
		<span class="alert-icon text-danger me-2">
			<i class="ti ti-ban ti-xs"></i>
		</span>
		{{ session('error') }}
		<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
	</div>
@endif

@php
	$depositAlreadyInvoiced = ! empty($depositInvoicePreview) && (bool) ($depositInvoicePreview['already_invoiced'] ?? false);
	$depositCtaStatuses = [
		\App\Models\ProjectStatus::STATUS_APPROVED,
		\App\Models\ProjectStatus::STATUS_IN_PROGRESS,
	];
	$showDepositAlreadyBanner = $depositAlreadyInvoiced
		&& (int) $project->status_id !== \App\Models\ProjectStatus::STATUS_INVOICED;
	$showDepositCta = ! empty($depositInvoicePreview)
		&& ! $depositAlreadyInvoiced
		&& in_array((int) $project->status_id, $depositCtaStatuses, true);
@endphp
@if ($showDepositAlreadyBanner || $showDepositCta)
	@php
		$formatDepositMoney = $formatProjectMoney;
	@endphp
	<div class="row mb-4">
		<div class="col-12">
			@if ($showDepositAlreadyBanner)
				<div class="alert alert-success mb-0" role="alert">
					<div class="d-flex align-items-center flex-wrap gap-2">
						<i class="ti ti-file-check ti-lg me-2 flex-shrink-0"></i>
						<div class="flex-grow-1 min-w-0">
							<span class="fw-medium d-block">{{ __('Deposit invoice already issued') }}</span>
							<span class="small text-muted d-block mt-1">
								{{ __('The 30% advance for this approved budget was invoiced.') }}
								@if (! empty($depositInvoicePreview['existing_stripe_invoice_id']))
									· {{ $depositInvoicePreview['existing_stripe_invoice_id'] }}
								@endif
							</span>
						</div>
						@if (! empty($depositInvoicePreview['existing_invoice_id']))
							<a href="{{ route('invoice.show', $depositInvoicePreview['existing_invoice_id']) }}" class="btn btn-success btn-sm waves-effect waves-light">
								<i class="ti ti-file-invoice ti-sm me-1"></i>{{ __('View invoice') }}
							</a>
						@endif
					</div>
				</div>
			@else
				<div class="alert alert-warning mb-0" role="alert">
					<form method="POST" action="{{ route('project.invoice-deposit', $project->id) }}">
						@csrf
						<div class="d-flex align-items-start flex-wrap gap-2 mb-2">
							<i class="ti ti-file-invoice ti-lg me-2 flex-shrink-0 mt-1"></i>
							<div class="flex-grow-1 min-w-0">
								<span class="fw-medium d-block">{{ __('Approved budget — invoice the 30% deposit') }}</span>
								<span class="small text-muted d-block mt-1">
									{{ __('Deposit') }}: {{ $formatDepositMoney($depositInvoicePreview['deposit_base']) }}
									· {{ $depositInvoicePreview['vat_label'] }}
									@if ($depositInvoicePreview['vat_applies'])
										({{ $formatDepositMoney($depositInvoicePreview['vat_amount']) }})
									@endif
									· {{ __('Total') }}: {{ $formatDepositMoney($depositInvoicePreview['total_with_vat']) }}
									@if (! empty($depositInvoicePreview['stripe_customer_id']))
										· <code>{{ $depositInvoicePreview['stripe_customer_id'] }}</code>
									@endif
								</span>
								@if (empty($depositInvoicePreview['stripe_customer_id']))
									<span class="small text-danger d-block mt-1">
										{{ __('Link a Stripe customer on the client before invoicing the deposit.') }}
										@if ($project->enterprise_id)
											<a href="{{ route('client.show', $project->enterprise_id) }}" class="alert-link">{{ __('Open client') }}</a>
										@endif
									</span>
								@endif
							</div>
							@can('update', $project)
								<button type="submit" class="btn btn-warning btn-sm waves-effect waves-light flex-shrink-0"
									{{ empty($depositInvoicePreview['stripe_customer_id']) ? 'disabled' : '' }}>
									<i class="ti ti-cash ti-sm me-1"></i>{{ __('Invoice deposit') }}
								</button>
							@endcan
						</div>

						@can('update', $project)
							<label for="deposit-invoice-description" class="form-label mb-1">{{ __('Invoice description') }}</label>
							<textarea
								id="deposit-invoice-description"
								name="description"
								class="form-control bg-white @error('description') is-invalid @enderror"
								rows="2"
								required
								maxlength="500"
								placeholder="{{ __('Invoice description') }}"
							>{{ old('description', $depositInvoicePreview['default_description']) }}</textarea>
							@error('description')
								<div class="invalid-feedback d-block">{{ $message }}</div>
							@enderror
						@endcan
					</form>
				</div>
			@endif
		</div>
	</div>
@endif

@if (! empty($balanceInvoicePreview))
	@php
		$formatBalanceMoney = $formatProjectMoney;
		$balanceAlreadyInvoiced = (bool) ($balanceInvoicePreview['already_invoiced'] ?? false);
	@endphp
	<div class="row mb-4">
		<div class="col-12">
			@if ($balanceAlreadyInvoiced)
				<div class="alert alert-success mb-0" role="alert">
					<div class="d-flex align-items-start flex-wrap gap-2">
						<i class="ti ti-file-check ti-lg me-2 flex-shrink-0"></i>
						<div class="flex-grow-1 min-w-0">
							<span class="fw-medium d-block">{{ __('Balance already invoiced') }}</span>
							<ul class="list-unstyled small text-muted mb-0 mt-1">
								@foreach ($balanceInvoicePreview['invoices'] as $balanceInvoice)
									<li>
										{{ __('Payment :current of :total', ['current' => $balanceInvoice['installment'] ?? 1, 'total' => $balanceInvoice['installments'] ?? 1]) }}
										· {{ $formatBalanceMoney($balanceInvoice['amount'] ?? 0) }}
										@if (! empty($balanceInvoice['due_date']))
											· {{ \Carbon\Carbon::parse($balanceInvoice['due_date'])->format('d/m/Y') }}
										@endif
										@if (! empty($balanceInvoice['invoice_id']))
											· <a href="{{ route('invoice.show', $balanceInvoice['invoice_id']) }}">{{ __('View invoice') }}</a>
										@endif
									</li>
								@endforeach
							</ul>
						</div>
					</div>
				</div>
			@else
				<div class="alert alert-info mb-0" role="alert" id="project-balance-invoice">
					<form method="POST" action="{{ route('project.invoice-balance', $project->id) }}">
						@csrf
						<div class="d-flex align-items-start flex-wrap gap-2 mb-2">
							<i class="ti ti-receipt ti-lg me-2 flex-shrink-0 mt-1"></i>
							<div class="flex-grow-1 min-w-0">
								<span class="fw-medium d-block">{{ __('Invoice the total or schedule payments') }}</span>
								<span class="small d-block mt-1">
									@if (($balanceInvoicePreview['deposit_base'] ?? 0) > 0)
										{{ __('Balance') }}: {{ $formatBalanceMoney($balanceInvoicePreview['remaining_base']) }}
										· {{ __('Deposit already invoiced') }}: {{ $formatBalanceMoney($balanceInvoicePreview['deposit_base']) }}
										·
									@endif
									{{ $balanceInvoicePreview['vat_label'] }}
									@if ($balanceInvoicePreview['vat_applies'])
										({{ $formatBalanceMoney($balanceInvoicePreview['vat_amount']) }})
									@endif
									· {{ __('Total') }}: {{ $formatBalanceMoney($balanceInvoicePreview['total_with_vat']) }}
								</span>
								@if (empty($balanceInvoicePreview['stripe_customer_id']))
									<span class="small text-danger d-block mt-1">
										{{ __('Link a Stripe customer on the client before invoicing the deposit.') }}
									</span>
								@endif
							</div>
							@can('update', $project)
								<button type="submit" name="billing_mode" value="total" class="btn btn-info btn-sm waves-effect waves-light flex-shrink-0"
									{{ empty($balanceInvoicePreview['stripe_customer_id']) ? 'disabled' : '' }}>
									<i class="ti ti-file-invoice ti-sm me-1"></i>{{ __('Invoice the total') }}
								</button>
							@endcan
						</div>

						@can('update', $project)
							<div class="row g-2 align-items-end">
								<div class="col-auto">
									<label for="balance-installments" class="form-label mb-1">{{ __('Number of payments') }}</label>
									<input type="number" id="balance-installments" name="installments" class="form-control form-control-sm bg-white w-px-100" min="1" max="12" value="{{ old('installments', 1) }}">
								</div>
								<div class="col-md-3">
									<label for="balance-start-date" class="form-label mb-1">{{ __('Fecha de inicio') }}</label>
									<input type="text" id="balance-start-date" name="start_date" class="form-control form-control-sm bg-white" value="{{ old('start_date', now()->toDateString()) }}" placeholder="dd/mm/aaaa" autocomplete="off">
								</div>
								<div class="col-auto">
									<button type="submit" name="billing_mode" value="installments" class="btn btn-outline-info btn-sm waves-effect waves-light"
										{{ empty($balanceInvoicePreview['stripe_customer_id']) ? 'disabled' : '' }}>
										<i class="ti ti-calendar ti-sm me-1"></i>{{ __('Schedule payments') }}
									</button>
								</div>
							</div>
							@php
								$balanceProjectName = $project->real_name ?: $project->name;
							@endphp
							<div
								id="balance-payment-lines"
								class="mt-2"
								data-remaining="{{ (int) $balanceInvoicePreview['remaining_base'] }}"
								data-partial="{{ ($balanceInvoicePreview['deposit_base'] ?? 0) > 0 ? '1' : '0' }}"
								data-project="{{ $balanceProjectName }}"
								data-balance="{{ __('Balance — :project', ['project' => $balanceProjectName]) }}"
								data-installment="{{ __('Installment :current of :total — :project', ['current' => '__C__', 'total' => '__T__', 'project' => $balanceProjectName]) }}"
								data-balance-installment="{{ __('Balance payment :current of :total — :project', ['current' => '__C__', 'total' => '__T__', 'project' => $balanceProjectName]) }}"
								data-today="{{ now()->toDateString() }}"
								data-label-description="{{ __('Invoice description') }}"
								data-label-date="{{ __('Date') }}"
								data-label-amount="{{ __('Amount') }}"
								data-currency="{{ $quoteCurrency }}"
							></div>
							<textarea
								id="balance-invoice-description"
								name="description"
								class="d-none"
								maxlength="2000"
								data-keep="{{ old('description') !== null ? '1' : '0' }}"
							>{{ old('description', $balanceInvoicePreview['default_description']) }}</textarea>
							@error('description')
								<div class="invalid-feedback d-block">{{ $message }}</div>
							@enderror
							@error('installments')
								<div class="invalid-feedback d-block">{{ $message }}</div>
							@enderror
							@error('start_date')
								<div class="invalid-feedback d-block">{{ $message }}</div>
							@enderror
							<script>
								(function () {
									var linesRoot = document.getElementById('balance-payment-lines');
									var count = document.getElementById('balance-installments');
									var date = document.getElementById('balance-start-date');
									var description = document.getElementById('balance-invoice-description');
									if (!linesRoot || !count || !description) {
										return;
									}
									var keepDescription = description.getAttribute('data-keep') === '1';
									var partial = linesRoot.getAttribute('data-partial') === '1';
									var currency = linesRoot.getAttribute('data-currency') || 'EUR';
									var money = function (amount) {
										var formatted = amount.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
										if (currency === 'USD') {
											return 'US$ ' + formatted;
										}
										if (currency === 'ARS') {
											return formatted + ' ARS';
										}
										return formatted + ' €';
									};
									var formatDisplayDate = function (iso) {
										var parts = String(iso || '').split('-');
										if (parts.length !== 3) {
											return iso || '';
										}
										return parts[2] + '/' + parts[1] + '/' + parts[0];
									};
									var shiftMonth = function (iso, months) {
										var parts = iso.split('-').map(function (value) { return parseInt(value, 10); });
										if (parts.length !== 3 || parts.some(function (value) { return isNaN(value); })) {
											return iso;
										}
										var monthIndex = parts[1] - 1 + months;
										var year = parts[0] + Math.floor(monthIndex / 12);
										var month = ((monthIndex % 12) + 12) % 12;
										var lastDay = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
										var day = Math.min(parts[2], lastDay);
										return year + '-' + String(month + 1).padStart(2, '0') + '-' + String(day).padStart(2, '0');
									};
									var clampParts = function () {
										var parts = parseInt(count.value, 10);
										if (!parts || parts < 1) {
											parts = 1;
										}
										if (parts > 12) {
											parts = 12;
										}
										return parts;
									};
									var labelFor = function (index, parts) {
										if (parts === 1) {
											return partial
												? (linesRoot.getAttribute('data-balance') || '')
												: (linesRoot.getAttribute('data-project') || '');
										}
										var template = partial
											? (linesRoot.getAttribute('data-balance-installment') || '')
											: (linesRoot.getAttribute('data-installment') || '');
										return template.replace('__C__', String(index + 1)).replace('__T__', String(parts));
									};
									var syncDescription = function () {
										var values = [];
										linesRoot.querySelectorAll('.balance-line-description').forEach(function (input) {
											values.push(input.value.trim());
										});
										if (values.length) {
											description.value = values.join('\n');
										}
									};
									var render = function (writeDescription) {
										var remaining = parseInt(linesRoot.getAttribute('data-remaining'), 10) || 0;
										var parts = clampParts();
										var startIso = date && date.value ? date.value : (linesRoot.getAttribute('data-today') || '');
										var base = Math.floor(remaining / parts);
										var kept = keepDescription
											? description.value.split(/\r\n|\n|\r/).map(function (line) { return line.trim(); }).filter(Boolean)
											: [];
										linesRoot.innerHTML = '';
										for (var index = 0; index < parts; index++) {
											var amount = base + (index === parts - 1 ? remaining - (base * parts) : 0);
											var row = document.createElement('div');
											row.className = 'row g-2 align-items-end mb-2';
											var label = (!writeDescription && kept.length === parts) ? kept[index] : labelFor(index, parts);
											row.innerHTML = ''
												+ '<div class="col-md-6">'
												+ '<label class="form-label mb-1">' + (linesRoot.getAttribute('data-label-description') || '') + '</label>'
												+ '<input type="text" class="form-control form-control-sm bg-white balance-line-description" maxlength="500" required>'
												+ '</div>'
												+ '<div class="col-md-3">'
												+ '<label class="form-label mb-1">' + (linesRoot.getAttribute('data-label-date') || '') + '</label>'
												+ '<input type="text" class="form-control form-control-sm" readonly tabindex="-1">'
												+ '</div>'
												+ '<div class="col-md-3">'
												+ '<label class="form-label mb-1">' + (linesRoot.getAttribute('data-label-amount') || '') + '</label>'
												+ '<input type="text" class="form-control form-control-sm" readonly tabindex="-1">'
												+ '</div>';
											var fields = row.querySelectorAll('input');
											fields[0].value = label;
											fields[1].value = formatDisplayDate(shiftMonth(startIso, index));
											fields[2].value = money(amount);
											fields[0].addEventListener('input', syncDescription);
											linesRoot.appendChild(row);
										}
										syncDescription();
									};
									count.addEventListener('input', function () {
										keepDescription = false;
										render(true);
									});
									if (date) {
										date.addEventListener('change', function () {
											keepDescription = false;
											render(true);
										});
									}
									var totalButton = description.form
										? description.form.querySelector('button[name="billing_mode"][value="total"]')
										: null;
									if (totalButton) {
										totalButton.addEventListener('click', function () {
											if (clampParts() > 1) {
												description.value = labelFor(0, 1);
											} else {
												syncDescription();
											}
										});
									}
									render(!keepDescription);
								})();
							</script>
						@endcan
					</form>
				</div>
			@endif
		</div>
	</div>
@endif

@if (session('deposit_invoice_url'))
	<div class="row mb-4">
		<div class="col-12">
			<div class="alert alert-info mb-0" role="alert">
				<div class="d-flex align-items-center flex-wrap gap-2">
					<i class="ti ti-link ti-lg me-2 flex-shrink-0"></i>
					<div class="flex-grow-1 min-w-0">
						<span class="fw-medium d-block">{{ __('Stripe invoice ready') }}</span>
						<span class="small text-muted">{{ __('Open the hosted Stripe invoice to send or collect payment.') }}</span>
					</div>
					<a href="{{ session('deposit_invoice_url') }}" target="_blank" rel="noopener noreferrer" class="btn btn-info btn-sm waves-effect waves-light">
						<i class="ti ti-external-link ti-sm me-1"></i>{{ __('Open in Stripe') }}
					</a>
				</div>
			</div>
		</div>
	</div>
@endif

<!-- Project Details Card - Full Width -->
<div class="card mb-4">
   <div class="card-header">
       <h5 class="mb-0">{{ __('Project Details') }}</h5>
   </div>
   <div class="card-body">
       <div class="row">
           <div class="col-md-6">
               <dl class="row mb-0">
								<dt class="col-4 text-truncate">{{ __('Internal Name for Collaborators') }}:</dt>
								<dd class="col-8">{{ $project->name ?: __('Not set') }}</dd>

								<dt class="col-4 text-truncate">{{ __('Client') }}:</dt>
								<dd class="col-8">{{ $project->client ? $project->client->name : __('Not assigned') }}</dd>

								<dt class="col-4 text-truncate">{{ __('Category') }}:</dt>
								<dd class="col-8">{{ $project->category ? $project->category->name : __('Not assigned') }}</dd>

								<dt class="col-4 text-truncate">{{ __('Responsible') }}:</dt>
								<dd class="col-8">{{ $project->responsible ? $project->responsible->name : __('Not assigned') }}</dd>

								<dt class="col-4 text-truncate">Participantes:</dt>
								<dd class="col-8">{{ $project->participants->pluck('name')->filter()->join(', ') ?: __('Not assigned') }}</dd>

								@php
									$budgetClientResponse = is_array(data_get($project->data, 'budget_client_response'))
										? data_get($project->data, 'budget_client_response')
										: null;
									$budgetResponseStatus = $budgetClientResponse['status'] ?? null;
									$quoteContact = $project->client?->quoteContact();
								@endphp

								@if ($quoteContact)
								<dt class="col-4 text-truncate">{{ __('Contact') }}:</dt>
								<dd class="col-8">
									<a href="{{ route('contact.show', $quoteContact->id) }}">
										{{ trim($quoteContact->name.' '.(string) ($quoteContact->surname ?? '')) }}
									</a>
								</dd>
								@endif
							</dl>
           </div>
           <div class="col-md-6">
               <dl class="row mb-0">
								<dt class="col-4 text-truncate">{{ __('Start Date') }}:</dt>
								<dd class="col-8">{{ $project->date_start ? \Carbon\Carbon::parse($project->date_start)->format('d/m/Y') : __('Not set') }}</dd>

								@if($project->date_material)
								<dt class="col-4 text-truncate">{{ __('Material Date') }}:</dt>
								<dd class="col-8">{{ \Carbon\Carbon::parse($project->date_material)->format('d/m/Y') }}</dd>
								@endif

								<dt class="col-4 text-truncate">{{ __('End Date') }}:</dt>
								<dd class="col-8">{{ $project->date_end ? \Carbon\Carbon::parse($project->date_end)->format('d/m/Y') : __('Not set') }}</dd>

								@if(auth()->user()->hasRole('admin'))
								@php
									$quoteTotals = app(\App\Services\ProjectBudgetSpecService::class)->computeQuoteTotals($project);
									$formatQuoteEuros = $formatProjectMoney;
								@endphp
								@if ($quoteTotals['grand_total'] > 0)
								<dt class="col-4 text-truncate">{{ __('Price') }}:</dt>
								<dd class="col-8">
									@if ($quoteTotals['discount_percent'] > 0)
										<s class="text-muted">{{ $formatQuoteEuros($quoteTotals['grand_total']) }}</s>
										{{ $formatQuoteEuros($quoteTotals['payable_total']) }}
										<span class="text-muted small">+ {{ __('I.V.A.') }}</span>
									@else
										{{ $formatQuoteEuros($quoteTotals['payable_total']) }}
										<span class="text-muted small">+ {{ __('I.V.A.') }}</span>
									@endif
								</dd>
								@endif
								@if($project->discount)
								<dt class="col-4 text-truncate">{{ __('Discount') }}:</dt>
								<dd class="col-8">{{ $project->discount }}%</dd>
								@endif
								@endif

								<dt class="col-4 text-truncate">{{ __('Status') }}:</dt>
								<dd class="col-8">
									{!! $project->status_label !!}
									@if ($budgetResponseStatus === 'accepted' && ! empty($budgetClientResponse['accepted_by_name']))
										<span class="text-muted ms-1">{{ $budgetClientResponse['accepted_by_name'] }}</span>
									@endif
									@if (! empty($budgetClientResponse['responded_at']))
										<br><span class="text-muted small">{{ __('Recorded on') }}: {{ \Carbon\Carbon::parse($budgetClientResponse['responded_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
									@endif
									@if ($budgetResponseStatus === 'reformulation_requested' && ! empty($budgetClientResponse['message']))
										<br><em class="small d-inline-block mt-1">{{ $budgetClientResponse['message'] }}</em>
									@endif
								</dd>
							</dl>
           </div>
       </div>
       @php
           $budgetEmail = is_array(data_get($project->data, 'budget_email')) ? data_get($project->data, 'budget_email') : null;
           $quoteEmail = filled($budgetEmail['to_email'] ?? null)
               ? $budgetEmail['to_email']
               : ($quoteContact?->email);
       @endphp
       @if (filled($quoteEmail) || $budgetEmail)
       <div class="row mt-3">
           <div class="col-12">
               <dl class="row mb-0">
                   <dt class="col-md-2 col-4 text-truncate">Email:</dt>
                   <dd class="col-md-10 col-8">
                       <div class="d-flex flex-wrap align-items-center gap-2">
                           <span>{{ $quoteEmail ?: '—' }}</span>
                           @if ($budgetEmail)
                               @if (! empty($budgetEmail['sent_at']))
                                   <span class="text-muted small">{{ __('Sent on') }}: {{ \Carbon\Carbon::parse($budgetEmail['sent_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
                               @endif
                               @if (! empty($budgetEmail['opened_at']))
                                   <span class="badge rounded-pill bg-label-success">{{ __('Email opened') }}</span>
                                   <span class="text-muted small">{{ \Carbon\Carbon::parse($budgetEmail['opened_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
                               @else
                                   <span class="badge rounded-pill bg-label-secondary">{{ __('Not opened yet') }}</span>
                               @endif
                               @if (! empty($budgetEmail['clicked_at']))
                                   <span class="badge rounded-pill bg-label-info">{{ __('Link clicked') }}</span>
                                   <span class="text-muted small">{{ \Carbon\Carbon::parse($budgetEmail['clicked_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
                                   @if ((int) ($budgetEmail['visited_count'] ?? 0) > 0)
                                       <span class="text-muted small">{{ trans_choice(':count time|:count times', (int) $budgetEmail['visited_count'], ['count' => (int) $budgetEmail['visited_count']]) }}</span>
                                   @endif
                               @endif
                           @endif
                       </div>
                   </dd>
               </dl>
           </div>
       </div>
       @endif
</div>
</div>

@unless (auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
<!-- Tasks and times block -->
<div class="card mb-4">
	<div class="card-header d-flex justify-content-between align-items-center">
		<h5 class="mb-0">{{ __('Tasks and times') }}</h5>
		<a href="{{ route('task.index', ['view' => 'kanban', 'project_id' => $project->id]) }}" class="btn btn-sm btn-outline-primary">
			<i class="ti ti-layout-kanban me-1"></i>{{ __('Open Kanban board') }}
		</a>
	</div>
	<div class="card-body">
		@if(isset($projectTasks) && $projectTasks->isNotEmpty())
			@php
				$totalEstimated = $projectTasks->sum('estimated_hours');
				$totalActual = $actualHoursByTaskId->sum();
			@endphp
			<p class="text-muted small mb-3">{{ __('Estimated and actual hours per task.') }}</p>
			<div class="d-flex gap-2 mb-3">
				<span class="badge bg-label-primary">{{ __('Estimated') }}: {{ \App\Helpers\Helpers::formatHoursHuman($totalEstimated) }}</span>
				<span class="badge bg-label-info">{{ __('Actual') }}: {{ \App\Helpers\Helpers::formatHoursHuman($totalActual) }}</span>
			</div>
			<div class="table-responsive">
				<table class="table table-bordered table-hover">
					<thead>
						<tr>
							<th>{{ __('Task') }}</th>
							<th class="text-center">{{ __('Responsible') }}</th>
							<th class="text-center">{{ __('Status') }}</th>
							<th class="text-end">{{ __('Hours') }}</th>
							<th class="text-end">{{ __('Actual') }}</th>
							<th class="text-center" style="width: 7rem;">{{ __('Timer') }}</th>
						</tr>
					</thead>
					<tbody>
						@foreach($projectTasks as $task)
						@php
							$isRunningThisTask = isset($runningTimer) && $runningTimer && (int) $runningTimer->task_id === (int) $task->id;
						@endphp
						<tr>
							<td>
								<a href="{{ route('task.show', $task->id) }}">{{ $task->title ?? '—' }}</a>
							</td>
							<td class="text-center">{{ $task->responsible?->name ?? '—' }}</td>
							<td class="text-center">
								@if($task->status)
									<span class="badge rounded-pill {{ $task->status->label_class ?? 'bg-label-secondary' }}">{{ $task->status->translated_name ?? $task->status->name }}</span>
								@else
									—
								@endif
							</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($task->estimated_hours) }}</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($actualHoursByTaskId->get($task->id, 0)) }}</td>
							<td class="text-center">
								@if($isRunningThisTask)
									<button type="button"
										class="btn btn-sm btn-label-danger project-stop-timer"
										data-time-id="{{ $runningTimer->id }}"
										title="{{ __('Stop timer') }}">
										<i class="ti ti-player-stop"></i>
									</button>
								@else
									<button type="button"
										class="btn btn-sm btn-label-primary project-start-timer"
										data-task-id="{{ $task->id }}"
										title="{{ __('Start timer') }}">
										<i class="ti ti-player-play"></i>
									</button>
								@endif
							</td>
						</tr>
						@endforeach
					</tbody>
					<tfoot>
						<tr class="fw-semibold">
							<td colspan="3" class="text-end">{{ __('Total') }}</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($totalEstimated) }}</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($totalActual) }}</td>
							<td></td>
						</tr>
					</tfoot>
				</table>
			</div>
		@else
			<p class="text-muted mb-0">{{ __('No tasks on this project board yet. Add the suggested tasks below (or in the Kanban) to register time per collaborator and task.') }}</p>
		@endif

		@if(isset($suggestedTasks) && count($suggestedTasks) > 0 && auth()->user()->can('manageBudget', $project))
			@php
				$suggestedTotalHours = collect($suggestedTasks)->sum(fn ($t) => ($t['included'] ?? true) && isset($t['estimated_hours']) && $t['estimated_hours'] !== '' && $t['estimated_hours'] !== null ? (float) $t['estimated_hours'] : 0);
			@endphp
			<hr class="my-4">
			<p class="text-muted small mb-3">{{ __('Suggested tasks from the budget. Assign who will do each and add them to the board.') }}</p>
			<div class="d-flex gap-2 mb-3">
				<span class="badge bg-label-primary">{{ __('Total') }}: {{ \App\Helpers\Helpers::formatHoursHuman($suggestedTotalHours) }}</span>
			</div>
			<div class="table-responsive">
				<table class="table table-bordered table-hover">
					<thead>
						<tr>
							<th>{{ __('Task') }}</th>
							<th class="text-center">{{ __('Task category') }}</th>
							<th class="text-end">{{ __('Hours') }}</th>
							<th class="text-center">{{ __('Level') }}</th>
							<th style="min-width: 220px;">{{ __('Who will do it') }}</th>
						</tr>
					</thead>
					<tbody>
						@foreach($suggestedTasks as $idx => $t)
						@php
							$suggestedIncluded = $t['included'] ?? true;
							$onBoard = $t['on_board'] ?? false;
							$responsibleName = null;
							if (!empty($t['responsible_id']) && isset($teamUsers) && isset($teamUsers[$t['responsible_id']])) {
								$responsibleName = $teamUsers[$t['responsible_id']];
							}
						@endphp
						<tr class="{{ $suggestedIncluded ? '' : 'table-secondary' }}">
							<td>{{ $t['title'] ?? '—' }}</td>
							<td class="text-center">{{ $t['category_name'] ?? '—' }}</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($t['estimated_hours'] ?? null) }}</td>
							<td class="text-center">{{ $t['resource_level'] ?? '—' }}</td>
							<td>
								@if($onBoard)
									<span class="text-muted">{{ $responsibleName ?? '—' }}</span>
									<span class="badge bg-label-success ms-1">{{ __('On board') }}</span>
								@elseif (auth()->user()->can('update', $project))
								@php
									$suggestedResponsibleId = $t['responsible_id'] ?? null;
									$suggestedResponsibleSelected = isset($participantUsers[$suggestedResponsibleId]) ? $suggestedResponsibleId : '';
								@endphp
								<form action="{{ route('project.add-suggested-task', $project->id) }}" method="POST" class="d-flex align-items-center gap-2">
									@csrf
									<input type="hidden" name="title" value="{{ $t['title'] ?? '' }}">
									<input type="hidden" name="category_name" value="{{ $t['category_name'] ?? '' }}">
									<input type="hidden" name="estimated_hours" value="{{ $t['estimated_hours'] ?? '' }}">
									<div class="flex-grow-1" style="min-width: 180px;">
										<x-team-users-select
											:id="'suggested_responsible_'.$idx"
											name="responsible_id"
											:label="__('Responsible')"
											:options="$participantUsers"
											:selected="$suggestedResponsibleSelected"
											:compact="true"
											:showNull="true"
											:disabled="! $suggestedIncluded || $participantUsers->isEmpty()"
										/>
									</div>
									<button type="submit" class="btn btn-sm btn-primary" {{ $suggestedIncluded ? '' : 'disabled' }}>
										<i class="ti ti-layout-kanban me-1"></i>{{ __('Add') }}
									</button>
								</form>
								@else
									<span class="text-muted">{{ $responsibleName ?? '—' }}</span>
								@endif
							</td>
						</tr>
						@endforeach
					</tbody>
					<tfoot>
						<tr class="fw-semibold">
							<td colspan="2" class="text-end">{{ __('Total') }}</td>
							<td class="text-end">{{ \App\Helpers\Helpers::formatHoursHuman($suggestedTotalHours) }}</td>
							<td colspan="2"></td>
						</tr>
					</tfoot>
				</table>
			</div>
		@endif
	</div>
</div>
@endunless

@unless (auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
<!-- Time Tracking for Project Tasks -->
@if(isset($timeEntries))
<div class="card mb-4">
   <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
       <h5 class="mb-0">{{ __('Recent time entries') }}</h5>
       <div class="d-flex align-items-center gap-2">
           <span class="badge bg-label-info">{{ __('Total') }}: {{ \App\Helpers\Helpers::formatHoursHuman($totalHours) }}</span>
           @if(isset($projectTasks) && $projectTasks->isNotEmpty())
               <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#projectTimeModal">
                   <i class="ti ti-clock-plus me-1"></i>{{ __('Register time') }}
               </button>
           @endif
       </div>
   </div>
   <div class="card-body">
       @if($timeEntries->isEmpty())
           <p class="text-muted mb-0">
               @if(isset($projectTasks) && $projectTasks->isNotEmpty())
                   {{ __('No time entries for this project yet. Start a timer on a task or register time manually.') }}
               @else
                   {{ __('No time entries for this project. Add tasks to the board first, then register time per collaborator and task.') }}
               @endif
           </p>
       @else
       <div class="table-responsive">
           <table class="table table-hover">
               <thead>
                   <tr>
                       <th>{{ __('Collaborator') }}</th>
                       <th>{{ __('Task') }}</th>
                       <th>{{ __('Description') }}</th>
                       <th class="text-center">{{ __('Start') }}</th>
                       <th class="text-center">{{ __('End') }}</th>
                       <th class="text-end">{{ __('Duration') }}</th>
                   </tr>
               </thead>
               <tbody>
                   @foreach($timeEntries as $entry)
                   <tr>
                       <td>{{ $entry->user?->name ?? '—' }}</td>
                       <td>
                           @if($entry->task)
                               <a href="{{ route('task.show', $entry->task->id) }}">{{ $entry->task->title }}</a>
                           @else
                               —
                           @endif
                       </td>
                       <td>{{ $entry->description ?: '—' }}</td>
                       <td class="text-center">{{ optional($entry->start_time)->format('d/m/Y H:i') }}</td>
                       <td class="text-center">{{ optional($entry->end_time)->format('d/m/Y H:i') ?? '—' }}</td>
                       <td class="text-end">
                           @php
                               $seconds = $entry->duration_seconds ?? ($entry->end_time && $entry->start_time ? $entry->end_time->diffInSeconds($entry->start_time) : 0);
                               $hours = floor($seconds / 3600);
                               $minutes = floor(($seconds % 3600) / 60);
                           @endphp
                           {{ sprintf('%02dh %02dm', $hours, $minutes) }}
                       </td>
                   </tr>
                   @endforeach
               </tbody>
           </table>
       </div>
       @endif
   </div>
</div>
@endif

@if(isset($projectTasks) && $projectTasks->isNotEmpty())
<div class="modal fade" id="projectTimeModal" tabindex="-1" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered">
		<div class="modal-content">
			<div class="modal-header">
				<h5 class="modal-title">{{ __('Register time') }}</h5>
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
			</div>
			<form method="POST" action="{{ route('project.time.store', $project->id) }}">
				@csrf
				<div class="modal-body">
					<p class="text-muted small mb-3">{{ __('Log work against a board task. Admins can assign the entry to another team collaborator.') }}</p>
					<div class="mb-3">
						<label for="project-time-task-id" class="form-label">{{ __('Task') }} (*)</label>
						<select id="project-time-task-id" name="task_id" class="select2 form-select" required data-placeholder="{{ __('Choose an option') }}">
							<option value=""></option>
							@foreach($projectTasks as $task)
								<option value="{{ $task->id }}" @selected((int) old('task_id') === (int) $task->id)>
									{{ $task->title }}
								</option>
							@endforeach
						</select>
					</div>
					@if(auth()->user()->hasRole('admin'))
					<div class="mb-3">
						<label for="project-time-user-id" class="form-label">{{ __('Collaborator') }}</label>
						<select id="project-time-user-id" name="user_id" class="select2 form-select" data-placeholder="{{ __('Choose an option') }}">
							@foreach(($participantUsers ?? collect()) as $teamUserId => $teamUserName)
								<option value="{{ $teamUserId }}" @selected((int) old('user_id', auth()->id()) === (int) $teamUserId)>
									{{ $teamUserName }}
								</option>
							@endforeach
						</select>
					</div>
					@endif
					<div class="row g-3">
						<div class="col-md-6">
							<label for="project-time-start" class="form-label">{{ __('Start') }} (*)</label>
							<input type="datetime-local" id="project-time-start" name="start_time" class="form-control"
								value="{{ old('start_time', now()->format('Y-m-d\TH:i')) }}" required>
						</div>
						<div class="col-md-6">
							<label for="project-time-end" class="form-label">{{ __('End') }}</label>
							<input type="datetime-local" id="project-time-end" name="end_time" class="form-control"
								value="{{ old('end_time') }}">
						</div>
						<div class="col-md-6">
							<label for="project-time-duration" class="form-label">{{ __('Duration (hours)') }}</label>
							<input type="number" step="0.25" min="0.25" max="24" id="project-time-duration" name="duration_hours"
								class="form-control" value="{{ old('duration_hours', '1') }}" placeholder="1">
							<small class="text-muted">{{ __('Used when end time is empty.') }}</small>
						</div>
						<div class="col-12">
							<label for="project-time-description" class="form-label">{{ __('Description') }}</label>
							<input type="text" id="project-time-description" name="description" class="form-control"
								value="{{ old('description') }}" maxlength="255">
						</div>
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
					<button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
				</div>
			</form>
		</div>
	</div>
</div>
@endif
@endunless

@if (! empty($collaboratorProformaPreview))
	@php
		$formatProformaMoney = $formatProjectMoney;
		$proformaPayable = (int) ($collaboratorProformaPreview['payable_total'] ?? 0);
		$proformaDefaultPercent = (float) ($collaboratorProformaPreview['default_percent'] ?? 30);
		$proformaRows = $collaboratorProformaPreview['collaborators'] ?? [];
		$hasProformaRows = $proformaRows !== [];
	@endphp
	<div class="row mb-4">
		<div class="col-12">
			<div class="card mb-0" id="project-collaborator-proformas">
				<div class="card-header d-flex flex-wrap justify-content-between align-items-start gap-2">
					<div class="d-flex align-items-start gap-2 min-w-0">
						<span class="avatar avatar-sm">
							<span class="avatar-initial rounded bg-label-primary">
								<i class="ti ti-file-invoice ti-sm"></i>
							</span>
						</span>
						<div class="min-w-0">
							<h5 class="card-title mb-1">{{ __('Proformas de compra por colaborador') }}</h5>
							@if ($hasProformaRows)
								<p class="card-subtitle text-muted mb-0">
									{{ __('Total del proyecto') }}: {{ $formatProformaMoney($proformaPayable) }}
									· {{ __('Por defecto') }}: {{ rtrim(rtrim(number_format($proformaDefaultPercent, 2, ',', ''), '0'), ',') }}%
								</p>
								@if ($proformaPayable <= 0)
									<p class="text-danger small mb-0 mt-1">{{ __('El presupuesto del proyecto debe ser mayor que cero.') }}</p>
								@endif
							@else
								<p class="card-subtitle text-muted mb-0">
									{{ __('Agregá un responsable o participantes con el botón Colaboradores para crear una proforma de compra por persona.') }}
								</p>
							@endif
						</div>
					</div>
					@can('update', $project)
						@if (! $hasProformaRows)
							<button type="button" class="btn btn-primary btn-sm waves-effect waves-light flex-shrink-0" data-bs-toggle="modal" data-bs-target="#projectParticipantsModal">
								<i class="ti ti-user-plus ti-sm me-1"></i>{{ __('Colaboradores') }}
							</button>
						@else
							<button type="submit" form="collaborator-proformas-form" class="btn btn-primary btn-sm waves-effect waves-light flex-shrink-0"
								{{ $proformaPayable <= 0 ? 'disabled' : '' }}>
								<i class="ti ti-files ti-sm me-1"></i>{{ __('Crear proformas seleccionadas') }}
							</button>
						@endif
					@endcan
				</div>
				@if ($hasProformaRows)
					<div class="card-body pt-0">
						<form method="POST" action="{{ route('project.collaborator-proformas', $project->id) }}" id="collaborator-proformas-form" data-currency="{{ $quoteCurrency }}" data-currency-unit="{{ $quoteCurrencyUnit }}">
							@csrf
							<div class="table-responsive border rounded">
								<table class="table table-hover mb-0 align-middle">
									<thead class="table-light">
										<tr>
											<th class="text-center" style="width: 2.75rem;"></th>
											<th>{{ __('Colaborador') }}</th>
											<th>{{ __('Proveedor') }}</th>
											<th style="width: 10rem;">{{ __('Modo') }}</th>
											<th style="width: 8rem;">{{ __('Valor') }}</th>
											<th class="text-end" style="width: 10rem;">{{ __('Importe') }}</th>
										</tr>
									</thead>
									<tbody>
										@foreach ($proformaRows as $index => $row)
											@php
												$rowMode = old("collaborators.$index.mode", 'percent');
												$rowValue = old("collaborators.$index.value", $proformaDefaultPercent);
												$rowSelected = old("collaborators.$index.selected", $row['already_issued'] ? '0' : '1');
												$previewAmount = $row['already_issued']
													? (float) ($row['amount'] ?? 0)
													: ($rowMode === 'amount'
														? (float) $rowValue
														: round($proformaPayable * (((float) $rowValue) / 100), 2));
											@endphp
											<tr @if ($row['already_issued']) class="table-success" @endif>
												<td class="text-center">
													@if ($row['already_issued'])
														<i class="ti ti-check text-success"></i>
													@else
														<input type="checkbox"
															class="form-check-input collaborator-proforma-selected"
															name="collaborators[{{ $index }}][selected]"
															value="1"
															{{ $rowSelected === '1' || $rowSelected === 1 ? 'checked' : '' }}
															{{ empty($row['enterprise_id']) || $proformaPayable <= 0 ? 'disabled' : '' }}>
														<input type="hidden" name="collaborators[{{ $index }}][user_id]" value="{{ $row['user_id'] }}">
													@endif
												</td>
												<td class="fw-medium">{{ $row['name'] }}</td>
												<td>
													@if (! empty($row['enterprise_name']))
														{{ $row['enterprise_name'] }}
													@else
														<span class="badge bg-label-danger">{{ __('Sin empresa') }}</span>
													@endif
												</td>
												<td>
													@if ($row['already_issued'])
														{{ ($row['mode'] ?? '') === 'amount' ? __('Importe fijo') : __('Porcentaje') }}
													@else
														<div class="position-relative">
															<select name="collaborators[{{ $index }}][mode]" class="form-select form-select-sm select2 collaborator-proforma-mode" data-index="{{ $index }}" data-placeholder="{{ __('Modo') }}">
																<option value="percent" @selected($rowMode === 'percent')>{{ __('Porcentaje') }}</option>
																<option value="amount" @selected($rowMode === 'amount')>{{ __('Importe fijo') }}</option>
															</select>
														</div>
													@endif
												</td>
												<td>
													@if ($row['already_issued'])
														{{ ($row['mode'] ?? '') === 'amount'
															? $formatProformaMoney($row['value'] ?? 0)
															: rtrim(rtrim(number_format((float) ($row['value'] ?? 0), 2, ',', ''), '0'), ',').'%' }}
													@else
														<div class="input-group input-group-sm">
															<input type="number"
																name="collaborators[{{ $index }}][value]"
																class="form-control collaborator-proforma-value"
																data-index="{{ $index }}"
																step="0.01"
																min="0.01"
																value="{{ $rowValue }}">
															<span class="input-group-text collaborator-proforma-unit" data-index="{{ $index }}">{{ $rowMode === 'amount' ? $quoteCurrencyUnit : '%' }}</span>
														</div>
													@endif
												</td>
												<td class="text-end fw-medium">
													<span class="collaborator-proforma-amount" data-index="{{ $index }}">{{ $formatProformaMoney($previewAmount) }}</span>
													@if (! empty($row['invoice_id']))
														<a href="{{ route('expense.edit', $row['invoice_id']) }}" class="btn btn-sm btn-icon btn-outline-success ms-1" title="{{ __('Ver') }}">
															<i class="ti ti-eye ti-xs"></i>
														</a>
													@endif
												</td>
											</tr>
										@endforeach
									</tbody>
								</table>
							</div>
						</form>
						<script>
							(function () {
								var form = document.getElementById('collaborator-proformas-form');
								if (!form) {
									return;
								}
								var payable = {{ (int) $proformaPayable }};
								var currency = form.getAttribute('data-currency') || 'EUR';
								var currencyUnit = form.getAttribute('data-currency-unit') || '€';
								var money = function (amount) {
									var formatted = amount.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
									if (currency === 'USD') {
										return 'US$ ' + formatted;
									}
									if (currency === 'ARS') {
										return formatted + ' ARS';
									}
									return formatted + ' €';
								};
								var syncRow = function (index) {
									var mode = form.querySelector('.collaborator-proforma-mode[data-index="' + index + '"]');
									var value = form.querySelector('.collaborator-proforma-value[data-index="' + index + '"]');
									var amount = form.querySelector('.collaborator-proforma-amount[data-index="' + index + '"]');
									var unit = form.querySelector('.collaborator-proforma-unit[data-index="' + index + '"]');
									if (!mode || !value || !amount) {
										return;
									}
									if (unit) {
										unit.textContent = mode.value === 'amount' ? currencyUnit : '%';
									}
									var raw = parseFloat(value.value);
									if (!raw || raw < 0) {
										raw = 0;
									}
									var total = mode.value === 'amount' ? raw : (payable * (raw / 100));
									amount.textContent = money(Math.round(total * 100) / 100);
								};
								form.querySelectorAll('.collaborator-proforma-value').forEach(function (el) {
									el.addEventListener('change', function () { syncRow(el.getAttribute('data-index')); });
									el.addEventListener('input', function () { syncRow(el.getAttribute('data-index')); });
								});
								var initModeSelects = function () {
									if (!window.jQuery || !jQuery.fn.select2) {
										form.querySelectorAll('.collaborator-proforma-mode').forEach(function (el) {
											el.addEventListener('change', function () { syncRow(el.getAttribute('data-index')); });
										});
										return;
									}
									var $form = jQuery(form);
									$form.find('.collaborator-proforma-mode').each(function () {
										var $el = jQuery(this);
										if ($el.hasClass('select2-hidden-accessible')) {
											$el.select2('destroy');
										}
										$el.select2({
											dropdownParent: jQuery(document.body),
											width: '100%',
											minimumResultsForSearch: Infinity,
											placeholder: $el.data('placeholder') || ''
										});
										$el.off('change.collaboratorProforma').on('change.collaboratorProforma', function () {
											syncRow(String($el.data('index')));
										});
									});
								};
								if (document.readyState === 'loading') {
									document.addEventListener('DOMContentLoaded', initModeSelects);
								} else {
									initModeSelects();
								}
								form.addEventListener('submit', function (event) {
									var selected = form.querySelectorAll('.collaborator-proforma-selected:checked');
									if (!selected.length) {
										event.preventDefault();
										alert(@json(__('Seleccioná al menos un colaborador.')));
										return;
									}
									form.querySelectorAll('tr').forEach(function (tr) {
										var checkbox = tr.querySelector('.collaborator-proforma-selected');
										if (checkbox && !checkbox.checked) {
											tr.querySelectorAll('input, select').forEach(function (input) {
												if (input !== checkbox) {
													input.disabled = true;
												}
											});
										}
									});
								});
							})();
						</script>
					</div>
				@endif
			</div>
		</div>
	</div>
@endif

<!-- Collaborators Section (Floating Cards) -->
@if($project->allCollaborators && $project->allCollaborators->count() > 0)
<div class="row mb-4" style="align-items: stretch;">
    @foreach($project->allCollaborators as $index => $collaborator)
        @php
            // Get the valoration for display
            $valorationIcon = 'ti-star-filled text-warning';
            $valorationText = 'Top';
            if ($collaborator->valoration) {
                switch($collaborator->valoration->name) {
                    case 'Top':
                        $valorationIcon = 'ti-star-filled text-warning';
                        $valorationText = 'Top';
                        break;
                    case 'Validada':
                        $valorationIcon = 'ti-check text-success';
                        $valorationText = 'Validada';
                        break;
                    case 'Interesante':
                        $valorationIcon = 'ti-clock text-info';
                        $valorationText = 'Interesante';
                        break;
                    case 'Ojo':
                        $valorationIcon = 'ti-eye text-warning';
                        $valorationText = 'Ojo';
                        break;
                    case 'Lista negra':
                        $valorationIcon = 'ti-x text-danger';
                        $valorationText = 'Lista negra';
                        break;
                }
            } else {
                // No valoration assigned
                $valorationIcon = 'ti-minus text-muted';
                $valorationText = 'Sin valoración';
            }

            // Get primary language combination for display
            $primaryLanguage = '';
            if ($collaborator->languageVariants->count() > 0) {
                $firstVariant = $collaborator->languageVariants->first();
                $sourceLang = $firstVariant->sourceLanguage ? $firstVariant->sourceLanguage->name : $firstVariant->source_language_code;
                $targetLang = $firstVariant->targetLanguage ? $firstVariant->targetLanguage->name : $firstVariant->target_language_code;
                $primaryLanguage = $sourceLang . ' → ' . $targetLang;
            }

            // Get primary service for display
            $primaryService = '';
            if ($collaborator->fares->count() > 0) {
                $firstFare = $collaborator->fares->first();
                $primaryService = $firstFare->name ?? 'N/A';
                if ($firstFare->type) {
                    $primaryService .= ' (' . $firstFare->type->name . ')';
                }
            }

            // Check if collaborator was removed from project
            $isRemoved = $collaborator->pivot->deleted_at !== null;

            // Get message status
            $messageStatus = $collaborator->pivot->status ?? 'sent';
            $messageStatusClass = [
                'sent' => 'bg-label-info',
                'viewed' => 'bg-label-warning',
                'accepted' => 'bg-label-success',
                'rejected' => 'bg-label-danger'
            ][$messageStatus] ?? 'bg-label-secondary';
        @endphp

        <div class="col-md-6 mb-3 d-flex">
            <div class="card border w-100 {{ $isRemoved ? 'bg-light opacity-75' : '' }}">
                <div class="card-body p-3 position-relative">
                    <!-- Dropdown Menu in top right corner -->
                    <div class="position-absolute top-0 end-0 mt-2 me-2">
                        <div class="dropdown">
                            <button class="btn p-0" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="ti ti-dots-vertical ti-sm text-muted"></i>
                            </button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item" href="{{ route('collaborator.show', $collaborator->id) }}">
                                    <i class="ti ti-eye me-2"></i>{{ __('View Details') }}
                                </a>
                                @if(!$isRemoved)
                                <a class="dropdown-item text-danger" href="javascript:void(0)"
                                   onclick="removeCollaboratorFromProject({{ $project->id }}, {{ $collaborator->id }}, '{{ $collaborator->name }}')">
                                    <i class="ti ti-trash me-2"></i>{{ __('Remove from Project') }}
                                </a>
                                @endif
                            </div>
                        </div>
                    </div>

                    <!-- Collaborator Info -->
                    <div class="d-flex align-items-center">
                        <div class="avatar avatar-md me-3">
                            <span class="avatar-initial rounded-circle bg-label-{{ ['primary', 'success', 'info', 'warning', 'danger'][($index % 5)] }}">{{ strtoupper(substr($collaborator->name, 0, 2)) }}</span>
                        </div>
                        <div>
                            <h6 class="mb-0">{{ $collaborator->name }}</h6>
                            @if($primaryService)
                                <small class="text-muted">{{ $primaryService }}</small>
                            @endif
                            <small class="text-muted d-block">{{ $primaryLanguage }}</small>
                            <div class="d-flex align-items-center mt-1">
                                <i class="ti {{ $valorationIcon }} ti-xs me-1"></i>
                                <small class="text-muted">{{ $valorationText }}</small>
                                @if($isRemoved)
                                    <span class="badge bg-secondary ms-2">Eliminado</span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>
@endif

@can('update', $project)
@php
	$participantOptions = \App\Support\AssignableTeamUsers::optionsForTeam(
		$project->team ?: auth()->user()->currentTeam
	);
	$selectedParticipants = old('participant_ids', $project->participants->pluck('id')->all());
	$selectedParticipants = array_map('intval', is_array($selectedParticipants) ? $selectedParticipants : []);
@endphp
<div class="modal fade" id="projectParticipantsModal" tabindex="-1" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered">
		<div class="modal-content">
			<div class="modal-header">
				<h5 class="modal-title">{{ __('Collaborators') }}</h5>
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
			</div>
			<form method="POST" action="{{ route('project.participants.update', $project->id) }}">
				@csrf
				<div class="modal-body">
					<label for="project-participant-ids" class="form-label">Participantes</label>
					<select id="project-participant-ids" name="participant_ids[]" class="form-select" multiple data-placeholder="Elegí quienes participan">
						@foreach ($participantOptions as $userId => $userName)
							<option value="{{ $userId }}" @selected(in_array((int) $userId, $selectedParticipants, true))>{{ $userName }}</option>
						@endforeach
					</select>
					@error('participant_ids')
						<div class="invalid-feedback d-block">{{ $message }}</div>
					@enderror
					@error('participant_ids.*')
						<div class="invalid-feedback d-block">{{ $message }}</div>
					@enderror
					<p class="text-muted small mb-0 mt-2">Quienes participan en este proyecto. El filtro de tareas muestra solo a estas personas.</p>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
					<button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
				</div>
			</form>
		</div>
	</div>
</div>
@endcan

@if ($project->isBudgetContentLocked() && (int) $project->status_id !== \App\Models\ProjectStatus::STATUS_INVOICED)
@php
	$lockedStatusOptions = \App\Models\ProjectStatus::query()
		->whereIn('id', $project->allowedStatusIdsWhenLocked())
		->orderBy('id')
		->get();
@endphp
<div class="modal fade" id="projectStatusModal" tabindex="-1" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered">
		<div class="modal-content">
			<div class="modal-header">
				<h5 class="modal-title">{{ __('Change status') }}</h5>
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
			</div>
			<form method="POST" action="{{ route('project.update-status', $project->id) }}">
				@csrf
				@method('PATCH')
				<div class="modal-body">
					<p class="text-muted small mb-3">
						{{ __('This approved budget is locked. Only the project status can be changed.') }}
					</p>
					<div class="mb-3">
						<label for="locked-status-id" class="form-label">{{ __('Project Status') }}</label>
						<select id="locked-status-id" name="status_id" class="select2 form-select" required data-placeholder="{{ __('Project Status') }}">
							@foreach ($lockedStatusOptions as $status)
								<option value="{{ $status->id }}" @selected((int) $project->status_id === (int) $status->id)>
									{{ $status->translated_name }}
								</option>
							@endforeach
						</select>
						@error('status_id')
							<div class="invalid-feedback d-block">{{ $message }}</div>
						@enderror
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
					<button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
				</div>
			</form>
		</div>
	</div>
</div>
@endif

@endsection

@push('scripts')
<script>
	// Initialize tooltips
	document.addEventListener('DOMContentLoaded', function() {
		var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
		var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
			return new bootstrap.Tooltip(tooltipTriggerEl);
		});

		var spanishLocale = {
			firstDayOfWeek: 1,
			weekdays: {
				shorthand: ['Do', 'Lu', 'Ma', 'Mi', 'Ju', 'Vi', 'Sa'],
				longhand: ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
			},
			months: {
				shorthand: ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'],
				longhand: ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre']
			},
			ordinal: function () { return 'º'; },
			rangeSeparator: ' a ',
			weekAbbreviation: 'Sem',
			scrollTitle: 'Desplázate para aumentar',
			toggleTitle: 'Haz clic para alternar'
		};

		var balanceStartDate = document.getElementById('balance-start-date');
		if (balanceStartDate && typeof flatpickr !== 'undefined') {
			flatpickr(balanceStartDate, {
				dateFormat: 'Y-m-d',
				altInput: true,
				altFormat: 'd/m/Y',
				locale: spanishLocale,
				minDate: 'today',
				allowInput: true,
				altInputClass: 'form-control form-control-sm bg-white',
				onChange: function () {
					balanceStartDate.dispatchEvent(new Event('change', { bubbles: true }));
				}
			});
		}

		var $timeModal = $('#projectTimeModal');
		if ($timeModal.length && $.fn.select2) {
			$('#project-time-task-id, #project-time-user-id').each(function () {
				var $el = $(this);
				if ($el.length) {
					$el.select2({
						dropdownParent: $timeModal,
						width: '100%',
						allowClear: ! $el.prop('required'),
						placeholder: $el.data('placeholder') || ''
					});
				}
			});
		}

		var $participantsModal = $('#projectParticipantsModal');
		var $participants = $('#project-participant-ids');
		if ($participantsModal.length && $participants.length && $.fn.select2) {
			$participants.select2({
				dropdownParent: $participantsModal,
				width: '100%',
				placeholder: $participants.data('placeholder') || '',
				closeOnSelect: false
			});
			@if ($errors->has('participant_ids') || $errors->has('participant_ids.*'))
			$participantsModal.modal('show');
			@endif
		}

		var $statusModal = $('#projectStatusModal');
		var $statusSelect = $('#locked-status-id');
		if ($statusModal.length && $statusSelect.length && $.fn.select2) {
			$statusSelect.select2({
				dropdownParent: $statusModal,
				width: '100%',
				allowClear: false,
				minimumResultsForSearch: Infinity,
				placeholder: $statusSelect.data('placeholder') || ''
			});
		}

		function projectTimerHeaders() {
			return {
				'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
				'Accept': 'application/json'
			};
		}

		$(document).on('click', '.project-start-timer', function () {
			var $btn = $(this);
			var taskId = $btn.data('task-id');
			$btn.prop('disabled', true);
			$.ajax({
				url: '{{ route("time.start") }}',
				method: 'POST',
				headers: projectTimerHeaders(),
				data: { task_id: taskId },
				success: function () {
					window.location.reload();
				},
				error: function (xhr) {
					$btn.prop('disabled', false);
					var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : '{{ __("Could not start timer.") }}';
					if (typeof toastr !== 'undefined') {
						toastr.error(msg);
					} else {
						alert(msg);
					}
				}
			});
		});

		$(document).on('click', '.project-stop-timer', function () {
			var $btn = $(this);
			var timeId = $btn.data('time-id');
			$btn.prop('disabled', true);
			$.ajax({
				url: '/time/' + timeId + '/stop',
				method: 'POST',
				headers: projectTimerHeaders(),
				success: function () {
					window.location.reload();
				},
				error: function (xhr) {
					$btn.prop('disabled', false);
					var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : '{{ __("Could not stop timer.") }}';
					if (typeof toastr !== 'undefined') {
						toastr.error(msg);
					} else {
						alert(msg);
					}
				}
			});
		});

	});

	// Function to remove collaborator from project
	function removeCollaboratorFromProject(projectId, collaboratorId, collaboratorName) {
		Swal.fire({
			title: '¿Estás seguro?',
			text: `¿Deseas eliminar a ${collaboratorName} de este proyecto?`,
			icon: 'warning',
			showCancelButton: true,
			confirmButtonText: 'Sí, eliminar',
			cancelButtonText: 'Cancelar',
			customClass: {
				confirmButton: 'btn btn-danger me-3',
				cancelButton: 'btn btn-label-secondary'
			},
			buttonsStyling: false
		}).then(function (result) {
			if (result.isConfirmed) {
				$.ajax({
					url: `/project/${projectId}/remove-collaborator/${collaboratorId}`,
					type: 'DELETE',
					data: {
						_token: $('meta[name="csrf-token"]').attr('content'),
					},
					success: function (response) {
						toastr.success('Colaborador eliminado del proyecto exitosamente');
						// Reload the page to update the collaborator list
						setTimeout(() => {
							location.reload();
						}, 1000);
					},
					error: function (response) {
						Swal.fire({
							title: 'Error',
							text: response.responseJSON?.message || 'Ha ocurrido un error',
							icon: 'error',
							customClass: {
								confirmButton: 'btn btn-primary'
							},
							buttonsStyling: false
						});
					}
				});
			}
		});
	}

</script>
@endpush
