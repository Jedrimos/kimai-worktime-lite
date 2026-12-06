<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Customer;
use App\Entity\User;
use App\Repository\ProjectRepository;
use App\Repository\Query\ProjectQuery;
use KimaiPlugin\WorkTimeLiteBundle\Service\MaintRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/maint')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MaintController extends AbstractController
{
    public function __construct(
        private readonly MaintRepository $repo,
        private readonly ProjectRepository $projectRepository,
        private readonly Settings $settings,
        private readonly Trash $trash,
    )
    {
    }

    /**
     * @return array{0: array<int, Customer>, 1: array<int, \App\Entity\Project>}
     */
    private function visible(User $user): array
    {
        $q = new ProjectQuery();
        $q->setCurrentUser($user);
        $q->setPageSize(1000);
        $q->setOrderBy('name');
        $customers = [];
        $projects = [];
        $absence = array_map(fn ($ids) => $ids['project'], $this->settings->getConfiguredAbsenceTypes());
        foreach ($this->projectRepository->getProjectsForQuery($q) as $p) {
            if (\in_array($p->getId(), $absence, true)) {
                continue;
            }
            $projects[$p->getId()] = $p;
            $customers[$p->getCustomer()->getId()] = $p->getCustomer();
        }
        uasort($customers, fn ($a, $b) => strcasecmp((string) $a->getName(), (string) $b->getName()));

        return [$customers, $projects];
    }

    #[Route(path: '', name: 'wtl_maint', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->settings->bool('site_maint', true)) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        [$customers, $projects] = $this->visible($user);
        $cid = $request->query->getInt('customer') ?: null;
        if ($cid !== null && !isset($customers[$cid])) {
            $cid = null;
        }
        $rows = array_values(array_filter($this->repo->all($user->getId(), $cid), fn ($r) => isset($customers[(int) $r['customer_id']])));
        $edit = $request->query->getInt('edit') ? $this->repo->find($user->getId(), $request->query->getInt('edit')) : null;

        return $this->render('@WorkTimeLite/maint/index.html.twig', [
            'rows' => $rows, 'customers' => $customers, 'projects' => $projects, 'customer' => $cid !== null ? $customers[$cid] : null,
            'presets' => MaintRepository::PRESETS, 'edit' => $edit, 'today' => date('Y-m-d'),
        ]);
    }

    #[Route(path: '/save', name: 'wtl_maint_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $user = $this->getUser();
        [$customers, $projects] = $this->visible($user);
        $r = $request->request;
        $cid = $r->getInt('customer');
        if ($this->isCsrfTokenValid('wtl_maint', (string) $r->get('_token')) && isset($customers[$cid]) && trim((string) $r->get('title')) !== '') {
            $pid = $r->getInt('project') ?: null;
            if ($pid !== null && (!isset($projects[$pid]) || $projects[$pid]->getCustomer()->getId() !== $cid)) {
                $pid = null;
            }
            $date = fn (string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->get($k)) ? (string) $r->get($k) : null;
            $this->repo->save($user->getId(), $r->getInt('id') ?: null, $cid, $pid, trim((string) $r->get('title')), max(1, $r->getInt('interval') ?: 12), $date('last'), $date('next'), trim((string) $r->get('note')) ?: null);
        }

        return $this->redirectToRoute('wtl_maint', $request->query->getInt('all') ? [] : ['customer' => $cid]);
    }

    #[Route(path: '/{mid}/done', name: 'wtl_maint_done', requirements: ['mid' => '\d+'], methods: ['POST'])]
    public function done(Request $request, int $mid): Response
    {
        if ($this->isCsrfTokenValid('wtl_maint', (string) $request->request->get('_token'))) {
            $this->repo->done($this->getUser()->getId(), $mid, date('Y-m-d'));
        }

        return $this->redirect((string) ($request->request->get('back') ?: $this->generateUrl('wtl_maint')));
    }

    #[Route(path: '/{mid}/delete', name: 'wtl_maint_delete', requirements: ['mid' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $mid): Response
    {
        $user = $this->getUser();
        if ($this->isCsrfTokenValid('wtl_maint', (string) $request->request->get('_token')) && ($m = $this->repo->find($user->getId(), $mid)) !== null) {
            $this->trash->delete($user->getId(), $m['title'] . ' gelöscht', [[MaintRepository::TABLE, ['id' => $mid]]]);
        }

        return $this->redirect((string) ($request->request->get('back') ?: $this->generateUrl('wtl_maint')));
    }
}
