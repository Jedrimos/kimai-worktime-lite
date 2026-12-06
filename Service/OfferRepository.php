<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Preisliste (pro Benutzer) und erstellte Angebote (nur Gewerbe-Modus).
 */
final class OfferRepository
{
    public const PRICES = 'kimai2_wtl_prices';
    public const OFFERS = 'kimai2_wtl_offers';
    private bool $ready = false;

    public function __construct(private readonly Connection $db)
    {
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $o = ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::PRICES . ' (user_id INT NOT NULL, name VARCHAR(190) NOT NULL, unit VARCHAR(20) DEFAULT NULL, price DECIMAL(12,2) NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(user_id, name))' . $o);
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::OFFERS . ' (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, project_id INT NOT NULL, sheet_id INT DEFAULT NULL, number VARCHAR(40) NOT NULL, offer_date DATE NOT NULL, total DECIMAL(12,2) NOT NULL, data_json LONGTEXT NOT NULL, created_at DATETIME NOT NULL, INDEX wtl_off_user (user_id, project_id), PRIMARY KEY(id))' . $o);
        $this->ready = true;
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? ''));
    }

    /**
     * @return array<string, array{name: string, unit: ?string, price: float}>
     */
    public function prices(int $userId): array
    {
        $this->ensure();
        $out = [];
        foreach ($this->db->fetchAllAssociative('SELECT name, unit, price FROM ' . self::PRICES . ' WHERE user_id = ? ORDER BY name', [$userId]) as $r) {
            $out[self::key((string) $r['name'])] = ['name' => (string) $r['name'], 'unit' => $r['unit'], 'price' => (float) $r['price']];
        }

        return $out;
    }

    public function setPrice(int $userId, string $name, ?string $unit, float $price): void
    {
        $this->ensure();
        $name = mb_substr(trim($name), 0, 190);
        if ($name === '') {
            return;
        }
        $this->db->executeStatement('INSERT INTO ' . self::PRICES . ' (user_id, name, unit, price, updated_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE unit = VALUES(unit), price = VALUES(price), updated_at = VALUES(updated_at)', [$userId, $name, $unit, $price, date('Y-m-d H:i:s')]);
    }

    public function deletePrice(int $userId, string $name): void
    {
        $this->ensure();
        $this->db->executeStatement('DELETE FROM ' . self::PRICES . ' WHERE user_id = ? AND name = ?', [$userId, $name]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function saveOffer(int $userId, int $projectId, ?int $sheetId, string $number, string $date, float $total, array $data): int
    {
        $this->ensure();
        $this->db->insert(self::OFFERS, ['user_id' => $userId, 'project_id' => $projectId, 'sheet_id' => $sheetId, 'number' => $number, 'offer_date' => $date, 'total' => $total, 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'created_at' => date('Y-m-d H:i:s')]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function offers(int $userId, int $projectId): array
    {
        $this->ensure();

        return $this->db->fetchAllAssociative('SELECT id, number, offer_date, total, sheet_id FROM ' . self::OFFERS . ' WHERE user_id = ? AND project_id = ? ORDER BY id DESC', [$userId, $projectId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function offer(int $userId, int $id): ?array
    {
        $this->ensure();
        $r = $this->db->fetchAssociative('SELECT * FROM ' . self::OFFERS . ' WHERE user_id = ? AND id = ?', [$userId, $id]);
        if ($r === false) {
            return null;
        }
        $r['data'] = json_decode((string) $r['data_json'], true) ?: [];

        return $r;
    }
}
