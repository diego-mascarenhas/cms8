<?php

namespace Tests\Unit;

use App\Services\ExpenseDocumentDetectionService;
use Tests\TestCase;

class ExpenseDocumentKindTest extends TestCase
{
    public function test_a_detected_invoice_is_an_expense_to_enter(): void
    {
        $kind = ExpenseDocumentDetectionService::documentKind([
            'document_number' => 'A-1044',
            'enterprise_name' => 'Acme',
            'payment_amount' => 120.5,
        ], 'scan.pdf', 'application/pdf');

        $this->assertSame('expense_invoice', $kind['document_kind']);
        $this->assertSame('Factura de Acme', $kind['document_label']);
    }

    public function test_a_photo_without_invoice_data_stays_an_image(): void
    {
        $kind = ExpenseDocumentDetectionService::documentKind([], 'photo.png', 'image/png');

        $this->assertSame('image', $kind['document_kind']);
        $this->assertSame('Imagen', $kind['document_label']);
    }

    public function test_a_pdf_without_invoice_data_stays_a_pdf(): void
    {
        $kind = ExpenseDocumentDetectionService::documentKind([], 'notas.pdf', 'application/pdf');

        $this->assertSame('pdf', $kind['document_kind']);
        $this->assertSame('PDF', $kind['document_label']);
    }
}
