<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Open;

use App\Pdf\HtmlToPdfConverter;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use KimaiPlugin\WorkTimeLiteBundle\Controller\TestController;
use KimaiPlugin\WorkTimeLiteBundle\Service\Electro;
use KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Öffentliche Seite hinter dem QR-Code im Verteiler: nur Stromkreisliste + letztes Prüfprotokoll,
 * keine Zeiten, keine Preise, keine Personendaten außer dem Firmenkopf. Zugriff nur über den geheimen Link.
 */
final class QrPublicController extends AbstractController
{
    public function __construct(
        private readonly MonteurRepository $monteur,
        private readonly ProjectRepository $projectRepository,
        private readonly UserRepository $userRepository,
        private readonly Settings $settings,
        private readonly HtmlToPdfConverter $pdfConverter,
    )
    {
    }

    /**
     * @return array<string, mixed>
     */
    private function load(string $token): array
    {
        if (!$this->settings->bool('site_qr', true) || !preg_match('/^[a-f0-9]{24,40}$/', $token) || ($ref = $this->monteur->byQrToken($token)) === null) {
            throw $this->createNotFoundException();
        }
        $project = $this->projectRepository->find($ref['project_id']);
        $user = $this->userRepository->find($ref['user_id']);
        if ($project === null || $user === null) {
            throw $this->createNotFoundException();
        }
        $boards = [];
        foreach ($this->monteur->circuits($ref['user_id'], $ref['project_id']) as $c) {
            $boards[(string) ($c['board'] ?? '')][] = $c;
        }
        $test = $this->monteur->latestTest($ref['user_id'], $ref['project_id']);

        return [
            'project' => $project,
            'boards' => $boards,
            'test' => $test,
            'employer' => trim((string) $user->getPreferenceValue('wtl_employer', '', false)) ?: $this->settings->string('zoll_employer'),
            'token' => $token,
            'user' => $user,
        ];
    }

    #[Route(path: '/wtl-qr/{token}', name: 'wtl_qr_public', methods: ['GET'])]
    public function show(string $token): Response
    {
        $r = $this->render('@WorkTimeLite/qr/public.html.twig', $this->load($token));
        $r->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $r;
    }

    #[Route(path: '/wtl-qr/{token}/protokoll', name: 'wtl_qr_public_test', methods: ['GET'])]
    public function test(string $token): Response
    {
        $d = $this->load($token);
        $test = $d['test'] ?? throw $this->createNotFoundException();
        $data = $test['data'];
        foreach ($data as &$c) {
            $c['_eval'] = TestController::evaluate($c);
            $c['_zsmax'] = Electro::zsMax((string) ($c['device'] ?? ''));
        }
        unset($c);
        $html = $this->renderView('@WorkTimeLite/test/pdf.html.twig', [
            'test' => $test, 'header' => $test['header'], 'data' => $data, 'project' => $d['project'], 'kinds' => TestController::KINDS,
            'signature' => null, 'logo' => null, 'employer' => $d['employer'],
        ]);
        $r = new Response($this->pdfConverter->convertToPdf($html, ['format' => 'A4-L', 'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 10, 'margin_right' => 10, 'shrink_tables_to_fit' => 1]));
        $r->headers->set('Content-Type', 'application/pdf');
        $r->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'Pruefprotokoll.pdf'));
        $r->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $r;
    }
}
