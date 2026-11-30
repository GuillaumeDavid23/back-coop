<?php

namespace App\Tests\Site\CoopIATour;

use App\Site\CoopIATour\Service\FareCatalog;
use PHPUnit\Framework\TestCase;

final class FareCatalogTest extends TestCase
{
    /** Grille de la tournée 2027 (mail de Marion BROYER du 24/11/2026, montants HT). */
    public function testGrid(): void
    {
        self::assertSame(
            ['cooperateur' => '290.00', 'non_cooperateur' => '390.00', 'anecs_cjec' => '150.00'],
            array_map(static fn (array $fare): string => $fare['amount'], FareCatalog::all()),
        );
    }

    /** Les tarifs sont annoncés HT sur le site : la TVA s'ajoute à l'encaissement. */
    public function testInclTaxAppliesTwentyPercent(): void
    {
        self::assertSame('20.00', FareCatalog::TAX_RATE);
        self::assertSame('348.00', FareCatalog::inclTax('290.00'));
        self::assertSame('468.00', FareCatalog::inclTax('390.00'));
        self::assertSame('180.00', FareCatalog::inclTax('150.00'));
    }

    public function testFindRejectsUnknownCode(): void
    {
        self::assertNull(FareCatalog::find('inconnu'));
        self::assertSame('290.00', FareCatalog::find('cooperateur')['amount']);
    }
}
