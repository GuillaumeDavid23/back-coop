<?php

namespace App\Entity;

enum SequenceType: string
{
    case INVOICE = 'invoice';
    case CREDIT_NOTE = 'credit_note';
    // Mode test (Site::testMode) : compteurs à part, pour qu'une facture
    // d'essai ne laisse jamais de trou dans la numérotation réelle.
    case TEST_INVOICE = 'test_invoice';
    case TEST_CREDIT_NOTE = 'test_credit_note';
}
