<?php

namespace App\Tests\Service\Billing;

use App\Entity\InvoiceSequence;
use App\Entity\SequenceType;
use App\Entity\Site;
use App\Repository\InvoiceSequenceRepository;
use App\Service\Billing\NumberingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Une facture de test tire son numéro d'un compteur à part : la numérotation
 * réelle ne doit garder aucun trou après des essais.
 */
final class NumberingServiceTest extends TestCase
{
    public function testTestInvoicesUseTheirOwnCounterAndPrefix(): void
    {
        $site = (new Site())->setCode('coop_ia_tour')->setName('Site')->setDomain('example.test')
            ->setInvoicePrefix('IA26-')->setCreditNotePrefix('IA26-AV-');

        $real = (new InvoiceSequence())->setSite($site)->setType(SequenceType::INVOICE)->setNextNumber(12);
        $test = (new InvoiceSequence())->setSite($site)->setType(SequenceType::TEST_INVOICE)->setNextNumber(3);
        $testCredit = (new InvoiceSequence())->setSite($site)->setType(SequenceType::TEST_CREDIT_NOTE)->setNextNumber(1);

        $sequences = $this->createStub(InvoiceSequenceRepository::class);
        $sequences->method('findOneForUpdate')->willReturnCallback(static fn (Site $s, SequenceType $type) => match ($type) {
            SequenceType::INVOICE => $real,
            SequenceType::TEST_INVOICE => $test,
            SequenceType::TEST_CREDIT_NOTE => $testCredit,
            default => null,
        });

        $numbering = new NumberingService($this->createStub(EntityManagerInterface::class), $sequences, new NullLogger());

        self::assertSame('TEST-IA26-000003', $numbering->nextInvoiceNumber($site, true)['number']);
        self::assertSame('TEST-IA26-AV-000001', $numbering->nextCreditNoteNumber($site, true)['number']);
        self::assertSame(12, $real->getNextNumber(), 'le compteur réel ne bouge pas');
        self::assertSame('IA26-000012', $numbering->nextInvoiceNumber($site)['number']);
    }
}
