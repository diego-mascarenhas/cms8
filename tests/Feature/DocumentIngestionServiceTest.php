<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\DocumentIngestion;
use App\Models\Invoice;
use App\Models\Team;
use App\Services\DocumentIngestionService;
use App\Services\DocumentOcrService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentIngestionServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
    }

    /**
     * @test
     */
    public function it_creates_ingestions_for_whatsapp_media(): void
    {
        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->andReturn(implode("\n", [
                'Jorge Martinez',
                'Sales Director',
                'www.clickdefense.io',
                '+34 624 159 557',
                'jorge@clickdefense.io',
            ]));

        $team = Team::factory()->create();
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);
        Storage::disk('public')->put('temp/chat-attachments/card.jpg', 'fake-image-bytes');
        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'files',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => 'https://cdn.example.com/factura-abril.pdf',
                    'content_type' => 'application/pdf',
                ],
                [
                    'url' => '/storage/temp/chat-attachments/card.jpg',
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-1',
            $team->id,
        );

        $this->assertGreaterThanOrEqual(2, count($records));
        $this->assertGreaterThanOrEqual(2, DocumentIngestion::query()->where('conversation_id', $conversation->id)->count());
        $this->assertDatabaseHas('document_ingestions', [
            'conversation_id' => $conversation->id,
            'document_type' => 'invoice',
            'classification_status' => 'classified',
        ]);
        $this->assertDatabaseHas('document_ingestions', [
            'conversation_id' => $conversation->id,
            'document_type' => 'business_card',
            'classification_status' => 'classified',
        ]);

        $cardRecord = DocumentIngestion::query()
            ->where('conversation_id', $conversation->id)
            ->where('file_name', 'card.jpg')
            ->whereNotNull('extracted_data')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($cardRecord);
        $this->assertIsArray($cardRecord->extracted_data);
        $this->assertContains('+34624159557', $cardRecord->extracted_data['phones'] ?? []);
        $this->assertContains('jorge@clickdefense.io', $cardRecord->extracted_data['emails'] ?? []);
        $this->assertSame('Jorge Martinez', $cardRecord->extracted_data['name'] ?? null);
        $this->assertSame('Sales Director', $cardRecord->extracted_data['title'] ?? null);
        $this->assertSame('Clickdefense', $cardRecord->extracted_data['company'] ?? null);
        $this->assertSame('https://www.clickdefense.io', $cardRecord->extracted_data['website'] ?? null);
    }

    /**
     * @test
     */
    public function it_marks_unknown_documents_for_manual_review(): void
    {
        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-2',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'image',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => 'https://cdn.example.com/random-image.png',
                    'content_type' => 'image/png',
                ],
            ],
        ]);

        app(DocumentIngestionService::class)->ingestFromConversationMedia($conversation, 'WhatsApp', 'wa-msg-2', null);

        $record = DocumentIngestion::query()->first();
        $this->assertNotNull($record);
        $this->assertSame('unknown', $record->document_type);
        $this->assertSame('needs_review', $record->classification_status);
    }

    /**
     * @test
     */
    public function it_stores_attachment_even_without_url_when_media_entry_exists(): void
    {
        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-3',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'attachment without direct url',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => '',
                    'content_type' => 'application/octet-stream',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia($conversation, 'WhatsApp', 'wa-msg-3', null);

        $this->assertCount(1, $records);
        $this->assertDatabaseHas('document_ingestions', [
            'conversation_id' => $conversation->id,
            'source_reference' => 'wa-msg-3',
            'classification_status' => 'needs_review',
        ]);
    }

    /**
     * @test
     */
    public function it_creates_purchase_invoice_from_whatsapp_invoice_photo(): void
    {
        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->andReturn(implode("\n", [
                'YOIGO',
                'Factura',
                'Número factura: YC260001189727',
                'Fecha factura: 2026-01-01',
                'Fecha vencimiento: 2026-01-05',
                'TOTAL A PAGAR: 16,00 €',
                'LA SINFÍN 40GB - 613194131',
            ]));

        $team = Team::factory()->create();
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);
        Storage::disk('public')->put('temp/chat-attachments/invoice-photo.jpg', 'fake-image-bytes');

        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-invoice-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'factura adjunta',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => '/storage/temp/chat-attachments/invoice-photo.jpg',
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-invoice-1',
            $team->id,
        );

        $this->assertCount(1, $records);

        $ingestion = DocumentIngestion::query()
            ->where('conversation_id', $conversation->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($ingestion);
        $this->assertSame('invoice', $ingestion->document_type);

        $invoice = Invoice::withoutGlobalScopes()->find($ingestion->entity_id);
        $this->assertNotNull($invoice);
        $this->assertSame('buy', $invoice->operation);
        $this->assertSame('YC260001189727', $invoice->number);
        $this->assertSame('16.00', number_format((float) $invoice->total_amount, 2, '.', ''));
    }

    /**
     * @test
     */
    public function it_creates_a_sale_in_ars_when_the_team_issued_the_invoice(): void
    {
        $this->seed(CurrencySeeder::class);

        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->andReturn(implode("\n", [
                'Factura',
                'Número de factura       0005-0626',
                'Fecha de emisión        23 de marzo de 2026',
                'Fecha de vencimiento    23 de marzo de 2026',
                'REVISION ALPHA S.L.     NIF: B16704934',
                'REVISION ALPHA S.L.                                 Facturar a',
                'González Besada 39                                  Toro Logística S.R.L.',
                'Piso 4º B                                           Argentina',
                '$80,000.00 con fecha de vencimiento del 23 de marzo de 2026',
                'Descripción                                                                            Cant.       Precio unitario             Importe',
                'Registro y Renovación de Dominios (.COM)                                                  2        $40,000.00            $80,000.00',
                '                                                                 Total                                                   $80,000.00',
                'CBU: 0000003100042016955017',
                'Alias: revision.alpha.arg',
                'AR CUIT 30-7140833-72',
            ]));

        $team = Team::factory()->create(['name' => 'REVISION ALPHA']);
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);
        Storage::disk('public')->put('temp/chat-attachments/issued-invoice.jpg', 'fake-image-bytes');

        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-issued-invoice-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'factura emitida',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => '/storage/temp/chat-attachments/issued-invoice.jpg',
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-issued-invoice-1',
            $team->id,
        );

        $ingestion = DocumentIngestion::query()
            ->where('conversation_id', $conversation->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($ingestion);
        $this->assertSame('ARS', $ingestion->extracted_data['invoice']['currency_code'] ?? null);
        $this->assertSame('2026-03-23', $ingestion->extracted_data['invoice']['date'] ?? null);

        $invoice = Invoice::withoutGlobalScopes()->find($ingestion->entity_id);
        $this->assertNotNull($invoice);
        $this->assertSame('sell', $invoice->operation);
        $this->assertSame('0005-0626', $invoice->number);
        $this->assertSame('2026-03-23', Carbon::parse($invoice->date)->toDateString());
        $this->assertSame('80000.00', number_format((float) $invoice->total_amount, 2, '.', ''));
        $this->assertSame('ARS', $invoice->currency_code);
        $this->assertSame(
            'Toro Logística S.R.L.',
            \App\Models\Enterprise::withoutGlobalScopes()->whereKey($invoice->enterprise_id)->value('name'),
        );
    }

    /**
     * @test
     */
    public function it_extracts_spare_part_fields_from_ocr_text(): void
    {
        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->andReturn(implode("\n", [
                'MANN FILTER',
                'Filtro de aceite',
                'Ref: W 719/45',
            ]));

        $team = Team::factory()->create();
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);
        $relative = 'temp/chat-attachments/filtro-pieza.jpg';
        $resolved = public_path('storage/'.$relative);
        if (! is_dir(dirname($resolved)))
        {
            mkdir(dirname($resolved), 0755, true);
        }
        file_put_contents($resolved, 'fake-image-bytes');

        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-part-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => 'esta es la pieza',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => '/storage/'.$relative,
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-part-1',
            $team->id,
        );

        $this->assertCount(1, $records);
        $ingestion = $records[0];
        $this->assertSame('unknown', $ingestion->document_type);
        $this->assertSame('Filtro De Aceite', $ingestion->extracted_data['part']['description'] ?? null);
        $this->assertSame('W 719/45', $ingestion->extracted_data['part']['code'] ?? null);
        $this->assertSame('Mann', $ingestion->extracted_data['part']['brand'] ?? null);

        @unlink($resolved);
    }

    /**
     * @test
     */
    public function it_reads_whatsapp_inbound_storage_and_extracts_oil_label(): void
    {
        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->once()
            ->andReturn(implode("\n", [
                'Shell',
                'HELIX',
                'HX7',
                '10W-40',
                'LUBRICANTE DE MOTOR CON TECNOLOGÍA SINTÉTICA',
            ]));

        $team = Team::factory()->create();
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);
        $relative = 'whatsapp-inbound/2026/08/27/helix-hx7.jpg';
        $resolved = storage_path('app/public/'.$relative);
        if (! is_dir(dirname($resolved)))
        {
            mkdir(dirname($resolved), 0755, true);
        }
        file_put_contents($resolved, 'fake-image-bytes');

        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-oil-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => '[Image]',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => 'https://cms8.test/storage/'.$relative,
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-oil-1',
            $team->id,
        );

        $this->assertCount(1, $records);
        $ingestion = $records[0];
        $this->assertSame('Shell', $ingestion->extracted_data['part']['brand'] ?? null);
        $this->assertSame('HX7 10W-40', $ingestion->extracted_data['part']['code'] ?? null);
        $this->assertNotEmpty($ingestion->extracted_data['part']['description'] ?? null);

        @unlink($resolved);
    }

    /**
     * @test
     */
    public function it_downloads_inbound_media_urls_for_ocr(): void
    {
        Http::fake([
            'https://wa.example.test/inbound-media/filtro.jpg' => Http::response('fake-image-bytes', 200),
        ]);

        $ocrMock = $this->mock(DocumentOcrService::class);
        $ocrMock->shouldReceive('extractTextFromLocalFile')
            ->once()
            ->andReturn(implode("\n", [
                'MANN FILTER',
                'Filtro de aceite',
                'Ref: W 719/45',
            ]));

        $team = Team::factory()->create();
        $team->setSetting('documents_ocr_mode', 'local', ['group' => 'documents']);

        $conversation = Conversation::create([
            'message_sid' => 'wa-msg-part-remote-1',
            'channel' => 'whatsapp',
            'from' => '34600000000',
            'to' => '34600000001',
            'body' => '[Image]',
            'status' => 'received',
            'direction' => 'inbound',
            'media' => [
                [
                    'url' => 'https://wa.example.test/inbound-media/filtro.jpg',
                    'content_type' => 'image/jpeg',
                ],
            ],
        ]);

        $records = app(DocumentIngestionService::class)->ingestFromConversationMedia(
            $conversation,
            'WhatsApp',
            'wa-msg-part-remote-1',
            $team->id,
        );

        $this->assertCount(1, $records);
        $ingestion = $records[0];
        $this->assertSame('Filtro De Aceite', $ingestion->extracted_data['part']['description'] ?? null);
        $this->assertSame('W 719/45', $ingestion->extracted_data['part']['code'] ?? null);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://wa.example.test/inbound-media/filtro.jpg');
    }
}
