<?php

namespace App\Twig;

use App\Repository\SiteRepository;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Indique aux gabarits publics si leur site est en mode test (case de la fiche
 * Site, réservée aux super administrateurs), pour afficher le bandeau qui
 * prévient le visiteur qu'aucune inscription ni aucun paiement n'est réel.
 */
final class SiteTestModeExtension extends AbstractExtension
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(private readonly SiteRepository $sites)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('site_test_mode', $this->isTestMode(...))];
    }

    public function isTestMode(string $siteCode): bool
    {
        return $this->cache[$siteCode] ??= $this->sites->findByCode($siteCode)?->isTestMode() ?? false;
    }
}
