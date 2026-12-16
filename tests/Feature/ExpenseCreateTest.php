<?php

namespace Tests\Feature;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentType;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\ManualInvoiceDocumentService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExpenseCreateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            \Database\Seeders\PaymentTypeSeeder::class,
        ]);
    }

    public function test_create_page_is_accessible_for_authenticated_user(): void
    {
        $user = $this->makeAdminUser();
        $account = $this->createAccountForTeam($user);
        $this->createPaymentType();

        $response = $this->actingAs($user)->get(route('expense.create'));

        $response
            ->assertOk()
            ->assertSee('Registrar un nuevo gasto', false)
            ->assertSee($account->name, false)
            ->assertSee('Transferencia bancaria', false)
            ->assertSee('Crear proveedor', false)
            ->assertSee('Nota de crédito', false)
            ->assertSee('createSupplierModal', false)
            ->assertSee('open-create-supplier-modal', false)
            ->assertSee('Dirección fiscal', false)
            ->assertSee('NIF/CIF', false)
            ->assertSee('createSupplierUrl', false)
            ->assertSee('line-category-badge', false)
            ->assertSee('Sin categoría', false)
            ->assertSee('lineCategoryModal', false)
            ->assertSee('id="line-category-empty"', false)
            ->assertDontSee('>Ítems</h6>', false)
            ->assertSee('expense-submit-btn', false)
            ->assertSee('document-number-duplicate-warning', false);
    }

    public function test_create_page_prefills_fields_from_the_mailbox(): void
    {
        $user = $this->makeAdminUser();
        $this->createAccountForTeam($user);
        $this->createPaymentType();

        $response = $this->actingAs($user)->get(route('expense.create', [
            'date' => '2026-10-26',
            'document_number' => 'A-8841',
            'currency' => 'EUR',
            'concept' => 'Hosting anual',
            'base_amount' => '150.00',
            'remarks' => 'Correo de proveedor@example.com',
        ]));

        $response->assertOk();
        $response->assertSee('value="2026-10-26"', false);
        $response->assertSee('value="A-8841"', false);
        $response->assertSee('Hosting anual', false);
        $response->assertSee('150,00', false);
        $response->assertSee('Correo de proveedor@example.com', false);
        $this->assertMatchesRegularExpression(
            '/data-currency-code="EUR"\s+selected/s',
            $response->getContent(),
        );
    }

    public function test_create_page_disables_unavailable_document_types(): void
    {
        $user = $this->makeAdminUser();
        $this->createAccountForTeam($user);
        $this->createPaymentType();

        $response = $this->actingAs($user)->get(route('expense.create'));
        $html = $response->getContent();

        foreach (['depreciation', 'dividend', 'payroll', 'loan'] as $documentType)
        {
            $this->assertMatchesRegularExpression(
                '/<button[^>]*data-document-type="'.$documentType.'"[^>]*disabled[^>]*>/',
                $html,
            );
        }
    }

    public function test_store_rejects_disabled_document_types(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'payroll',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'NOM-001',
                'expense_category' => 'Payroll',
                'lines' => [[
                    'concept' => 'Salary',
                    'base_amount' => '100.00',
                    'vat_percent' => '0',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '100.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertSessionHasErrors('document_type');
    }

    public function test_store_accepts_spanish_formatted_amounts(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-ES-001',
                'expense_category' => 'Software subscriptions',
                'lines' => [
                    [
                        'concept' => 'Monthly SaaS',
                        'base_amount' => '1.234,56',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '1.493,82',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success');

        $payment = Payment::withoutGlobalScopes()->latest()->first();

        $this->assertNotNull($payment);
        $this->assertSame('1493.82', number_format((float) $payment->amount, 2, '.', ''));
    }

    public function test_store_saves_a_supplier_credit_note(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'credit_note',
                'enterprise_id' => $supplier->id,
                'date' => '2026-09-12',
                'document_number' => 'NC-PROV-001',
                'lines' => [[
                    'concept' => 'Abono hosting',
                    'base_amount' => '100.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-09-12',
                    'amount' => '121.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success', 'Nota de crédito guardada correctamente.');

        $invoice = Invoice::withoutGlobalScopes()->where('number', 'NC-PROV-001')->first();

        $this->assertNotNull($invoice);
        $this->assertSame('buy', $invoice->operation);
        $this->assertSame(2, (int) $invoice->type_id);
        $this->assertSame(4, (int) $invoice->status);
        $this->assertTrue($invoice->isCreditNote());
    }

    public function test_store_persists_line_category_on_invoice_item(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();
        $category = \App\Models\Category::factory()->create([
            'team_id' => (int) $user->current_team_id,
            'name' => 'Software',
            'status' => 1,
            'parent_id' => null,
        ]);

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-CAT-001',
                'lines' => [
                    [
                        'concept' => 'Licencia anual',
                        'category_id' => $category->id,
                        'base_amount' => '100,00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '121,00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success');

        $invoice = Invoice::withoutGlobalScopes()->latest('id')->first();
        $this->assertNotNull($invoice);

        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice->id,
            'description' => 'Licencia anual',
            'category_id' => $category->id,
        ]);
    }

    public function test_store_validates_required_fields_with_laravel(): void
    {
        $user = $this->makeAdminUser();

        $response = $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'lines' => [[
                    'concept' => '',
                    'base_amount' => '0,00',
                    'vat_percent' => '0',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '',
                    'amount' => '',
                    'type_id' => '',
                    'account_id' => '',
                    'status' => '',
                ]],
                'submit_action' => 'save',
            ]);

        $response->assertSessionHasErrors([
            'enterprise_id',
            'date',
            'lines.0.concept',
            'lines.0.base_amount' => 'Importe obligatorio',
        ]);
    }

    public function test_store_creates_expense_payment_and_redirects(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-001',
                'expense_category' => 'Software subscriptions',
                'lines' => [
                    [
                        'concept' => 'Monthly SaaS',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '121.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'remarks' => 'Main operations tool',
                'tags' => 'operations,saas',
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success');

        $payment = Payment::withoutGlobalScopes()->latest()->first();

        $this->assertNotNull($payment);
        $this->assertSame('expense', $payment->transaction_type->value);
        $this->assertSame($supplier->id, $payment->enterprise_id);
        $this->assertSame($account->id, $payment->account_id);
        $this->assertSame($paymentType->id, $payment->type_id);
        $this->assertSame(2, $payment->status);
        $this->assertSame('121.00', number_format((float) $payment->amount, 2, '.', ''));

        $invoice = Invoice::withoutGlobalScopes()->find($payment->invoice_id);
        $this->assertNotNull($invoice);
        $this->assertSame('buy', $invoice->operation);
        $this->assertSame('FAC-001', $invoice->number);
        $this->assertSame($supplier->id, $invoice->enterprise_id);
        $this->assertSame('121.00', number_format((float) $invoice->total_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->balance, 2, '.', ''));

        $invoiceItem = $invoice->items()->first();
        $this->assertNotNull($invoiceItem);
        $this->assertSame('Monthly SaaS', $invoiceItem->description);
        $this->assertSame('100.00', number_format((float) $invoiceItem->unit_price, 2, '.', ''));
        $this->assertSame('21.00', number_format((float) $invoiceItem->tax_percentage, 2, '.', ''));
        $this->assertSame('121.00', number_format((float) $invoiceItem->total, 2, '.', ''));
    }

    public function test_store_creates_invoice_without_payments_when_amount_empty(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-SIN-PAGO',
                'lines' => [
                    [
                        'concept' => 'Servicio mensual',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success');

        $this->assertSame(0, Payment::withoutGlobalScopes()->count());

        $invoice = Invoice::withoutGlobalScopes()->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertSame('FAC-SIN-PAGO', $invoice->number);
        $this->assertSame('121.00', number_format((float) $invoice->total_amount, 2, '.', ''));
        $this->assertSame('121.00', number_format((float) $invoice->balance, 2, '.', ''));
    }

    public function test_store_creates_multiple_payments_and_pending_balance(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-002',
                'lines' => [
                    [
                        'concept' => 'Servicio trimestral',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [
                    [
                        'payment_date' => '2026-06-22',
                        'amount' => '60.00',
                        'type_id' => $paymentType->id,
                        'account_id' => $account->id,
                        'status' => 2,
                    ],
                    [
                        'payment_date' => '2026-07-22',
                        'amount' => '61.00',
                        'type_id' => $paymentType->id,
                        'account_id' => $account->id,
                        'status' => 2,
                    ],
                ],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'));

        $payments = Payment::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertSame('60.00', number_format((float) $payments[0]->amount, 2, '.', ''));
        $this->assertSame('61.00', number_format((float) $payments[1]->amount, 2, '.', ''));

        $invoice = Invoice::withoutGlobalScopes()->find($payments[0]->invoice_id);
        $this->assertNotNull($invoice);
        $this->assertSame('121.00', number_format((float) $invoice->total_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->balance, 2, '.', ''));
    }

    public function test_store_rejects_payments_total_above_invoice_total(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'lines' => [
                    [
                        'concept' => 'Servicio',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [
                    [
                        'payment_date' => '2026-06-22',
                        'amount' => '100.00',
                        'type_id' => $paymentType->id,
                        'account_id' => $account->id,
                        'status' => 2,
                    ],
                    [
                        'payment_date' => '2026-07-22',
                        'amount' => '50.00',
                        'type_id' => $paymentType->id,
                        'account_id' => $account->id,
                        'status' => 2,
                    ],
                ],
                'submit_action' => 'save',
            ])
            ->assertSessionHasErrors(['payments.0.amount']);
    }

    public function test_store_allows_partial_payment_below_invoice_total(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'lines' => [
                    [
                        'concept' => 'Servicio',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [
                    [
                        'payment_date' => '2026-06-22',
                        'amount' => '50.00',
                        'type_id' => $paymentType->id,
                        'account_id' => $account->id,
                        'status' => 2,
                    ],
                ],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'));

        $payment = Payment::withoutGlobalScopes()->latest()->first();
        $invoice = Invoice::withoutGlobalScopes()->find($payment->invoice_id);

        $this->assertNotNull($payment);
        $this->assertNotNull($invoice);
        $this->assertSame('50.00', number_format((float) $payment->amount, 2, '.', ''));
        $this->assertSame('121.00', number_format((float) $invoice->total_amount, 2, '.', ''));
        $this->assertSame('71.00', number_format((float) $invoice->balance, 2, '.', ''));
    }

    public function test_store_rejects_payment_account_with_different_currency_without_exchange(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $arsAccount = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'code' => 'bank-ars',
            'name' => 'Banco Galicia',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'currency_id' => 978,
                'lines' => [
                    [
                        'concept' => 'Servicio',
                        'base_amount' => '291.29',
                        'vat_percent' => '0',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [
                    [
                        'payment_date' => '2026-06-22',
                        'amount' => '291.29',
                        'type_id' => $paymentType->id,
                        'account_id' => $arsAccount->id,
                        'status' => 2,
                    ],
                ],
                'submit_action' => 'save',
            ])
            ->assertSessionHasErrors([
                'payments.0.document_amount',
                'payments.0.exchange_rate',
            ]);
    }

    public function test_store_rejects_duplicate_document_number_for_same_supplier(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        Invoice::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'enterprise_id' => $supplier->id,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => 'FAC-001',
            'date' => '2026-06-01',
            'due_date' => '2026-06-01',
            'gross_amount' => 121,
            'discount' => 0,
            'total_amount' => 121,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'fac-001',
                'lines' => [[
                    'concept' => 'Servicio',
                    'base_amount' => '100.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '121.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertSessionHasErrors(['document_number']);

        $this->assertSame(0, Payment::withoutGlobalScopes()->count());
    }

    public function test_store_allows_same_document_number_for_different_supplier(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $otherSupplier = Enterprise::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'type_id' => 2,
            'status_id' => 1,
            'name' => 'Otro proveedor',
            'email' => 'otro@test.test',
        ]);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        Invoice::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'enterprise_id' => $supplier->id,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => 'FAC-001',
            'date' => '2026-06-01',
            'due_date' => '2026-06-01',
            'gross_amount' => 121,
            'discount' => 0,
            'total_amount' => 121,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $otherSupplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-001',
                'lines' => [[
                    'concept' => 'Servicio',
                    'base_amount' => '100.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '121.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'))
            ->assertSessionHas('success');
    }

    public function test_check_document_duplicate_endpoint_detects_existing_invoice(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'enterprise_id' => $supplier->id,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => 'FAC-DUP-001',
            'date' => '2026-06-10',
            'due_date' => '2026-06-10',
            'gross_amount' => 50,
            'discount' => 0,
            'total_amount' => 60.5,
            'balance' => 60.5,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        $this->actingAs($user)
            ->postJson(route('expense.check-document-duplicate'), [
                'enterprise_id' => $supplier->id,
                'document_number' => 'fac-dup-001',
            ])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('invoice.number', 'FAC-DUP-001');
    }

    public function test_check_document_duplicate_endpoint_returns_false_when_not_found(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);

        $this->actingAs($user)
            ->postJson(route('expense.check-document-duplicate'), [
                'enterprise_id' => $supplier->id,
                'document_number' => 'FAC-NUEVA',
            ])
            ->assertOk()
            ->assertJsonPath('duplicate', false);
    }

    public function test_store_validates_required_fields(): void
    {
        $user = $this->makeAdminUser();

        $this->actingAs($user)
            ->post(route('expense.store'), [])
            ->assertSessionHasErrors([
                'enterprise_id',
                'date',
                'lines',
            ]);
    }

    public function test_store_persists_uploaded_document_using_team_hash_path(): void
    {
        Storage::fake('public');

        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-06-22',
                'document_number' => 'FAC-HASH-001',
                'expense_category' => 'Comunicaciones',
                'lines' => [
                    [
                        'concept' => 'Factura mensual telefonía',
                        'base_amount' => '100.00',
                        'vat_percent' => '21',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'payments' => [[
                    'payment_date' => '2026-06-22',
                    'amount' => '121.00',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
                'document_file' => UploadedFile::fake()->create('Factura Yoigo Enero.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect(route('expense.index'));

        $teamHash = Team::generateTeamHash((int) $user->current_team_id);
        $storedFiles = Storage::disk('public')->allFiles("expenses/{$teamHash}");

        $this->assertNotEmpty($storedFiles);

        $payment = Payment::withoutGlobalScopes()->latest()->first();
        $this->assertNotNull($payment);
        $this->assertStringContainsString('/storage/expenses/'.$teamHash.'/', (string) $payment->remarks);

        $invoice = Invoice::withoutGlobalScopes()->find($payment->invoice_id);
        $this->assertNotNull($invoice);
        $this->assertSame($storedFiles[0], app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice));
    }

    public function test_store_keeps_uploaded_document_when_there_is_no_payment(): void
    {
        Storage::fake('public');

        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-09-28',
                'document_number' => '138619415',
                'lines' => [
                    [
                        'concept' => 'Domain Renewal',
                        'base_amount' => '24.19',
                        'vat_percent' => '0',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'submit_action' => 'save',
                'document_file' => UploadedFile::fake()->create('network-solutions.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect(route('expense.index'));

        $this->assertSame(0, Payment::withoutGlobalScopes()->count());

        $invoice = Invoice::withoutGlobalScopes()->where('number', '138619415')->first();
        $this->assertNotNull($invoice);
        $storedPath = app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice);
        $this->assertNotSame('', (string) $storedPath);
        Storage::disk('public')->assertExists((string) $storedPath);
    }

    public function test_store_keeps_the_document_uploaded_at_insertion_when_the_file_input_is_empty(): void
    {
        Storage::fake('public');

        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $token = app(ManualInvoiceDocumentService::class)->storePendingDocument(
            UploadedFile::fake()->create('network-solutions.pdf', 120, 'application/pdf'),
            (int) $user->current_team_id,
        );

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-09-28',
                'document_number' => '138619416',
                'pending_document_token' => $token,
                'lines' => [
                    [
                        'concept' => 'Domain Renewal',
                        'base_amount' => '24.19',
                        'vat_percent' => '0',
                        'retention_percent' => '0',
                        'allocation_percent' => '100',
                    ],
                ],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('expense.index'));

        $invoice = Invoice::withoutGlobalScopes()->where('number', '138619416')->first();
        $this->assertNotNull($invoice);
        $storedPath = app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice);
        $this->assertStringEndsWith('network-solutions.pdf', (string) $storedPath);
        Storage::disk('public')->assertExists((string) $storedPath);
        $this->assertSame([], Storage::disk('public')->allFiles('expenses-pending'));
    }

    public function test_existing_purchase_can_store_the_supplier_document(): void
    {
        Storage::fake('public');

        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $user->current_team_id,
            'enterprise_id' => $supplier->id,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => '086000957222',
            'date' => '2026-07-02',
            'gross_amount' => 24.36,
            'total_amount' => 24.36,
            'balance' => 24.36,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice))
            ->assertRedirect(route('expense.edit', $invoice));

        $this->actingAs($user)
            ->get(route('expense.edit', $invoice))
            ->assertOk()
            ->assertSeeInOrder(['btn btn-icon btn-text-secondary', route('reviews.create', ['invoice', $invoice->id]), 'id="review-editor"'], false)
            ->assertSee('Guardar comprobante', false);

        $this->actingAs($user)
            ->post(route('invoice.document.store', $invoice), [
                'document_file' => UploadedFile::fake()->create('hetzner.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect(route('expense.edit', $invoice));

        $invoice->refresh();
        $storedPath = app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice);
        $this->assertNotSame('', (string) $storedPath);
        Storage::disk('public')->assertExists((string) $storedPath);

        $this->actingAs($user)
            ->get(route('expense.edit', $invoice))
            ->assertOk()
            ->assertSee(basename((string) $storedPath), false);
    }

    public function test_api_returns_the_create_form_and_stores_an_expense(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();
        $token = $user->createToken('expense-api')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/expenses/form')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['label' => 'Factura'])
            ->assertJsonFragment(['name' => 'Proveedor de prueba'])
            ->assertJsonFragment(['name' => 'Main bank account']);

        $this->withToken($token)
            ->postJson('/api/expenses', [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-11-12',
                'document_number' => 'API-GASTO-1',
                'lines' => [[
                    'concept' => 'Hosting',
                    'base_amount' => '10.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-11-12',
                    'amount' => '12.10',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Gasto guardado correctamente.');

        $this->assertNotNull(
            Invoice::withoutGlobalScopes()->where('number', 'API-GASTO-1')->first(),
        );
    }

    public function test_create_page_keeps_reconcile_line_ids_as_hidden_fields(): void
    {
        $user = $this->makeAdminUser();
        $this->createAccountForTeam($user);
        $this->createPaymentType();

        $this->actingAs($user)
            ->get(route('expense.create', [
                'statement_id' => 44,
                'statement_line_id' => 91,
            ]))
            ->assertOk()
            ->assertSee('name="bank_statement_id"', false)
            ->assertSee('value="44"', false)
            ->assertSee('name="bank_statement_line_id"', false)
            ->assertSee('value="91"', false);
    }

    public function test_store_from_reconcile_links_statement_line_and_redirects(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();
        [$statement, $line] = $this->createOpenStatementLine($user, $account, -12.10);

        $this->actingAs($user)
            ->post(route('expense.store'), [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-11-12',
                'document_number' => 'REC-GASTO-1',
                'bank_statement_id' => $statement->id,
                'bank_statement_line_id' => $line->id,
                'lines' => [[
                    'concept' => 'Hosting',
                    'base_amount' => '10.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-11-12',
                    'amount' => '12.10',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertRedirect(route('payment-account.statements.reconcile', [
                $account->id,
                $statement->id,
                'filter' => 'matched',
            ]))
            ->assertSessionHas('success');

        $line->refresh();
        $this->assertNotNull($line->payment_id);
        $this->assertSame('matched', $line->match_status);

        $payment = Payment::withoutGlobalScopes()->find($line->payment_id);
        $this->assertNotNull($payment);
        $this->assertSame((int) $account->id, (int) $payment->account_id);
    }

    public function test_api_store_from_reconcile_links_statement_line(): void
    {
        $user = $this->makeAdminUser();
        $supplier = $this->createSupplierForTeam($user);
        $account = $this->createAccountForTeam($user);
        $paymentType = $this->createPaymentType();
        [$statement, $line] = $this->createOpenStatementLine($user, $account, -12.10);
        $token = $user->createToken('expense-api')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/expenses', [
                'document_type' => 'invoice',
                'enterprise_id' => $supplier->id,
                'date' => '2026-11-12',
                'document_number' => 'API-REC-1',
                'bank_statement_id' => $statement->id,
                'bank_statement_line_id' => $line->id,
                'lines' => [[
                    'concept' => 'Hosting',
                    'base_amount' => '10.00',
                    'vat_percent' => '21',
                    'retention_percent' => '0',
                    'allocation_percent' => '100',
                ]],
                'payments' => [[
                    'payment_date' => '2026-11-12',
                    'amount' => '12.10',
                    'type_id' => $paymentType->id,
                    'account_id' => $account->id,
                    'status' => 2,
                ]],
                'submit_action' => 'save',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('reconcile.linked', true)
            ->assertJsonPath('reconcile.account_id', $account->id)
            ->assertJsonPath('reconcile.statement_id', $statement->id)
            ->assertJsonPath('reconcile.line_id', $line->id);

        $line->refresh();
        $this->assertNotNull($line->payment_id);
        $this->assertSame('matched', $line->match_status);
    }

    /**
     * @return array{0: BankStatement, 1: BankStatementLine}
     */
    private function createOpenStatementLine(User $user, PaymentAccount $account, float $amount): array
    {
        $statement = BankStatement::query()->create([
            'team_id' => (int) $user->current_team_id,
            'payment_account_id' => $account->id,
            'provider' => BankStatement::PROVIDER_UPLOAD,
            'period_year' => 2026,
            'period_month' => 11,
            'source' => BankStatement::SOURCE_UPLOAD,
            'original_filename' => 'movimientos.xlsx',
            'validation_summary' => [],
        ]);

        $line = BankStatementLine::query()->create([
            'bank_statement_id' => $statement->id,
            'payment_account_id' => $account->id,
            'external_id' => 'expense-line-1',
            'reference' => 'tgss cuota',
            'description' => 'tgss cuota',
            'occurred_at' => '2026-11-12',
            'amount' => $amount,
            'currency' => 'EUR',
            'match_status' => 'statement_only',
        ]);

        return [$statement, $line];
    }

    private function makeAdminUser(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }

    private function createAccountForTeam(User $user): PaymentAccount
    {
        return PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'code' => 'bank-main',
            'name' => 'Main bank account',
            'symbol' => '€',
            'currency_id' => 978,
            'status' => 1,
        ]);
    }

    private function createSupplierForTeam(User $user): Enterprise
    {
        return Enterprise::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'type_id' => 2,
            'status_id' => 1,
            'name' => 'Proveedor de prueba',
            'email' => 'proveedor@test.test',
        ]);
    }

    private function createPaymentType(): PaymentType
    {
        return PaymentType::query()->create([
            'name' => 'Transfer',
        ]);
    }
}
