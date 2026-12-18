<?php

namespace App\Services\Stripe;

use App\Models\Team;
use Stripe\StripeClient;

class TeamStripeSubscriptionServiceFactory
{
    public function make(Team $team): ?StripeSubscriptionService
    {
        $secret = trim((string) $team->getSetting('stripe_secret'));
        if ($secret === '')
        {
            return null;
        }

        return new StripeSubscriptionService(new StripeClient($secret));
    }
}
