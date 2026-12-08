<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Tagesplan pro Benutzer und Tag (z. B. aus dem Foto vom Auftragsheft).
 */
final class DayPlanRepository
{
    public const TABLE = 'kimai2_wtl_dayplan';
    public const REPORTS = 'kimai2_wtl_report_edit';
    private bool $ready = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (user_id INT NOT NULL, day DATE NOT NULL, data MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(user_id, day)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::REPORTS . ' (user_id INT NOT NULL, day DATE NOT NULL, project_id INT NOT NULL, data TEXT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(user_id, day, project_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->ready = true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get(int $userId, string $day): array
    {
        $this->ensure();
        $raw = $this->connection->fetchOne('SELECT data FROM ' . self::TABLE . ' WHERE user_id = ? AND day = ?', [$userId, $day]);
        $l = \is_string($raw) ? json_decode($raw, true) : null;

        return \is_array($l) ? array_values($l) : [];
    }

    /**
     * @param array<int, array<string, mixed>> $jobs
     */
    public function save(int $userId, string $day, array $jobs): void
    {
        $this->ensure();
        if ($jobs === []) {
            $this->connection->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE user_id = ? AND day = ?', [$userId, $day]);

            return;
        }
        $this->connection->executeStatement('REPLACE INTO ' . self::TABLE . ' (user_id, day, data, updated_at) VALUES (?, ?, ?, NOW())', [$userId, $day, json_encode(array_values($jobs), JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * Geprüfte/geänderte Baustellenberichte eines Tages.
     *
     * @return array<int, array<string, mixed>> project_id => Felder
     */
    public function reports(int $userId, string $day): array
    {
        $this->ensure();
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT project_id, data FROM ' . self::REPORTS . ' WHERE user_id = ? AND day = ?', [$userId, $day]) as $r) {
            $d = json_decode((string) $r['data'], true);
            if (\is_array($d)) {
                $out[(int) $r['project_id']] = $d;
            }
        }

        return $out;
    }

    /**
     * @return array<string, true> 'Y-m-d|pid' => true
     */
    public function reportKeys(int $userId, string $from, string $to): array
    {
        $this->ensure();
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT day, project_id FROM ' . self::REPORTS . ' WHERE user_id = ? AND day >= ? AND day < ?', [$userId, $from, $to]) as $r) {
            $out[$r['day'] . '|' . $r['project_id']] = true;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function saveReport(int $userId, string $day, int $projectId, array $data): void
    {
        $this->ensure();
        $this->connection->executeStatement('REPLACE INTO ' . self::REPORTS . ' (user_id, day, project_id, data, updated_at) VALUES (?, ?, ?, ?, NOW())', [$userId, $day, $projectId, json_encode($data, JSON_UNESCAPED_UNICODE)]);
    }
}
