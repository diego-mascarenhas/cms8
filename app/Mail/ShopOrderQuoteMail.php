<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ShopOrderQuoteMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{name: string, quantity: int, unit_price: float, line_total: float}>  $items
     */
    public function __construct(
        public string $recipientName,
        public string $businessName,
        public string $orderNumber,
        public string $currency,
        public array $items,
        public float $total,
        public string $publicUrl,
        public string $logoUrl,
    ) {}

    public function build(): self
    {
        return $this->subject('Pedido '.$this->orderNumber)
            ->view('emails.shop-order-quote', [
                'recipientName' => $this->recipientName,
                'businessName' => $this->businessName,
                'orderNumber' => $this->orderNumber,
                'currency' => $this->currency,
                'items' => $this->items,
                'total' => $this->formatMoney($this->total),
                'publicUrl' => $this->publicUrl,
                'logoUrl' => $this->logoUrl,
                'lines' => array_map(fn (array $item): array => [
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'amount' => $this->formatMoney($item['line_total']),
                ], $this->items),
            ]);
    }

    private function formatMoney(float $amount): string
    {
        return number_format($amount, 2, ',', '.').' '.$this->currency;
    }
}
