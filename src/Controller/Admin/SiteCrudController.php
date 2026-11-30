<?php

namespace App\Controller\Admin;

use App\Entity\Site;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Réservé à ROLE_SUPER_ADMIN. La restriction est portée ici et non par le seul
 * menu : masquer une entrée n'empêche personne d'ouvrir l'URL correspondante.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class SiteCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return Site::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Site')
            ->setEntityLabelInPlural('Sites')
            ->setDefaultSort(['name' => 'ASC']);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();
        yield TextField::new('name', 'Nom');
        yield TextField::new('code')->setHelp('Identifiant technique, ex: seminaire_cac');
        yield TextField::new('domain', 'Domaine')->setHelp('ex: seminaire-cac.clcomevents.fr');
        yield BooleanField::new('enabled', 'Actif');
        yield BooleanField::new('invoicingEnabled', 'Facturation')
            ->setHelp('Décocher pour les sites encaissés sans émission de facture (la confirmation part sans pièce jointe)');
        yield BooleanField::new('paymentsOpen', 'Paiements ouverts')
            ->setHelp("Décocher pour garder le site consultable sans permettre de payer. Pris en compte par La Coop' IA Tour uniquement ; les Séminaires CAC et IA l'ignorent.");
        yield BooleanField::new('testMode', 'Mode test')
            ->setHelp("Paiements sur le compte Stripe de test (carte 4242 4242 4242 4242), parcours ouvert même paiements fermés, bandeau « mode test » sur le site. Les inscriptions faites pendant ce temps sont marquées Test : factures et avoirs numérotés à part (préfixe TEST-), mails sans copie à l'organisation ni à la comptabilité. À décocher avant l'ouverture au public.");
        yield TextField::new('invoicePrefix', 'Préfixe facture')->hideOnIndex();
        yield TextField::new('invoiceSuffix', 'Suffixe facture')->hideOnIndex();
        yield TextField::new('creditNotePrefix', 'Préfixe avoir')->hideOnIndex();
        yield TextField::new('creditNoteSuffix', 'Suffixe avoir')->hideOnIndex();
        yield DateTimeField::new('createdAt')->hideOnForm();
        yield DateTimeField::new('updatedAt')->hideOnForm();
    }
}
