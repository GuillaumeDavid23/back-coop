<?php

namespace App\Site\CoopIATour\Service;

/**
 * Programme d'une étape de la tournée 2027, identique dans les trois villes
 * (mail de Marion BROYER du 24/11/2026, maquette validée) : matinée commune,
 * après-midi en deux groupes animés en parallèle par deux formateurs, puis
 * restitution et cocktail tous ensemble. « Susceptible de modification ».
 */
final class ProgrammeCatalog
{
    /** @return list<array{time: string, label: string, pause: bool}> */
    public static function morning(): array
    {
        return self::slots([
            ['09h00 - 09h30', 'Accueil café', true],
            ['09h30 - 10h30', "Table ronde participative - L'IA redistribue les cartes : comment évoluent les cabinets ?"],
            ['10h30 - 12h30', "Tronc commun - prendre la main sur l'outil, analyser la donnée du cabinet, préparer la relation client, produire les livrables"],
            ['12h30 - 13h30', 'Déjeuner', true],
        ]);
    }

    /** Groupe niveau 1 - IA Booster : découvrir et appliquer. */
    public static function booster(): array
    {
        return self::slots([
            ['13h30 - 14h30', 'Mise en pratique sur les documents du cabinet - balances, FEC, fichiers Excel'],
            ['14h30 - 15h30', 'Rédaction automatisée - courriers clients, notes de mission, reporting'],
            ['15h30 - 15h45', 'Pause', true],
            ['15h45 - 17h00', 'Révision comptable assistée par IA - cas pratiques liasse fiscale'],
            ['17h00 - 18h00', "Atelier guidé - premiers cas d'usage personnels"],
        ]);
    }

    /** Groupe niveau 2 - IA Performer : concevoir ses outils. */
    public static function performer(): array
    {
        return self::slots([
            ['13h30 - 14h30', "Du besoin à l'outil - repérer les irritants du cabinet et concevoir son premier outil"],
            ['14h30 - 15h30', 'Créer une interface métier - tableau de bord client, simulateur, outil de révision'],
            ['15h30 - 15h45', 'Pause', true],
            ['15h45 - 17h00', "Connecter et automatiser - brancher l'outil sur les données du cabinet, skills et partage à l'équipe"],
            ['17h00 - 18h00', 'Atelier libre - chaque participant repart avec son outil, accompagnement individuel'],
        ]);
    }

    /** Fin de journée, les deux groupes réunis. */
    public static function closing(): array
    {
        return self::slots([
            ['18h00 - 18h30', 'Restitution commune'],
            ['18h30 - 19h30', 'Cocktail apéritif'],
        ]);
    }

    /**
     * @param list<array{0: string, 1: string, 2?: bool}> $slots
     *
     * @return list<array{time: string, label: string, pause: bool}>
     */
    private static function slots(array $slots): array
    {
        return array_map(static fn (array $slot): array => [
            'time' => $slot[0],
            'label' => $slot[1],
            'pause' => $slot[2] ?? false,
        ], $slots);
    }
}
