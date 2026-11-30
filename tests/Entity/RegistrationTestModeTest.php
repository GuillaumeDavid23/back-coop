<?php

namespace App\Tests\Entity;

use App\Entity\Registration;
use App\Entity\Site;
use PHPUnit\Framework\TestCase;

/**
 * Une inscription hérite du mode test de son site à la création, puis le garde :
 * basculer le site ensuite ne doit rien changer à son compte Stripe ni à sa
 * numérotation.
 */
final class RegistrationTestModeTest extends TestCase
{
    public function testNewRegistrationFollowsTheSiteTestMode(): void
    {
        self::assertTrue((new Registration())->setSite($this->site(true))->isTest());
        self::assertFalse((new Registration())->setSite($this->site(false))->isTest());
    }

    public function testSavedRegistrationKeepsItsFlag(): void
    {
        $registration = (new Registration())->setSite($this->site(true));
        (new \ReflectionProperty(Registration::class, 'id'))->setValue($registration, 42);

        $registration->setSite($this->site(false));

        self::assertTrue($registration->isTest());
    }

    private function site(bool $testMode): Site
    {
        return (new Site())->setCode('coop_ia_tour')->setName('Site')->setDomain('example.test')->setTestMode($testMode);
    }
}
