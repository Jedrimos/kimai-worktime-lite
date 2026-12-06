<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Papierkorb mit "Rückgängig": gelöschte Zeilen werden kurz aufgehoben und lassen sich wiederherstellen.
 * Dateien (Fotos, Belege) werden erst beim Aufräumen nach 2 Tagen wirklich gelöscht.
 */
final class Trash
{
    private const TABLE = 'kimai2_wtl_trash';
    private const ALLOWED = ['kimai2_wtl_site_items', 'kimai2_wtl_site_sheets', 'kimai2_wtl_site_todos', 'kimai2_wtl_site_photos', 'kimai2_wtl_circuits', 'kimai2_wtl_tools', 'kimai2_wtl_stock', 'kimai2_wtl_packlist', 'kimai2_wtl_biz_entries', 'kimai2_wtl_maint', 'kimai2_wtl_knowledge', 'kimai2_wtl_tests', 'kimai2_wtl_boards'];
    private bool $ready = false;

    public function __construct(private readonly Connection $db, private readonly RequestStack $requestStack)
    {
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, label VARCHAR(200) NOT NULL, payload MEDIUMTEXT NOT NULL, files TEXT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX wtl_trash_user (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->ready = true;
    }

    /**
     * Löscht Zeilen (WHERE user_id = ? AND <where>) und merkt sie sich. Gibt die Anzahl zurück.
     *
     * @param array<int, array{0: string, 1: array<string, mixed>}> $targets Liste von [Tabelle, Bedingung]
     * @param array<int, string> $files Dateien, die nach Ablauf gelöscht werden
     */
    public function delete(int $userId, string $label, array $targets, array $files = []): int
    {
        $this->ensure();
        $this->purge();
        $payload = [];
        $count = 0;
        foreach ($targets as [$table, $where]) {
            if (!\in_array($table, self::ALLOWED, true)) {
                continue;
            }
            $where['user_id'] = $userId;
            $cond = implode(' AND ', array_map(fn ($k) => $k . ' = ?', array_keys($where)));
            $rows = $this->db->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE ' . $cond, array_values($where));
            foreach ($rows as $r) {
                $payload[] = [$table, $r];
            }
            $count += $this->db->executeStatement('DELETE FROM ' . $table . ' WHERE ' . $cond, array_values($where));
        }
        if ($payload !== []) {
            $this->db->insert(self::TABLE, ['user_id' => $userId, 'label' => mb_substr($label, 0, 200), 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'files' => $files !== [] ? json_encode($files) : null, 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
            $id = (int) $this->db->lastInsertId();
            $session = $this->requestStack->getSession();
            $session->set('wtl_undo', ['id' => $id, 'label' => $label, 't' => time()]);
        }

        return $count;
    }

    public function restore(int $userId, int $id): ?string
    {
        $this->ensure();
        $row = $this->db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === false) {
            return null;
        }
        // Eltern (Zettel) vor Kindern (Positionen) wiederherstellen
        $payload = json_decode((string) $row['payload'], true) ?: [];
        usort($payload, fn ($a, $b) => ($a[0] === 'kimai2_wtl_site_sheets' ? 0 : 1) <=> ($b[0] === 'kimai2_wtl_site_sheets' ? 0 : 1));
        foreach ($payload as [$table, $data]) {
            if (\in_array($table, self::ALLOWED, true) && (int) ($data['user_id'] ?? 0) === $userId) {
                $this->db->insert($table, $data);
            }
        }
        $this->db->delete(self::TABLE, ['id' => $id]);

        return (string) $row['label'];
    }

    /** Einträge älter als 2 Tage endgültig löschen (inkl. Dateien) */
    private function purge(): void
    {
        foreach ($this->db->fetchAllAssociative('SELECT id, files FROM ' . self::TABLE . ' WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)') as $r) {
            foreach (json_decode((string) $r['files'], true) ?: [] as $f) {
                if (\is_string($f) && str_contains($f, '/var/data/wtl_') && is_file($f)) {
                    @unlink($f);
                }
            }
            $this->db->delete(self::TABLE, ['id' => $r['id']]);
        }
    }
}
