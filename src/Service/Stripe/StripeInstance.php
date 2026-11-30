<?php

namespace App\Service\Stripe;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Identifiant court et stable de cette installation (production, préproduction,
 * poste de dev), dérivé de son APP_SECRET sans le révéler. Posé dans les
 * metadata de chaque session Checkout, il permet au webhook d'écarter les
 * sessions créées par une autre installation branchée sur le même compte
 * Stripe : c'est le cas du compte de test, partagé avec la préproduction.
 */
final class StripeInstance
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public function id(): string
    {
        return substr(hash('sha256', 'stripe-instance|'.$this->secret), 0, 12);
    }
}
