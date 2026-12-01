<?php

namespace App\Tests\Site\CoopIATour;

use App\Service\Export\AnswerHumanizer;
use App\Site\CoopIATour\Service\SessionCatalog;
use PHPUnit\Framework\TestCase;

final class SessionCatalogTest extends TestCase
{
    /** Dates de la maquette validée : trois jeudis. */
    public function testTourDates(): void
    {
        self::assertSame('Paris - jeudi 21 janvier 2027', SessionCatalog::label('paris'));
        self::assertSame('Strasbourg - jeudi 28 janvier 2027', SessionCatalog::label('strasbourg'));
        self::assertSame('Montpellier - jeudi 4 février 2027', SessionCatalog::label('montpellier'));
    }

    public function testFareLabelNamesCityAndDate(): void
    {
        self::assertSame('ANECS / CJEC - Montpellier · Jeudi 4 février 2027', SessionCatalog::fareLabel('ANECS / CJEC', 'montpellier'));
    }

    public function testUnknownSession(): void
    {
        self::assertNull(SessionCatalog::find('lyon'));
        self::assertNull(SessionCatalog::find(null));
    }

    /** Lisible dans le mail de confirmation et l'export. */
    public function testAnswerIsHumanized(): void
    {
        self::assertSame('Session', AnswerHumanizer::key('session'));
        self::assertSame('Paris - jeudi 21 janvier 2027', AnswerHumanizer::value('paris'));
    }
}
