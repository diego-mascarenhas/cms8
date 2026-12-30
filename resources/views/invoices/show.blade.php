@extends('layouts/layoutMaster')

@section('title', __('Invoice Detail'))

@section('page-style')
<link rel="stylesheet" href="{{asset('assets/vendor/libs/flatpickr/flatpickr.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/select2/select2.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/css/pages/app-invoice.css')}}" />
<style>
  .payment-status-trigger {
    cursor: pointer;
    line-height: 1;
  }

  .payment-status-trigger:hover .badge {
    opacity: 0.85;
  }
</style>
@endsection

@section('vendor-script')
<script src="{{asset('assets/vendor/libs/flatpickr/flatpickr.js')}}"></script>
<script src="{{asset('assets/vendor/libs/select2/select2.js')}}"></script>
@endsection

@section('content')
@php
    $currencyCode = $invoice->currency_code;
    $reportingCurrency = app(\App\Services\Finance\PaymentReportingCurrencyService::class)->reportingCurrencyForCurrentTeam();
    $invoiceDate = $invoice->date ? \Carbon\Carbon::parse($invoice->date) : now();
    $formatAmount = fn (float|int|null $amount): string => \App\Helpers\Helpers::formatDecimal($amount).' '.$currencyCode;
    $formatAmountWithReporting = fn (float|int|null $amount, string $toneClass = 'fw-medium'): string => \App\Support\InvoiceTableAmountFormatter::formatWithReporting(
        (float) $amount,
        $currencyCode,
        $reportingCurrency,
        $invoiceDate,
        $toneClass,
    );
    $formatPaymentAmount = fn (float $amount, string $code): string => \App\Helpers\Helpers::formatDecimal($amount).' '.strtoupper($code);
    $invoicePrintUrl = $invoice->stripeHostedInvoiceUrl();
    $invoiceDownloadUrl = $invoice->stripeInvoicePdfUrl();
    $invoiceStripeDashboardUrl = $invoice->stripeDashboardUrl();
    $showPendingBalance = round($invoice->collectionBalance(), 2) > 0
        && round($invoice->collectionBalance(), 2) < round((float) $invoice->total_amount, 2);
    $exchangeRateNote = \App\Support\InvoiceTableAmountFormatter::reportingConversionNote(
        (string) $currencyCode,
        (string) $reportingCurrency,
        $invoiceDate,
    );
    $billTo = $billTo ?? \App\Support\StripeInvoiceBillTo::forInvoice($invoice);
    $displayDueDate = $invoice->due_date
        ?? optional($invoice->stripeInvoiceSync?->invoice_due_date)->toDateString()
        ?? (round($invoice->collectionBalance(), 2) <= 0 ? $invoice->date : null);
    $paymentMethodLabel = collect($paymentDetails ?? [])
        ->pluck('method')
        ->filter(fn ($method) => filled($method))
        ->unique()
        ->values()
        ->implode(', ');
    $originalInvoice = $originalInvoice ?? null;
    $existingCreditNote = $existingCreditNote ?? null;
@endphp
<div class="row invoice-preview">
  <!-- Invoice -->
  <div class="col-xl-9 col-md-8 col-12 mb-md-0 mb-4">
    <div class="card invoice-preview-card">
      <div class="card-body">
        <div class="d-flex justify-content-between flex-xl-row flex-md-column flex-sm-row flex-column m-sm-3 m-0">
          <div class="mb-xl-0 mb-4">
            <div class="mb-4">
              <img
                src="{{ Helper::logoAssetForStyle() }}?v={{ config('variables.templateVersion', '1') }}"
                data-app-light-img="{{ Helper::logoThemeDataImg('light') }}"
                data-app-dark-img="{{ Helper::logoThemeDataImg('dark') }}"
                alt="{{ config('app.name') }}"
                class="d-block"
                style="max-height: 3.25rem; width: auto; height: auto; max-width: 220px; object-fit: contain; object-position: left center;"
              >
            </div>
            <p class="mb-2">{{ auth()->user()->currentTeam->name }}</p>
            <p class="mb-0">{{ auth()->user()->email }}</p>
          </div>
          <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
              <h4 class="fw-medium mb-0">{{ __('Invoice') }} #{{ $invoice->number }}</h4>
              {!! $invoice->status_badge !!}
              @isset($reviewInbox)
                <div class="d-print-none">
                  <x-review-pin :target="$invoice" header />
                </div>
              @endisset
            </div>
            <div class="mb-2 pt-1">
              <span>{{ __('Date') }}:</span>
              <span class="fw-medium">{{ \Carbon\Carbon::parse($invoice->date)->format('d-m-Y') }}</span>
            </div>
            @if($displayDueDate)
            <div class="mb-2 pt-1">
              <span>{{ __('Due Date') }}:</span>
              <span class="fw-medium">{{ \Carbon\Carbon::parse($displayDueDate)->format('d-m-Y') }}</span>
            </div>
            @endif
            <div @class(['pt-1', 'mb-2' => filled($paymentMethodLabel)])>
              <span>{{ __('Operation') }}:</span>
              <span class="fw-medium">{{ $invoice->operation === 'sell' ? __('Sale') : __('Purchase') }}</span>
            </div>
            @if(filled($paymentMethodLabel))
            <div class="pt-1">
              <span>{{ __('invoice_payment.type') }}:</span>
              <span class="fw-medium">{{ $paymentMethodLabel }}</span>
            </div>
            @endif
          </div>
        </div>

        <hr class="my-4 mx-n4" />

        <div class="row p-sm-3 p-0">
          @if($billTo)
          <div class="col-12 mb-2">
            <p class="mb-0 fw-medium">{{ $billTo->name }}</p>
          </div>
          <div class="col-xl-6 col-md-6 col-12 mb-xl-0 mb-md-0 mb-3">
            @if($billTo->taxId !== '')
            <p class="mb-1">
              <span class="text-muted">{{ __('CUIT') }}:</span>
              <span class="fw-medium">{{ $billTo->taxId }}</span>
            </p>
            @endif
            @if($billTo->fiscalCondition !== '')
            <p class="mb-0">
              <span class="text-muted">{{ __('Fiscal condition') }}:</span>
              <span class="fw-medium">{{ $billTo->fiscalCondition }}</span>
            </p>
            @endif
          </div>
          @if($billTo->hasContact())
          <div class="col-xl-6 col-md-6 col-12">
            @if($billTo->address !== '')
            <p class="mb-1">{{ $billTo->address }}</p>
            @endif
            @if($billTo->localityLine !== '')
            <p class="mb-1">{{ $billTo->localityLine }}</p>
            @endif
            @if($billTo->country !== '')
            <p class="mb-1">{{ $billTo->country }}</p>
            @endif
            @if($billTo->phone !== '')
            <p class="mb-1">{{ $billTo->phone }}</p>
            @endif
            @if($billTo->email !== '')
            <p class="mb-0">{{ $billTo->email }}</p>
            @endif
          </div>
          @endif
          @else
          <div class="col-12">
            <p class="mb-0 text-muted">{{ __('No enterprise assigned') }}</p>
          </div>
          @endif
        </div>

        <hr class="my-4 mx-n4" />

        @if($displayLineItems->isNotEmpty())
        <div class="table-responsive border-top">
          <table class="table m-0">
            <thead>
              <tr>
                <th>{{ __('Description') }}</th>
                <th class="text-center">{{ __('Quantity') }}</th>
                <th class="text-end">{{ __('Price') }}</th>
                <th class="text-end">{{ __('Discount') }}</th>
                <th class="text-end">{{ __('Total') }}</th>
              </tr>
            </thead>
            <tbody>
              @foreach($displayLineItems as $lineItem)
              @php
                $lineGrossAmount = round((float) $lineItem['unit_price'] * (float) $lineItem['quantity'], 2);
              @endphp
              <tr>
                <td>
                  <span>{{ $lineItem['description'] }}</span>
                  @if(filled($lineItem['category'] ?? null))
                    <small class="text-muted d-block">{{ $lineItem['category'] }}</small>
                  @endif
                </td>
                <td class="text-center">{{ (float) $lineItem['quantity'] == (int) $lineItem['quantity'] ? (int) $lineItem['quantity'] : \App\Helpers\Helpers::formatDecimal($lineItem['quantity']) }}</td>
                <td class="text-end text-nowrap">{{ $formatAmount($lineGrossAmount) }}</td>
                <td class="text-end text-nowrap">
                  @if((float) $lineItem['discount'] > 0)
                    <span class="text-danger">-{{ $formatAmount($lineItem['discount']) }}</span>
                  @else
                    <span class="text-muted">—</span>
                  @endif
                </td>
                <td class="text-end text-nowrap fw-medium">{{ $formatAmount($lineItem['total']) }}</td>
              </tr>
              @endforeach
              <tr>
                <td colspan="2" class="border-0 text-end pe-3 pt-3">{{ __('Subtotal') }}:</td>
                <td class="text-end border-0 pt-3 fw-medium text-nowrap">{{ $formatAmount($invoice->gross_amount) }}</td>
                <td class="border-0 pt-3"></td>
                <td class="border-0 pt-3"></td>
              </tr>
              @if($invoice->discount > 0)
              <tr>
                <td colspan="2" class="border-0 text-end pe-3">{{ __('Discount') }}:</td>
                <td class="border-0"></td>
                <td class="text-end border-0 text-danger fw-medium text-nowrap">-{{ $formatAmount($invoice->discount) }}</td>
                <td class="border-0"></td>
              </tr>
              @endif
              @if($showPendingBalance)
              <tr>
                <td colspan="2" class="border-0 text-end pe-3">{{ __('Balance') }}:</td>
                <td class="border-0"></td>
                <td class="border-0"></td>
                <td class="text-end border-0 text-nowrap">{!! $formatAmountWithReporting($invoice->balance, 'text-danger fw-medium') !!}</td>
              </tr>
              @endif
              <tr>
                <td colspan="2" class="border-0 text-end pe-3 pb-2 fw-medium">{{ __('Total') }}:</td>
                <td class="border-0 pb-2"></td>
                <td class="border-0 pb-2"></td>
                <td class="text-end border-0 pb-2 text-nowrap">{!! $formatAmountWithReporting($invoice->total_amount, 'h6 fw-medium') !!}</td>
              </tr>
            </tbody>
          </table>
        </div>
        @else
        <div class="alert alert-info mb-0">
          <div class="alert-body">
            {{ __('No items found for this invoice') }}
          </div>
        </div>
        <div class="table-responsive border-top">
          <table class="table m-0">
            <thead>
              <tr>
                <th>{{ __('Description') }}</th>
                <th class="text-center">{{ __('Quantity') }}</th>
                <th class="text-end">{{ __('Price') }}</th>
                <th class="text-end">{{ __('Discount') }}</th>
                <th class="text-end">{{ __('Total') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td colspan="2" class="border-0 text-end pe-3 pt-3">{{ __('Subtotal') }}:</td>
                <td class="text-end border-0 pt-3 fw-medium text-nowrap">{{ $formatAmount($invoice->gross_amount) }}</td>
                <td class="border-0 pt-3"></td>
                <td class="border-0 pt-3"></td>
              </tr>
              @if($invoice->discount > 0)
              <tr>
                <td colspan="2" class="border-0 text-end pe-3">{{ __('Discount') }}:</td>
                <td class="border-0"></td>
                <td class="text-end border-0 text-danger fw-medium text-nowrap">-{{ $formatAmount($invoice->discount) }}</td>
                <td class="border-0"></td>
              </tr>
              @endif
              @if($showPendingBalance)
              <tr>
                <td colspan="2" class="border-0 text-end pe-3">{{ __('Balance') }}:</td>
                <td class="border-0"></td>
                <td class="border-0"></td>
                <td class="text-end border-0 text-nowrap">{!! $formatAmountWithReporting($invoice->balance, 'text-danger fw-medium') !!}</td>
              </tr>
              @endif
              <tr>
                <td colspan="2" class="border-0 text-end pe-3 pb-2 fw-medium">{{ __('Total') }}:</td>
                <td class="border-0 pb-2"></td>
                <td class="border-0 pb-2"></td>
                <td class="text-end border-0 pb-2 text-nowrap">{!! $formatAmountWithReporting($invoice->total_amount, 'h6 fw-medium') !!}</td>
              </tr>
            </tbody>
          </table>
        </div>
        @endif

        <hr class="my-4" />

        <div class="row">
          <div class="col-12">
            <span class="fw-medium">{{ __('Note') }}:</span>
            @if($exchangeRateNote)
              <span>{{ $exchangeRateNote }}</span>
            @else
              <span>{{ __('Invoice auto-generated from imported data') }}</span>
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>
  <!-- /Invoice -->

  <!-- Invoice Actions -->
  <div class="col-xl-3 col-md-4 col-12 invoice-actions">
    @if (session('success'))
      <div class="alert alert-success alert-dismissible mb-3" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    @endif
    @if (session('warning'))
      <div class="alert alert-warning alert-dismissible mb-3" role="alert">
        {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    @endif
    @if (session('error'))
      <div class="alert alert-warning alert-dismissible mb-3" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    @endif
    @php
        $supplierDocumentExternalId = trim((string) $invoice->source_reference_id);
        $canAttachSupplierDocument = auth()->user()->can('update', $invoice)
            && ! str_starts_with($supplierDocumentExternalId, 'in_')
            && ! str_starts_with($supplierDocumentExternalId, 'cn_');
        $savedSupplierDocumentName = $supplierDocumentName ?? '';
    @endphp
    @if ($canAttachSupplierDocument)
    <div class="card mb-3">
      <div class="card-body">
        <h6 class="mb-2">{{ __('Supplier document') }}</h6>
        @if ($savedSupplierDocumentName !== '')
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <span class="small text-muted">{{ $savedSupplierDocumentName }}</span>
          <a href="{{ route('invoice.document.download', ['invoice' => $invoice->id, 'inline' => 1]) }}" target="_blank" rel="noopener" class="small">
            <i class="ti ti-external-link ti-xs me-1"></i>{{ __('Open') }}
          </a>
          <a href="{{ route('invoice.document.download', $invoice->id) }}" class="small">
            <i class="ti ti-download ti-xs me-1"></i>{{ __('Download') }}
          </a>
        </div>
        @else
        <p class="small text-muted mb-2">{{ __('Upload the supplier file so it can be downloaded from the accountant link.') }}</p>
        @endif
        <form method="POST" action="{{ route('invoice.document.store', $invoice) }}" enctype="multipart/form-data" id="invoiceSupplierDocumentForm">
          @csrf
          <input type="file" id="invoice_document_file" name="document_file" class="d-none" accept=".pdf,.jpg,.jpeg,.png,.webp">
          <div
            id="invoice-document-drop-zone"
            class="border rounded p-3 mb-2 position-relative @error('document_file') border-danger @enderror"
            style="border-style: dashed !important; cursor: pointer;"
            role="button"
            tabindex="0"
            aria-label="{{ __('Drop a file or click to upload') }}"
          >
            <div id="invoice-document-file-meta" class="d-none text-center">
              <span id="invoice-selected-document-name" class="text-primary small text-truncate d-block"></span>
              <span class="text-muted small">{{ __('Saving document...') }}</span>
            </div>
            <div id="invoice-document-drop-empty" class="d-flex flex-column align-items-center justify-content-center text-center">
              <i class="ti ti-cloud-upload ti-lg mb-2 text-muted"></i>
              <p class="mb-1 fw-medium">{{ __('Drop a file or click to upload') }}</p>
              <p class="mb-0 text-muted small">{{ __('PDF, JPG, PNG or WEBP') }}</p>
            </div>
          </div>
          <small id="invoice-document-drop-error" class="text-danger d-none d-block mb-2"></small>
          @error('document_file')
          <small class="text-danger d-block mb-2">{{ $message }}</small>
          @enderror
        </form>
      </div>
    </div>
    @endif
    <div class="card">
      <div class="card-body">
        <a class="btn btn-primary d-grid w-100 mb-2" href="{{ route('invoice.index', $invoiceListState ?? []) }}">
          <i class="ti ti-arrow-left ti-xs me-2"></i>
          {{ __('Back to List') }}
        </a>
        @if ($invoice->enterprise)
          @can('view', $invoice->enterprise)
          <a class="btn btn-label-secondary d-grid w-100 mb-2" href="{{ route('client.show', $invoice->enterprise->id) }}">
            <i class="ti ti-building ti-xs me-2"></i>
            {{ __('Ver empresa') }}
          </a>
          @endcan
        @endif
        @if ($invoicePrintUrl)
        <a class="btn btn-label-secondary d-grid w-100 mb-2" target="_blank" rel="noopener noreferrer" href="{{ $invoicePrintUrl }}">
          <i class="ti ti-printer ti-xs me-2"></i>
          {{ __('Print') }}
        </a>
        @endif
        @if ($invoiceDownloadUrl)
        <a class="btn btn-label-secondary d-grid w-100 mb-2" target="_blank" rel="noopener noreferrer" href="{{ $invoiceDownloadUrl }}">
          <i class="ti ti-download ti-xs me-2"></i>
          {{ __('Download') }}
        </a>
        @endif
        @if ($invoiceStripeDashboardUrl && ! auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
        <a class="btn btn-label-primary d-grid w-100 mb-2" target="_blank" rel="noopener noreferrer" href="{{ $invoiceStripeDashboardUrl }}">
          <i class="ti ti-brand-stripe ti-xs me-2"></i>
          {{ __('View in Stripe') }}
        </a>
        @endif
        @if ($canFinalizeDraft ?? false)
        <button type="button" class="btn btn-success d-grid w-100 mb-2" data-bs-toggle="modal" data-bs-target="#finalizeDraftModal">
          <i class="ti ti-file-invoice ti-xs me-2"></i>
          {{ __('Create invoice') }}
        </button>
        @endif
        @if ($canDiscardDraft ?? false)
        <button type="button" class="btn btn-danger d-grid w-100 mb-2" data-bs-toggle="modal" data-bs-target="#discardDraftModal">
          <i class="ti ti-trash ti-xs me-2"></i>
          {{ __('Delete draft') }}
        </button>
        @endif
        @if ($originalInvoice)
        <a class="btn btn-label-primary d-grid w-100 mb-2" href="{{ route('invoice.show', $originalInvoice->id) }}">
          <i class="ti ti-file-invoice ti-xs me-2"></i>
          {{ __('invoice_credit_note.view_original') }}
          <span class="small fw-normal">#{{ $originalInvoice->number }}</span>
        </a>
        @endif
        @if ($existingCreditNote)
        <a class="btn btn-label-info d-grid w-100 mb-2" href="{{ route('invoice.show', $existingCreditNote->id) }}">
          <i class="ti ti-receipt-refund ti-xs me-2"></i>
          {{ __('invoice_credit_note.view_existing') }}
          <span class="small fw-normal">#{{ $existingCreditNote->number }}</span>
        </a>
        @elseif ($canShowCreditNoteForm)
        <button
          type="button"
          class="btn btn-label-info d-grid w-100 mb-2"
          id="creditNoteOpenBtn"
        >
          <i class="ti ti-receipt-refund ti-xs me-2"></i>
          {{ __('invoice_credit_note.create_title') }}
        </button>
        @endif
        @can('invoice.edit')
        <a class="btn btn-label-secondary d-grid w-100 mb-2" href="#">
          <i class="ti ti-edit ti-xs me-2"></i>
          {{ __('Edit Invoice') }}
        </a>
        @endcan
        @if (! ($canDiscardDraft ?? false))
        @can('delete', $invoice)
        <button class="btn btn-danger d-grid w-100" onclick="deleteInvoice({{ $invoice->id }})">
          <i class="ti ti-trash ti-xs me-2"></i>
          {{ __('Delete Invoice') }}
        </button>
        @endcan
        @endif
      </div>
    </div>

    @unless ($invoice->isCreditNote())
    @if (isset($paymentDetails) && $paymentDetails->isNotEmpty())
    <div class="card mt-3">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h6 class="mb-0">{{ __('Payments') }}</h6>
          @if ($canResyncPayment)
          <form method="POST" action="{{ route('invoice.resync-payment', $invoice) }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-icon btn-primary" title="{{ __('invoice_payment.resync_button') }}">
              <i class="ti ti-refresh ti-xs"></i>
            </button>
          </form>
          @endif
        </div>
        @foreach ($paymentDetails as $paymentDetail)
          <div @class(['mb-0' => $loop->last, 'mb-3 pb-3 border-bottom' => ! $loop->last])>
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <span class="fw-medium">{{ \Carbon\Carbon::parse($paymentDetail['date'])->format('d-m-Y') }}</span>
              @if($paymentDetail['status_html'])
                {!! $paymentDetail['status_html'] !!}
              @endif
            </div>
            <p @class(['mb-2 fw-medium', 'text-success' => $paymentDetail['is_income'], 'text-danger' => ! $paymentDetail['is_income']])>
              {{ $paymentDetail['is_income'] ? '+' : '-' }}{{ $formatPaymentAmount($paymentDetail['amount'], $paymentDetail['currency_code']) }}
            </p>
            @if($paymentDetail['method'])
            <p class="mb-1">
              <span class="text-muted">{{ __('Type') }}:</span>
              <span class="fw-medium">{{ $paymentDetail['method'] }}</span>
            </p>
            @endif
            @if($paymentDetail['account'])
            <p class="mb-1">
              <span class="text-muted">{{ __('Account') }}:</span>
              <span class="fw-medium">{{ $paymentDetail['account'] }}</span>
            </p>
            @endif
            @if(! empty($paymentDetail['mercadopago']['operation_number']))
            <p class="mb-1">
              <span class="text-muted">{{ __('invoice_payment.mp_operation') }}:</span>
              <span class="fw-medium">{{ $paymentDetail['mercadopago']['operation_number'] }}</span>
            </p>
            @endif
            @if(! empty($paymentDetail['mercadopago']['identification_code']))
            <p class="mb-1">
              <span class="text-muted">{{ __('invoice_payment.mp_identification') }}:</span>
              <span class="fw-medium">{{ $paymentDetail['mercadopago']['identification_code'] }}</span>
            </p>
            @endif
            @if(! empty($paymentDetail['mercadopago']['cbu']))
            <p class="mb-0">
              <span class="text-muted">{{ __('invoice_payment.mp_cbu') }}:</span>
              <span class="fw-medium">{{ $paymentDetail['mercadopago']['cbu'] }}</span>
            </p>
            @endif
          </div>
        @endforeach
        @if (! empty($paymentObservations) && $paymentObservations->isNotEmpty())
          <div class="mt-3 pt-3 border-top">
            <p class="mb-2 fw-medium">{{ __('invoice_payment.observation_title') }}</p>
            @foreach ($paymentObservations as $observation)
              <p class="mb-1 text-muted">
                {{ $formatPaymentAmount((float) $observation->amount, $invoice->currency_code) }}
                · {{ $observation->remarks }}
              </p>
            @endforeach
          </div>
        @endif
      </div>
    </div>
    @endif
    @if ($paymentFormDefaults && ! empty($paymentFormDefaults['accounts']))
    @php
        $manualPaymentUrl = route('invoice.payments.store', $invoice);
        $electronicPaymentUrl = route('invoice.electronic-payments.store', $invoice);
        $showElectronicFields = $canLinkElectronicPayment;
        $mpAccountIds = $paymentFormDefaults['mercadopago_account_ids'] ?? [];
        $selectedAccountId = old('account_id', $paymentFormDefaults['account_id']);
        $startInMercadoPagoMode = $showElectronicFields
            && $selectedAccountId
            && in_array((int) $selectedAccountId, array_map('intval', $mpAccountIds), true);
    @endphp
    <div class="card mt-3">
      <div class="card-body">
        <h6 class="mb-3">{{ __('invoice_payment.register_title') }}</h6>
        @if ($errors->has('payment_sync_id'))
          <div class="alert alert-danger py-2">{{ $errors->first('payment_sync_id') }}</div>
        @endif
        <form
          action="{{ $manualPaymentUrl }}"
          method="POST"
          class="row g-3"
          id="invoiceManualPaymentForm"
          data-manual-action="{{ $manualPaymentUrl }}"
          data-electronic-action="{{ $electronicPaymentUrl }}"
        >
          @csrf
          <div class="col-12 js-manual-payment-field">
            <label for="amount" class="form-label">{{ __('invoice_payment.amount') }} <span class="text-danger">*</span></label>
            @php
                $amountInput = old('amount', $paymentFormDefaults['amount']);
                $parsedAmount = \App\Helpers\Helpers::parseDecimalInput($amountInput);
                $amountDisplay = \App\Helpers\Helpers::formatDecimal((float) ($parsedAmount ?? $paymentFormDefaults['amount']));
            @endphp
            <div class="input-group">
              <input
                type="text"
                inputmode="decimal"
                name="amount"
                id="amount"
                class="form-control @error('amount') is-invalid @enderror"
                value="{{ $amountDisplay }}"
                required
              >
              <span class="input-group-text">{{ $paymentFormDefaults['currency_code'] }}</span>
            </div>
            @error('amount')
              <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-12 js-manual-payment-field">
            <x-input-date
              id="date"
              label="{{ __('invoice_payment.date') }} (*)"
              value="{{ old('date', $paymentFormDefaults['date']) }}"
            />
          </div>
          <div class="col-12">
            <div class="form-group">
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-1" style="min-height: 2.25rem;">
                <label for="account_id" class="form-label mb-0">{{ __('invoice_payment.account') }} <span class="text-danger">*</span></label>
              </div>
              <select
                id="account_id"
                name="account_id"
                class="form-control select2 @error('account_id') is-invalid @enderror"
                data-placeholder="{{ __('Select') }}"
                required
              >
                <option value="">{{ __('Select') }}</option>
                @foreach ($paymentFormDefaults['accounts'] as $accountOption)
                  <option
                    value="{{ $accountOption['id'] }}"
                    data-mercadopago="{{ ! empty($accountOption['is_mercadopago']) ? '1' : '0' }}"
                    data-payment-types="{{ implode(',', $accountOption['payment_type_ids'] ?? []) }}"
                    @selected((string) $selectedAccountId === (string) $accountOption['id'])
                  >{{ $accountOption['name'] }}</option>
                @endforeach
              </select>
              @error('account_id')
                <div class="invalid-feedback d-block">{{ $message }}</div>
              @enderror
            </div>
          </div>
          <div class="col-12 js-manual-payment-field" id="invoicePaymentTypeField">
            <x-input-select
              id="type_id"
              label="{{ __('invoice_payment.type') }}"
              :options="$paymentFormDefaults['payment_types']"
              value="{{ old('type_id', $paymentFormDefaults['type_id']) }}"
              placeholder="{{ __('Select') }}"
              :required="true"
            />
          </div>
          @if ($showElectronicFields)
          <div class="col-12" id="invoicePaymentSyncField" @unless ($startInMercadoPagoMode) style="display:none" @endunless>
            <label for="payment_sync_id" class="form-label">{{ __('invoice_payment.electronic_sync') }}</label>
            <select
              id="payment_sync_id"
              name="payment_sync_id"
              class="form-control"
              data-placeholder="{{ __('invoice_payment.electronic_sync_placeholder') }}"
              data-search-url="{{ route('payments.syncs.mercadopago.search') }}"
            >
              <option value="">{{ __('invoice_payment.electronic_sync_placeholder') }}</option>
              @if (! empty($selectedElectronicPaymentSync))
                <option
                  value="{{ $selectedElectronicPaymentSync['id'] }}"
                  selected
                  data-operation-number="{{ $selectedElectronicPaymentSync['operation_number'] }}"
                  data-identification-code="{{ $selectedElectronicPaymentSync['identification_code'] }}"
                  data-amount="{{ $selectedElectronicPaymentSync['amount'] }}"
                  data-date="{{ $selectedElectronicPaymentSync['date'] }}"
                >{{ $selectedElectronicPaymentSync['text'] }}</option>
              @endif
            </select>
            <div class="form-text">{{ __('invoice_payment.electronic_hint') }}</div>
          </div>
          <div class="col-12" id="invoicePaymentReferenceFields" @unless ($startInMercadoPagoMode) style="display:none" @endunless>
            <div class="row g-3">
              <div class="col-12">
                <x-input-general
                  id="mp_operation_number"
                  label="{{ __('invoice_payment.mp_operation_number') }}"
                  value="{{ old('mp_operation_number', $selectedElectronicPaymentSync['operation_number'] ?? '') }}"
                  maxlength="64"
                />
              </div>
              <div class="col-12">
                <x-input-general
                  id="mp_identification_code"
                  label="{{ __('invoice_payment.mp_identification_code') }}"
                  value="{{ old('mp_identification_code', $selectedElectronicPaymentSync['identification_code'] ?? '') }}"
                  maxlength="120"
                />
              </div>
            </div>
            <div class="form-text">{{ __('invoice_payment.mp_reference_hint') }}</div>
          </div>
          @endif
          <div class="col-12 js-manual-payment-field">
            <x-input-textarea
              id="remarks"
              label="{{ __('invoice_payment.remarks') }}"
              value="{{ old('remarks', '') }}"
            />
          </div>
          <div class="col-12">
            <button type="submit" class="btn btn-primary w-100" id="invoicePaymentSubmitBtn">
              <i class="ti ti-cash me-1" id="invoicePaymentSubmitIcon"></i>
              <span id="invoicePaymentSubmitLabel">{{ __('invoice_payment.submit') }}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
    @elseif ($canLinkElectronicPayment)
    <div class="card mt-3">
      <div class="card-body">
        <h6 class="mb-3">{{ __('invoice_payment.electronic_title') }}</h6>
        <p class="mb-0 text-muted">{{ __('invoice_payment.electronic_empty') }}</p>
        <a href="{{ route('payments.syncs.mercadopago.index') }}" class="btn btn-sm btn-label-secondary mt-2">
          <i class="ti ti-list me-1"></i>{{ __('invoice_payment.electronic_open_queue') }}
        </a>
      </div>
    </div>
    @endif
    @endunless
  </div>
  <!-- /Invoice Actions -->
</div>

@if ($canFinalizeDraft ?? false)
<div class="modal fade" id="finalizeDraftModal" tabindex="-1" aria-labelledby="finalizeDraftModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST" action="{{ route('invoice.finalize-draft', $invoice) }}">
        @csrf
        @foreach ($invoiceListState ?? [] as $listKey => $listValue)
        <input type="hidden" name="{{ $listKey }}" value="{{ $listValue }}">
        @endforeach
        <div class="modal-header">
          <h5 class="modal-title" id="finalizeDraftModalLabel">
            <i class="ti ti-file-invoice me-2"></i>{{ __('Create invoice') }}
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
        </div>
        <div class="modal-body">
          <p class="mb-0">{{ __('Create this invoice from the Stripe draft? Stripe will issue it and may attempt to collect payment.') }}</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">
            {{ __('Cancel') }}
          </button>
          <button type="submit" class="btn btn-success">
            <i class="ti ti-file-invoice me-1"></i>{{ __('Create invoice') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@if ($canDiscardDraft ?? false)
<div class="modal fade" id="discardDraftModal" tabindex="-1" aria-labelledby="discardDraftModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST" action="{{ route('invoice.discard-draft', $invoice) }}">
        @csrf
        @foreach ($invoiceListState ?? [] as $listKey => $listValue)
        <input type="hidden" name="{{ $listKey }}" value="{{ $listValue }}">
        @endforeach
        <div class="modal-header">
          <h5 class="modal-title" id="discardDraftModalLabel">
            <i class="ti ti-trash me-2"></i>{{ __('Delete draft') }}
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
        </div>
        <div class="modal-body">
          <p class="mb-0">{{ __('Delete this Stripe draft from Humano and Stripe? This cannot be undone.') }}</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">
            {{ __('Cancel') }}
          </button>
          <button type="submit" class="btn btn-danger">
            <i class="ti ti-trash me-1"></i>{{ __('Delete draft') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@if ($canUpdatePaymentStatus)
<div class="modal fade" id="paymentStatusModal" tabindex="-1" aria-labelledby="paymentStatusModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form id="paymentStatusForm" method="POST">
        @csrf
        @method('PATCH')
        <div class="modal-header">
          <h5 class="modal-title" id="paymentStatusModalLabel">
            <i class="ti ti-status-change me-2"></i>{{ __('payment_status.modal_title') }}
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
        </div>
        <div class="modal-body">
          <label for="payment_status" class="form-label">{{ __('payment_status.status') }}</label>
          <select
            id="payment_status"
            name="status"
            class="form-select @error('status') is-invalid @enderror"
            required
          >
            @foreach ($paymentStatusOptions as $statusValue => $statusLabel)
              <option value="{{ $statusValue }}">{{ $statusLabel }}</option>
            @endforeach
          </select>
          @error('status')
            <div class="invalid-feedback d-block">{{ $message }}</div>
          @enderror
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">
            {{ __('Cancel') }}
          </button>
          <button type="submit" class="btn btn-primary">
            <i class="ti ti-check me-1"></i>{{ __('payment_status.save') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@if ($canShowCreditNoteForm && ! $existingCreditNote)
<div class="modal fade" id="creditNoteModal" tabindex="-1" aria-labelledby="creditNoteModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form
        action="{{ route('invoice.credit-notes.store', $invoice) }}"
        method="POST"
        onsubmit="return confirm(@json(__('invoice_credit_note.confirm')))"
      >
        @csrf
        <div class="modal-header">
          <h5 class="modal-title" id="creditNoteModalLabel">
            <i class="ti ti-receipt-refund me-2"></i>{{ __('invoice_credit_note.create_title') }}
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
        </div>
        <div class="modal-body">
          @unless ($canIssueCreditNote)
            <div class="alert alert-warning mb-3" role="alert">
              {{ __('invoice_credit_note.errors.stripe_not_configured') }}
            </div>
          @endunless
          <label for="credit_note_reason" class="form-label">{{ __('invoice_credit_note.reason') }}</label>
          <select
            id="credit_note_reason"
            name="reason"
            class="form-control select2 @error('reason') is-invalid @enderror"
            data-placeholder="{{ __('invoice_credit_note.reason') }}"
            @disabled(! $canIssueCreditNote)
            required
          >
            @foreach ($creditNoteReasons as $reason)
              <option value="{{ $reason }}" @selected(old('reason', $defaultCreditNoteReason) === $reason)>
                {{ __('invoice_credit_note.reasons.'.$reason) }}
              </option>
            @endforeach
          </select>
          @error('reason')
            <div class="invalid-feedback d-block">{{ $message }}</div>
          @enderror
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">
            {{ __('Cancel') }}
          </button>
          <button type="submit" class="btn btn-primary" @disabled(! $canIssueCreditNote)>
            <i class="ti ti-receipt-refund me-1"></i>{{ __('invoice_credit_note.issue_button') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@section('page-script')
<script>
function deleteInvoice(id) {
    if (confirm('{{ __("Are you sure you want to delete this invoice?") }}')) {
        fetch(`/invoice/destroy/${id}`, {
            method: 'DELETE',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            }
        }).then(async (response) => {
            const body = await response.json().catch(() => ({}));
            if (response.ok) {
                window.location.href = '{{ route("invoice.index") }}';
                return;
            }
            alert(body.message || '{{ __("Could not delete the invoice.") }}');
        }).catch(() => {
            alert('{{ __("Could not delete the invoice.") }}');
        });
    }
}

@if (! empty($paymentFormDefaults['accounts'] ?? null))
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('invoiceManualPaymentForm');
    if (! form) {
        return;
    }

    const accountSelect = document.getElementById('account_id');
    const syncField = document.getElementById('invoicePaymentSyncField');
    const referenceFields = document.getElementById('invoicePaymentReferenceFields');
    const syncSelect = document.getElementById('payment_sync_id');
    const operationInput = document.getElementById('mp_operation_number');
    const identificationInput = document.getElementById('mp_identification_code');
    const invoiceBalance = Number(@json((float) $paymentFormDefaults['amount']));
    let selectedSyncAmount = null;
    const typeSelect = document.getElementById('type_id');
    const amountInput = document.getElementById('amount');
    const dateInput = document.getElementById('date');
    const remarksInput = document.getElementById('remarks');
    const submitLabel = document.getElementById('invoicePaymentSubmitLabel');
    const submitIcon = document.getElementById('invoicePaymentSubmitIcon');
    const manualFields = form.querySelectorAll('.js-manual-payment-field');
    const manualAction = form.getAttribute('data-manual-action');
    const electronicAction = form.getAttribute('data-electronic-action');
    const manualSubmitLabel = @json(__('invoice_payment.submit'));
    const electronicSubmitLabel = @json(__('invoice_payment.electronic_submit'));
    const paymentTypes = @json($paymentFormDefaults['payment_types']);

    function setFieldEnabled(el, enabled) {
        if (! el) {
            return;
        }
        el.disabled = ! enabled;
        if (enabled) {
            el.setAttribute('name', el.id);
        } else {
            el.removeAttribute('name');
        }
    }

    function applyTypeOptions(allowedIds) {
        if (! typeSelect) {
            return;
        }

        const allowed = allowedIds.map(String);
        const current = typeSelect.value;
        const next = allowed.includes(current) ? current : (allowed[0] || '');

        typeSelect.innerHTML = '';
        paymentTypes.forEach(function (type) {
            if (! allowed.includes(String(type.id))) {
                return;
            }

            const option = document.createElement('option');
            option.value = String(type.id);
            option.textContent = type.name;
            option.selected = String(type.id) === String(next);
            typeSelect.appendChild(option);
        });

        if (window.jQuery && jQuery(typeSelect).hasClass('select2-hidden-accessible')) {
            jQuery(typeSelect).trigger('change.select2');
        }
    }

    function parseAmount(value) {
        if (value === null || value === undefined) {
            return NaN;
        }

        let normalized = String(value).trim().replace(/\s+/g, '');
        if (normalized === '') {
            return NaN;
        }

        const hasComma = normalized.indexOf(',') !== -1;
        const hasDot = normalized.indexOf('.') !== -1;
        if (hasComma && hasDot) {
            if (normalized.lastIndexOf(',') > normalized.lastIndexOf('.')) {
                normalized = normalized.replace(/\./g, '').replace(',', '.');
            } else {
                normalized = normalized.replace(/,/g, '');
            }
        } else if (hasComma) {
            normalized = normalized.replace(',', '.');
        }

        return Number(normalized);
    }

    function formatAmount(value) {
        return Number(value).toFixed(2).replace('.', ',');
    }

    function selectedSyncOption() {
        if (! syncSelect || syncSelect.value === '') {
            return null;
        }

        return syncSelect.options[syncSelect.selectedIndex] || null;
    }

    function syncAmountFromSelection(data) {
        if (data && data.amount !== undefined && data.amount !== null && data.amount !== '') {
            return Number(data.amount);
        }

        const option = selectedSyncOption();
        if (option && option.getAttribute('data-amount')) {
            return Number(option.getAttribute('data-amount'));
        }

        return selectedSyncAmount;
    }

    function fillReferenceFromSync(data) {
        const operation = data && data.operation_number ? String(data.operation_number) : '';
        const identification = data && data.identification_code ? String(data.identification_code) : '';
        const option = selectedSyncOption();

        if (operationInput) {
            operationInput.value = operation || (option ? (option.getAttribute('data-operation-number') || '') : '');
        }
        if (identificationInput) {
            identificationInput.value = identification || (option ? (option.getAttribute('data-identification-code') || '') : '');
        }

        selectedSyncAmount = syncAmountFromSelection(data);

        if (amountInput && selectedSyncAmount !== null && ! Number.isNaN(selectedSyncAmount)) {
            const nextAmount = Math.min(selectedSyncAmount, invoiceBalance);
            amountInput.value = formatAmount(nextAmount);
        }

        const dateValue = data && data.date ? String(data.date) : (option ? (option.getAttribute('data-date') || '') : '');
        if (dateInput && dateValue !== '') {
            if (dateInput._flatpickr) {
                dateInput._flatpickr.setDate(dateValue, true, 'Y-m-d');
            } else {
                dateInput.value = dateValue;
            }
        }
    }

    function usesFullElectronicLink() {
        if (! syncSelect || syncSelect.value === '' || selectedSyncAmount === null || Number.isNaN(selectedSyncAmount)) {
            return false;
        }

        const amount = amountInput ? parseAmount(amountInput.value) : NaN;
        if (Number.isNaN(amount)) {
            return false;
        }

        return Math.abs(selectedSyncAmount - amount) < 0.009 && selectedSyncAmount - invoiceBalance <= 0.009;
    }

    function togglePaymentMode() {
        if (! accountSelect) {
            return;
        }

        const selected = accountSelect.options[accountSelect.selectedIndex];
        const isMercadoPago = selected && selected.getAttribute('data-mercadopago') === '1' && !! syncField;
        const syncChosen = isMercadoPago && syncSelect && syncSelect.value !== '';
        const electronicLink = isMercadoPago && usesFullElectronicLink();
        const allowedTypes = selected
            ? String(selected.getAttribute('data-payment-types') || '').split(',').filter(Boolean)
            : [];

        form.action = electronicLink ? electronicAction : manualAction;

        manualFields.forEach(function (field) {
            field.style.display = '';
        });

        if (syncField) {
            syncField.style.display = isMercadoPago ? '' : 'none';
        }
        if (referenceFields) {
            referenceFields.style.display = isMercadoPago ? '' : 'none';
        }

        applyTypeOptions(allowedTypes);
        setFieldEnabled(amountInput, ! electronicLink);
        setFieldEnabled(dateInput, ! electronicLink);
        setFieldEnabled(typeSelect, ! electronicLink);
        setFieldEnabled(remarksInput, ! electronicLink);
        setFieldEnabled(syncSelect, isMercadoPago);
        setFieldEnabled(operationInput, isMercadoPago && ! electronicLink);
        setFieldEnabled(identificationInput, isMercadoPago && ! electronicLink);

        if (amountInput) {
            amountInput.required = ! electronicLink;
        }
        if (typeSelect) {
            typeSelect.required = ! electronicLink;
        }
        if (syncSelect) {
            syncSelect.required = false;
        }

        if (submitLabel) {
            submitLabel.textContent = electronicLink ? electronicSubmitLabel : manualSubmitLabel;
        }
        if (submitIcon) {
            submitIcon.className = electronicLink ? 'ti ti-link me-1' : 'ti ti-cash me-1';
        }
    }

    if (syncSelect && window.jQuery && jQuery.fn.select2 && ! jQuery(syncSelect).hasClass('select2-hidden-accessible')) {
        jQuery(syncSelect).select2({
            placeholder: syncSelect.getAttribute('data-placeholder') || '',
            allowClear: true,
            width: '100%',
            minimumInputLength: 3,
            ajax: {
                url: syncSelect.getAttribute('data-search-url'),
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return { q: params.term || '' };
                },
                processResults: function (data) {
                    return {
                        results: ((data && data.results) || []).map(function (row) {
                            return Object.assign({}, row, {
                                operation_number: row.operation_number || '',
                                identification_code: row.identification_code || '',
                                disabled: !!row.disabled,
                            });
                        }),
                    };
                },
            },
        });
    }

    if (window.jQuery && jQuery.fn.select2 && accountSelect && ! jQuery(accountSelect).hasClass('select2-hidden-accessible')) {
        jQuery(accountSelect).select2();
    }

    if (window.jQuery) {
        jQuery(accountSelect).on('change', togglePaymentMode);
        if (syncSelect) {
            jQuery(syncSelect).on('change', function () {
                if (syncSelect.value === '') {
                    selectedSyncAmount = null;
                    if (operationInput) {
                        operationInput.value = '';
                    }
                    if (identificationInput) {
                        identificationInput.value = '';
                    }
                }
                togglePaymentMode();
            });
            jQuery(syncSelect).on('select2:select', function (event) {
                fillReferenceFromSync(event.params && event.params.data ? event.params.data : null);
                togglePaymentMode();
            });
        }
        if (amountInput) {
            amountInput.addEventListener('input', togglePaymentMode);
        }
    } else if (accountSelect) {
        accountSelect.addEventListener('change', togglePaymentMode);
        if (syncSelect) {
            syncSelect.addEventListener('change', togglePaymentMode);
        }
    }

    if (syncSelect && syncSelect.value !== '' && operationInput && operationInput.value === '') {
        fillReferenceFromSync(null);
    } else if (syncSelect && syncSelect.value !== '') {
        selectedSyncAmount = syncAmountFromSelection(null);
    }

    togglePaymentMode();
});
@endif

@if ($canShowCreditNoteForm ?? false)
document.addEventListener('DOMContentLoaded', function () {
    const modalElement = document.getElementById('creditNoteModal');
    const openBtn = document.getElementById('creditNoteOpenBtn');

    if (! modalElement) {
        return;
    }

    if (modalElement.parentElement !== document.body) {
        document.body.appendChild(modalElement);
    }

    const reasonSelect = document.getElementById('credit_note_reason');
    if (reasonSelect && window.jQuery && jQuery.fn.select2 && ! jQuery(reasonSelect).hasClass('select2-hidden-accessible')) {
        jQuery(reasonSelect).select2({
            dropdownParent: jQuery(modalElement),
            width: '100%',
            minimumResultsForSearch: Infinity,
        });
    }

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);

    if (openBtn) {
        openBtn.addEventListener('click', function () {
            modal.show();
        });
    }

    @if ($errors->has('reason'))
    modal.show();
    @endif
});
@endif

@if ($canUpdatePaymentStatus ?? false)
document.addEventListener('DOMContentLoaded', function () {
    const modalElement = document.getElementById('paymentStatusModal');
    const form = document.getElementById('paymentStatusForm');
    const statusSelect = document.getElementById('payment_status');
    const updateStatusUrlTemplate = @json(route('payments.update-status', ['payment' => '__PAYMENT__']));

    if (! modalElement || ! form || ! statusSelect) {
        return;
    }

    // Keep the dialog above the Vuexy layout (transform/filter ancestors break Bootstrap
    // positioning and leave the backdrop covering the page while the dialog sits underneath).
    if (modalElement.parentElement !== document.body) {
        document.body.appendChild(modalElement);
    }

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);

    document.querySelectorAll('.payment-status-trigger').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            const paymentId = trigger.getAttribute('data-payment-id');
            const paymentStatus = trigger.getAttribute('data-payment-status');

            form.action = updateStatusUrlTemplate.replace('__PAYMENT__', paymentId);
            statusSelect.value = paymentStatus;
            modal.show();
        });
    });

    @if ($errors->has('status'))
    modal.show();
    @endif
});
@endif

document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('invoiceSupplierDocumentForm');
    const dropZone = document.getElementById('invoice-document-drop-zone');
    const input = document.getElementById('invoice_document_file');
    const emptyState = document.getElementById('invoice-document-drop-empty');
    const fileMeta = document.getElementById('invoice-document-file-meta');
    const fileName = document.getElementById('invoice-selected-document-name');
    const errorBox = document.getElementById('invoice-document-drop-error');
    const allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];
    const invalidFileMessage = @json(__('That file type is not allowed.'));
    let submitting = false;

    if (! form || ! dropZone || ! input) {
        return;
    }

    function submitSelectedFile() {
        if (submitting || ! input.files || input.files.length === 0) {
            return;
        }
        submitting = true;
        dropZone.style.pointerEvents = 'none';
        form.submit();
    }

    function showError(message) {
        if (! errorBox) {
            return;
        }
        errorBox.textContent = message;
        errorBox.classList.remove('d-none');
    }

    function clearError() {
        if (! errorBox) {
            return;
        }
        errorBox.textContent = '';
        errorBox.classList.add('d-none');
    }

    function extensionOf(file) {
        const name = String(file && file.name ? file.name : '');
        const parts = name.split('.');
        return parts.length > 1 ? parts.pop().toLowerCase() : '';
    }

    function renderSelectedFile() {
        const file = input.files && input.files[0] ? input.files[0] : null;
        const hasFile = !! file;

        if (emptyState) {
            emptyState.classList.toggle('d-none', hasFile);
        }
        if (fileMeta) {
            fileMeta.classList.toggle('d-none', ! hasFile);
        }
        if (fileName) {
            fileName.textContent = hasFile ? file.name : '';
        }
    }

    function assignFile(file) {
        if (! file) {
            return;
        }

        if (! allowedExtensions.includes(extensionOf(file))) {
            input.value = '';
            renderSelectedFile();
            showError(invalidFileMessage);
            return;
        }

        try {
            const transfer = new DataTransfer();
            transfer.items.add(file);
            input.files = transfer.files;
        } catch (error) {
            return;
        }

        clearError();
        renderSelectedFile();
        submitSelectedFile();
    }

    dropZone.addEventListener('click', function () {
        if (submitting) {
            return;
        }
        input.click();
    });

    dropZone.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }
        event.preventDefault();
        input.click();
    });

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function (eventName) {
        dropZone.addEventListener(eventName, function (event) {
            event.preventDefault();
            event.stopPropagation();
        });
    });

    dropZone.addEventListener('dragenter', function () {
        dropZone.classList.add('border-primary', 'bg-label-primary');
    });
    dropZone.addEventListener('dragover', function () {
        dropZone.classList.add('border-primary', 'bg-label-primary');
    });
    dropZone.addEventListener('dragleave', function () {
        dropZone.classList.remove('border-primary', 'bg-label-primary');
    });
    dropZone.addEventListener('drop', function (event) {
        dropZone.classList.remove('border-primary', 'bg-label-primary');
        const files = event.dataTransfer && event.dataTransfer.files ? event.dataTransfer.files : null;
        if (! files || files.length === 0) {
            return;
        }
        assignFile(files[0]);
    });

    input.addEventListener('change', function () {
        const file = input.files && input.files[0] ? input.files[0] : null;
        if (file && ! allowedExtensions.includes(extensionOf(file))) {
            input.value = '';
            renderSelectedFile();
            showError(invalidFileMessage);
            return;
        }
        clearError();
        renderSelectedFile();
        submitSelectedFile();
    });
});
</script>
@endsection
@endsection
