<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\Timesheet;
use App\Repository\ActivityRepository;
use App\Repository\ProjectRepository;
use App\Repository\TimesheetRepository;
use App\Timesheet\TimesheetService;
use App\Validator\ValidationFailedException;
use App\Configuration\SystemConfiguration;
use KimaiPlugin\WorkTimeLiteBundle\Service\AccountSummary;
use KimaiPlugin\WorkTimeLiteBundle\Service\MonteurRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\Settings;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use KimaiPlugin\WorkTimeLiteBundle\Service\SiteRepository;
use KimaiPlugin\WorkTimeLiteBundle\Service\UserWorkSettings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Startseite "Heute": Stempeln, Baustelle von heute, Restarbeiten, offenes Material.
 */
#[Route(path: '/today')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TodayController extends AbstractController
{
    public function __construct(
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\MaintRepository $maint,
        private readonly TimesheetRepository $timesheetRepository,
        private readonly TimesheetService $timesheetService,
        private readonly ProjectRepository $projectRepository,
        private readonly ActivityRepository $activityRepository,
        private readonly SiteRepository $siteRepository,
        private readonly UserWorkSettings $userSettings,
        private readonly Settings $settings,
        private readonly MonteurRepository $monteur,
        private readonly AccountSummary $accountSummary,
        private readonly SystemConfiguration $systemConfiguration,
        private readonly Trash $trash,
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\BusinessRepository $kv,
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\DayPlanRepository $dayPlan,
        private readonly \KimaiPlugin\WorkTimeLiteBundle\Service\AiImport $ai,
        private readonly \App\Customer\CustomerService $customerService,
        private readonly \App\Project\ProjectService $projectService,
    )
    {
    }

    #[Route(path: '', name: 'wtl_today', methods: ['GET'])]
    public function today(): Response
    {
        if (!$this->settings->bool('site_today', true)) {
            return $this->redirectToRoute('wtl_site');
        }
        $user = $this->getUser();
        $tz = new \DateTimeZone($user->getTimezone());
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->setTime(0, 0);

        $running = $this->timesheetRepository->getActiveEntries($user);
        $todays = $this->timesheetRepository->createQueryBuilder('t')
            ->where('t.user = :user')->andWhere('t.begin >= :from')->andWhere('t.begin < :to')
            ->setParameter('user', $user->getId())
            ->setParameter('from', \DateTime::createFromImmutable($today))
            ->setParameter('to', \DateTime::createFromImmutable($today->modify('+1 day')))
            ->orderBy('t.begin', 'ASC')->getQuery()->getResult();

        $worked = 0;
        foreach ($todays as $t) {
            $worked += $t->isRunning() ? ($now->getTimestamp() - $t->getBegin()->getTimestamp() - $t->getBreak()) : $t->getDuration();
        }

        // Baustelle von heute: läuft gerade > heute zuletzt > zuletzt überhaupt
        $absence = array_map(fn ($ids) => $ids['project'], $this->settings->getConfiguredAbsenceTypes());
        $current = null;
        foreach (array_merge($running, array_reverse($todays)) as $t) {
            if ($t->getProject() !== null && !\in_array($t->getProject()->getId(), $absence, true)) {
                $current = $t;
                break;
            }
        }
        $lastTs = null;
        if ($current === null) {
            foreach ($this->timesheetRepository->createQueryBuilder('t')->where('t.user = :user')->setParameter('user', $user->getId())->orderBy('t.begin', 'DESC')->setMaxResults(20)->getQuery()->getResult() as $t) {
                if ($t->getProject() !== null && !\in_array($t->getProject()->getId(), $absence, true)) {
                    $lastTs = $t;
                    break;
                }
            }
        }
        $siteTs = $current ?? $lastTs;
        // heute ausgewählte Baustelle (ohne Zeiteintrag) hat Vorrang
        $chosen = null;
        $pick = (string) $this->kv->get($user->getId(), 'today_site', '');
        if (str_starts_with($pick, $today->format('Y-m-d') . '|')) {
            $cp = $this->projectRepository->find((int) substr($pick, 11));
            if ($cp !== null) {
                $chosen = $cp;
            }
        }
        $project = $chosen ?? $current?->getProject();
        $onSiteToday = false;
        foreach ($todays as $t) {
            if ($project !== null && $t->getProject()?->getId() === $project->getId()) {
                $onSiteToday = true;
            }
        }
        // Vorschläge zum Auswählen: zuletzt besuchte + laufende Baustellen
        $candidates = [];
        foreach ($this->timesheetRepository->createQueryBuilder('t')->where('t.user = :user')->setParameter('user', $user->getId())->orderBy('t.begin', 'DESC')->setMaxResults(80)->getQuery()->getResult() as $t) {
            $tp = $t->getProject();
            if ($tp !== null && !\in_array($tp->getId(), $absence, true) && !isset($candidates[$tp->getId()]) && \count($candidates) < 5) {
                $candidates[$tp->getId()] = ['id' => $tp->getId(), 'name' => (string) $tp->getName(), 'cust' => (string) $tp->getCustomer()?->getName(), 'last' => $t->getBegin()->format('d.m.')];
            }
        }
        $allSites = [];
        $pq = new \App\Repository\Query\ProjectQuery();
        $pq->setCurrentUser($user);
        $pq->setPageSize(1000);
        foreach ($this->projectRepository->getProjectsForQuery($pq) as $ap) {
            if (!\in_array($ap->getId(), $absence, true)) {
                $allSites[] = ['id' => $ap->getId(), 'name' => (string) $ap->getName(), 'cust' => (string) $ap->getCustomer()?->getName()];
            }
        }

        // Baustellenberichte vom letzten Arbeitstag abgeben?
        $reportDue = null;
        if ($this->settings->bool('site_report', true)) {
            foreach ($this->timesheetRepository->createQueryBuilder('t')->where('t.user = :u')->andWhere('t.date >= :f')->andWhere('t.date < :to')->andWhere('t.end IS NOT NULL')
                ->setParameter('u', $user->getId())->setParameter('f', $today->modify('-14 days')->format('Y-m-d'))->setParameter('to', $today->format('Y-m-d'))
                ->orderBy('t.date', 'DESC')->setMaxResults(60)->getQuery()->getResult() as $t) {
                if ($t->getProject() !== null && !\in_array($t->getProject()->getId(), $absence, true)) {
                    $ld = \DateTimeImmutable::createFromInterface($t->getBegin())->setTimezone($today->getTimezone())->setTime(0, 0);
                    if ((string) $this->kv->get($user->getId(), 'report_sent', '') < $ld->format('Y-m-d')) {
                        $reportDue = $ld;
                    }
                    break;
                }
            }
        }

        // Tagesplan (Foto vom Heft)
        $plan = $this->dayPlan->get($user->getId(), $today->format('Y-m-d'));
        $doneIds = [];
        foreach ($todays as $t) {
            if ($t->getProject() !== null) {
                $doneIds[$t->getProject()->getId()] = true;
            }
        }
        $planJob = null;
        foreach ($plan as $i => $job) {
            $plan[$i]['i'] = $i;
            $plan[$i]['done'] = !empty($job['pid']) && isset($doneIds[(int) $job['pid']]);
            $plan[$i]['active'] = !empty($job['pid']) && $project !== null && (int) $job['pid'] === $project->getId();
            $plan[$i]['nav'] = self::navQuery($job, (string) $this->kv->get($user->getId(), 'heft_ort', ''));
            if ($plan[$i]['active']) {
                $planJob = $plan[$i];
            }
        }

        $todos = [];
        $allOpenTodos = 0;
        if ($this->settings->bool('site_todos', true)) {
            $all = $this->siteRepository->todos($user->getId(), null, false);
            $allOpenTodos = \count($all);
            if ($project !== null) {
                $todos = $this->siteRepository->todos($user->getId(), $project->getId());
            }
        }
        $openMaterial = \count($this->siteRepository->openMaterial($user->getId()));

        $customer = $project?->getCustomer();
        $mapsQuery = null;
        if ($project !== null) {
            $mapsQuery = preg_match('/\d/', (string) $project->getName())
                ? preg_replace('/\s*\(.*\)\s*$/', '', (string) $project->getName()) . ($customer?->getCity() ? ', ' . $customer->getCity() : '')
                : trim(implode(', ', array_filter([$customer?->getAddressLine1(), trim(($customer?->getPostCode() ?? '') . ' ' . ($customer?->getCity() ?? ''))])));
        }

        if ($planJob !== null && $planJob['nav'] !== '') {
            $mapsQuery = $planJob['nav'];
        }

        // Überstunden-Ampel
        $ampel = null;
        if ($this->settings->bool('site_ampel', true) && $user->hasWorkHourConfiguration()) {
            try {
                $balance = (int) $this->accountSummary->build($user, (int) $now->format('Y'))['balance'];
                $h = $balance / 3600;
                $yellow = (float) str_replace(',', '.', $this->settings->string('ampel_yellow', '20'));
                $red = (float) str_replace(',', '.', $this->settings->string('ampel_red', '40'));
                $ampel = ['balance' => $balance, 'color' => $h >= $red ? 'red' : ($h >= $yellow ? 'yellow' : 'green')];
            } catch (\Throwable) {
                $ampel = null;
            }
        }

        // Kacheln
        $tools = $this->settings->bool('site_tools', true) ? $this->monteur->tools($user->getId()) : null;
        $toolsOut = $tools !== null ? \count(array_filter($tools, fn ($t) => $t['project_id'] !== null)) : 0;
        $stockLow = $this->settings->bool('site_stock', true) ? \count($this->monteur->stock($user->getId(), true)) : null;
        $running_sites = [];
        if ($this->settings->bool('site_status', true)) {
            foreach ($this->monteur->allStatus($user->getId()) as $pid => $st) {
                if ($st === 'laeuft' && ($p = $this->projectRepository->find($pid)) !== null) {
                    $running_sites[] = $p;
                }
            }
        }
        $longRunning = false;
        foreach ($running as $r) {
            if ($now->getTimestamp() - $r->getBegin()->getTimestamp() > 10 * 3600) {
                $longRunning = true;
            }
        }

        return $this->render('@WorkTimeLite/today.html.twig', [
            'ampel' => $ampel,
            'longRunning' => $longRunning,
            'pack' => $this->settings->bool('site_packlist', true) ? $this->monteur->packlist($user->getId()) : null,
            'access' => $project !== null && $this->settings->bool('site_access', true) ? $this->monteur->meta($user->getId(), $project->getId())['access_info'] : null,
            'toolsOut' => $toolsOut,
            'useTools' => $tools !== null,
            'stockLow' => $stockLow,
            'runningSites' => $running_sites,
            'useFeierabend' => $this->settings->bool('site_feierabend', true),
            'stamp' => $this->settings->bool('today_stamp', false),
            'useReport' => $this->settings->bool('site_report', true),
            'absenceProjects' => $absence,
            'dueMaint' => $this->settings->bool('site_maint', true) ? $this->maint->due($user->getId(), 30) : [],
            'dueTests' => $this->settings->bool('site_tests', true) ? array_map(function ($d) { $d['project'] = $this->projectRepository->find($d['project_id']); return $d; }, $this->monteur->dueTests($user->getId(), 60)) : [],
            'now' => $now,
            'running' => $running,
            'todays' => $todays,
            'worked' => $worked,
            'soll' => $this->userSettings->getExpectedForDay($user, $today),
            'project' => $project,
            'isCurrent' => $current !== null || $chosen !== null,
            'chosen' => $chosen,
            'onSiteToday' => $onSiteToday,
            'candidates' => array_values($candidates),
            'allSites' => $allSites,
            'siteTs' => $siteTs,
            'mapsQuery' => $mapsQuery !== '' ? $mapsQuery : null,
            'phone' => ($planJob['phone'] ?? '') ?: ($customer?->getMobile() ?: $customer?->getPhone()),
            'plan' => $plan,
            'reportDue' => $reportDue,
            'planJob' => $planJob,
            'canAi' => $this->ai->enabled(),
            'heftName' => (string) $this->kv->get($user->getId(), 'heft_name', explode(' ', trim((string) ($user->getAlias() ?: $user->getUserIdentifier())))[0]),
            'heftOrt' => (string) $this->kv->get($user->getId(), 'heft_ort', ''),
            'todos' => $todos,
            'allOpenTodos' => $allOpenTodos,
            'openMaterial' => $openMaterial,
            'showTodos' => $this->settings->bool('site_todos', true),
            'showPhotos' => $this->settings->bool('site_photos', true),
        ]);
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function navQuery(array $job, string $ort): string
    {
        $addr = trim((string) ($job['address'] ?? ''));
        if ($addr === '') {
            return '';
        }
        $city = trim((string) ($job['city'] ?? '')) ?: $ort;

        return $addr . ($city !== '' ? ', ' . $city : '');
    }

    private function todayKey(): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone($this->getUser()->getTimezone())))->format('Y-m-d');
    }

    /**
     * Passende vorhandene Baustelle zum Heft-Eintrag suchen.
     *
     * @param array<string, mixed> $job
     */
    private function matchProject(array $job): ?int
    {
        $norm = static fn (string $x) => mb_strtolower(trim(preg_replace('/[^\pL\pN ]+/u', ' ', $x) ?? ''));
        $words = array_filter(explode(' ', $norm((string) ($job['customer'] ?? ''))), fn ($w) => mb_strlen($w) >= 3);
        $street = $norm(preg_replace('/\s*\d.*$/', '', (string) ($job['address'] ?? '')) ?? '');
        $q = new \App\Repository\Query\ProjectQuery();
        $q->setCurrentUser($this->getUser());
        $q->setPageSize(1000);
        $best = null;
        $bestScore = 0;
        foreach ($this->projectRepository->getProjectsForQuery($q) as $p) {
            $hay = ' ' . $norm($p->getName() . ' ' . $p->getCustomer()?->getName() . ' ' . $p->getCustomer()?->getAddressLine1()) . ' ';
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($hay, ' ' . $w . ' ')) {
                    $score += 2;
                } elseif (str_contains($hay, $w)) {
                    $score += 1;
                }
            }
            if ($street !== '' && mb_strlen($street) >= 5 && str_contains($hay, $street)) {
                $score += 2;
            }
            if ($score > $bestScore || ($score === $bestScore && $score > 0 && $p->isVisible() && $best !== null && !$best->isVisible())) {
                $best = $p;
                $bestScore = $score;
            }
        }

        return $bestScore >= 2 ? $best?->getId() : null;
    }

    #[Route(path: '/plan/ai', name: 'wtl_today_plan_ai', methods: ['POST'])]
    public function planAi(Request $request): Response
    {
        $user = $this->getUser();
        if (!$this->ai->enabled() || !$this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            return $this->json(['error' => 'KI-Import ist nicht eingerichtet'], 400);
        }
        $name = mb_substr(trim((string) $request->request->get('name')), 0, 40);
        $ort = mb_substr(trim((string) $request->request->get('ort')), 0, 60);
        if ($name !== '') {
            $this->kv->set($user->getId(), 'heft_name', $name);
        }
        $this->kv->set($user->getId(), 'heft_ort', $ort);
        $data = (string) $request->request->get('image');
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m) || \strlen($m[1]) > 7_000_000) {
            return $this->json(['error' => 'Bild fehlt oder ist zu groß'], 400);
        }
        try {
            $jobs = $this->ai->dayPlan($m[1], $name !== '' ? $name : 'Domi');
        } catch (\Throwable $e) {
            return $this->json(['error' => mb_substr($e->getMessage(), 0, 300)], 502);
        }
        foreach ($jobs as $i => $job) {
            $jobs[$i]['pid'] = $this->matchProject($job);
        }
        $this->dayPlan->save($user->getId(), $this->todayKey(), $jobs);

        return $this->json(['count' => \count($jobs)]);
    }

    #[Route(path: '/plan/{i}', name: 'wtl_today_plan_job', requirements: ['i' => '\d+'], methods: ['POST'])]
    public function planJob(Request $request, int $i): Response
    {
        $user = $this->getUser();
        if (!$this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('wtl_today');
        }
        $day = $this->todayKey();
        $plan = $this->dayPlan->get($user->getId(), $day);
        if (!isset($plan[$i])) {
            return $this->redirectToRoute('wtl_today');
        }
        $job = $plan[$i];
        switch ((string) $request->request->get('do')) {
            case 'del':
                unset($plan[$i]);
                break;
            case 'edit':
                foreach (['time' => 30, 'customer' => 100, 'address' => 120, 'city' => 60, 'phone' => 30, 'task' => 300, 'note' => 300] as $k => $len) {
                    $plan[$i][$k] = mb_substr(trim((string) $request->request->get($k)), 0, $len);
                }
                if (empty($job['pid'])) {
                    $plan[$i]['pid'] = $this->matchProject($plan[$i]);
                }
                break;
            case 'go':
                $pid = (int) ($job['pid'] ?? 0);
                if ($pid === 0 || $this->projectRepository->find($pid) === null) {
                    $name = trim((string) ($job['customer'] ?? '')) ?: trim((string) ($job['task'] ?? 'Baustelle'));
                    try {
                        $customer = $this->customerService->findCustomerByName($name);
                        if ($customer === null) {
                            $customer = $this->customerService->createNewCustomer($name);
                            $customer->setAddressLine1(($job['address'] ?? '') ?: null);
                            $customer->setCity(($job['city'] ?? '') ?: ((string) $this->kv->get($user->getId(), 'heft_ort', '') ?: null));
                            if (($job['phone'] ?? '') !== '') {
                                $customer->setMobile((string) $job['phone']);
                            }
                            $this->customerService->saveCustomer($customer);
                        }
                        $project = $this->projectService->findProjectByName($name, $customer);
                        if ($project === null) {
                            $project = $this->projectService->createNewProject($customer);
                            $project->setName($name);
                            $this->projectService->saveProject($project);
                        }
                        $pid = (int) $project->getId();
                        $this->addFlash('success', 'Baustelle „' . $name . '“ angelegt.');
                    } catch (\Throwable $e) {
                        $this->addFlash('error', 'Anlegen fehlgeschlagen: ' . $e->getMessage());

                        return $this->redirectToRoute('wtl_today');
                    }
                    $plan[$i]['pid'] = $pid;
                }
                $this->kv->set($user->getId(), 'today_site', $day . '|' . $pid);
                break;
        }
        $this->dayPlan->save($user->getId(), $day, array_values($plan));

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/plan/clear', name: 'wtl_today_plan_clear', methods: ['POST'])]
    public function planClear(Request $request): Response
    {
        if ($this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            $this->dayPlan->save($this->getUser()->getId(), $this->todayKey(), []);
        }

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/site', name: 'wtl_today_site', methods: ['POST'])]
    public function chooseSite(Request $request): Response
    {
        $user = $this->getUser();
        if ($this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            $pid = $request->request->getInt('project');
            $today = (new \DateTimeImmutable('today', new \DateTimeZone($user->getTimezone())))->format('Y-m-d');
            $this->kv->set($user->getId(), 'today_site', $pid > 0 ? $today . '|' . $pid : '');
        }

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/start/{id}', name: 'wtl_today_start', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function start(Request $request, int $id): Response
    {
        $user = $this->getUser();
        /** @var Timesheet|null $copy */
        $copy = $this->timesheetRepository->find($id);
        if ($copy === null || $copy->getUser()?->getId() !== $user->getId() || !$this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('wtl_today');
        }
        $timesheet = $this->timesheetService->createNewTimesheet($user, $request);
        $timesheet->setBegin(new \DateTime('now', new \DateTimeZone($user->getTimezone())));
        $timesheet->setEnd(null);
        $timesheet->setProject($copy->getProject());
        $timesheet->setActivity($copy->getActivity());
        try {
            $this->timesheetService->saveTimesheet($timesheet);
        } catch (ValidationFailedException $e) {
            $msgs = [];
            foreach ($e->getViolations() as $v) {
                $msgs[] = $v->getMessage();
            }
            $this->flashError('Konnte nicht starten: ' . implode(' ', $msgs));
        } catch (\Exception $e) {
            $this->flashError('Konnte nicht starten: ' . $e->getMessage());
        }

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/stop/{id}', name: 'wtl_today_stop', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function stop(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $ts = $this->timesheetRepository->find($id);
        if ($ts !== null && $ts->getUser()?->getId() === $user->getId() && $ts->isRunning() && $this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            try {
                $this->timesheetService->stopTimesheet($ts);
            } catch (\Exception $e) {
                $this->flashError('Konnte nicht stoppen: ' . $e->getMessage());
            }
        }

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/pack', name: 'wtl_today_pack', methods: ['POST'])]
    public function pack(Request $request): Response
    {
        $user = $this->getUser();
        if ($this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            $id = (int) $request->request->get('id');
            $action = (string) $request->request->get('action');
            if ($action === 'add') {
                foreach (preg_split('/\R/', (string) $request->request->get('text')) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $this->monteur->addPack($user->getId(), mb_substr(trim($line), 0, 300));
                    }
                }
            } elseif ($action === 'toggle') {
                $this->monteur->togglePack($user->getId(), $id);
            } elseif ($action === 'delete') {
                $this->trash->delete($user->getId(), 'Mitnehmen-Punkt gelöscht', [['kimai2_wtl_packlist', ['id' => $id]]]);
            }
        }

        return $this->redirectToRoute('wtl_today');
    }

    #[Route(path: '/feierabend', name: 'wtl_today_feierabend', methods: ['GET', 'POST'])]
    public function feierabend(Request $request): Response
    {
        $user = $this->getUser();
        $tz = new \DateTimeZone($user->getTimezone());
        $running = $this->timesheetRepository->getActiveEntries($user);
        $ts = $running[0] ?? null;
        $project = $ts?->getProject();

        $stamp = $this->settings->bool('today_stamp', false);
        if (!$stamp || $ts === null) {
            // Tagesabschluss ohne Stoppen: Baustelle = zuletzt heute eingetragen
            $ts = null;
            $todayEntries = $this->timesheetRepository->createQueryBuilder('t')->where('t.user = :u')->andWhere('t.date = :d')
                ->setParameter('u', $user->getId())->setParameter('d', (new \DateTimeImmutable('now', $tz))->format('Y-m-d'))
                ->orderBy('t.begin', 'DESC')->getQuery()->getResult();
            $absence = array_map(fn ($ids) => $ids['project'], $this->settings->getConfiguredAbsenceTypes());
            $project = null;
            foreach ($todayEntries as $t) {
                if ($t->getProject() !== null && !\in_array($t->getProject()->getId(), $absence, true)) {
                    $project = $t->getProject();
                    break;
                }
            }
        }

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('wtl_today', (string) $request->request->get('_token'))) {
            if ($ts !== null) {
                try {
                    $time = (string) $request->request->get('end');
                    if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
                        $end = (new \DateTime('now', $tz))->setTime((int) $m[1], (int) $m[2]);
                        if ($end <= $ts->getBegin()) {
                            $end = new \DateTime('now', $tz);
                        }
                        $ts->setEnd($end);
                        $brk = (string) $request->request->get('break');
                        if ($brk !== '' && preg_match('/^(\d+)$/', $brk)) {
                            $ts->setBreak((int) $brk * 60);
                        }
                        $this->timesheetService->updateTimesheet($ts);
                    } else {
                        $this->timesheetService->stopTimesheet($ts);
                    }
                } catch (\Exception $e) {
                    $this->flashError('Konnte nicht stoppen: ' . $e->getMessage());

                    return $this->redirectToRoute('wtl_today_feierabend');
                }
            }
            foreach ($request->request->all('done') as $tid) {
                $todo = $this->siteRepository->findTodo($user->getId(), (int) $tid);
                if ($todo !== null && $todo['done_at'] === null) {
                    $this->siteRepository->toggleTodo($user->getId(), (int) $tid);
                }
            }
            if ($project !== null) {
                foreach (preg_split('/\R/', (string) $request->request->get('todos')) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $this->siteRepository->addTodo($user->getId(), $project->getId(), mb_substr(trim($line), 0, 500));
                    }
                }
            }
            foreach (preg_split('/\R/', (string) $request->request->get('pack')) ?: [] as $line) {
                if (trim($line) !== '') {
                    $this->monteur->addPack($user->getId(), mb_substr(trim($line), 0, 300));
                }
            }
            if ($project !== null && $request->request->getBoolean('material')) {
                return $this->redirectToRoute('wtl_site_sheet_new', ['id' => $project->getId(), 'kind' => 'material']);
            }
            $this->addFlash('info', 'Schönen Feierabend! 🍺');

            return $this->redirectToRoute('wtl_today');
        }

        $now = new \DateTimeImmutable('now', $tz);
        $min = (int) $now->format('i');
        $rounded = $now->setTime((int) $now->format('H'), $min - $min % 5);

        return $this->render('@WorkTimeLite/feierabend.html.twig', [
            'ts' => $ts,
            'stamp' => $ts !== null,
            'project' => $project,
            'end' => $rounded->format('H:i'),
            'breakActive' => $this->systemConfiguration->isBreakTimeEnabled(),
            'todos' => $project !== null && $this->settings->bool('site_todos', true) ? $this->siteRepository->todos($user->getId(), $project->getId(), false) : [],
            'usePack' => $this->settings->bool('site_packlist', true),
        ]);
    }
}
