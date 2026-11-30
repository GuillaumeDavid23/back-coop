<?php

namespace App\Service\Export;

use App\Site\CoopIATour\Service\SessionCatalog;

/**
 * Rend lisibles les clés/valeurs brutes stockées en JSON (Registration/
 * Participant::answers) et quelques codes internes - utilisé à la fois par
 * les exports Excel et par l'affichage du BO, pour ne jamais montrer une
 * clé façon "cocktailAttendance" ou un code façon "tns" à un humain.
 */
final class AnswerHumanizer
{
    /**
     * Libellés lisibles des questions posées lors de l'inscription. La
     * transformation automatique d'une clé camelCase donne des résultats
     * incompréhensibles ("cocktailAttendance" => "Cocktail attendance") :
     * les questions connues sont donc traduites explicitement ici.
     *
     * Une clé absente de cette table retombe sur la conversion automatique :
     * un nouvel événement qui pose ses propres questions reste affichable
     * sans modification de code, il suffit d'ajouter une ligne pour soigner
     * le libellé.
     */
    private const array KEY_LABELS = [
        'cocktailAttendance' => 'Présence au cocktail apéritif',
        'motivation' => "Motif de l'inscription",
        'specialNeeds' => 'Besoins spécifiques',
        'consentAccepted' => 'Conditions générales acceptées',
        // Séminaire IA (seminaire_ia)
        'statut' => 'Statut',
        'subscriptionNumber' => "Numéro de facture d'adhésion",
        'category' => 'Catégorie',
        'eveningGuests' => 'Soirée du jeudi (nombre de personnes)',
        'roomType' => 'Type de chambre',
        // Questionnaire préalable du Séminaire IA
        'aiLevel' => "Niveau d'utilisation de l'IA",
        'aiFrequency' => "Fréquence d'utilisation d'une IA générative",
        'paidSubscription' => 'Abonnement payant à une IA générative',
        'paidSubscriptionTools' => 'Abonnement(s) détenu(s)',
        'claudeUsage' => 'Utilisation de Claude au cabinet',
        'claudeLicense' => 'Licence Claude pour les ateliers',
        'priorityUseCases' => "Cas d'usage prioritaires",
        'dailyTools' => 'Outils utilisés au quotidien',
        'toolsToBuild' => 'Outils à développer',
        'timeConsumingTasks' => 'Tâches les plus chronophages',
        // La Coop' IA Tour 2027 : ville choisie (code de SessionCatalog)
        'session' => 'Session',
    ];

    public static function key(string $key): string
    {
        if (isset(self::KEY_LABELS[$key])) {
            return self::KEY_LABELS[$key];
        }

        $withSpaces = preg_replace('/(?<!^)[A-Z]/', ' $0', $key);

        return ucfirst(mb_strtolower($withSpaces));
    }

    public static function value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Oui' : 'Non';
        }

        // Réponses à choix multiples : lisibles telles quelles dans un tableur
        // ou un mail, là où un encodage JSON afficherait crochets et guillemets.
        if (is_array($value)) {
            return implode(', ', array_map(self::value(...), $value));
        }

        return match ($value) {
            'oui' => 'Oui',
            'non' => 'Non',
            // Codes du Séminaire IA (statut, catégorie, type de chambre)
            'cooperateur' => 'Coopérateur',
            'non_cooperateur' => 'Non coopérateur',
            'cjec_anecs' => 'Adhérent CJEC/ANECS',
            'salarie' => 'Salarié',
            'tns' => 'Travailleur non salarié',
            'grand_lit' => '1 grand lit',
            'lits_separes' => '2 lits séparés',
            // Villes de La Coop' IA Tour 2027 : « Paris - jeudi 21 janvier 2027 »
            default => \is_string($value) && null !== SessionCatalog::find($value)
                ? SessionCatalog::label($value)
                : (string) ($value ?? ''),
        };
    }

    public static function civility(?string $civility): string
    {
        return match ($civility) {
            'mme' => 'Madame',
            'm' => 'Monsieur',
            default => $civility ?? '-',
        };
    }

    public static function participantStatus(?string $status): string
    {
        return match ($status) {
            'salarie' => 'Salarié',
            'tns' => 'Travailleur non salarié',
            default => $status ?? '-',
        };
    }

    public static function registrationStatus(string $status): string
    {
        return match ($status) {
            'pending' => 'Paiement non effectué',
            'confirmed' => 'Confirmée',
            'cancelled' => 'Désinscrite',
            default => $status,
        };
    }

    public static function paymentStatus(string $status): string
    {
        return match ($status) {
            'pending' => 'Non payé',
            'succeeded' => 'Réussi',
            'failed' => 'Abandonné',
            'refunded' => 'Remboursé',
            default => $status,
        };
    }
}
