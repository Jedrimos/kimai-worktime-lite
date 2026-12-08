<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Project;
use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Repository\ProjectRepository;
use App\Repository\Query\ProjectQuery;
use KimaiPlugin\WorkTimeLiteBundle\Service\BusinessRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Electro;
use KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Prüfprotokoll nach DIN VDE 0100-600 pro Baustelle.
 * Grenzwerte: Riso ≥ 1 MΩ, RCD t(IΔn) ≤ 300 ms (S: 500 ms), t(5·IΔn) ≤ 40 ms, UB ≤ 50 V,
 * Zs ≤ 2/3 · U0 / Ia (aus Schutzorgan).
 */
#[Route(path: '/site')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TestController extends AbstractController
{
    public const FIELDS = ['pos', 'description', 'device', 'cable', 'rpe', 'riso_l1', 'riso_l2', 'riso_l3', 'riso_n', 'zs', 'ik', 'rcd_type', 'rcd_idn', 't_n', 't_5', 'ub', 'note'];
    public const FLAGS = ['rcd', 'halb_ok', 'visual_ok', 'three'];
    public const KINDS = ['erst' => 'Erstprüfung', 'wiederholung' => 'Wiederholungsprüfung', 'aenderung' => 'Prüfung nach Änderung'];

    public function __construct(
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\BoardRepository $boards,
        private readonly MonteurRepository $monteur,
        private readonly BusinessRepository $kv,
        private readonly ProjectRepository $projectRepository,
        private readonly Settings $settings,
        private readonly HtmlToPdfConverter $pdfConverter,
        private readonly Trash $trash,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
    }

    private function deny(): void
    {
        if (!$this->settings->bool('site_tests', true)) {
            throw $this->createNotFoundException('Funktion ist ausgeschaltet');
        }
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
        throw $this->createNotFoundException('Projekt nicht gefunden');
    }

    private static function num(mixed $v): ?float
    {
        $v = trim(str_replace(',', '.', (string) $v));

        return $v === '' || !is_numeric($v) ? null : (float) $v;
    }

    /**
     * Bewertet einen Stromkreis. Rückgabe: Feld => ok|fail, plus 'result' => offen|ok|fail.
     *
     * @param array<string, mixed> $c
     * @return array<string, string>
     */
    public static function evaluate(array $c): array
    {
        $r = [];
        foreach (['riso_l1', 'riso_l2', 'riso_l3', 'riso_n'] as $f) {
            if (($v = self::num($c[$f] ?? null)) !== null) {
                $r[$f] = $v >= 1.0 ? 'ok' : 'fail';
            }
        }
        if (($zs = self::num($c['zs'] ?? null)) !== null && ($max = Electro::zsMax((string) ($c['device'] ?? ''))) !== null) {
            $r['zs'] = $zs <= $max ? 'ok' : 'fail';
        }
        if (!empty($c['rcd'])) {
            $maxN = ($c['rcd_type'] ?? '') === 'S' ? 500 : 300;
            if (($v = self::num($c['t_n'] ?? null)) !== null) {
                $r['t_n'] = $v <= $maxN ? 'ok' : 'fail';
            }
            if (($v = self::num($c['t_5'] ?? null)) !== null) {
                $r['t_5'] = $v <= 40 ? 'ok' : 'fail';
            }
            if (($v = self::num($c['ub'] ?? null)) !== null) {
                $r['ub'] = $v <= 50 ? 'ok' : 'fail';
            }
        }
        $vals = array_values($r);
        if (\array_key_exists('visual_ok', $c) && $c['visual_ok'] === false) {
            $vals[] = 'fail';
        }
        $r['result'] = $vals === [] ? 'offen' : (\in_array('fail', $vals, true) ? 'fail' : 'ok');

        return $r;
    }

    /**
     * @param array<int, array<string, mixed>> $data
     */
    private static function overall(array $data): string
    {
        $res = array_map(fn ($c) => self::evaluate($c)['result'], $data);
        if (\in_array('fail', $res, true)) {
            return 'fail';
        }

        return \in_array('ok', $res, true) && !\in_array('offen', $res, true) ? 'ok' : (\in_array('ok', $res, true) ? 'teil' : 'offen');
    }

    #[Route(path: '/{id}/doku', name: 'wtl_site_doku', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function doku(int $id): Response
    {
        $user = $this->getUser();
        $project = $this->project($user, $id);
        $circuits = $this->settings->bool('site_circuits', true) ? $this->monteur->circuits($user->getId(), $id) : [];
        $checks = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($circuits as $c) {
            $st = Electro::checkCircuit($c['device'], $c['cable'], $c['length'] !== null ? (float) $c['length'] : null, $this->settings->string('verlegeart', 'C'))['status'];
            if (isset($checks[$st])) {
                ++$checks[$st];
            }
        }

        return $this->render('@WorkTimeLite/test/doku.html.twig', [
            'project' => $project,
            'circuitCount' => \count($circuits),
            'checks' => $checks,
            'useCircuits' => $this->settings->bool('site_circuits', true),
            'useTests' => $this->settings->bool('site_tests', true),
            'tests' => $this->settings->bool('site_tests', true) ? $this->monteur->tests($user->getId(), $id) : [],
            'kinds' => self::KINDS,
            'useQr' => $this->settings->bool('site_qr', true),
            'qrToken' => $this->monteur->qrToken($user->getId(), $id),
            'useZip' => $this->settings->bool('site_zip', true),
            'useMaint' => $this->settings->bool('site_maint', true),
            'boards' => $this->boards->forProject($user->getId(), $id),
        ]);
    }

    private function qrSvg(string $url, int $size = 220): string
    {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(new \BaconQrCode\Renderer\RendererStyle\RendererStyle($size, 1), new \BaconQrCode\Renderer\Image\SvgImageBackEnd());

        return (new \BaconQrCode\Writer($renderer))->writeString($url);
    }

    #[Route(path: '/{id}/qr', name: 'wtl_site_qr', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function qr(Request $request, int $id): Response
    {
        if (!$this->settings->bool('site_qr', true)) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        $project = $this->project($user, $id);
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_qr', (string) $request->request->get('_token'))) {
            $this->monteur->setQrToken($user->getId(), $id, $request->request->get('action') === 'off' ? null : bin2hex(random_bytes(16)));

            return $this->redirectToRoute('wtl_site_qr', ['id' => $id]);
        }
        $token = $this->monteur->qrToken($user->getId(), $id);
        $url = $token !== null ? $this->generateUrl('wtl_qr_public', ['token' => $token], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL) : null;
        $data = ['project' => $project, 'token' => $token, 'url' => $url, 'svg' => $url !== null ? $this->qrSvg($url) : null];
        if ($url !== null && $request->query->get('pdf')) {
            $html = $this->renderView('@WorkTimeLite/qr/label_pdf.html.twig', $data + ['svg64' => base64_encode($this->qrSvg($url, 400))]);
            $r = new Response($this->pdfConverter->convertToPdf($html, ['format' => 'A4', 'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 10, 'margin_right' => 10]));
            $r->headers->set('Content-Type', 'application/pdf');
            $r->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'QR-Verteiler.pdf'));

            return $r;
        }

        return $this->render('@WorkTimeLite/qr/manage.html.twig', $data);
    }

    #[Route(path: '/{id}/test/new', name: 'wtl_test_new', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function new(Request $request, int $id): Response
    {
        $this->deny();
        $user = $this->getUser();
        $project = $this->project($user, $id);
        $data = [];
        $from = $request->query->getInt('from');
        if ($from > 0 && ($old = $this->monteur->test($user->getId(), $from)) !== null) {
            foreach ($old['data'] as $c) {
                $data[] = array_intersect_key($c, array_flip(['pos', 'description', 'device', 'cable', 'rcd', 'rcd_type', 'rcd_idn', 'three']));
            }
        } else {
            foreach ($this->monteur->circuits($user->getId(), $id) as $c) {
                $dev = Electro::parseDevice($c['device']);
                $cab = Electro::parseCable($c['cable']);
                $data[] = [
                    'pos' => (string) $c['pos'], 'description' => (string) $c['description'], 'device' => (string) $c['device'], 'cable' => (string) $c['cable'],
                    'rcd' => $dev['rcd'] ?? false,
                    'rcd_type' => preg_match('/Typ\s*([ABF]|AC|S)\b/i', (string) $c['device'], $m) ? strtoupper($m[1]) : 'A',
                    'rcd_idn' => preg_match('/\b0[,\.](\d+)\s*A/i', (string) $c['device'], $m) ? (string) (int) round((float) ('0.' . $m[1]) * 1000) : (preg_match('/(\d+)\s*mA/i', (string) $c['device'], $m) ? $m[1] : '30'),
                    'three' => ($dev['poles'] ?? 1) === 3 || ($cab['cores'] ?? 3) >= 5,
                ];
            }
        }
        if ($data === []) {
            $data[] = ['pos' => 'F1', 'rcd_type' => 'A', 'rcd_idn' => '30'];
        }

        return $this->render('@WorkTimeLite/test/edit.html.twig', [
            'project' => $project,
            'test' => null,
            'header' => $this->defaultHeader($user, $project),
            'data' => $data,
            'date' => (new \DateTimeImmutable('today', new \DateTimeZone($user->getTimezone())))->format('Y-m-d'),
            'kind' => $from > 0 ? 'wiederholung' : 'erst',
            'next' => '',
        ] + $this->viewHelpers());
    }

    /**
     * @return array<string, string>
     */
    private function defaultHeader(User $user, Project $project): array
    {
        $c = $project->getCustomer();
        $addr = trim(implode(', ', array_filter([$c?->getAddressLine1(), trim(($c?->getPostCode() ?? '') . ' ' . ($c?->getCity() ?? ''))])));

        return [
            'client' => (string) $c?->getName(),
            'site' => $project->getName() . ($addr !== '' ? ', ' . $addr : ''),
            'order' => (string) $project->getOrderNumber(),
            'type' => 'Wohngebäude',
            'net' => 'TN-C-S',
            'voltage' => '230/400 V',
            'tester' => $user->getDisplayName(),
            'device' => (string) $this->kv->get($user->getId(), 'test_device', ''),
            'serial' => (string) $this->kv->get($user->getId(), 'test_serial', ''),
            'calibrated' => (string) $this->kv->get($user->getId(), 'test_calibrated', ''),
            'remark' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function viewHelpers(): array
    {
        return ['kinds' => self::KINDS];
    }

    #[Route(path: '/{id}/test/save', name: 'wtl_test_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function create(Request $request, int $id): Response
    {
        $this->deny();

        return $this->persist($request, $this->getUser(), $id, null);
    }

    #[Route(path: '/test/{tid}', name: 'wtl_test', requirements: ['tid' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $tid): Response
    {
        $this->deny();
        $user = $this->getUser();
        $test = $this->monteur->test($user->getId(), $tid) ?? throw $this->createNotFoundException();
        $project = $this->project($user, (int) $test['project_id']);
        if ($request->isMethod('POST')) {
            return $this->persist($request, $user, (int) $test['project_id'], $tid);
        }
        $data = $test['data'];
        foreach ($data as &$c) {
            $c['_eval'] = self::evaluate($c);
            $c['_zsmax'] = Electro::zsMax((string) ($c['device'] ?? ''));
        }
        unset($c);

        return $this->render('@WorkTimeLite/test/edit.html.twig', [
            'project' => $project,
            'test' => $test,
            'header' => $test['header'] + $this->defaultHeader($user, $project),
            'data' => $data,
            'date' => $test['test_date'],
            'kind' => $test['kind'],
            'next' => (string) $test['next_date'],
        ] + $this->viewHelpers());
    }

    private function persist(Request $request, User $user, int $projectId, ?int $tid): Response
    {
        $this->project($user, $projectId);
        if (!$this->isCsrfTokenValid('wtl_test', (string) $request->request->get('_token'))) {
            $this->flashError('Sitzung abgelaufen, bitte nochmal speichern.');

            return $tid ? $this->redirectToRoute('wtl_test', ['tid' => $tid]) : $this->redirectToRoute('wtl_site_doku', ['id' => $projectId]);
        }
        $header = [];
        $h = $request->request->all('header');
        foreach (['client', 'site', 'order', 'type', 'net', 'voltage', 'tester', 'device', 'serial', 'calibrated', 'remark'] as $k) {
            $header[$k] = mb_substr(trim((string) ($h[$k] ?? '')), 0, 500);
        }
        // Prüfmittel für das nächste Mal merken
        $this->kv->set($user->getId(), 'test_device', $header['device'] ?: null);
        $this->kv->set($user->getId(), 'test_serial', $header['serial'] ?: null);
        $this->kv->set($user->getId(), 'test_calibrated', $header['calibrated'] ?: null);

        $data = [];
        foreach ($request->request->all('c') as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $c = [];
            foreach (self::FIELDS as $f) {
                $c[$f] = mb_substr(trim((string) ($row[$f] ?? '')), 0, 200);
            }
            foreach (self::FLAGS as $f) {
                $c[$f] = !empty($row[$f]);
            }
            $c['visual_ok'] = !isset($row['visual_set']) || !empty($row['visual_ok']);
            if (implode('', array_intersect_key($c, array_flip(['pos', 'description', 'device']))) === '' && implode('', array_intersect_key($c, array_flip(['rpe', 'riso_l1', 'zs', 't_n']))) === '') {
                continue;
            }
            $data[] = $c;
        }
        $date = (string) $request->request->get('date') ?: date('Y-m-d');
        $next = (string) $request->request->get('next') ?: null;
        $kind = (string) $request->request->get('kind');
        $kind = \array_key_exists($kind, self::KINDS) ? $kind : 'erst';
        $id = $this->monteur->saveTest($user->getId(), $tid, $projectId, $date, $kind, $next, $header, $data, self::overall($data));
        $this->addFlash('info', 'Prüfprotokoll gespeichert.');

        return $this->redirectToRoute('wtl_test', ['tid' => $id]);
    }

    #[Route(path: '/test/{tid}/delete', name: 'wtl_test_delete', requirements: ['tid' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $tid): Response
    {
        $user = $this->getUser();
        $test = $this->monteur->test($user->getId(), $tid) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('wtl_test', (string) $request->request->get('_token'))) {
            $this->trash->delete($user->getId(), 'Prüfprotokoll gelöscht', [['kimai2_wtl_tests', ['id' => $tid]]]);
        }

        return $this->redirectToRoute('wtl_site_doku', ['id' => $test['project_id']]);
    }

    #[Route(path: '/test/{tid}/pdf', name: 'wtl_test_pdf', requirements: ['tid' => '\d+'], methods: ['GET'])]
    public function pdf(int $tid): Response
    {
        $this->deny();
        $user = $this->getUser();
        $test = $this->monteur->test($user->getId(), $tid) ?? throw $this->createNotFoundException();
        $project = $this->project($user, (int) $test['project_id']);
        $data = $test['data'];
        foreach ($data as &$c) {
            $c['_eval'] = self::evaluate($c);
            $c['_zsmax'] = Electro::zsMax((string) ($c['device'] ?? ''));
        }
        unset($c);
        $sig = $this->projectDir . '/var/data/wtl_report/' . $user->getId() . '/signature.png';
        $logo = null;
        foreach (['png', 'jpg', 'webp'] as $e) {
            if (is_file($p = $this->projectDir . '/var/data/wtl_report/' . $user->getId() . '/logo.' . $e)) {
                $logo = $p;
            }
        }
        $html = $this->renderView('@WorkTimeLite/test/pdf.html.twig', [
            'test' => $test, 'header' => $test['header'], 'data' => $data, 'project' => $project, 'kinds' => self::KINDS,
            'signature' => is_file($sig) ? $sig : null, 'logo' => $logo,
            'employer' => trim((string) $user->getPreferenceValue('wtl_employer', '', false)) ?: $this->settings->string('zoll_employer'),
        ]);
        $pdf = $this->pdfConverter->convertToPdf($html, ['format' => 'A4-L', 'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 10, 'margin_right' => 10, 'shrink_tables_to_fit' => 1]);
        $r = new Response($pdf);
        $r->headers->set('Content-Type', 'application/pdf');
        $name = 'Pruefprotokoll ' . preg_replace('/[^\pL\pN \-_]/u', '', $project->getName()) . ' ' . $test['test_date'] . '.pdf';
        $r->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name, 'Pruefprotokoll.pdf'));

        return $r;
    }
}
