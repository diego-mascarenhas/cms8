<?php

namespace App\Services;

use App\Enums\CommunicationChannel;
use App\Mail\ShopOrderQuoteMail;
use App\Models\Order;
use App\Models\User;
use App\Services\Communications\CommunicationService;
use App\Support\BudgetPreviewUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShopOrderPublicLinkService
{
    public function ensureToken(Order $order): string
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $token = trim((string) ($metadata['public_token'] ?? ''));
        if ($token === '')
        {
            $token = Str::random(48);
            $metadata['public_token'] = $token;
            $order->metadata = $metadata;
            $order->save();
        }

        $this->rememberOrigin($order);

        return $token;
    }

    public function publicUrl(Order $order): string
    {
        $token = $this->ensureToken($order);
        $base = $this->frontendBase($order);

        if ($base !== null)
        {
            return $base.'/p/order/'.rawurlencode($token);
        }

        return url('/p/order/'.rawurlencode($token));
    }

    /**
     * @return array{
     *     order_number: string,
     *     business_name: string,
     *     logo_url: string|null,
     *     app_logo_url: string,
     *     currency: string,
     *     created_at: string|null,
     *     items: list<array{name: string, quantity: int, unit_price: float, line_total: float}>,
     *     total: float
     * }
     */
    public function payload(Order $order): array
    {
        $order->loadMissing(['currency', 'team']);
        $brand = $this->brand($order);
        $items = $this->publicItems($order);
        $total = round(array_sum(array_column($items, 'line_total')), 2);

        return [
            'order_number' => (string) $order->order_number,
            'business_name' => $brand['name'],
            'logo_url' => $brand['logo_url'],
            'app_logo_url' => $this->appLogoUrl($order),
            'currency' => $order->currency?->code ?: 'ARS',
            'created_at' => $order->created_at?->toIso8601String(),
            'items' => $items,
            'total' => $total > 0 ? $total : round((float) $order->total_amount, 2),
            'accepted_at' => $this->activity($order)['accepted_at'] ?? null,
        ];
    }

    /**
     * @return array{opened_count: int, opened_at: string|null, accepted_at: string|null}|null
     */
    public function activity(Order $order): ?array
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        if (trim((string) ($metadata['public_token'] ?? '')) === '')
        {
            return null;
        }

        $views = is_array($metadata['public_views'] ?? null) ? $metadata['public_views'] : [];
        $acceptance = is_array($metadata['public_acceptance'] ?? null) ? $metadata['public_acceptance'] : [];

        return [
            'opened_count' => max(0, (int) ($views['count'] ?? 0)),
            'opened_at' => is_string($views['last_opened_at'] ?? null) ? $views['last_opened_at'] : null,
            'accepted_at' => is_string($acceptance['accepted_at'] ?? null) ? $acceptance['accepted_at'] : null,
        ];
    }

    public function recordView(Order $order, ?User $viewer): bool
    {
        if ($this->viewerBelongsToOrderTeam($order, $viewer))
        {
            return false;
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $views = is_array($metadata['public_views'] ?? null) ? $metadata['public_views'] : [];
        $lastOpened = is_string($views['last_opened_at'] ?? null) ? $views['last_opened_at'] : null;
        if ($lastOpened !== null && Carbon::parse($lastOpened)->greaterThan(now()->subMinutes(2)))
        {
            return false;
        }

        $openedAt = now()->toIso8601String();
        $views['count'] = max(0, (int) ($views['count'] ?? 0)) + 1;
        $views['last_opened_at'] = $openedAt;
        if (! is_string($views['first_opened_at'] ?? null) || $views['first_opened_at'] === '')
        {
            $views['first_opened_at'] = $openedAt;
        }
        $metadata['public_views'] = $views;
        $order->metadata = $metadata;
        $order->save();

        return true;
    }

    public function accept(Order $order): Order
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $acceptance = is_array($metadata['public_acceptance'] ?? null) ? $metadata['public_acceptance'] : [];
        if (! is_string($acceptance['accepted_at'] ?? null) || $acceptance['accepted_at'] === '')
        {
            $metadata['public_acceptance'] = [
                'accepted_at' => now()->toIso8601String(),
            ];
            $order->metadata = $metadata;
            $order->save();
        }

        return $order;
    }

    /**
     * @return array{email: string, public_url: string}
     */
    public function sendEmail(Order $order, User $sender, ?string $appLogoUrl = null): array
    {
        $order->loadMissing(['contact', 'currency', 'team']);
        $email = trim((string) ($order->contact?->email ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false)
        {
            throw ValidationException::withMessages([
                'email' => ['Este pedido no tiene email.'],
            ]);
        }

        $senderAddress = trim((string) ($order->team?->getCommunicationEmailSender()['from_address'] ?? ''));
        if ($senderAddress === '')
        {
            throw ValidationException::withMessages([
                'email' => ['Configurá el remitente de email en Configuración antes de enviar.'],
            ]);
        }

        $name = trim((string) ($order->contact?->name ?? '').' '.(string) ($order->contact?->surname ?? ''));
        $publicUrl = $this->publicUrl($order);
        $payload = $this->payload($order);
        $logoUrl = $payload['logo_url'] ?: $this->safeAppLogoUrl($appLogoUrl, $order);
        $mail = new ShopOrderQuoteMail(
            recipientName: $name !== '' ? $name : $email,
            businessName: $payload['business_name'],
            orderNumber: $payload['order_number'],
            currency: $payload['currency'],
            items: $payload['items'],
            total: $payload['total'],
            publicUrl: $publicUrl,
            logoUrl: $logoUrl,
        );

        app(CommunicationService::class)->create($order->team, [
            'channel' => CommunicationChannel::Email,
            'recipient_email' => $email,
            'recipient_name' => $name !== '' ? $name : $email,
            'contact_id' => $order->contact_id,
            'subject' => 'Pedido '.$payload['order_number'],
            'message' => $mail->render(),
            'metadata' => [
                'html' => true,
                'order_id' => $order->id,
            ],
        ], $sender);

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $metadata['public_email'] = [
            'to_email' => $email,
            'sent_at' => now()->toIso8601String(),
            'sent_by' => $sender->id,
        ];
        $order->metadata = $metadata;
        $order->save();

        return [
            'email' => $email,
            'public_url' => $publicUrl,
        ];
    }

    public function findByToken(string $token): ?Order
    {
        $token = trim($token);
        if ($token === '')
        {
            return null;
        }

        return Order::withoutGlobalScope('team')
            ->where('metadata->public_token', $token)
            ->first();
    }

    private function viewerBelongsToOrderTeam(Order $order, ?User $viewer): bool
    {
        if (! $viewer)
        {
            return false;
        }

        if ((int) $viewer->current_team_id === (int) $order->team_id)
        {
            return true;
        }

        $team = $order->team;

        return $team !== null && $viewer->belongsToTeam($team);
    }

    private function rememberOrigin(Order $order): void
    {
        $origin = BudgetPreviewUrl::originFromRequest(request());
        if ($origin === null)
        {
            return;
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        if (($metadata['public_preview_base_url'] ?? null) === $origin)
        {
            return;
        }

        $metadata['public_preview_base_url'] = $origin;
        $order->metadata = $metadata;
        $order->save();
    }

    private function frontendBase(Order $order): ?string
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $stored = BudgetPreviewUrl::normalizeOrigin((string) ($metadata['public_preview_base_url'] ?? ''));
        if ($stored !== null && BudgetPreviewUrl::isAllowedOrigin($stored))
        {
            return $stored;
        }

        $fromRequest = BudgetPreviewUrl::originFromRequest(request());
        if ($fromRequest !== null)
        {
            return $fromRequest;
        }

        $configured = BudgetPreviewUrl::normalizeOrigin((string) config('projects.budget_preview_base_url'));
        if ($configured !== null && BudgetPreviewUrl::isAllowedOrigin($configured))
        {
            return $configured;
        }

        return null;
    }

    /**
     * @return array{name: string, logo_url: string|null}
     */
    private function brand(Order $order): array
    {
        $team = $order->team;
        $config = $team?->getSetting('business_config', []);
        if (is_string($config))
        {
            $decoded = json_decode($config, true);
            $config = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($config))
        {
            $config = [];
        }

        $name = trim((string) ($config['business_name'] ?? ''));
        if ($name === '')
        {
            $name = trim((string) ($team?->name ?? ''));
        }
        if ($name === '')
        {
            $name = 'Pedido';
        }

        return [
            'name' => $name,
            'logo_url' => $this->clientLogoUrl($order, $config),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function clientLogoUrl(Order $order, array $config): ?string
    {
        $logo = $config['_logo'] ?? null;
        $path = is_array($logo) ? trim((string) ($logo['path'] ?? '')) : '';
        $prefix = 'business/'.$order->team_id.'/';
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, $prefix))
        {
            return null;
        }

        if (! Storage::disk('public')->exists($path))
        {
            return null;
        }

        return url('/storage/'.ltrim($path, '/'));
    }

    private function safeAppLogoUrl(?string $candidate, Order $order): string
    {
        $fallback = $this->appLogoUrl($order);
        $candidate = trim((string) $candidate);
        $origin = BudgetPreviewUrl::normalizeOrigin($candidate);
        $path = (string) parse_url($candidate, PHP_URL_PATH);
        if ($origin === null || ! BudgetPreviewUrl::isAllowedOrigin($origin) || ! preg_match('/\.(png|jpe?g|webp|svg)$/i', $path))
        {
            return $fallback;
        }

        return $origin.$path;
    }

    private function appLogoUrl(Order $order): string
    {
        $base = $this->frontendBase($order) ?? 'https://estimator.idoneo.dev';

        return $base.'/logo-estimator-pluma.png';
    }

    /**
     * Selling prices only. Supplier cost stays off the public page and the email.
     *
     * @return list<array{name: string, quantity: int, unit_price: float, line_total: float}>
     */
    private function publicItems(Order $order): array
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $rows = is_array($metadata['items'] ?? null) ? $metadata['items'] : [];
        $items = [];

        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
            $name = trim((string) ($row['name'] ?? ''));
            $items[] = [
                'name' => $name !== '' ? $name : 'Producto',
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => round($quantity * $unitPrice, 2),
            ];
        }

        return $items;
    }
}
