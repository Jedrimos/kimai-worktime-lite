<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Project;
use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Repository\ProjectRepository;
use App\Repository\Query\ProjectQuery;
use KimaiPlugin\WorkTimeLiteBundle\Service\AiImport;
use KimaiPlugin\WorkTimeLiteBundle\Service\BoardRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\SiteRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Verteilerplaner (aus den Elektronikertools übernommen): Kabel → Sicherungen → FI → Belegungsplan.
 */
#[Route(path: '/site')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BoardController extends AbstractController
{
    public function __construct(
        private readonly BoardRepository $boards,
        private readonly MonteurRepository $monteur,
        private readonly SiteRepository $site,
        private readonly ProjectRepository $projectRepository,
        private readonly Settings $settings,
        private readonly Trash $trash,
        private readonly HtmlToPdfConverter $pdf,
    )
    {
    }

    private function guard(): User
    {
        if (!$this->settings->bool('site_circuits', true)) {
            throw $this->createNotFoundException();
        }

        return $this->getUser();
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

    /**
     * @return array<string, mixed>
     */
    private function board(User $user, int $bid): array
    {
        $b = $this->boards->find($user->getId(), $bid) ?? throw $this->createNotFoundException();
        $b['project'] = $this->project($user, (int) $b['project_id']);

        return $b;
    }

    #[Route(path: '/{id}/verteiler', name: 'wtl_board_new', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function create(Request $request, int $id): Response
    {
        $user = $this->guard();
        $this->project($user, $id);
        if (!$this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('wtl_site_doku', ['id' => $id]);
        }
        $name = trim((string) $request->request->get('name')) ?: 'Verteiler';

        return $this->redirectToRoute('wtl_board', ['bid' => $this->boards->create($user->getId(), $id, $name)]);
    }

    /**
     * Bestehende Stromkreisliste eines Verteilers in den Planer holen (FI-Zuordnung bleibt erhalten).
     */
    #[Route(path: '/{id}/verteiler/import', name: 'wtl_board_import', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function import(Request $request, int $id): Response
    {
        $user = $this->guard();
        $this->project($user, $id);
        $name = trim((string) $request->request->get('board'));
        if (!$this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token')) || $name === '') {
            return $this->redirectToRoute('wtl_site_circuits', ['id' => $id]);
        }
        $rows = array_values(array_filter($this->monteur->circuits($user->getId(), $id), fn ($r) => (string) $r['board'] === $name));
        $structure = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::structure($rows)[$name] ?? [];
        $uid = fn () => substr(bin2hex(random_bytes(6)), 0, 8);
        $data = ['kabel' => [], 'sich' => [], 'fi' => [], 'opts' => ['rk' => true, 'knx' => false, 'nb' => true, 'keep' => true], 'floors' => ['KG', 'EG', 'OG', 'DG', 'Außen']];
        $cable = function (?string $c): array {
            $c = (string) $c;
            $typ = preg_match('/^([A-Z][A-Za-z0-9()\-]+)\s+\d/', $c, $m) ? $m[1] : 'NYM-J';
            if (preg_match('/(\d+)\s*[x×]\s*([\d,\.]+)/i', $c, $m)) {
                return [$typ, (int) $m[1], (string) (float) str_replace(',', '.', $m[2])];
            }

            return [$typ, 3, '1.5'];
        };
        $lss = function (?string $d): array {
            $d = (string) $d;
            $dev = preg_match('/([BCDK])\s*(\d+)/i', $d, $m) ? strtoupper($m[1]) . $m[2] : 'B16';

            return [$dev, (bool) preg_match('/3\s*P|3-pol|3pol|dreipol/i', $d)];
        };
        foreach ($structure as $blk) {
            $fiId = null;
            if ($blk['kind'] === 'fi') {
                $h = (string) ($blk['head']['device'] ?? 'FI 40A/0,03A');
                $bem = preg_match('/(\d+)\s*A?\s*\//', $h, $m) ? (int) $m[1] : 40;
                $ma = preg_match('/\/\s*0?[,\.](\d+)/', $h, $m) ? (int) round((float) ('0.' . $m[1]) * 1000) : 30;
                $typ = preg_match('/Typ\s*([ABF]|AC)/i', $h, $m) ? strtoupper($m[1]) : 'A';
                $fiId = $uid();
                $fi = ['id' => $fiId, 'bem' => \in_array($bem, [25, 40, 63, 80], true) ? $bem : 40, 'typ' => $typ, 'ma' => \in_array($ma, [10, 30, 100, 300], true) ? $ma : 30, 'pole' => 4];
                // so viele Plätze, wie in der Liste schon stecken (z. B. 12er-Schiene mit FI separat)
                $te = 0;
                foreach ($blk['children'] as $ch) {
                    $te += preg_match('/3\s*P|3-pol/i', (string) $ch['device']) ? 3 : 1;
                }
                if ($te > 8) {
                    foreach ([10, 12, 14, 16, 24] as $sl) {
                        if ($te <= $sl) {
                            $data['opts']['slots'] = max((int) ($data['opts']['slots'] ?? 0), $sl);
                            break;
                        }
                    }
                }
                $data['fi'][] = $fi;
            }
            $items = $blk['children'];
            if ($blk['kind'] === 'fils' || $blk['kind'] === 'other') {
                array_unshift($items, $blk['head'] + ['_fils' => true]);
            }
            foreach ($items as $r) {
                $reserve = strcasecmp(trim((string) $r['description']), 'Reserve') === 0;
                [$dev, $p3] = $lss($r['device']);
                $s = ['id' => $uid(), 'kabel' => [], 'dev' => $dev, 'p3' => $p3, 'phase' => 'Auto', 'fils' => !empty($r['_fils']), 'reserve' => $reserve, 'fi' => $fiId, 'ma' => 30];
                if (!$reserve) {
                    [$typ, $adern, $qs] = $cable($r['cable']);
                    $kid = $uid();
                    $data['kabel'][] = ['id' => $kid, 'text' => (string) ($r['description'] ?: $r['pos']), 'room' => '', 'floor' => '', 'typ' => $typ, 'adern' => $adern, 'qs' => $qs, 'length' => $r['length'] !== null ? (float) $r['length'] : null];
                    $s['kabel'][] = $kid;
                }
                $data['sich'][] = $s;
            }
        }
        if ($data['fi'] === []) {
            $data['fi'][] = ['id' => $uid(), 'bem' => 40, 'typ' => 'A', 'ma' => 30, 'pole' => 4];
        }
        $bid = null;
        foreach ($this->boards->forProject($user->getId(), $id) as $b) {
            if ((string) $b['name'] === $name) {
                $bid = (int) $b['id'];
            }
        }
        $bid ??= $this->boards->create($user->getId(), $id, $name);
        $this->boards->save($user->getId(), $bid, $name, $data);

        return $this->redirectToRoute('wtl_board', ['bid' => $bid]);
    }

    #[Route(path: '/verteiler/{bid}', name: 'wtl_board', requirements: ['bid' => '\d+'], methods: ['GET'])]
    public function edit(int $bid, AiImport $ai): Response
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        $rooms = [];
        foreach ($this->site->rooms($user->getId(), (int) $b['project_id']) as $r) {
            $rooms[] = $r;
        }

        return $this->render('@WorkTimeLite/board/edit.html.twig', [
            'b' => $b, 'project' => $b['project'], 'rooms' => $rooms, 'canAi' => $ai->enabled(), 'habits' => $this->monteur->circuitHabits($user->getId()),
            'hasCircuits' => \count(array_filter($this->monteur->circuits($user->getId(), (int) $b['project_id']), fn ($c) => (string) $c['board'] === (string) $b['name'])) > 0,
        ]);
    }

    #[Route(path: '/verteiler/{bid}/save', name: 'wtl_board_save', requirements: ['bid' => '\d+'], methods: ['POST'])]
    public function save(Request $request, int $bid): JsonResponse
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        $in = json_decode($request->getContent(), true);
        if (!\is_array($in) || !$this->isCsrfTokenValid('wtl_board', (string) ($in['_token'] ?? ''))) {
            return $this->json(['error' => 'Ungültig'], 400);
        }
        $data = \is_array($in['data'] ?? null) ? $in['data'] : [];
        $name = trim((string) ($in['name'] ?? $b['name'])) ?: 'Verteiler';
        $this->boards->save($user->getId(), $bid, $name, $data);

        return $this->json(['ok' => true, 'saved' => date('H:i')]);
    }

    #[Route(path: '/verteiler/{bid}/apply', name: 'wtl_board_apply', requirements: ['bid' => '\d+'], methods: ['POST'])]
    public function apply(Request $request, int $bid): Response
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        if ($this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token'))) {
            $pid = (int) $b['project_id'];
            $rows = $b['data']['plan']['rows'] ?? [];
            if (\is_array($rows) && \count($rows) > 0) {
                foreach ($this->monteur->circuits($user->getId(), $pid) as $c) {
                    if ((string) $c['board'] === (string) $b['name']) {
                        $this->monteur->deleteCircuit($user->getId(), (int) $c['id']);
                    }
                }
                foreach ($rows as $r) {
                    if (!\is_array($r)) {
                        continue;
                    }
                    $this->monteur->addCircuit($user->getId(), $pid, [
                        'board' => mb_substr((string) $b['name'], 0, 100),
                        'pos' => mb_substr((string) ($r['pos'] ?? ''), 0, 30),
                        'device' => mb_substr((string) ($r['device'] ?? ''), 0, 100),
                        'description' => mb_substr((string) ($r['text'] ?? ''), 0, 300),
                        'cable' => mb_substr((string) ($r['cable'] ?? ''), 0, 100) ?: null,
                        'length' => is_numeric($r['length'] ?? null) ? (float) $r['length'] : null,
                    ]);
                }
                $this->addFlash('success', \count($rows) . ' Stromkreise in die Stromkreisliste übernommen.');
            }
        }

        return $this->redirectToRoute('wtl_site_circuits', ['id' => $b['project_id']]);
    }

    #[Route(path: '/verteiler/{bid}/material', name: 'wtl_board_material', requirements: ['bid' => '\d+'], methods: ['POST'])]
    public function material(Request $request, int $bid): Response
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        $items = $b['data']['plan']['bom'] ?? [];
        if (!$this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token')) || !\is_array($items) || $items === []) {
            return $this->redirectToRoute('wtl_board', ['bid' => $bid]);
        }
        $pid = (int) $b['project_id'];
        $today = (new \DateTimeImmutable('today', new \DateTimeZone($user->getTimezone())))->format('Y-m-d');
        $sheet = $this->site->createSheet($user->getId(), $pid, 'material', $today, 'Stückliste ' . $b['name'], null);
        foreach ($items as $it) {
            if (!\is_array($it) || trim((string) ($it['label'] ?? '')) === '') {
                continue;
            }
            $this->site->add($user->getId(), ['sheet_id' => $sheet, 'project_id' => $pid, 'item_date' => $today, 'kind' => 'material', 'quantity' => (float) ($it['qty'] ?? 1), 'unit' => mb_substr((string) ($it['unit'] ?? 'Stk'), 0, 20), 'text' => mb_substr((string) $it['label'], 0, 500), 'room' => null, 'supplier' => null]);
        }

        return $this->redirectToRoute('wtl_site_sheet', ['sid' => $sheet]);
    }

    #[Route(path: '/verteiler/{bid}/pdf', name: 'wtl_board_pdf', requirements: ['bid' => '\d+'], methods: ['GET'])]
    public function pdf(int $bid): Response
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        $html = $this->renderView('@WorkTimeLite/board/pdf.html.twig', [
            'b' => $b, 'd' => $b['data'], 'plan' => $b['data']['plan'] ?? [], 'project' => $b['project'],
            'employer' => trim((string) $user->getPreferenceValue('wtl_employer', '', false)) ?: $this->settings->string('zoll_employer'),
        ]);
        $r = new Response($this->pdf->convertToPdf($html, ['format' => 'A4-L', 'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 10, 'margin_right' => 10]));
        $r->headers->set('Content-Type', 'application/pdf');
        $r->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'Verteiler ' . preg_replace('/[^\pL\pN _-]+/u', '_', (string) $b['name']) . '.pdf', 'Verteiler.pdf'));

        return $r;
    }

    #[Route(path: '/verteiler/{bid}/delete', name: 'wtl_board_delete', requirements: ['bid' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $bid): Response
    {
        $user = $this->guard();
        $b = $this->board($user, $bid);
        if ($this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token'))) {
            $this->trash->delete($user->getId(), 'Verteiler „' . $b['name'] . '“ gelöscht', [[BoardRepository::TABLE, ['id' => $bid]]]);
        }

        return $this->redirectToRoute('wtl_site_doku', ['id' => $b['project_id']]);
    }

    #[Route(path: '/verteiler/ai', name: 'wtl_board_ai', methods: ['POST'])]
    public function ai(Request $request, AiImport $ai): JsonResponse
    {
        $this->guard();
        if (!$ai->enabled() || !$this->isCsrfTokenValid('wtl_board', (string) $request->request->get('_token'))) {
            return $this->json(['error' => 'KI-Import ist nicht eingerichtet'], 400);
        }
        $data = (string) $request->request->get('image');
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m) || \strlen($m[1]) > 7_000_000) {
            return $this->json(['error' => 'Bild fehlt oder ist zu groß'], 400);
        }
        try {
            return $this->json(['cables' => $ai->cables($m[1])]);
        } catch (\Throwable $e) {
            return $this->json(['error' => mb_substr($e->getMessage(), 0, 300)], 502);
        }
    }
}
