<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use KimaiPlugin\WorkTimeLiteBundle\Service\KnowledgeRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/knowledge')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class KnowledgeController extends AbstractController
{
    public function __construct(
        private readonly KnowledgeRepository $repo,
        private readonly Settings $settings,
        private readonly Trash $trash,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    )
    {
    }

    private function deny(): void
    {
        if (!$this->settings->bool('site_knowledge', true)) {
            throw $this->createNotFoundException();
        }
    }

    private function dir(int $userId): string
    {
        $d = $this->projectDir . '/var/data/wtl_knowledge/' . $userId;
        if (!is_dir($d)) {
            mkdir($d, 0775, true);
        }

        return $d;
    }

    #[Route(path: '', name: 'wtl_knowledge', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->deny();
        $cat = (string) $request->query->get('cat', '');
        $q = trim((string) $request->query->get('q', ''));

        return $this->render('@WorkTimeLite/knowledge/index.html.twig', [
            'rows' => $this->repo->list($this->getUser()->getId(), $cat ?: null, $q),
            'cat' => $cat, 'q' => $q, 'categories' => KnowledgeRepository::CATEGORIES, 'useCalc' => $this->settings->bool('site_calc', true),
        ]);
    }

    #[Route(path: '/{id}', name: 'wtl_knowledge_view', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function view(int $id): Response
    {
        $this->deny();
        $e = $this->repo->find($this->getUser()->getId(), $id) ?? throw $this->createNotFoundException();

        return $this->render('@WorkTimeLite/knowledge/view.html.twig', ['e' => $e, 'own' => (int) $e['user_id'] === $this->getUser()->getId()]);
    }

    #[Route(path: '/{id}/image', name: 'wtl_knowledge_image', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function image(int $id): Response
    {
        $e = $this->repo->find($this->getUser()->getId(), $id) ?? throw $this->createNotFoundException();
        $path = $this->projectDir . '/var/data/wtl_knowledge/' . (int) $e['user_id'] . '/' . basename((string) $e['image']);
        if (!$e['image'] || !is_file($path)) {
            throw $this->createNotFoundException();
        }

        return new BinaryFileResponse($path);
    }

    #[Route(path: '/edit/{id}', name: 'wtl_knowledge_edit', requirements: ['id' => '\d+'], defaults: ['id' => 0], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $this->deny();
        $uid = $this->getUser()->getId();
        $e = $id > 0 ? $this->repo->find($uid, $id) : null;
        if ($id > 0 && ($e === null || (int) $e['user_id'] !== $uid)) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_knowledge', (string) $request->request->get('_token'))) {
            $r = $request->request;
            if ($r->get('action') === 'delete' && $e !== null) {
                $this->trash->delete($uid, '„' . $e['title'] . '“ gelöscht', [[KnowledgeRepository::TABLE, ['id' => $id]]]);

                return $this->redirectToRoute('wtl_knowledge');
            }
            $data = [
                'title' => mb_substr(trim((string) $r->get('title')) ?: 'Ohne Titel', 0, 200),
                'category' => \in_array($r->get('category'), KnowledgeRepository::CATEGORIES, true) ? (string) $r->get('category') : null,
                'tags' => mb_substr(trim((string) $r->get('tags')), 0, 255) ?: null,
                'body' => (string) $r->get('body'),
                'pinned' => $r->getBoolean('pinned') ? 1 : 0,
                'shared' => $r->getBoolean('shared') ? 1 : 0,
            ];
            $file = $request->files->get('image');
            if ($file !== null && $file->isValid() && str_starts_with((string) $file->getMimeType(), 'image/')) {
                $name = bin2hex(random_bytes(12)) . '.' . ($file->guessExtension() ?: 'jpg');
                $file->move($this->dir($uid), $name);
                $data['image'] = $name;
            } elseif ($r->getBoolean('remove_image')) {
                $data['image'] = null;
            }
            $id = $this->repo->save($uid, $e !== null ? $id : null, $data);

            return $this->redirectToRoute('wtl_knowledge_view', ['id' => $id]);
        }

        return $this->render('@WorkTimeLite/knowledge/edit.html.twig', ['e' => $e, 'categories' => KnowledgeRepository::CATEGORIES]);
    }
}
