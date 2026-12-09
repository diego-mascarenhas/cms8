<?php

namespace App\Services\Billing;

use App\Enums\EmailPlan;
use App\Models\Team;
use App\Services\StripeAccountResolver;
use App\Services\TaxIdentifierService;
use App\Services\TeamStripeCustomerService;
use App\Support\BillingUpdateError;
use App\Support\StripeErrorMessage;
use Illuminate\Support\Facades\Log;

class TeamBillingDataService
{
    public function __construct(
        private TeamStripeCustomerService $customerService,
        private TaxIdentifierService $taxIdentifierService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(Team $team): array
    {
        $team->resetProspectMonthlyLimitsIfNeeded();

        $mailerSubscription = $team->subscription('mailer');

        if ($mailerSubscription && $mailerSubscription->active())
        {
            $currentPlan = EmailPlan::fromStripePriceId($mailerSubscription->stripe_price);
        } else
        {
            $currentPlan = $team->getEmailPlan();
        }

        $billing = $this->fetchStripeBillingFields($team);

        return [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
            ],
            'email_plan' => [
                'key' => $currentPlan->value,
                'name' => $currentPlan->getDisplayName(),
                'description' => $currentPlan->getDescription(),
            ],
            'usage' => [
                'monthly_limit' => $currentPlan->getMonthlyLimit(),
                'monthly_used' => (int) $team->getSetting('email_monthly_used', 0),
                'daily_limit' => $currentPlan->getDailyLimit(),
                'daily_used' => (int) $team->getSetting('email_daily_used', 0),
                'contact_limit' => $currentPlan->getContactLimit(),
                'prospect_plan' => $team->getProspectPlan()->value,
                'prospect_credits_remaining' => $team->getRemainingProspectCredits(),
            ],
            'billing' => $billing,
            'mailer_subscription' => $mailerSubscription ? [
                'stripe_status' => $mailerSubscription->stripe_status,
                'active' => $mailerSubscription->active(),
                'ends_at' => $mailerSubscription->ends_at?->toIso8601String(),
            ] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{success: bool, message: string, warning?: string, errors?: array<string, list<string>>, customer_updated?: bool}
     */
    public function updateBilling(Team $team, array $input): array
    {
        try
        {
            $taxIdNormalized = $this->taxIdentifierService->normalize((string) $input['tax_id']);
            $customerName = ! empty($input['business_name'])
                ? (string) $input['business_name']
                : (string) $input['individual_name'];
            $phone = $this->normalizePhoneNumber((string) $input['phone'], (string) $input['country']);

            $taxFailure = $this->pushBillingToStripe($team, $input, $taxIdNormalized, $customerName, $phone);

            if ($taxFailure !== null)
            {
                return [
                    'success' => false,
                    'message' => $taxFailure['message'],
                    'errors' => $taxFailure['errors'],
                    'customer_updated' => true,
                ];
            }

            return [
                'success' => true,
                'message' => __('Datos de facturación actualizados correctamente.'),
                'customer_updated' => true,
            ];
        } catch (\Throwable $e)
        {
            Log::error('Error updating billing data', StripeErrorMessage::logContext($e));

            $failure = BillingUpdateError::fromThrowable($e);

            return [
                'success' => false,
                'message' => $failure['message'],
                'errors' => $failure['errors'],
                'customer_updated' => false,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{message: string, errors: array<string, list<string>>}|null
     */
    private function pushBillingToStripe(
        Team $team,
        array $input,
        string $taxIdNormalized,
        string $customerName,
        string $phone,
        bool $retried = false,
    ): ?array {
        $customerId = $this->customerService->getOrCreateStripeCustomerIdForCategory($team, '');
        if (! $customerId)
        {
            throw new \RuntimeException(__('No se pudo crear el cliente de facturación.'));
        }

        \Stripe\Stripe::setApiKey(StripeAccountResolver::secretForCategory(''));

        try
        {
            \Stripe\Customer::update($customerId, [
                'name' => $customerName,
                'phone' => $phone,
                'address' => [
                    'country' => (string) $input['country'],
                ],
                'metadata' => [
                    'individual_name' => (string) $input['individual_name'],
                    'business_name' => (string) ($input['business_name'] ?? ''),
                    'tax_id' => $taxIdNormalized,
                    'country' => (string) $input['country'],
                ],
            ]);
        } catch (\Exception $e)
        {
            if (! $retried && StripeErrorMessage::isMissingCustomer($e))
            {
                $this->customerService->forgetPersistedCustomerId($team);

                return $this->pushBillingToStripe($team, $input, $taxIdNormalized, $customerName, $phone, true);
            }

            throw $e;
        }

        try
        {
            $taxIds = \Stripe\Customer::allTaxIds($customerId, ['limit' => 100]);
            foreach ($taxIds->data as $taxId)
            {
                \Stripe\Customer::deleteTaxId($customerId, $taxId->id);
            }

            $taxIdType = $this->taxIdentifierService->resolveStripeTaxIdType(
                (string) $input['country'],
                $taxIdNormalized,
            );

            if ($taxIdType !== null)
            {
                \Stripe\Customer::createTaxId($customerId, [
                    'type' => $taxIdType,
                    'value' => $taxIdNormalized,
                ]);
            }
        } catch (\Throwable $e)
        {
            Log::error('Could not update tax ID', array_merge([
                'customer' => $customerId,
                'country' => $input['country'],
                'tax_id' => $taxIdNormalized,
            ], StripeErrorMessage::logContext($e)));

            return BillingUpdateError::fromThrowable($e, 'tax_id');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchStripeBillingFields(Team $team): array
    {
        $defaults = [
            'has_stripe_customer' => false,
            'individual_name' => '',
            'business_name' => '',
            'country' => '',
            'phone' => '',
            'tax_id' => '',
        ];

        try
        {
            $customerId = $this->customerService->getStripeCustomerIdForCategory($team, '');
            if (! $customerId)
            {
                return $defaults;
            }

            \Stripe\Stripe::setApiKey(StripeAccountResolver::secretForCategory(''));
            $customer = \Stripe\Customer::retrieve($customerId);

            $customerTeamId = $customer->metadata->team_id ?? null;
            if ($customerTeamId && (int) $customerTeamId !== (int) $team->id)
            {
                return $defaults;
            }

            $taxId = '';
            try
            {
                $taxIds = \Stripe\Customer::allTaxIds($customerId, ['limit' => 10]);
                if (count($taxIds->data) > 0)
                {
                    $taxId = $taxIds->data[0]->value ?? '';
                }
            } catch (\Exception $e)
            {
                Log::warning('Could not retrieve tax IDs: '.$e->getMessage());
            }

            $collected = $customer->collected_information ?? null;
            $individualName = $this->firstFilled([
                $customer->metadata->individual_name ?? null,
                is_object($collected) ? ($collected->individual_name ?? null) : null,
            ]);

            return [
                'has_stripe_customer' => true,
                'individual_name' => $individualName,
                'business_name' => $this->resolveBusinessName($team, $customer, $individualName),
                'country' => (string) ($customer->address->country ?? $customer->metadata->country ?? ''),
                'phone' => (string) ($customer->phone ?? ''),
                'tax_id' => $taxId,
            ];
        } catch (\Exception $e)
        {
            Log::error('Error fetching Stripe billing fields: '.$e->getMessage(), [
                'team_id' => $team->id,
            ]);

            return $defaults;
        }
    }

    public function resolveBusinessName(Team $team, object $customer, string $individualName = ''): string
    {
        $collected = $customer->collected_information ?? null;

        $fromStripe = $this->firstFilled([
            $customer->metadata->business_name ?? null,
            $customer->metadata->company_name ?? null,
            is_object($collected) ? ($collected->business_name ?? null) : null,
        ]);

        if ($fromStripe !== '')
        {
            return $fromStripe;
        }

        $customerName = trim((string) ($customer->name ?? ''));
        $teamName = trim((string) $team->name);
        if ($customerName !== ''
            && strcasecmp($customerName, $individualName) !== 0
            && strcasecmp($customerName, $teamName) !== 0)
        {
            return $customerName;
        }

        return $this->firstFilled([
            $team->getDecodedBusinessConfig()['business_name'] ?? null,
        ]);
    }

    /**
     * @param  list<mixed>  $candidates
     */
    public function firstFilled(array $candidates): string
    {
        foreach ($candidates as $candidate)
        {
            $value = trim((string) $candidate);
            if ($value !== '')
            {
                return $value;
            }
        }

        return '';
    }

    public function normalizePhoneNumber(string $phone, string $country): string
    {
        $cleaned = preg_replace('/[^0-9+]/', '', $phone);

        if (str_starts_with($cleaned, '+'))
        {
            return $cleaned;
        }

        $countryCode = match ($country)
        {
            'AR' => '+54',
            'ES' => '+34',
            'MX' => '+52',
            'US' => '+1',
            'CO' => '+57',
            'CL' => '+56',
            'PE' => '+51',
            'UY' => '+598',
            'BR' => '+55',
            default => '',
        };

        if ($country === 'AR' && ! str_starts_with($cleaned, '9'))
        {
            if (str_starts_with($cleaned, '15'))
            {
                $cleaned = substr($cleaned, 2);
            }
            $cleaned = '9'.$cleaned;
        }

        return $countryCode.$cleaned;
    }
}
