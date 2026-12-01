<?php

namespace App\Site\CoopIATour\Controller;

use App\Entity\Participant;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Repository\PaymentRepository;
use App\Repository\SiteRepository;
use App\Service\Stripe\PaymentSynchronizer;
use App\Service\Stripe\StripeCheckoutService;
use App\Site\LogsInvalidSubmit;
use App\Site\CoopIATour\Form\QuestionnaireType;
use App\Site\CoopIATour\Form\RegistrationStep1Type;
use App\Site\CoopIATour\Service\FareCatalog;
use App\Site\CoopIATour\Service\SessionCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RegistrationController extends AbstractController
{
    use LogsInvalidSubmit;

    private const string SESSION_KEY = 'iatour_registration_data';
    private const string QUESTIONNAIRE_KEY = 'iatour_questionnaire_data';
    private const string SITE_CODE = 'coop_ia_tour';

    public function __construct(
        private readonly SiteRepository $sites,
        private readonly EntityManagerInterface $em,
        private readonly StripeCheckoutService $stripeCheckout,
        private readonly PaymentSynchronizer $paymentSynchronizer,
        #[Autowire(service: 'monolog.logger.payment')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Questionnaire préalable repris du Séminaire IA Deauville : il sert à
     * calibrer les ateliers (niveau, outils, licence Claude). Le forfait choisi
     * sur la page d'accueil le traverse jusqu'au formulaire d'inscription.
     */
    #[Route('/inscription/questionnaire', name: 'registration_questionnaire', methods: ['GET', 'POST'])]
    public function questionnaire(Request $request): Response
    {
        if ($closed = $this->redirectIfClosed()) {
            return $closed;
        }

        $fare = (string) $request->query->get('fare', '');
        if (null !== FareCatalog::find($fare)) {
            $data = $request->getSession()->get(self::SESSION_KEY) ?? [];
            $request->getSession()->set(self::SESSION_KEY, ['fare' => $fare] + $data);
        }

        // Ville choisie sur la page d'accueil (« S'inscrire à Paris ») : cochée
        // d'office, le participant peut encore en changer.
        $questionnaire = $request->getSession()->get(self::QUESTIONNAIRE_KEY) ?? [];
        $session = (string) $request->query->get('session', '');
        if (null !== SessionCatalog::find($session)) {
            $questionnaire['session'] = $session;
        }

        $form = $this->createForm(QuestionnaireType::class, $questionnaire ?: null, ['with_session' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $request->getSession()->set(self::QUESTIONNAIRE_KEY, $form->getData());

            return $this->redirectToRoute('iatour_registration_step1');
        }

        $this->logInvalidSubmit($form, 'iatour.registration.questionnaire_invalid');

        return $this->render('sites/coop_ia_tour/registration/questionnaire.html.twig', [
            'form' => $form,
            'sessions' => SessionCatalog::all(),
        ]);
    }

    #[Route('/inscription', name: 'registration_step1', methods: ['GET', 'POST'])]
    public function step1(Request $request): Response
    {
        if ($closed = $this->redirectIfClosed()) {
            return $closed;
        }

        if (null === $request->getSession()->get(self::QUESTIONNAIRE_KEY)) {
            $this->logger->info('iatour.registration.questionnaire_missing', ['method' => $request->getMethod()]);

            // Renvoi explicite : sans message, l'utilisateur qui revient ici
            // après expiration de sa session croit à un bouton défaillant.
            $this->addFlash('iatour_notice', 'Merci de répondre au questionnaire avant de poursuivre votre inscription.');

            return $this->redirectToRoute('iatour_registration_questionnaire', array_filter(['fare' => $request->query->get('fare')]));
        }

        // Retour depuis le récapitulatif : on repart de la saisie déjà faite,
        // pour n'avoir qu'à corriger l'information voulue. Un forfait passé en
        // paramètre (lien « Choisir ce forfait ») prime sur celui retenu.
        $data = $request->getSession()->get(self::SESSION_KEY) ?? [];
        $fare = $request->query->get('fare') ?? $data['fare'] ?? null;
        $data['fare'] = null !== FareCatalog::find((string) $fare)
            ? $fare
            : array_key_first(FareCatalog::all());

        $form = $this->createForm(RegistrationStep1Type::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $request->getSession()->set(self::SESSION_KEY, $form->getData());

            return $this->redirectToRoute('iatour_registration_step2');
        }

        $this->logInvalidSubmit($form, 'iatour.registration.step1_invalid');

        return $this->render('sites/coop_ia_tour/registration/step1.html.twig', [
            'form' => $form,
            'selectedFare' => FareCatalog::find($data['fare']),
        ]);
    }

    #[Route('/inscription/recapitulatif', name: 'registration_step2', methods: ['GET'])]
    public function step2(Request $request): Response
    {
        if ($closed = $this->redirectIfClosed()) {
            return $closed;
        }

        $data = $request->getSession()->get(self::SESSION_KEY);
        if ($data === null) {
            $this->logger->info('iatour.registration.recap_session_missing');

            return $this->redirectToRoute('iatour_registration_step1');
        }

        $fare = FareCatalog::find($data['fare']);
        $paymentsOpen = $this->paymentsOpen();
        $sessionCode = $request->getSession()->get(self::QUESTIONNAIRE_KEY, [])['session'] ?? null;

        // Fermés, le récapitulatif n'affiche pas le bouton : sans cette trace,
        // rien ne distingue ce visiteur de celui qui renonce à payer.
        $this->logger->info('iatour.registration.recap_viewed', [
            'fare' => $data['fare'],
            'payments_open' => $paymentsOpen,
        ]);

        return $this->render('sites/coop_ia_tour/registration/step2.html.twig', [
            'questionnaire' => $request->getSession()->get(self::QUESTIONNAIRE_KEY, []),
            'data' => $data,
            'fare' => $fare,
            'session' => SessionCatalog::find($sessionCode),
            // « Paris · Jeudi 21 janvier 2027 », suivi du lieu avec le même séparateur
            // (retour de Marion du 01/12/2026). Le libellé figé dans l'inscription,
            // la facture et les mails reste SessionCatalog::label().
            'sessionLabel' => null !== SessionCatalog::find($sessionCode)
                ? sprintf('%s · %s', SessionCatalog::find($sessionCode)['city'], ucfirst(SessionCatalog::longDate($sessionCode)))
                : null,
            'payments_open' => $paymentsOpen,
        ]);
    }

    #[Route('/inscription/paiement', name: 'registration_pay', methods: ['POST'])]
    public function pay(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('iatour_payment', (string) $request->request->get('_token'))) {
            $this->logger->warning('iatour.registration.csrf_invalid');

            return $this->redirectToRoute('iatour_registration_step2');
        }

        // Paiements fermés depuis l'admin (fiche Site) : rien n'est créé, ni
        // inscription ni session Stripe, même si le formulaire a été posté.
        if (!$this->paymentsOpen()) {
            $this->logger->info('iatour.registration.payments_closed');

            return $this->redirectToRoute('iatour_registration_step2');
        }

        // La case des CGV est "required" dans le gabarit ; on la revérifie ici,
        // le navigateur n'étant pas une barrière fiable.
        if (!$request->request->getBoolean('terms_accepted')) {
            $this->logger->info('iatour.registration.terms_not_accepted');
            $this->addFlash('iatour_notice', "Merci d'accepter les conditions générales de vente et les conditions d'annulation pour valider votre inscription.");

            return $this->redirectToRoute('iatour_registration_step2');
        }

        $data = $request->getSession()->get(self::SESSION_KEY);
        if ($data === null) {
            // Session expirée, ou retour arrière depuis la page Stripe : les
            // données sont effacées juste avant d'y rediriger.
            $this->logger->info('iatour.registration.pay_session_missing');

            return $this->redirectToRoute('iatour_registration_step1');
        }

        $fare = FareCatalog::find($data['fare']);
        if ($fare === null) {
            $this->logger->error('iatour.registration.invalid_fare', ['fare' => $data['fare']]);

            return $this->redirectToRoute('iatour_registration_step1');
        }

        $questionnaire = $request->getSession()->get(self::QUESTIONNAIRE_KEY, []);
        $sessionCode = $questionnaire['session'] ?? null;
        if (null === SessionCatalog::find($sessionCode)) {
            // Questionnaire rempli avant la tournée 2027, ou session expirée.
            $this->logger->info('iatour.registration.session_missing', ['session' => $sessionCode]);
            $this->addFlash('iatour_notice', 'Merci de choisir votre ville avant de valider votre inscription.');

            return $this->redirectToRoute('iatour_registration_questionnaire');
        }

        $site = $this->sites->findByCode(self::SITE_CODE);
        if ($site === null) {
            $this->logger->error('iatour.registration.site_missing');
            throw $this->createNotFoundException('Site introuvable.');
        }

        $registration = new Registration();
        $registration->setSite($site)
            ->setFareCode($data['fare'])
            ->setFareLabel(SessionCatalog::fareLabel($fare['label'], $sessionCode))
            ->setAmountExclTax($fare['amount'])
            ->setTaxRate(FareCatalog::TAX_RATE)
            ->setAmountInclTax(FareCatalog::inclTax($fare['amount']))
            ->setStatus(RegistrationStatus::PENDING)
            ->setAnswers([
                'motivation' => $data['motivation'],
                'specialNeeds' => $data['specialNeeds'] ?? null,
                'cocktailAttendance' => $data['cocktailAttendance'],
                // Réponses du questionnaire préalable, conservées avec
                // l'inscription pour préparer les ateliers.
                ...$questionnaire,
            ]);

        $participant = new Participant();
        $participant->setCivility($data['civility'])
            ->setFirstName($data['firstName'])
            ->setLastName($data['lastName'])
            ->setEmail($data['email'])
            ->setPhone($data['mobile'])
            ->setCompany($data['company'])
            ->setStatus($data['status'])
            ->setAddress($data['address'])
            ->setPostalCode($data['postalCode'])
            ->setCity($data['city'])
            ->setMotivation($data['motivation'])
            ->setSpecialNeeds($data['specialNeeds'] ?? null)
            ->setConsentAccepted((bool) $data['consentAccepted'])
            ->setAnswers(['cocktailAttendance' => $data['cocktailAttendance']]);

        $registration->addParticipant($participant);

        $this->em->persist($registration);
        $this->em->persist($participant);
        $this->em->flush();

        $this->logger->info('iatour.registration.created', [
            'registration_id' => $registration->getId(),
            'fare' => $data['fare'],
            'session' => $sessionCode,
            'amount' => $fare['amount'],
            'email' => $data['email'],
            'test' => $registration->isTest(),
        ]);

        $successUrl = $this->generateUrl('iatour_registration_success', [], UrlGeneratorInterface::ABSOLUTE_URL)
            . '?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->generateUrl('iatour_registration_cancelled', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $session = $this->stripeCheckout->createCheckoutSession($registration, $successUrl, $cancelUrl);

        // Trace le paiement en attente dès maintenant : c'est ce qui permet de
        // rafraîchir le statut depuis le BO si le webhook Stripe se perd.
        $this->paymentSynchronizer->createPendingPayment($registration, $session);

        $request->getSession()->remove(self::SESSION_KEY);
        $request->getSession()->remove(self::QUESTIONNAIRE_KEY);

        return $this->redirect($session->url);
    }

    /**
     * Page de remerciement. Le session_id fourni par Stripe ne sert QU'À
     * afficher le bon récapitulatif : il ne valide jamais un paiement, seul le
     * webhook (ou le rafraîchissement manuel depuis le BO) fait foi.
     */
    #[Route('/inscription/merci', name: 'registration_success', methods: ['GET'])]
    public function success(Request $request, PaymentRepository $payments): Response
    {
        $sessionId = (string) $request->query->get('session_id', '');
        $payment = '' !== $sessionId ? $payments->findByStripeCheckoutSessionId($sessionId) : null;
        $registration = $payment?->getRegistration();

        // Ne jamais afficher l'inscription d'un autre site que celui-ci.
        if (null !== $registration && $registration->getSite()->getCode() !== self::SITE_CODE) {
            $registration = null;
        }

        $sessionCode = $registration?->getAnswers()['session'] ?? null;

        return $this->render('sites/coop_ia_tour/registration/success.html.twig', [
            'registration' => $registration,
            'participant' => $registration?->getPrimaryParticipant(),
            'isConfirmed' => $registration?->getStatus() === RegistrationStatus::CONFIRMED,
            'sessionCode' => null !== SessionCatalog::find($sessionCode) ? $sessionCode : null,
            'session' => SessionCatalog::find($sessionCode),
            'sessionDate' => null !== SessionCatalog::find($sessionCode) ? SessionCatalog::longDate($sessionCode) : null,
        ]);
    }

    /**
     * Fichier .ics de l'étape choisie (« Ajouter à mon agenda » sur la page de
     * remerciement). Sans lieu connu, l'événement porte le nom de la ville.
     */
    #[Route('/inscription/agenda.ics', name: 'registration_ics', methods: ['GET'])]
    public function calendar(Request $request): Response
    {
        $code = (string) $request->query->get('session', '');
        $session = SessionCatalog::find($code) ?? throw $this->createNotFoundException('Session inconnue.');

        $utc = new \DateTimeZone('UTC');
        $start = SessionCatalog::date($code);
        $end = new \DateTimeImmutable($session['date'].' '.SessionCatalog::ENDS_AT, new \DateTimeZone('Europe/Paris'));
        $location = null !== $session['venue']
            ? $session['venue'].', '.str_replace("\n", ', ', (string) $session['address'])
            : $session['city'];

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//La Coop des Experts//Coop IA Tour//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            sprintf('UID:coop-ia-tour-%s-%s@clcomevents.fr', $start->format('Y'), $code),
            'DTSTAMP:'.gmdate('Ymd\THis\Z'),
            'DTSTART:'.$start->setTimezone($utc)->format('Ymd\THis\Z'),
            'DTEND:'.$end->setTimezone($utc)->format('Ymd\THis\Z'),
            'SUMMARY:La Coop\' IA Tour - '.$session['city'],
            'LOCATION:'.addcslashes($location, ',;'),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return new Response(implode("\r\n", $lines), Response::HTTP_OK, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="coop-ia-tour-%s-%s.ics"', $code, $start->format('Y')),
        ]);
    }

    #[Route('/inscription/annule', name: 'registration_cancelled', methods: ['GET'])]
    public function cancelled(): Response
    {
        return $this->render('sites/coop_ia_tour/registration/cancelled.html.twig');
    }

    /**
     * Paiements fermés : le parcours renvoie à l'accueil, qui affiche l'annonce,
     * plutôt que de laisser remplir un formulaire sans issue.
     */
    private function redirectIfClosed(): ?RedirectResponse
    {
        if ($this->paymentsOpen()) {
            return null;
        }

        $this->logger->info('iatour.registration.closed_redirect');

        return $this->redirectToRoute('iatour_home');
    }

    /**
     * Interrupteur de la fiche Site ; fermé si la fiche manque. Le mode test
     * ouvre le parcours (paiement sur le compte Stripe de test).
     */
    private function paymentsOpen(): bool
    {
        $site = $this->sites->findByCode(self::SITE_CODE);

        return null !== $site && ($site->isPaymentsOpen() || $site->isTestMode());
    }
}
