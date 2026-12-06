<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Wiederkehrende Prüfungen/Wartungen pro Kunde (E-Check, RCD-Test, Wallbox, Rauchmelder …).
 */
final class MaintRepository
{
    public const TABLE = 'kimai2_wtl_maint';
    public const PRESETS = [
        'E-Check / Wiederholungsprüfung' => 48,
        'RCD-Prüftaste (Kunde erinnern)' => 6,
        'Ortsveränderliche Geräte (DGUV V3)' => 12,
        'Wallbox-Prüfung' => 12,
        'Rauchwarnmelder' => 12,
        'Blitzschutz' => 24,
        'PV-Anlage Sichtprüfung' => 24,
    ];
    private bool $ready = false;

    public function __construct(private readonly Connection $db)
    {
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, customer_id INT NOT NULL, project_id INT DEFAULT NULL,
            title VARCHAR(150) NOT NULL, interval_months INT NOT NULL DEFAULT 12, last_date DATE DEFAULT NULL, next_date DATE DEFAULT NULL,
            note VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL,
            INDEX wtl_maint_user (user_id, next_date), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->ready = true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(int $userId, ?int $customerId = null): array
    {
        $this->ensure();
        $sql = 'SELECT * FROM ' . self::TABLE . ' WHERE user_id = ?';
        $p = [$userId];
        if ($customerId !== null) {
            $sql .= ' AND customer_id = ?';
            $p[] = $customerId;
        }

        return $this->db->fetchAllAssociative($sql . ' ORDER BY next_date IS NULL, next_date, title', $p);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function due(int $userId, int $days = 30): array
    {
        $this->ensure();

        return $this->db->fetchAllAssociative('SELECT * FROM ' . self::TABLE . ' WHERE user_id = ? AND next_date IS NOT NULL AND next_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY) ORDER BY next_date', [$userId, $days]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $userId, int $id): ?array
    {
        $this->ensure();
        $r = $this->db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE user_id = ? AND id = ?', [$userId, $id]);

        return $r === false ? null : $r;
    }

    private static function next(?string $last, int $months): ?string
    {
        if ($last === null || $last === '') {
            return null;
        }

        return (new \DateTimeImmutable($last))->modify('+' . max(1, $months) . ' months')->format('Y-m-d');
    }

    public function save(int $userId, ?int $id, int $customerId, ?int $projectId, string $title, int $months, ?string $last, ?string $next, ?string $note): void
    {
        $this->ensure();
        $next = $next ?: self::next($last, $months);
        $data = ['customer_id' => $customerId, 'project_id' => $projectId, 'title' => mb_substr($title, 0, 150), 'interval_months' => max(1, $months), 'last_date' => $last ?: null, 'next_date' => $next, 'note' => $note !== null ? mb_substr($note, 0, 500) : null];
        if ($id !== null && $this->find($userId, $id) !== null) {
            $this->db->update(self::TABLE, $data, ['id' => $id, 'user_id' => $userId]);
        } else {
            $this->db->insert(self::TABLE, $data + ['user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        }
    }

    public function done(int $userId, int $id, string $date): void
    {
        if (($m = $this->find($userId, $id)) === null) {
            return;
        }
        $this->db->update(self::TABLE, ['last_date' => $date, 'next_date' => self::next($date, (int) $m['interval_months'])], ['id' => $id, 'user_id' => $userId]);
    }
}
