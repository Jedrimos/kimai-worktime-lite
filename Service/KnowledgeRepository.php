<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Doctrine\DBAL\Connection;

final class KnowledgeRepository
{
    public const TABLE = 'kimai2_wtl_knowledge';
    public const CATEGORIES = ['Anschluss', 'Gerät', 'Norm', 'Kunde', 'Trick', 'Grundwissen'];
    private bool $ready = false;

    public function __construct(private readonly Connection $db, private readonly BusinessRepository $kv)
    {
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, shared TINYINT(1) NOT NULL DEFAULT 0,
            title VARCHAR(200) NOT NULL, category VARCHAR(50) DEFAULT NULL, tags VARCHAR(255) DEFAULT NULL, body TEXT DEFAULT NULL,
            image VARCHAR(64) DEFAULT NULL, pinned TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            INDEX wtl_kn_user (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->ready = true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(int $userId, ?string $category = null, string $q = ''): array
    {
        $this->ensure();
        $this->seed($userId);
        $sql = 'SELECT * FROM ' . self::TABLE . ' WHERE (user_id = ? OR shared = 1)';
        $p = [$userId];
        if ($category !== null && $category !== '') {
            $sql .= ' AND category = ?';
            $p[] = $category;
        }
        if ($q !== '') {
            $sql .= ' AND (title LIKE ? OR body LIKE ? OR tags LIKE ?)';
            array_push($p, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
        }

        return $this->db->fetchAllAssociative($sql . ' ORDER BY pinned DESC, updated_at DESC', $p);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $userId, int $id): ?array
    {
        $this->ensure();
        $r = $this->db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ? AND (user_id = ? OR shared = 1)', [$id, $userId]);

        return $r === false ? null : $r;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(int $userId, ?int $id, array $data): int
    {
        $this->ensure();
        $now = date('Y-m-d H:i:s');
        if ($id !== null) {
            $this->db->update(self::TABLE, $data + ['updated_at' => $now], ['id' => $id, 'user_id' => $userId]);

            return $id;
        }
        $this->db->insert(self::TABLE, $data + ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);

        return (int) $this->db->lastInsertId();
    }

    private function seed(int $userId): void
    {
        $key = 'wtl_kn_seeded';
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE user_id = ?', [$userId]) > 0) {
            return;
        }
        if ($this->kv->get($userId, $key) !== null) {
            return;
        }
        $entries = [
            ['Aderfarben (DIN EN 60445)', "L1 braun · L2 schwarz · L3 grau\nN blau\nPE grün-gelb\n\nAlte Anlagen (vor 2006): L oft schwarz/braun, N blau, PE grün-gelb – ganz alt (vor 1965): PEN/Nullleiter grau, Schutzleiter rot. Immer messen!", 'Farben, Leiter, Kennzeichnung'],
            ['Abschaltzeiten TN-System (VDE 0100-410)', "Endstromkreise mit Steckdosen ≤ 63 A und fest angeschlossene ≤ 32 A: 0,4 s (230 V)\nVerteilerstromkreise und größer: 5 s\n\nZs max (vereinfacht, ⅔-Regel): 2/3 · 230 V / Ia\nIa: B = 5·In, C = 10·In, D = 20·In\nB16 → Zs ≤ 1,92 Ω", 'Zs, Schleifenimpedanz, Abschaltbedingung'],
            ['Bad – Schutzbereiche (VDE 0100-701)', "Bereich 0: Innenraum Wanne/Dusche – IPX7, nur SELV ≤ 12 V AC\nBereich 1: über Wanne/Dusche bis 2,25 m – mind. IPX4 (IPX5 bei Strahlwasser)\nBereich 2: 60 cm um Bereich 1 – mind. IPX4\n\nAlle Stromkreise im Bad über RCD ≤ 30 mA. Steckdosen erst außerhalb Bereich 2 (60 cm).", 'Badezimmer, IP, RCD'],
            ['Installationszonen (DIN 18015-3)', "Waagerecht: 15–45 cm unter der Decke (ZW-o) und 15–45 cm über dem Fußboden (ZW-u), in Räumen mit Arbeitsflächen zusätzlich 90–120 cm (ZW-m)\nSenkrecht: 10–30 cm neben Rohbaukanten, Türen und Fenstern (ZS-t / ZS-f / ZS-e)\nSchalter vorzugsweise 105 cm, Steckdosen 30 cm über FFB.", 'Leitungsführung, Unterputz, Zonen'],
            ['IP-Schutzarten', "1. Ziffer Fremdkörper: 2 = Finger, 4 = > 1 mm, 5 = staubgeschützt, 6 = staubdicht\n2. Ziffer Wasser: 4 = Spritzwasser, 5 = Strahlwasser, 6 = starkes Strahlwasser, 7 = zeitweiliges Untertauchen, 8 = dauerndes Untertauchen\n\nBeispiele: Außen-Steckdose IP44, Feuchtraum IP54/IP55, Bad Bereich 1 IPX4.", 'IP44, IP65, Feuchtraum'],
        ];
        foreach ($entries as [$t, $b, $tags]) {
            $this->save($userId, null, ['title' => $t, 'body' => $b, 'tags' => $tags, 'category' => 'Grundwissen']);
        }
        $this->kv->set($userId, $key, '1');
    }
}
