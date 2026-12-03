<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class CommercialDocumentInterpreter
{
    public function __construct(
        private DocumentAiOcrService $ocr,
        private DocumentOcrService $localText = new DocumentOcrService,
    ) {}

    /**
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}
     */
    public function interpret(string $path, string $originalName, ?int $teamId = null): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true))
        {
            return $this->interpretImage($path, $teamId, $originalName);
        }

        $text = trim($this->sourceText($path, $originalName, $teamId));
        $parsed = $text !== ''
            ? (
                $this->priceListFromText($text, $originalName)
                ?? $this->quotationFromText($text, $originalName)
                ?? $this->requisitionFromText($text, $originalName)
            )
            : null;
        if ($parsed !== null)
        {
            return $parsed;
        }

        if ($text === '')
        {
            if ($extension === 'pdf')
            {
                return $this->interpretAttachment($path, $teamId, $originalName);
            }

            throw new RuntimeException(__('The file could not be read.'));
        }

        return $this->documentFromTextChunks($text, $teamId);
    }

    /**
     * Huge PDFs overflow a single JSON reply. Parse the extracted text in chunks.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}
     */
    private function documentFromTextChunks(string $text, ?int $teamId): array
    {
        $chunks = $this->textChunks($text, 14000);
        $merged = [];
        $supplier = null;
        $currency = null;
        $kind = 'price_list';

        foreach ($chunks as $chunk)
        {
            try
            {
                $json = $this->ocr->complete(
                    'You extract commercial lines from supplier lists and ship requisitions. Return only JSON.',
                    $this->promptFor($chunk, $teamId),
                    $teamId,
                );
                $part = $this->documentFromModelText($json);
            } catch (\Throwable)
            {
                continue;
            }

            $supplier ??= $part['supplier_name'];
            $currency ??= $part['currency'];
            if (($part['kind'] ?? '') === 'requisition')
            {
                $kind = 'requisition';
            }
            foreach ($part['lines'] as $line)
            {
                $merged[] = $line;
                if (count($merged) >= 2000)
                {
                    break 2;
                }
            }
        }

        if ($merged === [])
        {
            Log::warning('Commercial document text was not interpreted', [
                'chars' => mb_strlen($text),
                'sample' => mb_substr(preg_replace('/\s+/', ' ', $text) ?? $text, 0, 400),
            ]);

            throw new RuntimeException(__('The file could not be interpreted.'));
        }

        return [
            'kind' => $kind,
            'supplier_name' => $supplier,
            'currency' => $currency,
            'lines' => $merged,
        ];
    }

    /**
     * @return list<string>
     */
    private function textChunks(string $text, int $maxChars): array
    {
        $text = trim($text);
        if ($text === '')
        {
            return [];
        }

        if (mb_strlen($text) <= $maxChars)
        {
            return [$text];
        }

        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [$text];
        $chunks = [];
        $current = '';
        foreach ($lines as $line)
        {
            $candidate = $current === '' ? $line : $current."\n".$line;
            if ($current !== '' && mb_strlen($candidate) > $maxChars)
            {
                $chunks[] = $current;
                $current = $line;

                continue;
            }

            $current = $candidate;
        }

        if (trim($current) !== '')
        {
            $chunks[] = $current;
        }

        return $chunks !== [] ? $chunks : [$text];
    }

    /**
     * Large photos time out if the vision model must return every line as JSON.
     * OCR the (resized) image to text first, then parse like a PDF. Fall back to
     * a single vision JSON pass when OCR returns nothing.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}
     */
    private function interpretImage(string $path, ?int $teamId, ?string $originalName = null): array
    {
        $label = $originalName ?: 'lista.jpg';
        $text = trim((string) $this->ocr->extractTextFromLocalFile($path, $teamId, $label));
        if ($text !== '')
        {
            $parsed = $this->priceListFromText($text, $label)
                ?? $this->quotationFromText($text, $label)
                ?? $this->requisitionFromText($text, $label);
            if ($parsed !== null)
            {
                return $parsed;
            }

            return $this->documentFromTextChunks($text, $teamId);
        }

        return $this->interpretAttachment($path, $teamId, $originalName);
    }

    /**
     * PDFs and photos use the invoice vision model. DeepSeek only sees text.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}
     */
    private function interpretAttachment(string $path, ?int $teamId, ?string $originalName = null): array
    {
        $prompt = $this->resolveSupplierListPrompt($teamId)
            ."\n\nThe price list is the attached file. Read the products and prices from that file.";
        $text = $this->ocr->completeWithFile(
            $path,
            'You read supplier price lists. Return only JSON.',
            $prompt,
            $teamId,
            $originalName,
        );

        return $this->documentFromModelText($text);
    }

    public function sourceText(string $path, string $originalName, ?int $teamId = null): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($extension === 'xlsx')
        {
            return $this->spreadsheetText($path);
        }

        if (in_array($extension, ['csv', 'txt'], true))
        {
            return (string) file_get_contents($path);
        }

        $local = trim((string) $this->localText->extractTextFromLocalFile($path));
        if ($local !== '')
        {
            return $local;
        }

        return trim((string) $this->ocr->extractTextFromLocalFile($path, $teamId));
    }

    public function spreadsheetText(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true)
        {
            throw new RuntimeException(__('The spreadsheet could not be read.'));
        }

        $shared = [];
        $sharedXml = $this->officeXml($zip->getFromName('xl/sharedStrings.xml'));
        if ($sharedXml !== null)
        {
            foreach ($sharedXml->si as $item)
            {
                $text = '';
                foreach ($item->xpath('.//t') ?: [] as $part)
                {
                    $text .= (string) $part;
                }
                $shared[] = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
            }
        }

        $lines = [];
        foreach ($this->spreadsheetSheets($zip) as $sheet)
        {
            $xml = $this->officeXml($zip->getFromName($sheet['path']));
            if ($xml === null)
            {
                continue;
            }

            if ($sheet['name'] !== '')
            {
                $lines[] = '# '.$sheet['name'];
            }

            foreach ($xml->sheetData->row as $row)
            {
                $cells = [];
                foreach ($row->c as $cell)
                {
                    $type = (string) $cell['t'];
                    $value = (string) $cell->v;
                    if ($type === 's' && ctype_digit($value))
                    {
                        $value = $shared[(int) $value] ?? '';
                    }
                    $inline = trim((string) ($cell->is->t ?? ''));
                    if ($inline !== '')
                    {
                        $value = $inline;
                    }
                    if (trim($value) !== '')
                    {
                        $cells[] = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
                    }
                }

                if ($cells !== [])
                {
                    $lines[] = implode("\t", $cells);
                }

                if (count($lines) >= 5000)
                {
                    break 2;
                }
            }
        }

        $zip->close();

        return implode("\n", $lines);
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private function spreadsheetSheets(ZipArchive $zip): array
    {
        $workbook = $this->plainXml($zip->getFromName('xl/workbook.xml'));
        $rels = $this->plainXml($zip->getFromName('xl/_rels/workbook.xml.rels'));
        if ($workbook === null || $rels === null)
        {
            return [
                ['name' => '', 'path' => 'xl/worksheets/sheet1.xml'],
                ['name' => '', 'path' => 'xl/worksheets/sheet2.xml'],
                ['name' => '', 'path' => 'xl/worksheets/sheet3.xml'],
            ];
        }

        $targets = [];
        $package = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $relationships = $rels->children($package)->Relationship;
        if (count($relationships) === 0)
        {
            $relationships = $rels->Relationship;
        }

        foreach ($relationships as $relationship)
        {
            $attributes = $relationship->attributes();
            $id = (string) $attributes['Id'];
            $target = (string) $attributes['Target'];
            if ($id === '' || $target === '')
            {
                continue;
            }

            $targets[$id] = str_starts_with($target, '/')
                ? ltrim($target, '/')
                : (str_starts_with($target, 'xl/') ? $target : 'xl/'.ltrim($target, '/'));
        }

        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relation = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $sheets = [];
        foreach ($workbook->children($main)->sheets->sheet as $sheet)
        {
            $attributes = $sheet->attributes();
            $state = strtolower((string) $attributes['state']);
            $name = trim((string) $attributes['name']);
            if ($state === 'hidden' || $state === 'veryhidden' || strcasecmp($name, 'INTRO') === 0)
            {
                continue;
            }

            $id = (string) $sheet->attributes($relation)['id'];
            $path = $targets[$id] ?? '';
            if ($path === '')
            {
                continue;
            }

            $sheets[] = [
                'name' => $name,
                'path' => $path,
            ];
        }

        return $sheets !== [] ? $sheets : [
            ['name' => '', 'path' => 'xl/worksheets/sheet1.xml'],
        ];
    }

    private function plainXml(string|false $contents): ?\SimpleXMLElement
    {
        if (! is_string($contents) || $contents === '')
        {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    private function officeXml(string|false $contents): ?\SimpleXMLElement
    {
        if (! is_string($contents) || $contents === '')
        {
            return null;
        }

        // Excel declares compatibility prefixes (mc, x14ac, xr) and then uses
        // them on the worksheet. Drop the declarations, the prefixed attributes
        // (mc:Ignorable), and prefixes on tags so local names stay readable.
        $contents = preg_replace('/\sxmlns(:[\w.-]+)?="[^"]*"/', '', $contents) ?? $contents;
        $contents = preg_replace('/\s[\w.-]+:[\w.-]+="[^"]*"/', '', $contents) ?? $contents;
        $contents = preg_replace('/(<\/?)[\w.-]+:/', '$1', $contents) ?? $contents;

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /**
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}
     */
    public function documentFromModelText(string $text): array
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text) ?? $text;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $decoded = null;
        if ($start !== false && $end !== false && $end >= $start)
        {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        }

        if (! is_array($decoded))
        {
            $decoded = $this->salvagePartialDocument($text);
        }

        if (! is_array($decoded))
        {
            throw new RuntimeException(__('The file could not be interpreted.'));
        }

        $lines = [];
        foreach (array_slice((array) ($decoded['lines'] ?? []), 0, 2000) as $line)
        {
            if (! is_array($line))
            {
                continue;
            }

            $name = trim((string) ($line['name'] ?? ''));
            if ($name === '')
            {
                continue;
            }

            $lines[] = [
                'code' => strtoupper(trim((string) ($line['code'] ?? ''))),
                'name' => $name,
                'cost' => $this->number($line['cost'] ?? null),
                'quantity' => $this->number($line['quantity'] ?? null),
                'unit' => $this->nullableString($line['unit'] ?? null, 32),
                'barcode' => $this->nullableString($line['barcode'] ?? null, 64),
                'oem' => $this->nullableString($line['oem'] ?? null, 80),
            ];
        }

        if ($lines === [])
        {
            throw new RuntimeException(__('The file could not be interpreted.'));
        }

        $kind = ($decoded['kind'] ?? '') === 'requisition' ? 'requisition' : 'price_list';
        if (! collect($lines)->contains(fn (array $line): bool => $line['cost'] !== null))
        {
            $kind = 'requisition';
        }

        $currency = strtoupper(trim((string) ($decoded['currency'] ?? '')));

        return [
            'kind' => $kind,
            'supplier_name' => $this->nullableString($decoded['supplier_name'] ?? null, 75),
            'currency' => in_array($currency, ['ARS', 'USD', 'EUR'], true) ? $currency : null,
            'lines' => $lines,
        ];
    }

    /**
     * Large lists often truncate the closing JSON. Keep every complete line object.
     *
     * @return array{kind?: string, supplier_name?: ?string, currency?: ?string, lines: list<array<string, mixed>>}|null
     */
    private function salvagePartialDocument(string $text): ?array
    {
        if (preg_match_all('/\{[^{}]*"name"\s*:\s*"(?:\\\\.|[^"\\\\])*"\s*[^{}]*\}/u', $text, $matches) < 1)
        {
            return null;
        }

        $lines = [];
        foreach ($matches[0] as $raw)
        {
            $line = json_decode($raw, true);
            if (is_array($line) && trim((string) ($line['name'] ?? '')) !== '')
            {
                $lines[] = $line;
            }
        }

        if ($lines === [])
        {
            return null;
        }

        $supplier = null;
        $currency = null;
        if (preg_match('/"supplier_name"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/u', $text, $match) === 1)
        {
            $supplier = stripcslashes($match[1]);
        }
        if (preg_match('/"currency"\s*:\s*"([A-Z]{3})"/', $text, $match) === 1)
        {
            $currency = $match[1];
        }

        return [
            'kind' => 'price_list',
            'supplier_name' => $supplier,
            'currency' => $currency,
            'lines' => $lines,
        ];
    }

    /**
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}|null
     */
    public function priceListFromText(string $text, string $originalName = ''): ?array
    {
        $columns = $this->columnPriceListFromText($text, $originalName);
        if ($columns !== null)
        {
            return $columns;
        }

        $stacked = $this->stackedPriceListFromText($text, $originalName);
        if ($stacked !== null)
        {
            return $stacked;
        }

        $rows = [];
        $preface = [];
        $pending = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $rawLine)
        {
            $line = trim($rawLine);
            if ($line === '')
            {
                continue;
            }

            if ($pending !== [] && preg_match('/^\d{5,14}\s/', $line) !== 1)
            {
                $pending[] = $line;
                $row = $this->pricedRow(implode(' ', $pending));
                if ($row !== null)
                {
                    $rows[] = $row;
                    $pending = [];
                    if (count($rows) >= 4000)
                    {
                        break;
                    }
                }

                continue;
            }

            if ($pending !== [])
            {
                $preface[] = implode(' ', $pending);
                $pending = [];
            }

            $found = $this->pricedRows($line);
            if ($found !== [])
            {
                foreach ($found as $row)
                {
                    $rows[] = $row;
                    if (count($rows) >= 4000)
                    {
                        break 2;
                    }
                }

                continue;
            }

            if (preg_match('/^\d{5,14}\s/', $line) === 1)
            {
                $pending = [$line];

                continue;
            }

            if ($rows === [] && $pending === [] && preg_match('/\b(COD(?:\s*REF)?|PRODUCTO|PV\s*\d)\b/i', $line) !== 1)
            {
                $preface[] = $line;
            }
        }

        if ($pending !== [])
        {
            $row = $this->pricedRow(implode(' ', $pending));
            if ($row !== null && count($rows) < 4000)
            {
                $rows[] = $row;
            }
        }

        if (count($rows) < 3)
        {
            return null;
        }

        $haystack = $originalName.' '.implode(' ', $preface);

        return [
            'kind' => 'price_list',
            'supplier_name' => $this->knownListSupplier($haystack)
                ?? $this->supplierLabel($this->supplierFromPreface($preface, $originalName)),
            'currency' => $this->knownListSupplier($haystack) !== null ? 'ARS' : null,
            'lines' => $rows,
        ];
    }

    /**
     * Some PDFs extract one field per line: code, then the name, then $1.296,184.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: null, unit: null, barcode: ?string, oem: null}>}|null
     */
    private function stackedPriceListFromText(string $text, string $originalName): ?array
    {
        $rawLines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $count = count($rawLines);
        $rows = [];
        $preface = [];
        $index = 0;

        while ($index < $count)
        {
            $line = trim($rawLines[$index]);
            if ($line === '' || preg_match('/^\d{5,14}$/', $line) !== 1)
            {
                if ($rows === [] && $line !== '')
                {
                    $preface[] = $line;
                }
                $index++;

                continue;
            }

            $code = $line;
            $nameParts = [];
            $index++;
            while ($index < $count)
            {
                $next = trim($rawLines[$index]);
                if ($next === '')
                {
                    $index++;

                    continue;
                }
                if (preg_match('/^\$\s*\d/u', $next) === 1 || preg_match('/^\d{5,14}$/', $next) === 1)
                {
                    break;
                }
                $nameParts[] = $next;
                $index++;
            }

            $priceLine = trim((string) ($rawLines[$index] ?? ''));
            if (preg_match('/^\$\s*(\d[\d.]*(?:,\d{2,4})?)$/u', $priceLine, $match) !== 1)
            {
                continue;
            }

            $name = trim(implode(' ', $nameParts));
            $cost = $this->number($match[1]);
            $index++;
            if ($name === '' || $cost === null || preg_match('/[A-Za-zÁÉÍÓÚÑáéíóúñ]/u', $name) !== 1)
            {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'name' => $name,
                'cost' => $cost,
                'quantity' => null,
                'unit' => null,
                'barcode' => strlen($code) >= 8 ? $code : null,
                'oem' => null,
            ];
            if (count($rows) >= 4000)
            {
                break;
            }
        }

        if (count($rows) < 3)
        {
            return null;
        }

        $haystack = $originalName.' '.implode(' ', $preface);

        return [
            'kind' => 'price_list',
            'supplier_name' => $this->knownListSupplier($haystack)
                ?? $this->supplierLabel($this->supplierFromPreface($preface, $originalName)),
            'currency' => preg_match('/lista\s*reventa|\breventa\b|\$/i', $haystack.$text) === 1 ? 'ARS' : null,
            'lines' => $rows,
        ];
    }

    /**
     * The Golomax logo is an image. The extracted header only says REVENTA.
     */
    private function knownListSupplier(string $haystack): ?string
    {
        if (preg_match('/lista\s*reventa|\breventa\b/i', $haystack) === 1)
        {
            return 'Golomax';
        }

        return null;
    }

    private function supplierLabel(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '' || preg_match('/^(lista|reventa|precios|fecha|listado)(\b|\s|$)/iu', $name) === 1)
        {
            return null;
        }

        return $name;
    }

    /**
     * Ship RFQ / requisition tables: No, Description, Item Code, Ref, Drawing, Quantity, UoM.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: ?string}>}|null
     */
    public function requisitionFromText(string $text, string $originalName = ''): ?array
    {
        $pending = null;
        $rawRows = [];

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $rawLine)
        {
            $line = trim($rawLine);
            if ($line === ''
                || preg_match('/^Page\s+\d+\s+of\s+\d+$/i', $line) === 1
                || preg_match('/^Vessel Notes\b/i', $line) === 1
                || preg_match('/^(No\.|Number|Description|Item Code)\b/i', $line) === 1)
            {
                continue;
            }

            if ($this->looksLikeRequisitionRow($line))
            {
                if ($pending !== null)
                {
                    $rawRows[] = $pending;
                }
                $pending = $line;

                continue;
            }

            if ($pending !== null && ! str_contains($line, "\t"))
            {
                $columns = explode("\t", $pending);
                $name = (string) ($columns[1] ?? '');
                $open = substr_count($name, '(');
                $close = substr_count($name, ')');
                $truncated = $open > $close || preg_match('/[x,\-]$/i', rtrim($name)) === 1;
                if ($truncated && count($columns) >= 2)
                {
                    $columns[1] = trim($name.' '.$line);
                    $pending = implode("\t", $columns);
                }
            }
        }

        if ($pending !== null)
        {
            $rawRows[] = $pending;
        }

        $lines = [];
        foreach ($rawRows as $row)
        {
            $parsed = $this->requisitionRow($row);
            if ($parsed !== null && count($lines) < 2000)
            {
                $lines[] = $parsed;
            }
        }

        if (count($lines) < 3)
        {
            return null;
        }

        return [
            'kind' => 'requisition',
            'supplier_name' => $this->supplierFromQuotation($text, $originalName),
            'currency' => null,
            'lines' => $lines,
        ];
    }

    private function looksLikeRequisitionRow(string $line): bool
    {
        if (preg_match('/^\d{1,4}\t.+/', $line) !== 1 || ! str_contains($line, "\t"))
        {
            return false;
        }

        $parts = explode("\t", $line);

        return count($parts) >= 6
            && is_numeric(str_replace(',', '', $parts[count($parts) - 2] ?? ''))
            && preg_match('/^[A-Za-z0-9\/\-]{1,12}$/', (string) ($parts[count($parts) - 1] ?? '')) === 1;
    }

    /**
     * @return array{code: string, name: string, cost: null, quantity: ?float, unit: ?string, barcode: null, oem: null}|null
     */
    private function requisitionRow(string $row): ?array
    {
        $parts = array_values(array_map('trim', explode("\t", $row)));
        if (count($parts) < 6)
        {
            return null;
        }

        $unit = $this->nullableString($parts[count($parts) - 1] ?? null, 32);
        $quantity = $this->number($parts[count($parts) - 2] ?? null);
        $name = trim((string) ($parts[1] ?? ''));
        $code = strtoupper(trim((string) ($parts[2] ?? '')));

        if ($name === '' || $quantity === null || $quantity <= 0)
        {
            return null;
        }

        if ($code !== '' && preg_match('/^(KGS?|PCS?|SET|TIN|LTR|PACK|JAR|BTL|C\/S|PC|PKT|UOM)$/i', $code) === 1)
        {
            $code = '';
        }

        return [
            'code' => $code,
            'name' => $name,
            'cost' => null,
            'quantity' => $quantity,
            'unit' => $unit,
            'barcode' => null,
            'oem' => null,
        ];
    }

    /**
     * Ship-chandler quotations: item, description, code, quantity, unit, unit price, discount and amount.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: ?string, oem: null}>}|null
     */
    public function quotationFromText(string $text, string $originalName = ''): ?array
    {
        $pending = null;
        $rawRows = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $rawLine)
        {
            $line = trim($rawLine);
            if ($line === '' || preg_match('/^Page\s+\d+\s+of\s+\d+$/i', $line) === 1)
            {
                continue;
            }

            if (preg_match('/^\d{1,4}[A-Za-z].*\t\d{4,14}\t/', $line) === 1)
            {
                if ($pending !== null)
                {
                    $rawRows[] = $pending;
                }
                $pending = $line;

                continue;
            }

            if ($pending !== null && ! str_contains($line, "\t") && preg_match('/^(Subtotal|Grand Total|Total)\b/i', $line) !== 1)
            {
                $columns = explode("\t", $pending, 2);
                $columns[0] = trim($columns[0].' '.$line);
                $pending = implode("\t", $columns);
            }
        }

        if ($pending !== null)
        {
            $rawRows[] = $pending;
        }

        $lines = [];
        foreach ($rawRows as $row)
        {
            $parsed = $this->quotationRow($row);
            if ($parsed !== null && count($lines) < 2000)
            {
                $lines[] = $parsed;
            }
        }

        if (count($lines) < 3)
        {
            return null;
        }

        $currency = null;
        if (preg_match('/\b(USD|EUR|ARS)\b/', $text, $match) === 1)
        {
            $currency = $match[1];
        }

        $priced = false;
        foreach ($lines as $line)
        {
            if ($line['cost'] !== null)
            {
                $priced = true;

                break;
            }
        }

        return [
            'kind' => $priced ? 'price_list' : 'requisition',
            'supplier_name' => $this->supplierFromQuotation($text, $originalName),
            'currency' => $currency,
            'lines' => $lines,
        ];
    }

    /**
     * @param  list<string>  $lines
     */
    private function supplierFromPreface(array $lines, string $originalName): ?string
    {
        foreach ($lines as $line)
        {
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? $line);
            if (preg_match('/^([A-ZÁÉÍÓÚÑ][A-ZÁÉÍÓÚÑ0-9&.\'\-]{2,})(?:\s|$)/u', $line, $match) === 1)
            {
                return $this->nullableString($match[1], 75);
            }
        }

        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $base = preg_replace('/^\d{4}[-_.]\d{2}[-_.]\d{2}[-_.]/', '', $base) ?? $base;
        $base = preg_replace('/[-_.]+(listado|lista|productos|precios|price).*/i', '', $base) ?? $base;
        $base = trim(str_replace(['-', '_', '.'], ' ', $base));

        return $this->nullableString($base, 75);
    }

    private function supplierFromQuotation(string $text, string $originalName): ?string
    {
        $haystack = $originalName.' '.$text;
        if (preg_match('/seven[\s_.-]*seas/i', $haystack) === 1)
        {
            $name = 'Seven Seas Ship Suppliers';
            if (preg_match('/argentina/i', $haystack) === 1)
            {
                $name .= ' Argentina';
            }

            return $name;
        }

        return $this->supplierFromPreface([], $originalName);
    }

    /**
     * @return array{code: string, name: string, cost: ?float, quantity: ?float, unit: ?string, barcode: null, oem: null}|null
     */
    private function quotationRow(string $line): ?array
    {
        $parts = array_values(array_filter(array_map('trim', explode("\t", $line)), fn (string $part): bool => $part !== ''));
        if (count($parts) < 4)
        {
            return null;
        }

        $name = trim((string) preg_replace('/^\d{1,4}/', '', $parts[0]));
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        $code = strtoupper($parts[1]);
        if ($name === '' || preg_match('/^\d{4,14}$/', $code) !== 1)
        {
            return null;
        }

        $unitIndex = null;
        $unit = null;
        foreach ($parts as $index => $part)
        {
            if (preg_match('/^(KG|KGS|PC|PCS|LT|LTR|ML|GR|BOX|CTN|TIN|BTL|SET|EA|DOZ)$/i', $part) === 1)
            {
                $unitIndex = $index;
                $unit = strtoupper($part === 'KGS' ? 'KG' : $part);

                break;
            }
        }

        $requested = $unitIndex !== null ? $this->number($parts[$unitIndex - 1] ?? null) : null;
        $supplied = $unitIndex !== null ? $this->number($parts[$unitIndex + 1] ?? null) : null;
        $price = $unitIndex !== null ? $this->number($parts[$unitIndex + 2] ?? null) : null;
        $discount = null;
        if ($unitIndex !== null && preg_match('/^([\d.]+)\s*%$/', $parts[$unitIndex + 3] ?? '', $match) === 1)
        {
            $discount = (float) $match[1];
        }
        $amount = $unitIndex !== null ? $this->number($parts[$unitIndex + 4] ?? null) : null;
        $quantity = $supplied ?? $requested;
        $cost = null;
        if ($amount !== null && $quantity !== null && $quantity > 0)
        {
            $cost = round($amount / $quantity, 2);
        } elseif ($price !== null)
        {
            $cost = $discount !== null && $discount > 0 && $discount < 100
                ? round($price * (1 - ($discount / 100)), 2)
                : $price;
        }

        return [
            'code' => $code,
            'name' => $name,
            'cost' => $cost,
            'quantity' => $quantity,
            'unit' => $unit,
            'barcode' => null,
            'oem' => null,
        ];
    }

    /**
     * A laid-out price list: code, name, optional discount quantity, unit, list price, discount and bonified price.
     * The discount quantity is not an order quantity. cost is the bonified price.
     *
     * @return array{kind: string, supplier_name: ?string, currency: ?string, lines: list<array{code: string, name: string, cost: ?float, quantity: null, unit: ?string, barcode: null, oem: null}>}|null
     */
    private function columnPriceListFromText(string $text, string $originalName): ?array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $rawLine)
        {
            $row = $this->columnPriceRow($rawLine);
            if ($row === null)
            {
                continue;
            }

            $lines[] = $row;
            if (count($lines) >= 2000)
            {
                break;
            }
        }

        if (count($lines) < 3)
        {
            return null;
        }

        $supplier = $this->supplierFromPreface(preg_split('/\r\n|\n|\r/', $text) ?: [], $originalName);
        $currency = null;
        if (preg_match('/precio bonif|grito de asencio|marjuanc/i', $text) === 1)
        {
            $supplier = 'MarJuanC';
            $currency = 'ARS';
        }

        return [
            'kind' => 'price_list',
            'supplier_name' => $supplier,
            'currency' => $currency,
            'lines' => $lines,
        ];
    }

    /**
     * @return array{code: string, name: string, cost: ?float, quantity: null, unit: ?string, barcode: null, oem: null}|null
     */
    private function columnPriceRow(string $line): ?array
    {
        $line = rtrim($line);
        if (preg_match('/^([A-Z0-9][A-Z0-9]{0,13})\s{2,}(.+)$/u', $line, $match) !== 1)
        {
            return null;
        }

        $rest = trim($match[2]);
        if (preg_match('/(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2}|#N\/A)\s*$/', $rest, $cost, PREG_OFFSET_CAPTURE) !== 1)
        {
            return null;
        }

        $rest = rtrim(substr($rest, 0, $cost[0][1]));
        if (preg_match('/(\d{1,2}[.,]\d{2}%|\+\d+\s+\S+\s+bonif\.)\s*$/iu', $rest, $discount, PREG_OFFSET_CAPTURE) !== 1)
        {
            return null;
        }

        $rest = rtrim(substr($rest, 0, $discount[0][1]));
        if (preg_match('/(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2}|#N\/A)\s*$/', $rest, $listPrice, PREG_OFFSET_CAPTURE) !== 1)
        {
            return null;
        }

        $rest = rtrim(substr($rest, 0, $listPrice[0][1]));
        $unit = null;
        if (preg_match('/(?:^|\s)(Uni|Kg|Lt)\s*$/iu', $rest, $unitMatch) === 1)
        {
            $unit = $unitMatch[1];
            $rest = rtrim(substr($rest, 0, -strlen($unitMatch[0])));
        }

        if (preg_match('/\s{2,}(\d{1,4})$/', $rest, $quantity) === 1)
        {
            $rest = rtrim(substr($rest, 0, -strlen($quantity[0])));
        }

        $name = trim(preg_replace('/\s+/', ' ', $rest) ?? $rest);
        $name = trim(preg_replace('/\s*\(\d{1,2}[.,]\d{2}\)\s*$/', '', $name) ?? $name);
        if ($name === '' || preg_match('/[A-Za-zÁÉÍÓÚÑáéíóúñ]/u', $name) !== 1)
        {
            return null;
        }

        return [
            'code' => strtoupper($match[1]),
            'name' => $name,
            'cost' => $this->number(trim($cost[0][0])),
            'quantity' => null,
            'unit' => $unit,
            'barcode' => null,
            'oem' => null,
        ];
    }

    /**
     * @return array{code: string, name: string, cost: ?float, quantity: null, unit: null, barcode: ?string, oem: null}|null
     */
    private function pricedRow(string $line): ?array
    {
        return $this->pricedRows($line)[0] ?? null;
    }

    /**
     * @return list<array{code: string, name: string, cost: float, quantity: null, unit: null, barcode: ?string, oem: null}>
     */
    private function pricedRows(string $line): array
    {
        $line = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
        // LISTA REVENTA prints "$1229,98" or "$1296,184". A layout extract puts two products on one line.
        $price = '(?:\$\s*)?(?:\d{1,3}(?:\.\d{3})+,\d{2,4}|\d{1,3}(?:,\d{3})+\.\d{2,4}|\d+[.,]\d{2,4})';
        $pattern = '/(?:^|\s)(\d{5,14})\s+(.+?)\s+('.$price.')(?:\s+'.$price.')?(?=\s+\d{5,14}\s|\s*$)/u';
        if (preg_match_all($pattern, $line, $matches, PREG_SET_ORDER) < 1)
        {
            return [];
        }

        $rows = [];
        foreach ($matches as $match)
        {
            $name = trim($match[2]);
            $cost = $this->number($match[3]);
            if ($name === '' || $cost === null)
            {
                continue;
            }

            $code = $match[1];
            $rows[] = [
                'code' => $code,
                'name' => $name,
                'cost' => $cost,
                'quantity' => null,
                'unit' => null,
                'barcode' => strlen($code) >= 8 ? $code : null,
                'oem' => null,
            ];
        }

        return $rows;
    }

    public function promptFor(string $text, ?int $teamId = null): string
    {
        return $this->resolveSupplierListPrompt($teamId)."\n\nDocument:\n{$text}";
    }

    public function resolveSupplierListPrompt(?int $teamId): string
    {
        if ($teamId === null)
        {
            return $this->defaultSupplierListPrompt();
        }

        $prompt = Prompt::forTeam($teamId)
            ->forModule('shop')
            ->where('section_key', 'supplier_price_list')
            ->active()
            ->first();
        $instruction = trim((string) ($prompt?->prompt_instruction ?? ''));
        if ($instruction === '')
        {
            return $this->defaultSupplierListPrompt();
        }

        $withLists = $this->withCurrentSupplierLists($instruction);
        if ($withLists !== $instruction && $prompt !== null)
        {
            $prompt->prompt_instruction = $withLists;
            $prompt->save();
        }

        return $withLists;
    }

    public function withCurrentSupplierLists(string $instruction): string
    {
        if (str_contains($instruction, 'MarJuanC') || ! str_contains($instruction, 'LISTA REVENTA'))
        {
            return $instruction;
        }

        $formats = $this->addedSupplierListFormats();
        $marker = 'Return only JSON';
        if (str_contains($instruction, $marker))
        {
            return str_replace($marker, $formats."\n\n".$marker, $instruction);
        }

        return rtrim($instruction)."\n\n".$formats;
    }

    public function addedSupplierListFormats(): string
    {
        return <<<'PROMPT'
- MarJuanC alimentos lists, dated like 13-11-2026, from Grito de Asencio. A row is a short code, a product name, a parenthetical such as (21.00), a discount quantity, a unit (Uni or Kg), Prec. Lista, a discount percent, and Precio bonif. cost is Precio bonif. 17,753.37 is 17753.37. The parentheses are IVA, not a pack count and not quantity. Cant p/ desc is not an order quantity. A note such as "+1 bolsa bonif." is not a price. Category bands such as ACEITES, AZUCARES, BAKERY and CREMAS y MANTECA are not products. supplier_name is MarJuanC. currency is ARS. Example: ACE120 ACEITE DE GIRASOL DON HUGO X 5 LTS (21.00), Precio bonif. 17,753.37, so cost is 17753.37.
- Del Campo Distribuidora, "LISTA DE PRECIOS COMPLETA". Columns are PRODUCTO, MARCA, TIPO ENVASE, CONTENIDO and PRECIO FINAL. name is the product plus the brand when the brand is not "CONSULTAR MARCA". cost is PRECIO FINAL. $8.508 means 8508. CONTENIDO such as 850 GRS or 3,1 KILOS stays in the name. ENCARGADo or a missing price has cost null. Section titles such as CONSERVAS DE FRUTA and SALSAS Y ADEREZOS are not products. Skip phones, gluten and kosher marks, and the stock disclaimer. supplier_name is Del Campo Distribuidora. currency is ARS.
- La Reina Mayorista, also shown as Precios Mayorista or Mayorista Almacén. One sheet per category: ALMACEN, QUESOS, FIAMBRES, ENCURTIDOS, FRUTAS SECAS, CONDIMENTOS, CONGELADOS and PAPELERA. Skip the INTRO sheet. Columns are Producto, Consumidor Final, Consumidor Final en Efectivo, Precios Comerciantes and Precios Comerciantes por cantidad. cost is Precios Comerciantes, the third price. Do not use the consumer prices or the quantity price. 23,300.50 and 23300.5 are 23300.5. Rows marked NUEVO or OFERTA are still products. Category labels such as JAMON CRUDO, BARRAS and HAMBURGUESAS are not products. Skip the Muñiz banner, the Saturday delivery note, the phone, the mail and Instagram. supplier_name is La Reina Mayorista. currency is ARS. A screenshot of that same grid is the same list: ignore the browser and the desktop around it.
PROMPT;
    }

    public function ensureSupplierListPrompt(Team $team): Prompt
    {
        $module = Module::query()->firstOrCreate(
            ['key' => 'shop'],
            [
                'name' => 'Shop',
                'icon' => 'ti ti-building-store',
                'description' => 'Shop',
                'is_core' => false,
                'group' => 'work',
                'order' => 0,
                'status' => 1,
            ],
        );

        return Prompt::withoutGlobalScope('team')->firstOrCreate(
            [
                'team_id' => $team->id,
                'module_id' => $module->id,
                'section_key' => 'supplier_price_list',
            ],
            [
                'section_label' => 'Proveedores: lectura de listas de precios',
                'prompt_instruction' => $this->defaultSupplierListPrompt(),
                'helper_text' => 'Prompt que lee listas de precios y pedidos de proveedores. La respuesta es JSON con kind, supplier_name, currency y lines.',
                'order' => 4,
                'is_active' => true,
            ],
        );
    }

    public function defaultSupplierListPrompt(): string
    {
        return <<<'PROMPT'
Extract the commercial lines from this document. It is either a supplier price list or a ship requisition.

Price lists from this operation:
- LISTA REVENTA from Golomax. The logo is an image, so the text header says Lista, Fecha and REVENTA. supplier_name is Golomax. currency is ARS. A row is a numeric code, an abbreviated product name, a pack count in parentheses, and a price that starts with $. The pack count is not an order quantity. cost is the unit price. $1296,184 is 1296.18. Example: 1101287 ALF.AGUILA M.TORTAx69g.DARK (21) $1229,98
- LBP and palta.com.ar sheets: price per kilogram, Argentine format such as 1.044,00. unit is KG.
- Photo flyers such as Don Silvio / La Granja Don Silvio: columns VACUNA, POLLO, CERDO, EMBUTIDOS and ACHURAS. Each row is a cut and a price per kilogram. $ 13.890 means 13890. A cell that says consultar has cost null. supplier_name is the brand printed on the flyer. currency is ARS. unit is KG. Skip slogans, phones, delivery banners and the minimum order.
- Wholesale magazines and Lista de Precios Mayorista: read only product rows. Skip ads, page numbers and IVA notes.
- Maxikol product lists and other supplier quotations. Each product has a name and a unit cost.
PROMPT
            ."\n"
            .$this->addedSupplierListFormats()
            ."\n\n"
            .<<<'PROMPT'
Requisition examples: "STORES REQUISITION FORM", RFQ, and galley or bond store sheets. Each item has an ISSA/IMPA code, a description, and a requested quantity. Those rows usually have no unit cost.
Quotation examples: Seven Seas qt sheets. A row has the item number, description, supplier code, requested quantity, unit, supplied quantity, unit price, discount percent and line amount. cost is the net unit price, the line amount divided by the supplied quantity. Rows marked NA have no cost. currency is the code printed beside the grand total.

Return only JSON with this shape:
{"kind":"price_list","supplier_name":null,"currency":"ARS","lines":[{"code":"","name":"","cost":12900,"quantity":3,"unit":"PC","barcode":null,"oem":null}]}

Rules:
- kind is "price_list" when rows have a unit cost, otherwise "requisition".
- supplier_name is the company that issued the list, or null.
- currency is ARS, USD, or EUR, or null.
- cost is a JSON number. Use a dot as the decimal separator and no thousands separator. 12.900,00 and 13.890 are 12900 and 13890. 1229,98 is 1229.98. 17,753.37 and 23300.5 are 17753.37 and 23300.5. If there is no unit cost, cost is null.
- quantity is the amount requested. When there are columns for immediate use and for stock, add them. Ignore ROB. A pack count in parentheses is not quantity. If there is no quantity, quantity is null.
- code is the supplier code or ISSA/IMPA code. Keep internal single spaces. Do not invent codes.
- Skip titles, page numbers, totals, ads, phones and empty rows. Do not invent products.
- Return at most 500 lines.
PROMPT;
    }

    private function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value))
        {
            return round((float) $value, 2);
        }

        $raw = trim((string) $value);
        if ($raw === '')
        {
            return null;
        }

        $raw = preg_replace('/[^\d,.\-]/', '', $raw) ?? '';
        if ($raw === '' || $raw === '-')
        {
            return null;
        }

        $lastComma = strrpos($raw, ',');
        $lastDot = strrpos($raw, '.');
        if ($lastComma !== false && $lastDot !== false)
        {
            if ($lastComma > $lastDot)
            {
                $raw = str_replace('.', '', $raw);
                $raw = str_replace(',', '.', $raw);
            } else
            {
                $raw = str_replace(',', '', $raw);
            }
        } elseif ($lastComma !== false)
        {
            $raw = str_replace(',', '.', $raw);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw) === 1)
        {
            $raw = str_replace('.', '', $raw);
        }

        if (! is_numeric($raw))
        {
            return null;
        }

        $number = round((float) $raw, 2);

        return $number < 0 ? null : $number;
    }

    private function nullableString(mixed $value, int $limit): ?string
    {
        $text = trim((string) $value);
        if ($text === '')
        {
            return null;
        }

        return Str::limit($text, $limit, '');
    }
}
