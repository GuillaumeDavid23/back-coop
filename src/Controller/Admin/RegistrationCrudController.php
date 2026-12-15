<?php

namespace App\Controller\Admin;

use App\Entity\PaymentMethod;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Form\ManualPaymentType;
use App\Form\ManualRegistrationType;
use App\Form\ParticipantType;
use App\Repository\CreditNoteRepository;
use App\Repository\InvoiceRepository;
use App\Repository\RegistrationRepository;
use App\Service\Billing\BillingDocumentProvider;
use App\Service\Billing\ManualPaymentRecorder;
use App\Service\Billing\ManualRegistrationCreator;
use App\Service\Billing\ManualRegistrationEditor;
use App\Service\Billing\RegistrationCancellationService;
use App\Service\Export\AnswerHumanizer;
use App\Service\Stripe\PaymentSynchronizer;
use App\Service\Stripe\StripeCheckoutService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Stripe\Exception\ApiErrorException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use App\Service\Site\SiteContext;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class RegistrationCrudController extends AbstractSiteScopedCrudController
{
    public function __construct(
        SiteContext $siteContext,
        AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly RegistrationCancellationService $cancellationService,
        private readonly InvoiceRepository $invoices,
        private readonly RegistrationRepository $registrations,
        private readonly CreditNoteRepository $creditNotes,
        private readonly BillingDocumentProvider $documents,
        private readonly StripeCheckoutService $stripeCheckout,
        private readonly PaymentSynchronizer $paymentSynchronizer,
        private readonly ManualPaymentRecorder $manualPayments,
        private readonly ManualRegistrationEditor $manualEditor,
        private readonly ManualRegistrationCreator $manualCreator,
    ) {
        parent::__construct($siteContext, $adminUrlGenerator);
    }

    public static function getEntityFqcn(): string
    {
        return Registration::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Inscription')
            ->setEntityLabelInPlural('Inscriptions')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setPaginatorPageSize(30)
            ->overrideTemplate('crud/index', 'admin/registration_index.html.twig')
            ->overrideTemplate('crud/detail', 'admin/registration_detail.html.twig')
            ->setSearchFields(['id', 'fareLabel', 'participants.firstName', 'participants.lastName', 'participants.email', 'participants.company'])
            // Un clic sur une ligne doit ouvrir la vue détail (infos participant +
            // actions Facture/Avoir/Désinscrire), pas le formulaire de modification.
            ->setDefaultRowAction(Action::DETAIL);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('status', "Statut d'inscription")
                ->setChoices([
                    'Inscrit (confirmé)' => RegistrationStatus::CONFIRMED->value,
                    'Paiement non effectué' => RegistrationStatus::PENDING->value,
                    'Désinscrit' => RegistrationStatus::CANCELLED->value,
                ])
                ->canSelectMultiple())
            ->add(TextFilter::new('fareLabel', 'Forfait'))
            ->add(BooleanFilter::new('test', 'Inscription de test'))
            ->add(DateTimeFilter::new('createdAt', 'Date d\'inscription'));
    }

    /**
     * Par défaut le tableau ne montre que les inscrits (confirmés + en attente) :
     * les désinscriptions restent consultables mais ne polluent pas la liste de
     * travail. Dès que l'utilisateur choisit lui-même un statut dans les filtres,
     * on le laisse totalement maître de ce qu'il voit.
     */
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $qb = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

        if (!\array_key_exists('status', $searchDto->getAppliedFilters() ?? [])) {
            $qb->andWhere(sprintf('%s.status != :not_cancelled', $qb->getRootAliases()[0]))
                ->setParameter('not_cancelled', RegistrationStatus::CANCELLED);
        }

        return $qb;
    }

    /** Inscriptions du mode test (badge TEST) : voir AbstractSiteScopedCrudController. */
    protected function excludeTestData(QueryBuilder $qb): void
    {
        $qb->andWhere(sprintf('%s.test = false', $qb->getRootAliases()[0]));
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $site = $this->siteContext->getCurrentSite();
        $pageName = $responseParameters->get('pageName');

        if (Crud::PAGE_INDEX === $pageName && $site !== null) {
            $responseParameters->set('registration_stats', $this->registrations->getStats($site));
        }

        if (Crud::PAGE_DETAIL === $pageName) {
            /** @var Registration $registration */
            $registration = $responseParameters->get('entity')->getInstance();
            $responseParameters->set('invoice_number', $this->invoices->findOneBy(['registration' => $registration])?->getNumber());
            $responseParameters->set('credit_note_number', $this->creditNotes->findOneByRegistration($registration)?->getNumber());
        }

        return $responseParameters;
    }

    public function configureActions(Actions $actions): Actions
    {
        $downloadInvoice = Action::new('downloadInvoice', 'Facture', 'fa fa-file-invoice')
            ->linkToCrudAction('downloadInvoice')
            ->displayIf(fn (Registration $registration) => $this->invoices->findOneBy(['registration' => $registration]) !== null);

        // Le PDF est généré à la demande s'il manque (voir BillingDocumentProvider),
        // donc il suffit que l'avoir existe pour proposer le téléchargement.
        $downloadCreditNote = Action::new('downloadCreditNote', 'Avoir', 'fa fa-file-invoice-dollar')
            ->linkToCrudAction('downloadCreditNote')
            ->displayIf(fn (Registration $registration) => $this->creditNotes->findOneByRegistration($registration) !== null);

        // Une inscription en attente de paiement n'a rien à annuler ni à créditer :
        // l'action n'apparaît que sur une inscription confirmée (voir
        // RegistrationCancellationService::canCancel).
        $unregister = Action::new('unregister', 'Désinscrire', 'fa fa-user-slash')
            ->linkToCrudAction('unregister')
            ->displayIf(fn (Registration $registration) => $this->cancellationService->canCancel($registration))
            ->askConfirmation(
                'Confirmer la désinscription ?',
                'Désinscrire',
            )
            ->setHtmlAttributes([
                'data-action-confirmation-content' => "Cette action annule l'inscription et génère automatiquement un avoir si une facture existait. Aucun remboursement Stripe n'est effectué automatiquement : si un remboursement est dû, il doit être fait manuellement depuis le dashboard Stripe.",
            ])
            ->addCssClass('text-danger');

        // Rattrapage manuel quand un webhook Stripe s'est perdu : on relit l'état
        // réel de la session Checkout côté Stripe (voir PaymentSynchronizer).
        $refreshPayment = Action::new('refreshPayment', 'Rafraîchir le paiement', 'fa fa-rotate')
            ->linkToCrudAction('refreshPayment')
            ->displayIf(static fn (Registration $registration) => $registration->getStatus() === RegistrationStatus::PENDING);

        // Vérification directe dans le dashboard Stripe : c'est la seule source
        // qui dit si la carte a été refusée, si la page a été quittée, ou si un
        // remboursement a eu lieu. Ouvert dans un onglet pour ne pas perdre le BO.
        $viewOnStripe = Action::new('viewOnStripe', 'Voir sur Stripe', 'fa fa-arrow-up-right-from-square')
            ->linkToUrl(static fn (Registration $registration) => $registration->getLatestPayment()?->getStripeDashboardUrl() ?? '#')
            ->displayIf(static fn (Registration $registration) => $registration->getLatestPayment()?->getStripeDashboardUrl() !== null)
            ->setHtmlAttributes(['target' => '_blank', 'rel' => 'noopener']);

        // Toute inscription que Stripe n'a pas confirmée - session abandonnée,
        // carte refusée, ou formulaire quitté avant même le paiement - peut
        // passer en gestion manuelle : sans cela, elle resterait éternellement
        // "paiement non effectué", sans facture et sans moyen de la classer.
        $switchToManual = Action::new('switchToManualPayment', 'Passer en paiement manuel', 'fa fa-hand-holding-dollar')
            ->linkToCrudAction('manualPayment')
            ->displayIf(fn (Registration $registration) => $this->manualPayments->canRecord($registration)
                && !$registration->isManuallyHandled());

        // Déjà en gestion manuelle : le même écran sert à noter le règlement
        // reçu (confirmation + facture) ou définitivement non reçu.
        $recordManualPayment = Action::new('recordManualPayment', 'Constater le paiement', 'fa fa-clipboard-check')
            ->linkToCrudAction('manualPayment')
            ->displayIf(fn (Registration $registration) => $this->manualPayments->canRecord($registration)
                && $registration->isManuallyHandled());

        $exportParticipants = Action::new('exportParticipants', 'Exporter les participants (Excel)', 'fa fa-file-excel')
            ->linkToUrl(fn () => $this->generateUrl('admin_export_participants'))
            ->createAsGlobalAction();

        $newRegistration = Action::new('newManualRegistration', 'Inscrire un participant', 'fa fa-user-plus')
            ->linkToCrudAction('newManualRegistration')
            ->displayIf(fn () => ManualRegistrationCreator::supports($this->siteContext->getCurrentSite()))
            ->createAsGlobalAction();

        $newQuickRegistration = Action::new('newQuickRegistration', 'Inscription rapide', 'fa fa-bolt')
            ->linkToCrudAction('newQuickRegistration')
            ->displayIf(fn () => ManualRegistrationCreator::supports($this->siteContext->getCurrentSite()))
            ->createAsGlobalAction();

        $completeRegistration = Action::new('completeRegistration', 'Compléter le formulaire', 'fa fa-pen-to-square')
            ->linkToCrudAction('completeRegistration')
            ->displayIf(fn (Registration $registration) => $this->manualCreator->canComplete($registration));

        $editQuestionnaire = Action::new('editQuestionnaire', 'Modifier le questionnaire', 'fa fa-list-check')
            ->linkToCrudAction('editQuestionnaire')
            ->displayIf(fn (Registration $registration) => $this->manualCreator->canEditQuestionnaire($registration));

        return $actions
            // Le statut ne change que via le webhook Stripe, le constat manuel ou la
            // désinscription contrôlée (voir RegistrationCancellationService) - jamais
            // par édition libre. Le forfait n'est éditable qu'en paiement manuel non
            // encore réglé (voir ManualRegistrationEditor). L'action NEW standard reste
            // coupée : une inscription se crée par le formulaire de son site
            // (voir ManualRegistrationCreator).
            ->disable(Action::DELETE, Action::NEW)
            ->add(Crud::PAGE_INDEX, $newRegistration)
            ->add(Crud::PAGE_INDEX, $newQuickRegistration)
            ->add(Crud::PAGE_INDEX, $completeRegistration)
            ->add(Crud::PAGE_DETAIL, $completeRegistration)
            ->add(Crud::PAGE_INDEX, $editQuestionnaire)
            ->add(Crud::PAGE_DETAIL, $editQuestionnaire)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $downloadInvoice)
            ->add(Crud::PAGE_INDEX, $downloadCreditNote)
            ->add(Crud::PAGE_INDEX, $refreshPayment)
            ->add(Crud::PAGE_INDEX, $switchToManual)
            ->add(Crud::PAGE_INDEX, $recordManualPayment)
            ->add(Crud::PAGE_INDEX, $viewOnStripe)
            ->add(Crud::PAGE_INDEX, $unregister)
            ->add(Crud::PAGE_DETAIL, $refreshPayment)
            ->add(Crud::PAGE_DETAIL, $switchToManual)
            ->add(Crud::PAGE_DETAIL, $recordManualPayment)
            ->add(Crud::PAGE_DETAIL, $viewOnStripe)
            ->add(Crud::PAGE_DETAIL, $downloadInvoice)
            ->add(Crud::PAGE_DETAIL, $downloadCreditNote)
            ->add(Crud::PAGE_DETAIL, $unregister)
            ->add(Crud::PAGE_INDEX, $exportParticipants)
            ->setPermission(Action::EDIT, 'ROLE_ADMIN');
    }

    #[AdminRoute]
    public function downloadInvoice(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $invoice = $this->invoices->findOneBy(['registration' => $registration]);
        if ($invoice === null) {
            throw $this->createNotFoundException('Aucune facture pour cette inscription.');
        }

        $response = new BinaryFileResponse($this->documents->invoicePath($invoice));
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $invoice->getNumber().'.pdf');

        return $response;
    }

    #[AdminRoute]
    public function downloadCreditNote(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $creditNote = $this->creditNotes->findOneByRegistration($registration);
        if ($creditNote === null) {
            throw $this->createNotFoundException('Aucun avoir pour cette inscription.');
        }

        $response = new BinaryFileResponse($this->documents->creditNotePath($creditNote));
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $creditNote->getNumber().'.pdf');

        return $response;
    }

    #[AdminRoute]
    public function refreshPayment(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $back = $this->redirect($context->getRequest()->query->get('referrer') ?: $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->generateUrl());

        $payment = $registration->getLatestPayment();
        $sessionId = $payment?->getStripeCheckoutSessionId();

        if ($sessionId === null) {
            $this->addFlash('warning', "Aucune session de paiement Stripe n'est associée à cette inscription : impossible de rafraîchir son statut.");

            return $back;
        }

        try {
            $session = $this->stripeCheckout->retrieveCheckoutSession($sessionId, $registration->isTest());
        } catch (ApiErrorException $e) {
            $this->addFlash('danger', sprintf('Stripe n\'a pas pu être interrogé : %s', $e->getMessage()));

            return $back;
        }

        $statusBefore = $payment->getStatus();
        $this->paymentSynchronizer->syncFromSession($session);
        $statusAfter = $registration->getStatus();

        if ($statusAfter === RegistrationStatus::CONFIRMED) {
            $this->addFlash('success', 'Paiement confirmé auprès de Stripe : inscription confirmée, la facture est en cours de génération.');
        } elseif ($payment->getStatus() !== $statusBefore) {
            $this->addFlash('warning', sprintf('Statut du paiement mis à jour : %s.', $registration->getLatestPaymentStatusLabel()));
        } else {
            // Formulation en clair : c'est ce message qui répond à la question
            // "il a payé ou pas ?" quand le statut affiché ne suffit pas.
            $this->addFlash('info', match ($session->status) {
                'open' => "Stripe confirme que la page de paiement est toujours ouverte : aucun règlement n'a été reçu, rien n'a été encaissé.",
                'expired' => "La session de paiement a expiré chez Stripe : le règlement n'a jamais été effectué.",
                default => sprintf('Aucun changement : Stripe renvoie la session dans l\'état "%s".', $session->status ?? 'inconnu'),
            });
        }

        return $back;
    }

    /**
     * Écran unique du paiement manuel : bascule l'inscription en gestion
     * manuelle et note où en est le règlement - encore attendu, reçu, ou
     * définitivement non reçu (voir ManualPaymentRecorder).
     *
     * Passe par un formulaire plutôt qu'un simple bouton : moyen de règlement,
     * date de réception et référence sont imprimés sur la facture et ne
     * peuvent pas être devinés.
     */
    #[AdminRoute]
    public function manualPayment(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $back = $this->redirect($context->getRequest()->query->get('referrer') ?: $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($registration->getId())
            ->generateUrl());

        // Garde-fou serveur : l'action est déjà masquée dans ces cas, mais une
        // URL forgée (ou un double envoi du formulaire) ne doit jamais émettre
        // une seconde facture sur une inscription déjà payée.
        if (!$this->manualPayments->canRecord($registration)) {
            $this->addFlash('warning', $registration->getStatus() === RegistrationStatus::CANCELLED
                ? "Cette inscription est désinscrite : il n'y a plus de règlement à constater."
                : 'Le paiement de cette inscription est déjà constaté.');

            return $back;
        }

        $form = $this->createForm(ManualPaymentType::class, options: [
            'invoicing' => $registration->getSite()->isInvoicingEnabled(),
        ]);
        $form->handleRequest($context->getRequest());

        if ($form->isSubmitted() && $form->isValid()) {
            $this->addFlash(...$this->record($registration, $form));

            return $back;
        }

        return $this->render('admin/manual_payment.html.twig', [
            'registration' => $registration,
            'form' => $form,
            'back_url' => $back->getTargetUrl(),
        ]);
    }

    /**
     * Exécute l'issue choisie et rend le message à afficher. Le message dit ce
     * qui vient d'être fait ET ce qui part par email : c'est la seule trace que
     * l'utilisateur aura d'un envoi qu'il a pu décocher.
     *
     * @return array{string, string} type de flash, message
     */
    private function record(Registration $registration, FormInterface $form): array
    {
        $recordedBy = $this->getUser()?->getUserIdentifier() ?? 'inconnu';
        $notify = (bool) $form->get('notifyParticipant')->getData();
        $reference = $form->get('reference')->getData() ?: null;
        $invoicing = $registration->getSite()->isInvoicingEnabled();
        /** @var PaymentMethod $method */
        $method = $form->get('method')->getData();

        return ManualPaymentType::OUTCOME_PAID === $form->get('outcome')->getData()
            ? $this->recordPaid($registration, $method, $form, $reference, $recordedBy, $notify, $invoicing)
            : $this->awaitPayment($registration, $method, $recordedBy, $notify, $invoicing);
    }

    /** @return array{string, string} */
    private function recordPaid(
        Registration $registration,
        PaymentMethod $method,
        FormInterface $form,
        ?string $reference,
        string $recordedBy,
        bool $notify,
        bool $invoicing,
    ): array {
        /** @var \DateTimeImmutable $paidAt */
        $paidAt = $form->get('paidAt')->getData();
        $hadInvoice = null !== $this->invoices->findOneBy(['registration' => $registration]);

        $payment = $this->manualPayments->recordPaid($registration, $method, $paidAt, $reference, $recordedBy, $notify);

        return ['success', sprintf(
            'Règlement de %s € constaté (%s) : inscription confirmée. %s',
            $payment->getAmount(),
            $method->label(),
            match (true) {
                !$invoicing => $notify
                    ? "Aucune facture pour ce site : seule la confirmation part au participant."
                    : "Aucune facture pour ce site, et aucun email envoyé.",
                $hadInvoice => $notify
                    ? "La facture émise passe en acquittée et repart au participant."
                    : "La facture émise passe en acquittée ; aucun email envoyé, elle reste téléchargeable ici.",
                default => $notify
                    ? "La facture acquittée est en cours de génération et partira au participant."
                    : "La facture acquittée est en cours de génération ; aucun email envoyé, elle sera téléchargeable ici.",
            },
        )];
    }

    /** @return array{string, string} */
    private function awaitPayment(
        Registration $registration,
        PaymentMethod $method,
        string $recordedBy,
        bool $notify,
        bool $invoicing,
    ): array {
        $this->manualPayments->switchToManual($registration, $method, $invoicing, $notify, $recordedBy);

        return ['success', sprintf(
            'Inscription passée en paiement manuel (%s), en attente du règlement. %s',
            $method->label(),
            match (true) {
                !$invoicing => "Aucune facture n'est émise pour ce site. Revenez sur « Constater le paiement » à réception du règlement.",
                $notify => "La facture non acquittée, avec les coordonnées bancaires, est en cours de génération et partira au participant. Elle deviendra acquittée dès que vous constaterez le règlement.",
                default => "La facture non acquittée est en cours de génération ; aucun email envoyé, elle est téléchargeable ici. Elle deviendra acquittée dès que vous constaterez le règlement.",
            },
        )];
    }

    #[AdminRoute]
    public function newManualRegistration(AdminContext $context): Response
    {
        return $this->createRegistration(
            $context,
            ManualRegistrationType::MODE_COMPLETE,
            'Inscrire un participant',
            'Formulaire et questions du site, saisis pour le compte du participant.',
        );
    }

    #[AdminRoute]
    public function newQuickRegistration(AdminContext $context): Response
    {
        return $this->createRegistration(
            $context,
            ManualRegistrationType::MODE_QUICK,
            'Inscription rapide',
            'Les informations essentielles suffisent. Le formulaire et les questions pourront être complétés depuis l\'inscription.',
        );
    }

    /** Les deux saisies mènent au constat de règlement : c'est lui qui confirme et facture. */
    private function createRegistration(AdminContext $context, string $mode, string $title, string $intro): Response
    {
        if (null !== $redirect = $this->ensureSiteSelected()) {
            return $redirect;
        }

        $site = $this->siteContext->getCurrentSite();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $site);

        $indexUrl = $this->adminUrlGenerator->setController(self::class)->setAction(Action::INDEX)->generateUrl();
        if (!ManualRegistrationCreator::supports($site)) {
            $this->addFlash('warning', "Ce site n'a pas de formulaire d'inscription à saisir depuis le BO.");

            return $this->redirect($indexUrl);
        }

        $form = $this->createForm(ManualRegistrationType::class, options: ['site_code' => $site->getCode(), 'mode' => $mode]);
        $form->handleRequest($context->getRequest());

        if ($form->isSubmitted() && $form->isValid()) {
            $registration = $this->manualCreator->create(
                $site,
                $form->get('registration')->getData(),
                $form->has('questionnaire') ? ($form->get('questionnaire')->getData() ?? []) : [],
                $this->getUser()?->getUserIdentifier() ?? 'inconnu',
            );

            $this->addFlash('success', sprintf('Inscription #%d créée. Indiquez où en est le règlement.', $registration->getId()));

            return $this->redirect($this->adminUrlGenerator
                ->setController(self::class)
                ->setAction('manualPayment')
                ->setEntityId($registration->getId())
                ->generateUrl());
        }

        return $this->render('admin/manual_registration.html.twig', [
            'form' => $form,
            'page_title' => $title,
            'page_intro' => $intro,
            'submit_label' => "Créer l'inscription",
            'back_url' => $indexUrl,
            'display_rules' => ManualRegistrationCreator::displayRules($site->getCode()),
            'current_fare' => '',
            'current_statut' => '',
        ]);
    }

    #[AdminRoute]
    public function completeRegistration(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $detailUrl = $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($registration->getId())
            ->generateUrl();

        if (!$this->manualCreator->canComplete($registration)) {
            $this->addFlash('warning', "Le formulaire de cette inscription n'est pas à compléter.");

            return $this->redirect($detailUrl);
        }

        $siteCode = $registration->getSite()->getCode();
        $form = $this->createForm(ManualRegistrationType::class, $this->manualCreator->prefill($registration), [
            'site_code' => $siteCode,
            'mode' => ManualRegistrationType::MODE_FILL,
        ]);
        $form->handleRequest($context->getRequest());

        if ($form->isSubmitted() && $form->isValid()) {
            $this->manualCreator->complete(
                $registration,
                $form->get('registration')->getData(),
                $form->has('questionnaire') ? ($form->get('questionnaire')->getData() ?? []) : [],
                $this->getUser()?->getUserIdentifier() ?? 'inconnu',
            );

            // Une facture encore à régler reprend les coordonnées complétées ;
            // une facture acquittée reste telle qu'émise.
            $this->manualEditor->apply($registration);
            $this->addFlash('success', 'Formulaire complété.');

            return $this->redirect($detailUrl);
        }

        return $this->render('admin/manual_registration.html.twig', [
            'form' => $form,
            'page_title' => sprintf('Compléter l\'inscription #%d', $registration->getId()),
            'page_intro' => sprintf('Formule retenue : %s. Elle n\'est pas modifiable ici.', $registration->getFareLabel()),
            'submit_label' => 'Enregistrer',
            'back_url' => $detailUrl,
            'display_rules' => ManualRegistrationCreator::displayRules($siteCode),
            'current_fare' => $registration->getFareCode(),
            'current_statut' => $registration->getAnswers()['statut'] ?? '',
        ]);
    }

    /**
     * Corrige les réponses du questionnaire d'une inscription déjà complète,
     * avec les questions du formulaire public. La ville n'y figure pas : elle
     * est reprise dans le libellé du forfait et la facture.
     */
    #[AdminRoute]
    public function editQuestionnaire(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        $detailUrl = $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($registration->getId())
            ->generateUrl();

        if (!$this->manualCreator->canEditQuestionnaire($registration)) {
            $this->addFlash('warning', "Le questionnaire de cette inscription n'est pas modifiable.");

            return $this->redirect($detailUrl);
        }

        $questionnaireType = ManualRegistrationCreator::formsFor($registration->getSite()->getCode())['questionnaire'];
        $form = $this->createForm($questionnaireType, $registration->getAnswers());
        $form->handleRequest($context->getRequest());

        if ($form->isSubmitted() && $form->isValid()) {
            $this->manualCreator->updateQuestionnaire(
                $registration,
                $form->getData() ?? [],
                $this->getUser()?->getUserIdentifier() ?? 'inconnu',
            );
            $this->addFlash('success', 'Questionnaire modifié.');

            return $this->redirect($detailUrl);
        }

        return $this->render('admin/registration_questionnaire.html.twig', [
            'form' => $form,
            'page_title' => sprintf('Questionnaire de l\'inscription #%d', $registration->getId()),
            'page_intro' => sprintf('%s - %s', $registration->getParticipantsFullNames(), $registration->getFareLabel()),
            'back_url' => $detailUrl,
        ]);
    }

    #[AdminRoute]
    public function unregister(AdminContext $context): Response
    {
        /** @var Registration $registration */
        $registration = $context->getEntity()->getInstance();
        $this->denyAccessUnlessGranted('SITE_ACCESS', $registration->getSite());

        // Garde-fou serveur : l'action est déjà masquée pour ces cas (voir
        // configureActions), mais une URL forgée ne doit pas passer outre.
        if (!$this->cancellationService->canCancel($registration)) {
            $this->addFlash('warning', $registration->getStatus() === RegistrationStatus::CANCELLED
                ? 'Cette inscription est déjà désinscrite.'
                : "Cette inscription n'est pas confirmée (paiement en attente) : il n'y a rien à désinscrire ni à créditer.");

            return $this->redirect($this->adminUrlGenerator
                ->setController(self::class)
                ->setAction(Action::INDEX)
                ->generateUrl());
        }

        $creditNote = $this->cancellationService->cancel($registration);

        $this->addFlash('success', $creditNote !== null
            ? sprintf(
                "Inscription désinscrite. Avoir %s généré (%s €) - pensez à effectuer le remboursement Stripe manuellement si besoin, il n'est jamais automatique.",
                $creditNote->getNumber(),
                $creditNote->getAmount(),
            )
            : 'Inscription désinscrite (aucune facture associée, pas d\'avoir à générer).');

        return $this->redirect($this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->generateUrl());
    }

    /**
     * Inscription en paiement manuel non réglé : la formule et le participant
     * viennent peut-être de changer, la facture à régler doit suivre.
     */
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        parent::updateEntity($entityManager, $entityInstance);

        if (!$entityInstance instanceof Registration) {
            return;
        }

        $invoice = $this->manualEditor->apply($entityInstance);
        if (null !== $invoice) {
            $this->addFlash('success', sprintf(
                'Facture %s mise à jour (%s € TTC, %s) : téléchargez-la depuis l\'inscription pour la renvoyer au participant.',
                $invoice->getNumber(),
                $invoice->getAmountInclTax(),
                $entityInstance->getFareLabel(),
            ));
        }
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();

        if (Crud::PAGE_EDIT === $pageName) {
            // Édition complète des informations des participants directement depuis
            // l'inscription - mais jamais du tarif/forfait/statut (voir plus bas).
            yield CollectionField::new('participants', 'Participant(s)')
                ->setEntryType(ParticipantType::class)
                ->setFormTypeOptions(['by_reference' => false])
                ->allowAdd(false)
                ->allowDelete(false);

            // En paiement manuel non réglé, rien n'est encaissé : la formule peut
            // encore être corrigée, la facture à régler suivra (voir updateEntity).
            $registration = $this->getContext()?->getEntity()->getInstance();
            $fares = $registration instanceof Registration ? $this->manualEditor->fareChoices($registration) : null;
            if (null !== $fares) {
                yield ChoiceField::new('fareCode', 'Formule')
                    ->setChoices(array_combine(
                        array_map(static fn (array $fare) => sprintf('%s - %s € TTC', $fare['label'], $fare['amountInclTax']), $fares),
                        array_keys($fares),
                    ))
                    ->setHelp('Le montant, le paiement attendu et la facture non acquittée sont recalculés à l\'enregistrement.');
            }
        } elseif (Crud::PAGE_DETAIL === $pageName) {
            // Vue détail : toutes les infos du participant (une inscription n'en a
            // qu'un seul en pratique, voir Registration::getPrimaryParticipant).
            yield TextField::new('primaryParticipant.civility', 'Civilité')
                ->formatValue(static fn ($value) => AnswerHumanizer::civility($value));
            yield TextField::new('participantsFullNames', 'Participant(s)');
            yield TextField::new('participantsEmails', 'Email');
            yield TextField::new('primaryParticipant.phone', 'Téléphone');
            yield TextField::new('primaryParticipant.company', 'Société / Cabinet');
            yield TextField::new('primaryParticipant.status', 'Statut')
                ->formatValue(static fn ($value) => AnswerHumanizer::participantStatus($value));
            yield TextField::new('primaryParticipant.address', 'Adresse');
            yield TextField::new('primaryParticipant.postalCode', 'Code postal');
            yield TextField::new('primaryParticipant.city', 'Ville');
            yield TextareaField::new('primaryParticipant.motivation', 'Motif');
            yield TextareaField::new('primaryParticipant.specialNeeds', 'Besoins spécifiques');
        } elseif (Crud::PAGE_INDEX === $pageName) {
            yield TextField::new('participantsFullNames', 'Participant(s)')->hideOnForm();
            yield TextField::new('participantsEmails', 'Email')->hideOnForm();
        }

        yield TextField::new('fareLabel', 'Forfait')
            ->formatValue(static fn ($value, ?Registration $registration) => $registration?->isTest()
                ? '<span class="badge badge-danger" title="Inscription faite en mode test : aucun paiement réel">TEST</span> '.htmlspecialchars((string) $value)
                : htmlspecialchars((string) $value))
            ->renderAsHtml()
            ->hideOnForm();
        yield MoneyField::new('amountInclTax', 'Montant TTC')->setCurrency('EUR')->setStoredAsCents(false)->hideOnForm();
        // Libellé accordé au genre du participant (voir Registration::getGenderedStatusLabel) -
        // un ChoiceField ne peut pas produire un libellé dynamique par ligne, d'où ce badge HTML.
        yield TextField::new('genderedStatusLabel', 'Inscription')
            ->formatValue(static function ($value, Registration $registration): string {
                // L'explication est portée par un title : elle répond à la
                // question "il a payé ou pas ?" sans alourdir le tableau.
                $help = $registration->getStatusHelp();

                return sprintf(
                    '<span class="badge badge-%s"%s>%s</span>',
                    $registration->getStatusBadgeVariant(),
                    null !== $help ? ' title="'.htmlspecialchars($help, \ENT_QUOTES).'"' : '',
                    $registration->getGenderedStatusLabel(),
                );
            })
            ->renderAsHtml()
            ->hideOnForm();
        yield TextField::new('latestPaymentStatusLabel', 'Paiement')->hideOnForm();
        yield DateTimeField::new('createdAt', 'Créée le')->hideOnForm();

        if (Crud::PAGE_DETAIL === $pageName) {
            // Une inscription = un paiement = un participant : on peut donc afficher
            // à plat le paiement et les documents de facturation liés.
            yield MoneyField::new('latestPayment.amount', 'Montant payé')
                ->setCurrency('EUR')->setStoredAsCents(false);
            yield DateTimeField::new('latestPayment.paidAt', 'Payé le');
            yield TextField::new('latestPayment.stripeCheckoutSessionId', 'Session Stripe');
            // Un identifiant vide ici n'est pas une donnée manquante, c'est une
            // information : Stripe ne crée la transaction bancaire qu'au moment
            // où la carte est soumise. On l'écrit plutôt que d'afficher
            // "Aucun(e)", qui laissait croire à un bug.
            yield TextField::new('latestPayment.stripePaymentIntentId', 'Transaction Stripe')
                ->formatValue(static fn (?string $value) => $value
                    ?? "Aucune : le paiement n'a jamais été soumis à la banque depuis cette page.");
            // Les numéros de facture/avoir sont ajoutés par le template de détail
            // (voir configureResponseParameters) : un champ ne peut pas être défini
            // deux fois sur la même propriété "id" sans écraser l'IdField.
        }
    }
}
