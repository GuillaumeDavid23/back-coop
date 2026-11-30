<?php

namespace App\Twig;

use App\Repository\SiteRepository;
use App\Site\CoopIATour\Service\SessionCatalog;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Expose aux gabarits de La Coop' IA Tour l'interrupteur « Paiements ouverts »
 * de la fiche Site : fermé, le site retire ses boutons d'inscription et affiche
 * l'annonce du report, au lieu de ne bloquer qu'au récapitulatif.
 */
final class CoopIATourExtension extends AbstractExtension
{
    private const string SITE_CODE = 'coop_ia_tour';

    private ?bool $open = null;

    public function __construct(private readonly SiteRepository $sites)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('iatour_registration_open', $this->isRegistrationOpen(...)),
            // Dates des étapes 2027 en français (voir SessionCatalog)
            new TwigFunction('iatour_session_weekday', SessionCatalog::weekday(...)),
            new TwigFunction('iatour_session_month', SessionCatalog::monthYear(...)),
            new TwigFunction('iatour_session_label', SessionCatalog::label(...)),
        ];
    }

    /**
     * Fermé si la fiche manque, comme dans RegistrationController. Le mode test
     * ouvre le parcours, pour l'essayer avant l'ouverture.
     */
    public function isRegistrationOpen(): bool
    {
        $site = $this->sites->findByCode(self::SITE_CODE);

        return $this->open ??= null !== $site && ($site->isPaymentsOpen() || $site->isTestMode());
    }
}
