<?php

namespace App\Tests\Service\Stripe;

use App\Service\Stripe\StripeInstance;
use PHPUnit\Framework\TestCase;

final class StripeInstanceTest extends TestCase
{
    public function testIdIsStablePerSecretAndHidesIt(): void
    {
        $id = (new StripeInstance('secret-prod'))->id();

        self::assertSame($id, (new StripeInstance('secret-prod'))->id());
        self::assertNotSame($id, (new StripeInstance('secret-preprod'))->id());
        self::assertSame(12, \strlen($id));
        self::assertStringNotContainsString('secret', $id);
    }
}
