<?php

namespace App\Site\CoopIATour\Service;

/**
 * Les trois étapes de la tournée 2027, d'une journée chacune (mail de Marion
 * BROYER du 24/11/2026, maquette validée). Le participant choisit sa ville en
 * tête du questionnaire ; le groupe de l'après-midi est affecté ensuite par
 * l'organisation.
 *
 * Lieu, adresse et lien restent à null tant qu'Hélèna GUINOISEAU ne les a pas
 * transmis : la page affiche alors « Lieu dévoilé prochainement » et « Adresse à
 * venir » (mail de Marion du 30/11/2026). Paris : jeudi 21 janvier, confirmé par
 * Marion le 30/11/2026.
 */
final class SessionCatalog
{
    /** Horaires d'une étape, accueil café compris, cocktail jusqu'à 19h30. */
    public const string STARTS_AT = '09:00';
    public const string ENDS_AT = '19:30';

    /**
     * @return array<string, array{city: string, date: string, venue: ?string, address: ?string, url: ?string, photo: string, photoAlt: string, photoCredit: ?string, exampleTag: bool}>
     */
    public static function all(): array
    {
        return [
            'paris' => [
                'city' => 'Paris',
                'date' => '2027-01-21',
                'venue' => 'Comet Bercy',
                'address' => "40 avenue des Terroirs de France\n75012 Paris",
                'url' => 'https://www.comet-meetings.com/lieux/comet-bercy',
                'photo' => '/images/sites/coop_ia_tour/venue-comet-bercy-11.jpg',
                'photoAlt' => 'Comet Bercy, lieu de la session de Paris',
                'photoCredit' => null,
                'exampleTag' => false,
            ],
            'strasbourg' => [
                'city' => 'Strasbourg',
                'date' => '2027-01-28',
                // Lieu transmis par Hélèna GUINOISEAU le 18/12/2026, adresse
                // tirée du site de l'hôtel. Photo de la cour envoyée par Hélèna
                // le 21/12/2026, recadrée en 16/10 comme la carte.
                'venue' => 'Hôtel Léonor',
                'address' => "11 rue de la Nuée Bleue\n67000 Strasbourg",
                'url' => 'https://leonor-hotel.com/fr/',
                'photo' => '/images/sites/coop_ia_tour/venue-leonor-strasbourg-cour.jpg',
                'photoAlt' => 'Cour de l\'Hôtel Léonor, lieu de la session de Strasbourg',
                'photoCredit' => null,
                'exampleTag' => false,
            ],
            'montpellier' => [
                'city' => 'Montpellier',
                'date' => '2027-02-04',
                // Lieu et photo transmis par Hélèna GUINOISEAU le 29/12/2026,
                // photo recadrée en 16/10 comme la carte.
                'venue' => 'Domaine de Rieucoulon',
                'address' => "2420 avenue de Toulouse\n34070 Montpellier",
                'url' => 'https://rieucoulon-evenement.com/',
                'photo' => '/images/sites/coop_ia_tour/venue-rieucoulon-montpellier.jpg',
                'photoAlt' => 'Terrasse du Domaine de Rieucoulon, lieu de la session de Montpellier',
                'photoCredit' => null,
                'exampleTag' => false,
            ],
        ];
    }

    /** @return array{city: string, date: string, venue: ?string, address: ?string, url: ?string, photo: string, photoAlt: string, photoCredit: ?string, exampleTag: bool}|null */
    public static function find(?string $code): ?array
    {
        return null === $code ? null : (self::all()[$code] ?? null);
    }

    public static function date(string $code): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::all()[$code]['date'].' '.self::STARTS_AT, new \DateTimeZone('Europe/Paris'));
    }

    private const array DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const array MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /** « jeudi », sans dépendre de l'extension intl. */
    public static function weekday(string $code): string
    {
        return self::DAYS[(int) self::date($code)->format('w')];
    }

    /** « janvier 2027 » */
    public static function monthYear(string $code): string
    {
        $date = self::date($code);

        return self::MONTHS[(int) $date->format('n') - 1].' '.$date->format('Y');
    }

    /** Sépare la ville de la date dans fareLabel(). */
    public const string DATE_SEPARATOR = ' · ';

    /** « jeudi 21 janvier 2027 » */
    public static function longDate(string $code): string
    {
        return sprintf('%s %d %s', self::weekday($code), (int) self::date($code)->format('j'), self::monthYear($code));
    }

    /** « Paris - jeudi 21 janvier 2027 » : libellé figé dans l'inscription, la facture et les mails. */
    public static function label(string $code): string
    {
        return sprintf('%s - %s', self::all()[$code]['city'], self::longDate($code));
    }

    /**
     * Libellé du forfait figé dans l'inscription, avec la ville et la date :
     * c'est lui que reprennent Stripe, la facture, l'avoir et les mails, et
     * sur lequel filtre la liste du BO (« Forfait » contient « Paris »).
     * « Non coopérateur - Montpellier · Jeudi 4 février 2027 » (format
     * demandé par Marion BROYER le 01/12/2026) ; Stripe affiche la date sous
     * le libellé, à partir de DATE_SEPARATOR.
     */
    public static function fareLabel(string $fareLabel, string $code): string
    {
        return sprintf('%s - %s%s%s', $fareLabel, self::all()[$code]['city'], self::DATE_SEPARATOR, ucfirst(self::longDate($code)));
    }

    /** @return array<string, string> libellé => code, pour le choix du questionnaire */
    public static function choices(): array
    {
        $choices = [];
        foreach (array_keys(self::all()) as $code) {
            $choices[self::label($code)] = $code;
        }

        return $choices;
    }
}
