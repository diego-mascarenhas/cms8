<?php

namespace App\Services\Billing;

use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SubscriptionClientLinker
{
    /**
     * Point the subscription's Stripe customer at an enterprise, and move its hosting with it.
     */
    public function link(User $user, ServiceSync $sync, ?int $enterpriseId): ServiceSync
    {
        $teamId = (int) ($user->currentTeam?->id ?? 0);

        if ($teamId === 0 || (int) $sync->team_id !== $teamId)
        {
            throw new RuntimeException('La suscripción no pertenece al equipo.');
        }

        $customerId = trim((string) $sync->customer_id);

        if ($customerId === '')
        {
            throw new RuntimeException('Esta suscripción no tiene un cliente de Stripe para asociar.');
        }

        DB::transaction(function () use ($teamId, $customerId, $enterpriseId, $sync): void
        {
            if ($enterpriseId === null)
            {
                $this->clearCustomer($teamId, $customerId);

                return;
            }

            $enterprise = Enterprise::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->whereKey($enterpriseId)
                ->whereNull('deleted_at')
                ->first();

            if (! $enterprise instanceof Enterprise)
            {
                throw new RuntimeException('El cliente seleccionado no es válido para tu equipo.');
            }

            if (filled($enterprise->code) && (string) $enterprise->code !== $customerId)
            {
                throw new RuntimeException('El cliente ya está asociado a otro cliente de Stripe.');
            }

            $this->clearCustomer($teamId, $customerId, (int) $enterprise->id);

            if ((string) $enterprise->code !== $customerId)
            {
                $enterprise->update(['code' => $customerId]);
            }

            Service::withoutGlobalScopes()
                ->where('subscription_id', $sync->id)
                ->update(['enterprise_id' => $enterprise->id]);

            $this->moveHostingService($sync, (int) $enterprise->id);
        });

        return $sync->fresh()->load('enterprise:id,name,code') ?? $sync;
    }

    private function clearCustomer(int $teamId, string $customerId, ?int $exceptEnterpriseId = null): void
    {
        Enterprise::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('code', $customerId)
            ->when($exceptEnterpriseId !== null, fn ($query) => $query->where('id', '!=', $exceptEnterpriseId))
            ->whereNull('deleted_at')
            ->update(['code' => null]);
    }

    private function moveHostingService(ServiceSync $sync, int $enterpriseId): void
    {
        $domainName = $sync->hostingDomainCandidate();

        if ($domainName === null || $domainName === '')
        {
            return;
        }

        $domain = Domain::query()
            ->whereRaw('LOWER(domain) = ?', [$domainName])
            ->whereHas('server', fn ($query) => $query->where('team_id', $sync->team_id))
            ->first();

        if ($domain === null || $domain->service_id === null)
        {
            return;
        }

        $service = Service::withoutGlobalScopes()->find($domain->service_id);

        if (! $service instanceof Service)
        {
            return;
        }

        $payload = ['enterprise_id' => $enterpriseId];

        if ($service->subscription_id === null || (int) $service->subscription_id === (int) $sync->id)
        {
            $payload['subscription_id'] = $sync->id;
        }

        $service->update($payload);
    }
}
