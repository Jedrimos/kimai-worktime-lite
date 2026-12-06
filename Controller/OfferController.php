<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Project;
use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Repository\ProjectRepository;
use App\Repository\Query\ProjectQuery;
use KimaiPlugin\WorkTimeLiteBundle\EventSubscriber\UserPreferenceSubscriber;
use KimaiPlugin\WorkTimeLiteBundle\Service\BusinessRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\OfferRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\SiteRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Angebot aus einem Aufmaß – nur im Gewerbe-Modus (eigene Firma), nie für den Arbeitgeber.
 */
#[Route(path: '/offer')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OfferController extends AbstractController
{
    public function __construct(
        private readonly OfferRepository $offers,
        private readonly SiteRepository $site,
        private readonly BusinessRepository $kv,
        private readonly ProjectRepository $projectRepository,
        private readonly Settings $settings,
        private readonly HtmlToPdfConverter $pdf,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    )
    {
    }

    private function guard(): User
    {
        $user = $this->getUser();
        if (!$this->settings->bool('site_offer', true) || !(bool) $user->getPreferenceValue(UserPreferenceSubscriber::BUSINESS, false, false)) {
            throw $this->createNotFoundException('Angebote gibt es nur im Gewerbe-Modus');
        }

        return $user;
    }

    private function project(User $user, int $id): Project
    {
        $q = new ProjectQuery();
        $q->setCurrentUser($user);
        $q->setPageSize(1000);
        foreach ($this->projectRepository->getProjectsForQuery($q) as $p) {
            if ($p->getId() === $id) {
                return $p;
            }
        }
        throw $this->createNotFoundException();
    }

    private static function num(mixed $v): float
    {
        $s = str_replace([' ', '€'], '', (string) $v);
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        }

        return is_numeric($s) ? (float) $s : 0.0;
    }

    #[Route(path: '/sheet/{sid}', name: 'wtl_offer_new', requirements: ['sid' => '\d+'], methods: ['GET', 'POST'])]
    public function new(Request $request, int $sid): Response
    {
        $user = $this->guard();
        $uid = $user->getId();
        $sheet = $this->site->findSheet($uid, $sid) ?? throw $this->createNotFoundException();
        $project = $this->project($user, (int) $sheet['project_id']);

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_offer', (string) $request->request->get('_token'))) {
            $r = $request->request;
            $rows = [];
            $sum = 0.0;
            $q = (array) $r->all('qty');
            $u = (array) $r->all('unit');
            $t = (array) $r->all('text');
            $p = (array) $r->all('price');
            $remember = $r->getBoolean('remember');
            foreach ($t as $i => $text) {
                $text = trim((string) $text);
                if ($text === '') {
                    continue;
                }
                $qty = self::num($q[$i] ?? 0);
                $price = self::num($p[$i] ?? 0);
                $unit = trim((string) ($u[$i] ?? '')) ?: null;
                $line = round($qty * $price, 2);
                $rows[] = ['qty' => $qty, 'unit' => $unit, 'text' => $text, 'price' => $price, 'total' => $line];
                $sum += $line;
                if ($remember && $price > 0) {
                    $this->offers->setPrice($uid, $text, $unit, $price);
                }
            }
            $small = $r->getBoolean('kleinunternehmer');
            $vat = $small ? 0.0 : round($sum * 0.19, 2);
            $this->kv->set($uid, 'offer_small', $small ? '1' : '0');
            $this->kv->set($uid, 'offer_valid', (string) max(1, $r->getInt('valid', 30)));
            $intro = trim((string) $r->get('intro'));
            $this->kv->set($uid, 'offer_intro', mb_substr($intro, 0, 500));
            $year = date('Y');
            $last = (string) $this->kv->get($uid, 'offer_no', '');
            $n = str_starts_with($last, $year . ':') ? (int) substr($last, 5) + 1 : 1;
            $this->kv->set($uid, 'offer_no', $year . ':' . $n);
            $number = sprintf('A-%s-%03d', $year, $n);
            $data = ['rows' => $rows, 'net' => $sum, 'vat' => $vat, 'small' => $small, 'valid' => max(1, $r->getInt('valid', 30)), 'intro' => $intro, 'title' => trim((string) $r->get('title'))];
            $id = $this->offers->saveOffer($uid, $project->getId(), $sid, $number, date('Y-m-d'), $sum + $vat, $data);

            return $this->redirectToRoute('wtl_offer_pdf', ['id' => $id]);
        }

        $prices = $this->offers->prices($uid);
        $rows = [];
        foreach ($this->site->itemsForSheet($uid, $sid) as $it) {
            $k = OfferRepository::key((string) $it['text']);
            $rows[] = ['qty' => $it['quantity'] !== null ? (float) $it['quantity'] : 1, 'unit' => $it['unit'], 'text' => $it['text'] . ($it['room'] ? ' (' . $it['room'] . ')' : ''), 'price' => $prices[$k]['price'] ?? null, 'known' => isset($prices[$k])];
        }

        return $this->render('@WorkTimeLite/offer/new.html.twig', [
            'sheet' => $sheet, 'project' => $project, 'rows' => $rows, 'prices' => $prices,
            'small' => $this->kv->get($uid, 'offer_small', '1') === '1',
            'valid' => (int) $this->kv->get($uid, 'offer_valid', '30'),
            'intro' => (string) $this->kv->get($uid, 'offer_intro', 'vielen Dank für Ihre Anfrage. Gerne bieten wir Ihnen folgende Leistungen an:'),
            'old' => $this->offers->offers($uid, $project->getId()),
        ]);
    }

    #[Route(path: '/{id}/pdf', name: 'wtl_offer_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pdf(int $id): Response
    {
        $user = $this->guard();
        $offer = $this->offers->offer($user->getId(), $id) ?? throw $this->createNotFoundException();
        $project = $this->project($user, (int) $offer['project_id']);
        $logo = null;
        foreach (['png', 'jpg', 'webp'] as $ext) {
            if (is_file($f = $this->projectDir . '/var/data/wtl_report/' . $user->getId() . '/logo.' . $ext)) {
                $logo = $f;
                break;
            }
        }
        $html = $this->renderView('@WorkTimeLite/offer/pdf.html.twig', [
            'offer' => $offer, 'd' => $offer['data'], 'project' => $project, 'customer' => $project->getCustomer(), 'logo' => $logo,
            'sender' => trim((string) $user->getPreferenceValue('wtl_employer', '', false)) ?: $this->settings->string('zoll_employer'),
            'footer' => $this->settings->string('offer_footer'),
        ]);
        $r = new Response($this->pdf->convertToPdf($html, ['format' => 'A4', 'margin_top' => 15, 'margin_bottom' => 20, 'margin_left' => 20, 'margin_right' => 15]));
        $r->headers->set('Content-Type', 'application/pdf');
        $r->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'Angebot ' . $offer['number'] . '.pdf', 'Angebot.pdf'));

        return $r;
    }

    #[Route(path: '/prices', name: 'wtl_offer_prices', methods: ['GET', 'POST'])]
    public function prices(Request $request): Response
    {
        $user = $this->guard();
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_offer', (string) $request->request->get('_token'))) {
            $r = $request->request;
            if ($r->get('delete')) {
                $this->offers->deletePrice($user->getId(), (string) $r->get('delete'));
            } elseif (trim((string) $r->get('name')) !== '') {
                $this->offers->setPrice($user->getId(), (string) $r->get('name'), trim((string) $r->get('unit')) ?: null, self::num($r->get('price')));
            }

            return $this->redirectToRoute('wtl_offer_prices');
        }

        return $this->render('@WorkTimeLite/offer/prices.html.twig', ['prices' => $this->offers->prices($user->getId())]);
    }
}
