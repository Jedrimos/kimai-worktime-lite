<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Verteilerplaner: ein Datensatz pro Verteiler (HV, UV EG …) mit Kabeln, Sicherungen, FIs und berechnetem Plan als JSON.
 */
final class BoardRepository
{
    public const TABLE = 'kimai2_wtl_boards';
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
            id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, project_id INT NOT NULL, name VARCHAR(100) NOT NULL,
            data_json MEDIUMTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            INDEX wtl_boards_user_project (user_id, project_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->ready = true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forProject(int $userId, int $projectId): array
    {
        $this->ensure();

        return $this->db->fetchAllAssociative('SELECT id, name, updated_at, data_json FROM ' . self::TABLE . ' WHERE user_id = ? AND project_id = ? ORDER BY name', [$userId, $projectId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $userId, int $id): ?array
    {
        $this->ensure();
        $r = $this->db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE user_id = ? AND id = ?', [$userId, $id]);
        if ($r === false) {
            return null;
        }
        $r['data'] = json_decode((string) $r['data_json'], true) ?: [];

        return $r;
    }

    public function create(int $userId, int $projectId, string $name): int
    {
        $this->ensure();
        $now = date('Y-m-d H:i:s');
        $this->db->insert(self::TABLE, ['user_id' => $userId, 'project_id' => $projectId, 'name' => mb_substr($name, 0, 100), 'data_json' => null, 'created_at' => $now, 'updated_at' => $now]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(int $userId, int $id, string $name, array $data): void
    {
        $this->ensure();
        $this->db->update(self::TABLE, ['name' => mb_substr($name, 0, 100), 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id, 'user_id' => $userId]);
    }
}
