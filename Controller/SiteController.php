<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Project;
use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Repository\ProjectRepository;
use App\Repository\TimesheetRepository;
use App\Repository\Query\ProjectQuery;
use KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use KimaiPlugin\WorkTimeLiteBundle\Service\SiteRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Baustellen-Zettel: Aufmaß, Material (Bestellliste) und Notizen pro Projekt.
 */
#[Route(path: '/site')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SiteController extends AbstractController
{
    public const UNITS = ['Stk', 'm', 'm²', 'm³', 'Rolle', 'Pkg', 'Satz', 'h', 'kg', 'l'];
    public const KIND_LABELS = ['aufmass' => 'Aufmaß', 'material' => 'Material', 'notiz' => 'Notiz'];
    public const SHEET_TITLES = ['aufmass' => 'Aufmaß', 'material' => 'Materialbestellung', 'notiz' => 'Notizen'];

    public function __construct(
        private readonly SiteRepository $repository,
        private readonly ProjectRepository $projectRepository,
        private readonly HtmlToPdfConverter $pdfConverter,
        private readonly Settings $settings,
        private readonly TimesheetRepository $timesheetRepository,
        private readonly MonteurRepository $monteur,
        private readonly Trash $trash,
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\BoardRepository $boardRepository,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
    }

    /**
     * @return array<int, Project>
     */
    private function visibleProjects(User $user): array
    {
        $query = new ProjectQuery();
        $query->setCurrentUser($user);
        $query->setPageSize(1000);
        $query->setOrderBy('name');
        $absence = array_map(fn ($ids) => $ids['project'], $this->settings->getConfiguredAbsenceTypes());
        $result = [];
        foreach ($this->projectRepository->getProjectsForQuery($query) as $project) {
            if (\in_array($project->getId(), $absence, true)) {
                continue;
            }
            $result[$project->getId()] = $project;
        }

        return $result;
    }

    private function loadProject(User $user, int $id): Project
    {
        $projects = $this->visibleProjects($user);
        if (!isset($projects[$id])) {
            throw $this->createNotFoundException('Projekt nicht gefunden');
        }

        return $projects[$id];
    }

    #[Route(path: '', name: 'wtl_site', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->getUser();
        $projects = $this->visibleProjects($user);
        $recent = [];
        foreach ($this->repository->projectsWithItems($user->getId()) as $row) {
            if (isset($projects[$row['project_id']])) {
                $recent[] = $row + ['project' => $projects[$row['project_id']]];
            }
        }

        $status = $this->settings->bool('site_status', true) ? $this->monteur->allStatus($user->getId()) : [];
        $customers = [];
        foreach ($projects as $project) {
            $c = $project->getCustomer();
            $key = $c?->getId() ?? 0;
            $customers[$key] ??= ['name' => $c?->getName() ?? '–', 'projects' => []];
            $customers[$key]['projects'][] = ['id' => $project->getId(), 'name' => $project->getName(), 'status' => $status[$project->getId()] ?? null];
        }
        uasort($customers, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        // Baustellen, auf denen ich zuletzt war (aus meinen Zeiten)
        $since = (new \DateTimeImmutable('-90 days'))->format('Y-m-d');
        $rows = $this->timesheetRepository->createQueryBuilder('t')
            ->select('IDENTITY(t.project) pid, MAX(t.date) last, SUM(t.duration) total')
            ->where('t.user = :user')->andWhere('t.date >= :since')
            ->setParameter('user', $user->getId())->setParameter('since', $since)
            ->groupBy('t.project')->orderBy('last', 'DESC')->setMaxResults(15)
            ->getQuery()->getArrayResult();
        $visited = [];
        foreach ($rows as $r) {
            if (isset($projects[(int) $r['pid']])) {
                $visited[] = ['project' => $projects[(int) $r['pid']], 'last' => $r['last'], 'total' => (int) $r['total']];
            }
        }

        return $this->render('@WorkTimeLite/site/index.html.twig', [
            'useMaint' => $this->settings->bool('site_maint', true),
            'statusLabels' => MonteurRepository::STATUS,
            'useStatus' => $this->settings->bool('site_status', true),
            'templates' => $this->settings->bool('site_templates', true) ? $this->monteur->templates($user->getId()) : [],
            'visited' => $visited,
            'customers' => $customers,
            'recent' => $recent,
            'openCount' => \count($this->repository->openMaterial($user->getId())),
        ]);
    }

    #[Route(path: '/orders', name: 'wtl_site_orders', methods: ['GET'])]
    public function orders(Request $request): Response
    {
        $user = $this->getUser();
        $all = $request->query->getBoolean('all');

        return $this->render('@WorkTimeLite/site/orders.html.twig', $this->ordersData($user, $all) + [
            'all' => $all,
            'stockLow' => $this->settings->bool('site_stock', true) ? $this->monteur->stock($user->getId(), true) : [],
        ]);
    }

    #[Route(path: '/orders/pdf', name: 'wtl_site_orders_pdf', methods: ['GET'])]
    public function ordersPdf(Request $request): Response
    {
        $user = $this->getUser();
        $html = $this->renderView('@WorkTimeLite/site/pdf.html.twig', $this->ordersData($user, $request->query->getBoolean('all')) + [
            'stockLow' => $this->settings->bool('site_stock', true) ? $this->monteur->stock($user->getId(), true) : [],
            'mode' => 'orders',
            'user' => $user,
            'now' => new \DateTimeImmutable('now', new \DateTimeZone($user->getTimezone())),
        ]);

        return $this->pdfResponse($html, 'Bestellliste ' . date('Y-m-d'));
    }

    /**
     * @return array<string, mixed>
     */
    private function ordersData(User $user, bool $all): array
    {
        $projects = $this->visibleProjects($user);
        $groups = [];
        foreach ($this->repository->openMaterial($user->getId(), $all) as $item) {
            $supplier = trim((string) $item['supplier']) !== '' ? (string) $item['supplier'] : 'Ohne Großhändler';
            $item['project'] = $projects[(int) $item['project_id']] ?? null;
            $groups[$supplier][] = $item;
        }

        return ['groups' => $groups];
    }

    #[Route(path: '/{id}', name: 'wtl_site_project', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function project(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $kind = $request->query->has('kind') ? $this->kind($request->query->get('kind')) : 'overview';
        $counts = ['aufmass' => 0, 'material' => 0, 'notiz' => 0];
        $openMaterial = 0;
        $allSheets = $this->repository->sheetsForProject($user->getId(), $id);
        foreach ($allSheets as $sheet) {
            ++$counts[$sheet['kind']];
            $openMaterial += (int) $sheet['open_items'];
        }

        return $this->render('@WorkTimeLite/site/project.html.twig', [
            'overview' => $kind === 'overview' ? $this->overview($user, $project) + ['openMaterial' => $openMaterial, 'sheets' => $allSheets] : null,
            'project' => $project,
            'kind' => $kind,
            'kinds' => self::KIND_LABELS,
            'titles' => self::SHEET_TITLES,
            'counts' => $counts,
            'sheets' => $this->repository->sheetsForProject($user->getId(), $id, $kind),
        ]);
    }

    #[Route(path: '/{id}/new', name: 'wtl_site_sheet_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function newSheet(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $kind = $this->kind($request->query->get('kind'));
        $tz = new \DateTimeZone($user->getTimezone());

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $date = $this->postDate($request, $tz);
            $title = mb_substr(trim((string) $request->request->get('title')), 0, 150);
            $supplier = $kind === 'material' ? mb_substr(trim((string) $request->request->get('supplier')), 0, 100) : '';
            $sheetId = $this->repository->createSheet($user->getId(), $id, $kind, $date->format('Y-m-d'), $title !== '' ? $title : null, $supplier !== '' ? $supplier : null);
            $this->addRows($request, $user, $sheetId, $id, $kind, $date->format('Y-m-d'), $supplier);

            return $this->redirectToRoute('wtl_site_sheet', ['sid' => $sheetId]);
        }

        return $this->render('@WorkTimeLite/site/sheet.html.twig', [
            'project' => $project,
            'kind' => $kind,
            'sheet' => null,
            'items' => [],
            'titles' => self::SHEET_TITLES,
            'today' => (new \DateTimeImmutable('today', $tz))->format('Y-m-d'),
        ] + $this->formHelpers($request, $user, $kind));
    }

    #[Route(path: '/sheet/{sid}', name: 'wtl_site_sheet', requirements: ['sid' => '\d+'], methods: ['GET', 'POST'])]
    public function sheet(Request $request, int $sid): Response
    {
        $user = $this->getUser();
        $sheet = $this->repository->findSheet($user->getId(), $sid) ?? throw $this->createNotFoundException();
        $project = $this->loadProject($user, (int) $sheet['project_id']);
        $kind = (string) $sheet['kind'];

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            if ($request->request->has('edit_head')) {
                $date = $this->postDate($request, new \DateTimeZone($user->getTimezone()));
                $title = mb_substr(trim((string) $request->request->get('title')), 0, 150);
                $supplier = $kind === 'material' ? mb_substr(trim((string) $request->request->get('supplier')), 0, 100) : '';
                $this->repository->updateSheet($user->getId(), $sid, $date->format('Y-m-d'), $title !== '' ? $title : null, $supplier !== '' ? $supplier : null);
            } else {
                $this->addRows($request, $user, $sid, (int) $sheet['project_id'], $kind, (string) $sheet['sheet_date'], (string) $sheet['supplier']);
            }

            return $this->redirectToRoute('wtl_site_sheet', ['sid' => $sid]);
        }

        return $this->render('@WorkTimeLite/site/sheet.html.twig', [
            'project' => $project,
            'kind' => $kind,
            'sheet' => $sheet,
            'items' => $this->repository->itemsForSheet($user->getId(), $sid),
            'titles' => self::SHEET_TITLES,
            'today' => (string) $sheet['sheet_date'],
        ] + $this->formHelpers($request, $user, $kind));
    }

    #[Route(path: '/sheet/{sid}/template', name: 'wtl_site_sheet_template', requirements: ['sid' => '\d+'], methods: ['POST'])]
    public function sheetToTemplate(Request $request, int $sid): Response
    {
        $user = $this->getUser();
        $sheet = $this->repository->findSheet($user->getId(), $sid) ?? throw $this->createNotFoundException();
        $name = mb_substr(trim((string) $request->request->get('name')), 0, 150);
        if ($name !== '' && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $lines = [];
            foreach ($this->repository->itemsForSheet($user->getId(), $sid) as $item) {
                $lines[] = ['quantity' => $item['quantity'] !== null ? (float) $item['quantity'] : null, 'unit' => $item['unit'], 'text' => $item['text']];
            }
            $this->monteur->addTemplate($user->getId(), (string) $sheet['kind'], $name, $lines);
            $this->addFlash('info', 'Vorlage „' . $name . '“ gespeichert.');
        }

        return $this->redirectToRoute('wtl_site_sheet', ['sid' => $sid]);
    }

    #[Route(path: '/template/{tid}/delete', name: 'wtl_site_template_delete', requirements: ['tid' => '\d+'], methods: ['POST'])]
    public function templateDelete(Request $request, int $tid): Response
    {
        $user = $this->getUser();
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $this->monteur->deleteTemplate($user->getId(), $tid);
        }

        return $this->redirect($this->safeBack($request, $this->generateUrl('wtl_site')));
    }

    #[Route(path: '/sheet/{sid}/delete', name: 'wtl_site_sheet_delete', requirements: ['sid' => '\d+'], methods: ['POST'])]
    public function deleteSheet(Request $request, int $sid): Response
    {
        $user = $this->getUser();
        $sheet = $this->repository->findSheet($user->getId(), $sid) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $this->trash->delete($user->getId(), self::SHEET_TITLES[$sheet['kind']] . ($sheet['title'] ? ' „' . $sheet['title'] . '“' : '') . ' gelöscht', [['kimai2_wtl_site_items', ['sheet_id' => $sid]], ['kimai2_wtl_site_sheets', ['id' => $sid]]]);
        }

        return $this->redirectToRoute('wtl_site_project', ['id' => $sheet['project_id'], 'kind' => $sheet['kind']]);
    }

    #[Route(path: '/sheet/{sid}/pdf', name: 'wtl_site_sheet_pdf', requirements: ['sid' => '\d+'], methods: ['GET'])]
    public function sheetPdf(int $sid): Response
    {
        $user = $this->getUser();
        $sheet = $this->repository->findSheet($user->getId(), $sid) ?? throw $this->createNotFoundException();
        $project = $this->loadProject($user, (int) $sheet['project_id']);
        $sheet['items_list'] = $this->repository->itemsForSheet($user->getId(), $sid);
        $title = self::SHEET_TITLES[$sheet['kind']];

        return $this->pdfResponse($this->renderView('@WorkTimeLite/site/pdf.html.twig', [
            'mode' => 'project',
            'title' => $title,
            'project' => $project,
            'sheets' => [$sheet],
            'titles' => self::SHEET_TITLES,
            'user' => $user,
            'now' => new \DateTimeImmutable('now', new \DateTimeZone($user->getTimezone())),
        ]), $title . ' ' . $project->getName() . ' ' . $sheet['sheet_date']);
    }

    #[Route(path: '/{id}/pdf', name: 'wtl_site_project_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function projectPdf(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $only = (string) $request->query->get('kind', '');
        $only = \array_key_exists($only, self::KIND_LABELS) ? $only : null;
        $title = $only !== null ? self::SHEET_TITLES[$only] : 'Baustellenbericht';
        $photos = [];
        if ($only === null && $this->settings->bool('site_photos', true)) {
            foreach (array_reverse($this->repository->photos($user->getId(), $id)) as $photo) {
                $path = $this->photoDir($user->getId()) . '/' . basename((string) $photo['filename']);
                if (is_file($path)) {
                    $photos[] = $photo + ['path' => $path];
                }
            }
        }
        $sheets = [];
        foreach (['aufmass', 'material', 'notiz'] as $k) {
            if ($only !== null && $only !== $k) {
                continue;
            }
            foreach (array_reverse($this->repository->sheetsForProject($user->getId(), $id, $k)) as $sheet) {
                $sheet['items_list'] = $this->repository->itemsForSheet($user->getId(), (int) $sheet['id']);
                $sheets[] = $sheet;
            }
        }

        return $this->pdfResponse($this->renderView('@WorkTimeLite/site/pdf.html.twig', [
            'mode' => 'project',
            'title' => $title,
            'project' => $project,
            'sheets' => $sheets,
            'photos' => $photos,
            'titles' => self::SHEET_TITLES,
            'user' => $user,
            'now' => new \DateTimeImmutable('now', new \DateTimeZone($user->getTimezone())),
        ]), $title . ' ' . $project->getName() . ' ' . date('Y-m-d'));
    }

    /**
     * Was für den Monteur zählt: Adresse, Ansprechpartner, Infos, eigene Stunden.
     *
     * @return array<string, mixed>
     */
    private function overview(User $user, Project $project): array
    {
        $customer = $project->getCustomer();
        $place = array_filter([$customer?->getAddressLine1(), trim(($customer?->getPostCode() ?? '') . ' ' . ($customer?->getCity() ?? ''))]);
        $address = $place !== [] ? implode(', ', $place) : trim((string) $customer?->getAddress());
        // Projekte heißen oft wie die Adresse ("Musterstr. 5") – dann die nehmen
        $mapsQuery = preg_match('/\d/', (string) $project->getName()) ? preg_replace('/\s*\(.*\)\s*$/', '', (string) $project->getName()) . ($customer?->getCity() ? ', ' . $customer->getCity() : '') : $address;

        $qb = $this->timesheetRepository->createQueryBuilder('t');
        $stats = $qb->select('SUM(t.duration) total, COUNT(DISTINCT t.date) days, MIN(t.date) first, MAX(t.date) last')
            ->where('t.user = :user')->andWhere('t.project = :project')
            ->setParameter('user', $user->getId())->setParameter('project', $project->getId())
            ->getQuery()->getSingleResult();

        $recent = $this->timesheetRepository->createQueryBuilder('t')
            ->where('t.user = :user')->andWhere('t.project = :project')
            ->setParameter('user', $user->getId())->setParameter('project', $project->getId())
            ->orderBy('t.begin', 'DESC')->setMaxResults(8)
            ->getQuery()->getResult();

        $with = [];
        foreach ($recentAll = $this->timesheetRepository->createQueryBuilder('t')->join('t.meta', 'm')
            ->where('t.user = :user')->andWhere('t.project = :project')->andWhere('m.name = :n')
            ->setParameter('user', $user->getId())->setParameter('project', $project->getId())->setParameter('n', \KimaiPlugin\WorkTimeLiteBundle\Service\CustomFields::COMPANIONS)
            ->getQuery()->getResult() as $t) {
            foreach (\KimaiPlugin\WorkTimeLiteBundle\Service\CustomFields::splitCompanions($t->getMetaField(\KimaiPlugin\WorkTimeLiteBundle\Service\CustomFields::COMPANIONS)?->getValue()) as $n) {
                $with[$n] = ($with[$n] ?? 0) + 1;
            }
        }
        arsort($with);

        return [
            'with' => $with,
            'customer' => $customer,
            'address' => $address,
            'mapsQuery' => $mapsQuery !== '' ? $mapsQuery : null,
            'phone' => $customer?->getMobile() ?: $customer?->getPhone(),
            'phone2' => $customer?->getMobile() && $customer?->getPhone() ? $customer->getPhone() : null,
            'stats' => $stats,
            'recent' => $recent,
            'todos' => $this->settings->bool('site_todos', true) ? $this->repository->todos($user->getId(), $project->getId()) : null,
            'meta' => $this->monteur->meta($user->getId(), $project->getId()),
            'useStatus' => $this->settings->bool('site_status', true),
            'useAccess' => $this->settings->bool('site_access', true),
            'useCircuits' => $this->settings->bool('site_circuits', true) || $this->settings->bool('site_tests', true),
            'testCount' => $this->settings->bool('site_tests', true) ? \count($this->monteur->tests($user->getId(), $project->getId())) : 0,
            'circuitCount' => $this->settings->bool('site_circuits', true) ? \count($this->monteur->circuits($user->getId(), $project->getId())) : 0,
            'statusLabels' => MonteurRepository::STATUS,
            'photos' => $this->settings->bool('site_photos', true) ? \array_slice($this->repository->photos($user->getId(), $project->getId()), 0, 6) : null,
            'photoCount' => $this->settings->bool('site_photos', true) ? \count($this->repository->photos($user->getId(), $project->getId())) : 0,
        ];
    }

    private function kind(mixed $kind): string
    {
        $kind = (string) $kind;

        return \array_key_exists($kind, self::KIND_LABELS) ? $kind : 'aufmass';
    }

    private function postDate(Request $request, \DateTimeZone $tz): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable((string) $request->request->get('date', 'today'), $tz);
        } catch (\Exception) {
            return new \DateTimeImmutable('today', $tz);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formHelpers(Request $request, User $user, string $kind): array
    {
        return [
            'canOffer' => $kind !== 'notiz' && $this->settings->bool('site_offer', true) && (bool) $user->getPreferenceValue('wtl_business', false, false),
            'canAi' => $kind !== 'notiz' && trim($this->settings->string('ai_api_key')) !== '',
            'favorites' => $kind !== 'notiz' && $this->settings->bool('site_favorites', true) ? $this->repository->favorites($user->getId(), $kind) : [],
            'templates' => $kind !== 'notiz' && $this->settings->bool('site_templates', true) ? $this->monteur->templates($user->getId(), $kind) : null,
            'units' => self::UNITS,
            'suggestions' => $this->repository->suggestions($user->getId(), $kind),
            'suppliers' => $this->repository->suppliers($user->getId()),
            'defUnit' => (string) (((array) $request->getSession()->get('wtl_site_last', []))['unit_' . $kind] ?? ($kind === 'aufmass' ? 'm' : 'Stk')),
        ];
    }

    private function addRows(Request $request, User $user, int $sheetId, int $projectId, string $kind, string $date, string $supplier): int
    {
        $added = 0;
        $lastUnit = null;
        foreach ($request->request->all('rows') as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $text = trim((string) ($row['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $qty = trim(str_replace(',', '.', (string) ($row['quantity'] ?? '')));
            $unit = $kind === 'notiz' ? '' : mb_substr(trim((string) ($row['unit'] ?? '')), 0, 20);
            $room = mb_substr(trim((string) ($row['room'] ?? '')), 0, 100);
            $lastUnit = $unit !== '' ? $unit : $lastUnit;
            $this->repository->add($user->getId(), [
                'sheet_id' => $sheetId,
                'project_id' => $projectId,
                'item_date' => $date,
                'kind' => $kind,
                'quantity' => is_numeric($qty) ? (float) $qty : null,
                'unit' => $unit !== '' ? $unit : null,
                'text' => mb_substr($text, 0, 500),
                'room' => $room !== '' ? $room : null,
                'supplier' => $supplier !== '' ? $supplier : null,
            ]);
            ++$added;
        }
        if ($lastUnit !== null) {
            $last = (array) $request->getSession()->get('wtl_site_last', []);
            $last['unit_' . $kind] = $lastUnit;
            $request->getSession()->set('wtl_site_last', $last);
        }

        return $added;
    }

    // ---------- Restarbeiten ----------

    #[Route(path: '/todos', name: 'wtl_site_todos', methods: ['GET'])]
    public function todos(): Response
    {
        $this->denyUnless('site_todos');
        $user = $this->getUser();
        $projects = $this->visibleProjects($user);
        $groups = [];
        foreach ($this->repository->todos($user->getId(), null, false) as $todo) {
            if (isset($projects[(int) $todo['project_id']])) {
                $groups[(int) $todo['project_id']]['project'] = $projects[(int) $todo['project_id']];
                $groups[(int) $todo['project_id']]['todos'][] = $todo;
            }
        }

        return $this->render('@WorkTimeLite/site/todos.html.twig', ['groups' => $groups]);
    }

    #[Route(path: '/{id}/todo', name: 'wtl_site_todo_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function todoAdd(Request $request, int $id): Response
    {
        $this->denyUnless('site_todos');
        $user = $this->getUser();
        $this->loadProject($user, $id);
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            foreach (preg_split('/\R/', (string) $request->request->get('text')) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $this->repository->addTodo($user->getId(), $id, mb_substr($line, 0, 500));
                }
            }
        }

        return $this->redirect($this->safeBack($request, $this->generateUrl('wtl_site_project', ['id' => $id])));
    }

    #[Route(path: '/todo/{tid}/{action}', name: 'wtl_site_todo_action', requirements: ['tid' => '\d+', 'action' => 'toggle|delete'], methods: ['POST'])]
    public function todoAction(Request $request, int $tid, string $action): Response
    {
        $user = $this->getUser();
        $todo = $this->repository->findTodo($user->getId(), $tid) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $action === 'delete' ? $this->trash->delete($user->getId(), 'Punkt „' . mb_substr((string) $todo['text'], 0, 40) . '“ gelöscht', [['kimai2_wtl_site_todos', ['id' => $tid]]]) : $this->repository->toggleTodo($user->getId(), $tid);
        }

        return $this->redirect($this->safeBack($request, $this->generateUrl('wtl_site_project', ['id' => $todo['project_id']])));
    }

    #[Route(path: '/{id}/meta', name: 'wtl_site_meta', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function meta(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $this->loadProject($user, $id);
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            if ($request->request->has('status')) {
                $st = (string) $request->request->get('status');
                $this->monteur->setMeta($user->getId(), $id, 'status', \array_key_exists($st, MonteurRepository::STATUS) ? $st : null);
            }
            if ($request->request->has('access_info')) {
                $a = trim((string) $request->request->get('access_info'));
                $this->monteur->setMeta($user->getId(), $id, 'access_info', $a !== '' ? mb_substr($a, 0, 2000) : null);
            }
        }

        return $this->redirect($this->safeBack($request, $this->generateUrl('wtl_site_project', ['id' => $id])));
    }

    // ---------- Stromkreisliste ----------

    #[Route(path: '/{id}/circuits', name: 'wtl_site_circuits', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function circuits(Request $request, int $id): Response
    {
        $this->denyUnless('site_circuits');
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $habits = $this->monteur->circuitHabits($user->getId());
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $data = $this->circuitData($request);
            $mode = (string) $request->request->get('mode', 'child');
            $q = $request->request->getInt('q') ?: null;
            $board = $data['board'] ?? '';
            $same = array_values(array_filter($this->monteur->circuits($user->getId(), $id), fn ($r) => (string) ($r['board'] ?? '') === (string) $board));
            if ($request->request->get('action') === 'renumber' && $q !== null) {
                // Kinder eines FI lückenlos neu durchnummerieren (1F1, 1F2 …)
                $kids = [];
                foreach ($same as $r) {
                    $p = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($r['pos']);
                    if ($p['type'] === 'child' && $p['q'] === $q) {
                        $kids[] = $r + ['_n' => $p['n']];
                    }
                }
                usort($kids, fn ($x, $y) => [$x['_n'], $x['id']] <=> [$y['_n'], $y['id']]);
                foreach ($kids as $i => $k) {
                    $this->monteur->updateCircuit($user->getId(), (int) $k['id'], ['pos' => ($habits['scheme'] === 'QF' ? 'Q' : '') . $q . 'F' . ($i + 1)]);
                }

                return $this->redirect($this->generateUrl('wtl_site_circuits', ['id' => $id]) . '#q' . $q);
            }
            if ($mode === 'q' && ($data['device'] ?? null) === null) {
                $data['device'] = $habits['fi'];
            }
            // vergessene Sicherung dazwischen einfügen: alle danach rutschen eins weiter
            $after = $request->request->getInt('insert_after');
            if ($after > 0 && $mode === 'child' && $q !== null) {
                foreach ($same as $r) {
                    if ((int) $r['id'] === $after) {
                        $p0 = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($r['pos']);
                        $useQ = stripos(trim((string) $r['pos']), 'Q') === 0;
                        foreach ($same as $o) {
                            $po = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($o['pos']);
                            if ($po['type'] === 'child' && $po['q'] === $q && $po['n'] > $p0['n']) {
                                $this->monteur->updateCircuit($user->getId(), (int) $o['id'], ['pos' => ($useQ ? 'Q' : '') . $q . 'F' . ($po['n'] + 1)]);
                            }
                        }
                        $data['pos'] = ($useQ ? 'Q' : '') . $q . 'F' . ($p0['n'] + 1);
                    }
                }
            }
            if (($data['pos'] ?? null) === null) {
                $data['pos'] = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::nextPos($same, $mode, $q, $habits['scheme']);
            }
            if ($mode === 'q' || ($data['description'] ?? null) !== null || ($data['device'] ?? null) !== null) {
                $this->monteur->addCircuit($user->getId(), $id, $data);
                $request->getSession()->set('wtl_last_board', $board);
                // gleich weiter eintragen: Formular am selben FI wieder öffnen
                $openQ = $mode === 'q' && \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::isFi($data['device']) ? \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($data['pos'])['q'] : ($mode === 'child' ? $q : null);
                $request->getSession()->set('wtl_circuit_open', $openQ !== null || $mode === 'loose' ? ['board' => $board, 'mode' => $openQ !== null ? 'child' : 'loose', 'q' => $openQ] : null);
            }

            return $this->redirect($this->generateUrl('wtl_site_circuits', ['id' => $id]) . ($q ? '#q' . $q : ''));
        }
        $rows = $this->monteur->circuits($user->getId(), $id);
        $va = $this->settings->string('verlegeart', 'C');
        foreach ($rows as &$r) {
            $r['check'] = \KimaiPlugin\WorkTimeLiteBundle\Service\Electro::checkCircuit($r['device'], $r['cable'], $r['length'] !== null ? (float) $r['length'] : null, $va);
        }
        unset($r);
        $structure = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::structure($rows);
        $next = [];
        foreach ($structure as $board => $blocks) {
            $same = array_values(array_filter($rows, fn ($r) => (string) ($r['board'] ?? '') === (string) $board));
            $next[$board] = ['q' => \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::nextPos($same, 'q'), 'loose' => \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::nextPos($same, 'loose')];
            foreach ($blocks as $blk) {
                if ($blk['q'] !== null) {
                    $next[$board][$blk['q']] = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::nextPos($same, 'child', $blk['q'], $habits['scheme']);
                }
            }
        }
        $open = $request->getSession()->get('wtl_circuit_open');
        $request->getSession()->remove('wtl_circuit_open');

        return $this->render('@WorkTimeLite/site/circuits.html.twig', [
            'verlegeart' => \KimaiPlugin\WorkTimeLiteBundle\Service\Electro::VERLEGEARTEN[$va] ?? $va,
            'project' => $project,
            'structure' => $structure,
            'count' => \count($rows),
            'next' => $next,
            'habits' => $habits,
            'open' => $open,
            'lastBoard' => (string) $request->getSession()->get('wtl_last_board', ''),
            'planner' => $this->boardsFor($user->getId(), $id),
        ]);
    }

    /**
     * @return array<string, int> Verteilername → Planer-ID
     */
    private function boardsFor(int $userId, int $projectId): array
    {
        $out = [];
        foreach ($this->boardRepository->forProject($userId, $projectId) as $b) {
            $out[(string) $b['name']] = (int) $b['id'];
        }

        return $out;
    }

    #[Route(path: '/circuit/{cid}/{action}', name: 'wtl_site_circuit_action', requirements: ['cid' => '\d+', 'action' => 'edit|delete|up|down'], methods: ['POST'])]
    public function circuitAction(Request $request, int $cid, string $action): Response
    {
        $user = $this->getUser();
        $pid = $this->monteur->circuitProject($user->getId(), $cid) ?? throw $this->createNotFoundException();
        $q = null;
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            if ($action === 'up' || $action === 'down') {
                // mit dem Nachbarn am selben FI die Nummer tauschen
                $all = $this->monteur->circuits($user->getId(), $pid);
                $me = null;
                foreach ($all as $r) {
                    if ((int) $r['id'] === $cid) {
                        $me = $r;
                    }
                }
                if ($me !== null) {
                    $pm = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($me['pos']);
                    $q = $pm['q'];
                    $sib = [];
                    foreach ($all as $r) {
                        $pr = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($r['pos']);
                        if ((string) $r['board'] === (string) $me['board'] && $pr['type'] === $pm['type'] && $pr['q'] === $pm['q']) {
                            $sib[] = $r + ['_n' => $pr['n']];
                        }
                    }
                    usort($sib, fn ($a, $b) => [$a['_n'], $a['id']] <=> [$b['_n'], $b['id']]);
                    $i = array_search($cid, array_map(fn ($r) => (int) $r['id'], $sib), true);
                    $j = $action === 'up' ? $i - 1 : $i + 1;
                    if ($i !== false && isset($sib[$j])) {
                        $this->monteur->updateCircuit($user->getId(), $cid, ['pos' => $sib[$j]['pos']]);
                        $this->monteur->updateCircuit($user->getId(), (int) $sib[$j]['id'], ['pos' => $me['pos']]);
                    }
                }

                return $this->redirect($this->generateUrl('wtl_site_circuits', ['id' => $pid]) . '#c' . $cid);
            }
            if ($action === 'delete') {
                $this->trash->delete($user->getId(), 'Stromkreis gelöscht', [['kimai2_wtl_circuits', ['id' => $cid]]]);
            } else {
                $data = $this->circuitData($request);
                $move = $request->request->getInt('moveq');
                if ($move > 0) {
                    // an einen anderen FI hängen: nächste freie Nummer dort
                    $board = $data['board'] ?? '';
                    $same = array_values(array_filter($this->monteur->circuits($user->getId(), $pid), fn ($r) => (string) ($r['board'] ?? '') === (string) $board && (int) $r['id'] !== $cid));
                    $data['pos'] = \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::nextPos($same, 'child', $move, $this->monteur->circuitHabits($user->getId())['scheme']);
                    $q = $move;
                }
                $this->monteur->updateCircuit($user->getId(), $cid, $data);
                $q ??= \KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::parse($data['pos'] ?? '')['q'];
            }
        }

        return $this->redirect($this->generateUrl('wtl_site_circuits', ['id' => $pid]) . ($q ? '#q' . $q : ''));
    }

    #[Route(path: '/{id}/circuits/labels', name: 'wtl_site_labels_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function labelsPdf(int $id): Response
    {
        $this->denyUnless('site_circuits');
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $boards = [];
        foreach ($this->monteur->circuits($user->getId(), $id) as $r) {
            $boards[(string) ($r['board'] ?? '')][] = $r;
        }

        return $this->pdfResponse($this->renderView('@WorkTimeLite/site/labels_pdf.html.twig', ['project' => $project, 'boards' => $boards]), 'Beschriftung ' . $project->getName());
    }

    #[Route(path: '/{id}/circuits/material', name: 'wtl_site_circuits_material', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function circuitsToMaterial(Request $request, int $id): Response
    {
        $this->denyUnless('site_circuits');
        $user = $this->getUser();
        $this->loadProject($user, $id);
        if (!$this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('wtl_site_doku', ['id' => $id]);
        }
        $devices = [];
        $cables = [];
        foreach ($this->monteur->circuits($user->getId(), $id) as $r) {
            if (trim((string) $r['device']) !== '') {
                $k = trim((string) $r['device']);
                $devices[$k] = ($devices[$k] ?? 0) + 1;
            }
            if (trim((string) $r['cable']) !== '' && $r['length'] !== null) {
                $k = trim((string) $r['cable']);
                $cables[$k] = ($cables[$k] ?? 0) + (float) $r['length'];
            }
        }
        if ($devices === [] && $cables === []) {
            $this->flashError('Keine Schutzorgane oder Leitungslängen eingetragen.');

            return $this->redirectToRoute('wtl_site_doku', ['id' => $id]);
        }
        $today = (new \DateTimeImmutable('today', new \DateTimeZone($user->getTimezone())))->format('Y-m-d');
        $sheet = $this->repository->createSheet($user->getId(), $id, 'material', $today, 'Stückliste Verteiler', null);
        ksort($devices, SORT_NATURAL);
        foreach ($devices as $text => $n) {
            $this->repository->add($user->getId(), ['sheet_id' => $sheet, 'project_id' => $id, 'item_date' => $today, 'kind' => 'material', 'quantity' => $n, 'unit' => 'Stk', 'text' => $text, 'room' => null, 'supplier' => null]);
        }
        foreach ($cables as $text => $m) {
            // 10 % Verschnitt, auf volle 5 m aufgerundet
            $q = (int) (ceil($m * 1.1 / 5) * 5);
            $this->repository->add($user->getId(), ['sheet_id' => $sheet, 'project_id' => $id, 'item_date' => $today, 'kind' => 'material', 'quantity' => $q, 'unit' => 'm', 'text' => $text, 'room' => null, 'supplier' => null]);
        }
        $this->addFlash('info', 'Stückliste als Materialbestellung angelegt (Leitungen +10 % Verschnitt).');

        return $this->redirectToRoute('wtl_site_sheet', ['sid' => $sheet]);
    }

    #[Route(path: '/{id}/circuits/pdf', name: 'wtl_site_circuits_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function circuitsPdf(int $id): Response
    {
        $this->denyUnless('site_circuits');
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $boards = [];
        foreach ($this->monteur->circuits($user->getId(), $id) as $r) {
            $boards[(string) ($r['board'] ?? '')][] = $r;
        }

        return $this->pdfResponse($this->renderView('@WorkTimeLite/site/circuits_pdf.html.twig', [
            'project' => $project,
            'boards' => $boards,
            'user' => $user,
            'now' => new \DateTimeImmutable('now', new \DateTimeZone($user->getTimezone())),
        ]), 'Stromkreisliste ' . $project->getName());
    }

    /**
     * @return array<string, mixed>
     */
    private function circuitData(Request $request): array
    {
        $out = [];
        foreach (['board' => 100, 'pos' => 30, 'device' => 100, 'description' => 300, 'cable' => 100] as $k => $len) {
            $v = mb_substr(trim((string) $request->request->get($k)), 0, $len);
            $out[$k] = $v !== '' ? $v : null;
        }
        $l = trim(str_replace(',', '.', (string) $request->request->get('length')));
        $out['length'] = is_numeric($l) ? round((float) $l, 1) : null;
        // 1- oder 3-polig: am Schutzorgan als " 3P" vermerken (versteht auch Check, Prüfprotokoll und Planer)
        $poles = (string) $request->request->get('poles');
        if (($poles === '1' || $poles === '3') && $out['device'] !== null && !\KimaiPlugin\WorkTimeLiteBundle\Service\CircuitLayout::isFi($out['device'])) {
            $base = trim((string) preg_replace('/\s*(3[- ]?pol\.?|3P|dreipolig)\s*$/i', '', $out['device']));
            $out['device'] = $poles === '3' ? $base . ' 3P' : $base;
        }

        return $out;
    }

    // ---------- Fotos ----------

    private function photoDir(int $userId): string
    {
        return $this->projectDir . '/var/data/wtl_photos/' . $userId;
    }

    #[Route(path: '/{id}/photos', name: 'wtl_site_photos', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function photos(Request $request, int $id): Response
    {
        $this->denyUnless('site_photos');
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $comment = mb_substr(trim((string) $request->request->get('comment')), 0, 500);
            $dir = $this->photoDir($user->getId());
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $count = 0;
            foreach ($request->files->all('photos') as $file) {
                if ($file === null || !$file->isValid() || $file->getSize() > 20 * 1024 * 1024) {
                    continue;
                }
                $info = @getimagesize($file->getPathname());
                $ext = match ($info[2] ?? null) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', default => null };
                if ($ext === null) {
                    continue;
                }
                $name = bin2hex(random_bytes(12)) . '.' . $ext;
                $file->move($dir, $name);
                $pkind = (string) $request->request->get('kind', 'foto');
                $pkind = \in_array($pkind, ['foto', 'vorher', 'nachher', 'zaehler', 'typenschild'], true) ? $pkind : 'foto';
                if (\in_array($pkind, ['zaehler', 'typenschild'], true) && !$this->settings->bool('site_meters', true)) {
                    $pkind = 'foto';
                }
                $meterNo = mb_substr(trim((string) $request->request->get('meter_no')), 0, 60);
                $reading = mb_substr(trim((string) $request->request->get('reading')), 0, 60);
                $this->repository->addPhoto($user->getId(), $id, $name, $comment !== '' ? $comment : null, $pkind, $meterNo !== '' ? $meterNo : null, $reading !== '' ? $reading : null);
                ++$count;
            }
            if ($count === 0) {
                $this->flashError('Kein Bild erkannt (JPG, PNG oder WebP).');
            }

            return $this->redirectToRoute('wtl_site_photos', ['id' => $id]);
        }

        return $this->render('@WorkTimeLite/site/photos.html.twig', [
            'useMeters' => $this->settings->bool('site_meters', true),
            'project' => $project,
            'photos' => $this->repository->photos($user->getId(), $id),
        ]);
    }

    #[Route(path: '/photo/{pid}', name: 'wtl_site_photo', requirements: ['pid' => '\d+'], methods: ['GET'])]
    public function photo(int $pid): Response
    {
        $user = $this->getUser();
        $photo = $this->repository->findPhoto($user->getId(), $pid) ?? throw $this->createNotFoundException();
        $path = $this->photoDir($user->getId()) . '/' . basename((string) $photo['filename']);
        if (!is_file($path)) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    #[Route(path: '/ai/positions', name: 'wtl_site_ai', methods: ['POST'])]
    public function aiPositions(Request $request, \KimaiPlugin\WorkTimeLiteBundle\Service\AiImport $ai): Response
    {
        if (!$ai->enabled() || !$this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            return $this->json(['error' => 'KI-Import ist nicht eingerichtet'], 400);
        }
        $data = (string) $request->request->get('image');
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m) || \strlen($m[1]) > 7_000_000) {
            return $this->json(['error' => 'Bild fehlt oder ist zu groß'], 400);
        }
        try {
            $rows = $ai->positions($m[1], (string) $request->request->get('kind', 'material'));
        } catch (\Throwable $e) {
            return $this->json(['error' => mb_substr($e->getMessage(), 0, 300)], 502);
        }

        return $this->json(['rows' => $rows]);
    }

    #[Route(path: '/{id}/zip', name: 'wtl_site_zip', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function zip(Request $request, int $id, \Symfony\Component\HttpKernel\HttpKernelInterface $kernel, \KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository $monteur): Response
    {
        $this->denyUnless('site_zip');
        $user = $this->getUser();
        $project = $this->loadProject($user, $id);
        $files = [];
        $fetch = function (string $route, array $params) use ($kernel, $request): ?string {
            $sub = Request::create($this->generateUrl($route, $params), 'GET', [], $request->cookies->all(), [], $request->server->all());
            if ($request->hasSession()) {
                $sub->setSession($request->getSession());
            }
            try {
                $r = $kernel->handle($sub, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST, false);
            } catch (\Throwable) {
                return null;
            }

            return $r->getStatusCode() === 200 ? (string) $r->getContent() : null;
        };
        $clean = static fn (string $s): string => trim(preg_replace('/[^\pL\pN _.-]+/u', '_', $s) ?? 'x', ' _');
        $files['Uebersicht.pdf'] = $fetch('wtl_site_project_pdf', ['id' => $id]);
        $n = 0;
        foreach ($this->repository->sheetsForProject($user->getId(), $id) as $sh) {
            $label = ['aufmass' => 'Aufmass', 'material' => 'Material', 'notiz' => 'Notiz', 'stueckliste' => 'Stueckliste'][$sh['kind']] ?? $sh['kind'];
            $files[sprintf('Zettel/%02d %s %s%s.pdf', ++$n, substr((string) $sh['sheet_date'], 0, 10), $label, $sh['title'] ? ' ' . $clean((string) $sh['title']) : '')] = $fetch('wtl_site_sheet_pdf', ['sid' => $sh['id']]);
        }
        if ($this->settings->bool('site_circuits', true) && \count($monteur->circuits($user->getId(), $id)) > 0) {
            $files['Stromkreisliste.pdf'] = $fetch('wtl_site_circuits_pdf', ['id' => $id]);
            $files['Beschriftung.pdf'] = $fetch('wtl_site_labels_pdf', ['id' => $id]);
        }
        if ($this->settings->bool('site_tests', true)) {
            foreach ($monteur->tests($user->getId(), $id) as $t) {
                $files['Pruefprotokolle/' . substr((string) $t['test_date'], 0, 10) . ' Protokoll ' . $t['id'] . '.pdf'] = $fetch('wtl_test_pdf', ['tid' => $t['id']]);
            }
        }
        $tmp = tempnam(sys_get_temp_dir(), 'wtlzip');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            if ($content !== null && $content !== '') {
                $zip->addFromString($name, $content);
            }
        }
        if ($this->settings->bool('site_photos', true)) {
            $dir = $this->photoDir($user->getId());
            foreach ($this->repository->photos($user->getId(), $id) as $i => $ph) {
                $path = $dir . '/' . basename((string) $ph['filename']);
                if (is_file($path)) {
                    $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
                    $zip->addFile($path, sprintf('Fotos/%03d %s%s.%s', $i + 1, $ph['kind'] !== 'foto' ? $ph['kind'] . ' ' : '', $clean(mb_substr((string) ($ph['comment'] ?? ''), 0, 40)), $ext));
                }
            }
        }
        $zip->close();
        $response = new \Symfony\Component\HttpFoundation\BinaryFileResponse($tmp);
        $response->setContentDisposition(\Symfony\Component\HttpFoundation\ResponseHeaderBag::DISPOSITION_ATTACHMENT, $clean($project->getName()) . ' ' . date('Y-m-d') . '.zip', 'Baustelle.zip');
        $response->headers->set('Content-Type', 'application/zip');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route(path: '/photo/{pid}/draw', name: 'wtl_site_photo_draw', requirements: ['pid' => '\d+'], methods: ['GET', 'POST'])]
    public function photoDraw(Request $request, int $pid): Response
    {
        $this->denyUnless('site_photos');
        $user = $this->getUser();
        $photo = $this->repository->findPhoto($user->getId(), $pid) ?? throw $this->createNotFoundException();
        $project = $this->loadProject($user, (int) $photo['project_id']);
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $data = (string) $request->request->get('image');
            if (preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m) && \strlen($m[1]) < 15_000_000) {
                $name = bin2hex(random_bytes(12)) . '.jpg';
                file_put_contents($this->photoDir($user->getId()) . '/' . $name, base64_decode($m[1]));
                $comment = trim((string) $photo['comment']);
                $this->repository->addPhoto($user->getId(), (int) $photo['project_id'], $name, ($comment !== '' ? $comment . ' ' : '') . '(markiert)', (string) ($photo['kind'] ?? 'foto'), $photo['meter_no'] ?? null, $photo['reading'] ?? null);
            }

            return $this->redirectToRoute('wtl_site_photos', ['id' => $photo['project_id']]);
        }

        return $this->render('@WorkTimeLite/site/photo_draw.html.twig', ['photo' => $photo, 'project' => $project]);
    }

    #[Route(path: '/photo/{pid}/{action}', name: 'wtl_site_photo_action', requirements: ['pid' => '\d+', 'action' => 'delete|comment'], methods: ['POST'])]
    public function photoAction(Request $request, int $pid, string $action): Response
    {
        $user = $this->getUser();
        $photo = $this->repository->findPhoto($user->getId(), $pid) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            if ($action === 'delete') {
                $this->trash->delete($user->getId(), 'Foto gelöscht', [['kimai2_wtl_site_photos', ['id' => $pid]]], [$this->photoDir($user->getId()) . '/' . basename((string) $photo['filename'])]);
            } else {
                $c = mb_substr(trim((string) $request->request->get('comment')), 0, 500);
                $this->repository->updatePhotoComment($user->getId(), $pid, $c !== '' ? $c : null);
            }
        }

        return $this->redirectToRoute('wtl_site_photos', ['id' => $photo['project_id']]);
    }

    private function denyUnless(string $feature): void
    {
        if (!$this->settings->bool($feature, true)) {
            throw $this->createNotFoundException('Funktion ist ausgeschaltet');
        }
    }

    private function safeBack(Request $request, string $fallback): string
    {
        $back = (string) $request->request->get('back');

        return str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : $fallback;
    }

    #[Route(path: '/item/{id}/delete', name: 'wtl_site_item_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $item = $this->repository->find($user->getId(), $id);
        if ($item !== null && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $this->trash->delete($user->getId(), '„' . mb_substr((string) $item['text'], 0, 40) . '“ gelöscht', [['kimai2_wtl_site_items', ['id' => $id]]]);
        }

        return $this->back($request, $item);
    }

    #[Route(path: '/item/{id}/delivered', name: 'wtl_site_item_delivered', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delivered(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $item = $this->repository->find($user->getId(), $id);
        if ($item !== null && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $v = trim(str_replace(',', '.', (string) $request->request->get('delivered')));
            $this->repository->setDelivered($user->getId(), $id, is_numeric($v) ? (float) $v : null);
        }

        return $this->back($request, $item);
    }

    #[Route(path: '/item/{id}/status', name: 'wtl_site_item_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function status(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $item = $this->repository->find($user->getId(), $id);
        if ($item !== null && $this->isCsrfTokenValid('wtl_site', (string) $request->request->get('_token'))) {
            $this->repository->setStatus($user->getId(), $id, (string) $request->request->get('status'));
        }

        return $this->back($request, $item);
    }

    /**
     * @param array<string, mixed>|null $item
     */
    private function back(Request $request, ?array $item): Response
    {
        if ($request->request->get('back') === 'orders') {
            return $this->redirectToRoute('wtl_site_orders', $request->request->getBoolean('all') ? ['all' => 1] : []);
        }
        if ($item === null) {
            return $this->redirectToRoute('wtl_site');
        }

        if (!empty($item['sheet_id'])) {
            return $this->redirectToRoute('wtl_site_sheet', ['sid' => $item['sheet_id']]);
        }

        return $this->redirectToRoute('wtl_site_project', ['id' => $item['project_id'], 'kind' => $item['kind']]);
    }

    private function pdfResponse(string $html, string $name): Response
    {
        $pdf = $this->pdfConverter->convertToPdf($html, ['format' => 'A4']);
        $name = preg_replace('/[^\pL\pN \-_.]/u', '', $name) . '.pdf';
        $response = new Response($pdf);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name, 'Baustelle.pdf'));

        return $response;
    }
}
