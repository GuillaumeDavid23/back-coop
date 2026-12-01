<?php

namespace App\Service\Stripe;

use App\Entity\Registration;
use App\Site\CoopIATour\Service\SessionCatalog;
use Psr\Log\LoggerInterface;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deux comptes Stripe : le compte réel (STRIPE_SECRET_KEY) et, pour les
 * inscriptions faites en mode test (Registration::isTest), le compte de test
 * (STRIPE_TEST_SECRET_KEY). Le choix suit l'inscription et non l'état actuel du
 * site, pour qu'une inscription de test reste relue sur le bon compte même
 * après la sortie du mode test.
 */
final class StripeCheckoutService
{
    private ?StripeClient $liveClient = null;
    private ?StripeClient $testClient = null;

    public function __construct(
        #[Autowire(env: 'STRIPE_SECRET_KEY')]
        private readonly string $secretKey,
        #[Autowire(env: 'default::STRIPE_TEST_SECRET_KEY')]
        private readonly ?string $testSecretKey,
        private readonly StripeInstance $instance,
        #[Autowire(service: 'monolog.logger.payment')]
        private readonly LoggerInterface $logger,
    ) {
    }

    private function client(bool $test): StripeClient
    {
        if (!$test) {
            return $this->liveClient ??= new StripeClient($this->secretKey);
        }

        if (null === $this->testSecretKey || '' === $this->testSecretKey) {
            $this->logger->error('stripe.test_key_missing');

            throw new \LogicException('Mode test : STRIPE_TEST_SECRET_KEY n\'est pas configurée sur ce serveur.');
        }

        return $this->testClient ??= new StripeClient($this->testSecretKey);
    }

    public function createCheckoutSession(Registration $registration, string $successUrl, string $cancelUrl): Session
    {
        $site = $registration->getSite();
        $amountInCents = (int) round(((float) $registration->getAmountInclTax()) * 100);
        $email = $registration->getPrimaryParticipant()?->getEmail();

        $context = [
            'site_id' => $site->getId(),
            'site_code' => $site->getCode(),
            'registration_id' => $registration->getId(),
            'fare_code' => $registration->getFareCode(),
            'amount_cents' => $amountInCents,
            'test' => $registration->isTest(),
        ];

        $this->logger->info('stripe.checkout.create.start', $context);

        $payload = [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $amountInCents,
                    'product_data' => $this->productData($site->getName(), $registration->getFareLabel()),
                ],
            ]],
            'metadata' => [
                'site_id' => (string) $site->getId(),
                'site_code' => $site->getCode(),
                'registration_id' => (string) $registration->getId(),
                // Instance qui a créé la session : le compte de test est
                // partagé avec la préproduction, dont les identifiants
                // d'inscription recoupent ceux d'ici (voir StripeWebhookController).
                'instance' => $this->instance->id(),
                'test' => $registration->isTest() ? '1' : '0',
            ],
        ];

        // Préremplit l'email déjà saisi dans le formulaire d'inscription : le
        // champ est alors affiché en lecture seule par Stripe, ce qui garantit
        // que le reçu part sur la même adresse que la confirmation d'inscription.
        if (null !== $email) {
            $payload['customer_email'] = $email;
        }

        try {
            $session = $this->client($registration->isTest())->checkout->sessions->create($payload);
        } catch (ApiErrorException $e) {
            $this->logger->error('stripe.checkout.create.failed', $context + [
                'exception' => $e->getMessage(),
                'stripe_error_type' => $e->getError()?->type,
                'stripe_error_code' => $e->getError()?->code,
            ]);
            throw $e;
        }

        $this->logger->info('stripe.checkout.create.success', $context + [
            'stripe_checkout_session_id' => $session->id,
        ]);

        return $session;
    }

    /**
     * Relit l'état d'une session Checkout auprès de Stripe - utilisé par le
     * bouton "Rafraîchir le paiement" du BO quand un webhook s'est perdu
     * (voir PaymentSynchronizer).
     */
    public function retrieveCheckoutSession(string $sessionId, bool $test = false): Session
    {
        try {
            return $this->client($test)->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException $e) {
            $this->logger->error('stripe.checkout.retrieve.failed', [
                'stripe_checkout_session_id' => $sessionId,
                'exception' => $e->getMessage(),
                'stripe_error_type' => $e->getError()?->type,
            ]);
            throw $e;
        }
    }

    /**
     * « La Coop' IA Tour - Non coopérateur - Montpellier » avec la date en
     * description, que Stripe affiche sur sa propre ligne sous le libellé
     * (forfait au format SessionCatalog::fareLabel()). Les autres forfaits
     * restent sur une seule ligne.
     *
     * @return array{name: string, description?: string}
     */
    private function productData(string $siteName, string $fareLabel): array
    {
        $parts = explode(SessionCatalog::DATE_SEPARATOR, $fareLabel, 2);
        if (2 !== \count($parts)) {
            return ['name' => sprintf('%s - %s', $siteName, $fareLabel)];
        }

        return ['name' => sprintf('%s - %s', $siteName, $parts[0]), 'description' => $parts[1]];
    }
}
