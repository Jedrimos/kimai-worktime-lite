<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use App\Repository\ProjectRepository;
use App\Repository\Query\ProjectQuery;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Eine Suche über alles: Baustellen, Zettel-Positionen, Restarbeiten, Stromkreise, Fotos, Werkzeug, Wissen.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SearchController extends AbstractController
{
    public function __construct(
        private readonly Connection $db,
        private readonly ProjectRepository $projectRepository,
    )
    {
    }

    private function tableExists(string $t): bool
    {
        return (bool) $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
    }

    #[Route(path: '/search', name: 'wtl_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $user = $this->getUser();
        $q = trim((string) $request->query->get('q'));
        $results = [];
        $projects = [];
        $pq = new ProjectQuery();
        $pq->setCurrentUser($user);
        $pq->setPageSize(1000);
        foreach ($this->projectRepository->getProjectsForQuery($pq) as $p) {
            $projects[$p->getId()] = $p;
        }

        if (mb_strlen($q) >= 2) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $uid = $user->getId();
            $lq = mb_strtolower($q);

            foreach ($projects as $p) {
                $hay = mb_strtolower($p->getName() . ' ' . ($p->getCustomer()?->getName() ?? '') . ' ' . ($p->getComment() ?? '') . ' ' . ($p->getOrderNumber() ?? ''));
                if (str_contains($hay, $lq)) {
                    $results['Baustellen'][] = ['title' => $p->getName(), 'sub' => $p->getCustomer()?->getName(), 'url' => $this->generateUrl('wtl_site_project', ['id' => $p->getId()]), 'icon' => 'fa-hard-hat'];
                }
            }
            if ($this->tableExists('kimai2_wtl_site_items')) {
                $rows = $this->db->fetchAllAssociative('SELECT i.id, i.sheet_id, i.project_id, i.kind, i.text, i.quantity, i.unit, i.item_date, i.supplier, s.title FROM kimai2_wtl_site_items i LEFT JOIN kimai2_wtl_site_sheets s ON s.id = i.sheet_id WHERE i.user_id = ? AND (i.text LIKE ? OR i.room LIKE ? OR i.supplier LIKE ? OR s.title LIKE ?) ORDER BY i.item_date DESC LIMIT 40', [$uid, $like, $like, $like, $like]);
                foreach ($rows as $r) {
                    if (!isset($projects[(int) $r['project_id']])) {
                        continue;
                    }
                    $kind = ['aufmass' => 'Aufmaß', 'material' => 'Material', 'notiz' => 'Notiz'][$r['kind']] ?? $r['kind'];
                    $qty = $r['quantity'] !== null ? rtrim(rtrim(number_format((float) $r['quantity'], 3, ',', ''), '0'), ',') . ' ' . $r['unit'] . ' ' : '';
                    $results['Zettel'][] = ['title' => $qty . $r['text'], 'sub' => $kind . ' · ' . $projects[(int) $r['project_id']]->getName() . ' · ' . date('d.m.Y', strtotime((string) $r['item_date'])) . ($r['supplier'] ? ' · ' . $r['supplier'] : ''), 'url' => $r['sheet_id'] ? $this->generateUrl('wtl_site_sheet', ['sid' => $r['sheet_id']]) : $this->generateUrl('wtl_site_project', ['id' => $r['project_id']]), 'icon' => $r['kind'] === 'material' ? 'fa-boxes' : ($r['kind'] === 'notiz' ? 'fa-sticky-note' : 'fa-ruler-combined')];
                }
            }
            if ($this->tableExists('kimai2_wtl_site_todos')) {
                foreach ($this->db->fetchAllAssociative('SELECT project_id, text, done_at FROM kimai2_wtl_site_todos WHERE user_id = ? AND text LIKE ? ORDER BY done_at IS NOT NULL, id DESC LIMIT 20', [$uid, $like]) as $r) {
                    if (isset($projects[(int) $r['project_id']])) {
                        $results['Restarbeiten'][] = ['title' => $r['text'], 'sub' => $projects[(int) $r['project_id']]->getName() . ($r['done_at'] ? ' · erledigt' : ''), 'url' => $this->generateUrl('wtl_site_project', ['id' => $r['project_id']]), 'icon' => 'fa-tasks'];
                    }
                }
            }
            if ($this->tableExists('kimai2_wtl_circuits')) {
                foreach ($this->db->fetchAllAssociative('SELECT project_id, board, pos, device, description, cable FROM kimai2_wtl_circuits WHERE user_id = ? AND (description LIKE ? OR device LIKE ? OR cable LIKE ? OR board LIKE ?) LIMIT 20', [$uid, $like, $like, $like, $like]) as $r) {
                    if (isset($projects[(int) $r['project_id']])) {
                        $results['Stromkreise'][] = ['title' => trim($r['pos'] . ' ' . $r['description']), 'sub' => trim($r['board'] . ' · ' . $r['device'] . ' · ' . $r['cable'], ' ·') . ' · ' . $projects[(int) $r['project_id']]->getName(), 'url' => $this->generateUrl('wtl_site_circuits', ['id' => $r['project_id']]), 'icon' => 'fa-th'];
                    }
                }
            }
            if ($this->tableExists('kimai2_wtl_site_photos')) {
                foreach ($this->db->fetchAllAssociative('SELECT id, project_id, comment, meter_no, reading, created_at FROM kimai2_wtl_site_photos WHERE user_id = ? AND (comment LIKE ? OR meter_no LIKE ? OR reading LIKE ?) LIMIT 20', [$uid, $like, $like, $like]) as $r) {
                    if (isset($projects[(int) $r['project_id']])) {
                        $results['Fotos'][] = ['title' => trim(($r['meter_no'] ? $r['meter_no'] . ' ' : '') . ($r['comment'] ?? '')), 'sub' => $projects[(int) $r['project_id']]->getName() . ' · ' . date('d.m.Y', strtotime((string) $r['created_at'])), 'url' => $this->generateUrl('wtl_site_photos', ['id' => $r['project_id']]), 'icon' => 'fa-camera', 'img' => $this->generateUrl('wtl_site_photo', ['pid' => $r['id']])];
                    }
                }
            }
            if ($this->tableExists('kimai2_wtl_tools')) {
                foreach ($this->db->fetchAllAssociative('SELECT name, location FROM kimai2_wtl_tools WHERE user_id = ? AND (name LIKE ? OR location LIKE ?) LIMIT 10', [$uid, $like, $like]) as $r) {
                    $results['Werkzeug'][] = ['title' => $r['name'], 'sub' => 'liegt: ' . ($r['location'] ?: 'unbekannt'), 'url' => $this->generateUrl('wtl_tools'), 'icon' => 'fa-tools'];
                }
            }
            if ($this->tableExists('kimai2_wtl_maint')) {
                foreach ($this->db->fetchAllAssociative('SELECT customer_id, title, next_date, note FROM kimai2_wtl_maint WHERE user_id = ? AND (title LIKE ? OR note LIKE ?) LIMIT 10', [$uid, $like, $like]) as $r) {
                    $results['Wartung'][] = ['title' => $r['title'], 'sub' => $r['next_date'] ? 'fällig ' . date('d.m.Y', strtotime((string) $r['next_date'])) : '', 'url' => $this->generateUrl('wtl_maint', ['customer' => $r['customer_id']]), 'icon' => 'fa-calendar-check'];
                }
            }
            if ($this->tableExists('kimai2_wtl_knowledge')) {
                foreach ($this->db->fetchAllAssociative('SELECT id, title, category FROM kimai2_wtl_knowledge WHERE (user_id = ? OR shared = 1) AND (title LIKE ? OR body LIKE ? OR tags LIKE ?) LIMIT 15', [$uid, $like, $like, $like]) as $r) {
                    $results['Wissen'][] = ['title' => $r['title'], 'sub' => $r['category'], 'url' => $this->generateUrl('wtl_knowledge_view', ['id' => $r['id']]), 'icon' => 'fa-book'];
                }
            }
        }

        return $this->render('@WorkTimeLite/search.html.twig', ['q' => $q, 'results' => $results, 'count' => array_sum(array_map('count', $results))]);
    }
}
