<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

/**
 * Elektro-Berechnungen (vereinfacht) – Grundlage für Stromkreisliste, Prüfprotokoll und Rechner.
 * Belastbarkeit Cu/PVC 30 °C nach DIN VDE 0298-4 / IEC 60364-5-52 ohne Häufung und Temperaturfaktor.
 */
final class Electro
{
    public const QS = [1.5, 2.5, 4, 6, 10, 16, 25, 35];
    public const LSS = [6, 10, 13, 16, 20, 25, 32, 40, 50, 63];
    public const VERLEGEARTEN = ['B1' => 'B1 – im Rohr in der Wand', 'B2' => 'B2 – Kabelkanal / Rohr auf Wand', 'C' => 'C – direkt auf/in der Wand (NYM)', 'E' => 'E – frei in Luft / Kabelrinne'];

    /** 2 belastete Adern (1-phasig) */
    private const IZ2 = [
        '1.5' => ['B1' => 17.5, 'B2' => 16.5, 'C' => 19.5, 'E' => 22],
        '2.5' => ['B1' => 24, 'B2' => 23, 'C' => 27, 'E' => 30],
        '4' => ['B1' => 32, 'B2' => 30, 'C' => 36, 'E' => 40],
        '6' => ['B1' => 41, 'B2' => 38, 'C' => 46, 'E' => 51],
        '10' => ['B1' => 57, 'B2' => 52, 'C' => 63, 'E' => 70],
        '16' => ['B1' => 76, 'B2' => 69, 'C' => 85, 'E' => 94],
        '25' => ['B1' => 101, 'B2' => 90, 'C' => 112, 'E' => 119],
        '35' => ['B1' => 125, 'B2' => 111, 'C' => 138, 'E' => 148],
    ];

    /** 3 belastete Adern (Drehstrom) */
    private const IZ3 = [
        '1.5' => ['B1' => 15.5, 'B2' => 15, 'C' => 17.5, 'E' => 18.5],
        '2.5' => ['B1' => 21, 'B2' => 20, 'C' => 24, 'E' => 25],
        '4' => ['B1' => 28, 'B2' => 27, 'C' => 32, 'E' => 34],
        '6' => ['B1' => 36, 'B2' => 34, 'C' => 41, 'E' => 43],
        '10' => ['B1' => 50, 'B2' => 46, 'C' => 57, 'E' => 60],
        '16' => ['B1' => 68, 'B2' => 62, 'C' => 76, 'E' => 80],
        '25' => ['B1' => 89, 'B2' => 80, 'C' => 96, 'E' => 101],
        '35' => ['B1' => 110, 'B2' => 99, 'C' => 119, 'E' => 126],
    ];

    /**
     * "B16", "C32 3-pol", "FI/LS B16 0,03" → Charakteristik, Nennstrom, Polzahl, FI?
     *
     * @return array{char: ?string, in: ?float, poles: int, rcd: bool}|null
     */
    public static function parseDevice(?string $device): ?array
    {
        $d = mb_strtoupper(trim((string) $device));
        if ($d === '') {
            return null;
        }
        $rcd = str_contains($d, 'FI') || str_contains($d, 'RCD') || str_contains($d, 'RCBO');
        $char = null;
        $in = null;
        if (preg_match('/\b([BCDK])\s?(\d{1,3})\b/', $d, $m)) {
            $char = $m[1];
            $in = (float) $m[2];
        }
        $poles = preg_match('/\b3[- ]?(POL|P)\b|3P\b|3-POL/', $d) ? 3 : 1;

        return ['char' => $char, 'in' => $in, 'poles' => $poles, 'rcd' => $rcd];
    }

    /**
     * "NYM-J 3x1,5" → Adern 3, Querschnitt 1.5
     *
     * @return array{cores: int, qs: float}|null
     */
    public static function parseCable(?string $cable): ?array
    {
        if (preg_match('/(\d{1,2})\s*[x×]\s*(\d{1,3}(?:[.,]\d)?)/i', (string) $cable, $m)) {
            return ['cores' => (int) $m[1], 'qs' => (float) str_replace(',', '.', $m[2])];
        }

        return null;
    }

    public static function iz(float $qs, int $phases, string $verlegeart = 'C'): ?float
    {
        $t = $phases === 3 ? self::IZ3 : self::IZ2;
        $k = rtrim(rtrim(number_format($qs, 1, '.', ''), '0'), '.');

        return $t[$k][$verlegeart] ?? null;
    }

    /** Spannungsfall in % (Cu, cos φ = 1) */
    public static function voltageDrop(float $current, float $length, float $qs, int $phases): float
    {
        $kappa = 56.0;
        $u = $phases === 3 ? 400.0 : 230.0;
        $du = ($phases === 3 ? sqrt(3) : 2) * $current * $length / ($kappa * $qs);

        return $du / $u * 100;
    }

    /** Größte Länge bei ΔU ≤ $maxPct */
    public static function maxLength(float $current, float $qs, int $phases, float $maxPct = 3.0): float
    {
        $u = $phases === 3 ? 400.0 : 230.0;

        return ($maxPct / 100 * $u) * 56.0 * $qs / (($phases === 3 ? sqrt(3) : 2) * $current);
    }

    /** Abschaltbedingung: Zs max = 2/3 · U0 / Ia (Ia = 5·In bei B, 10·In bei C, 20·In bei D/K) */
    public static function zsMax(?string $device, bool $twoThirds = true): ?float
    {
        $p = self::parseDevice($device);
        if ($p === null || $p['in'] === null || $p['char'] === null) {
            return null;
        }
        $factor = match ($p['char']) { 'B' => 5, 'C' => 10, default => 20 };
        $zs = 230.0 / ($factor * $p['in']);

        return $twoThirds ? $zs * 2 / 3 : $zs;
    }

    /** Größter LSS, der zum Querschnitt passt (In ≤ Iz) */
    public static function recommendBreaker(float $qs, int $phases, string $verlegeart = 'C'): ?int
    {
        $iz = self::iz($qs, $phases, $verlegeart);
        if ($iz === null) {
            return null;
        }
        $best = null;
        foreach (self::LSS as $in) {
            if ($in <= $iz) {
                $best = $in;
            }
        }

        return $best;
    }

    /**
     * Prüft einen Stromkreis: Schutzorgan ↔ Leitung ↔ Länge.
     *
     * @return array{status: string, notes: array<int, string>, iz: ?float, du: ?float, recommend: ?string}
     */
    public static function checkCircuit(?string $device, ?string $cable, ?float $length, string $verlegeart = 'C'): array
    {
        $d = self::parseDevice($device);
        $c = self::parseCable($cable);
        $notes = [];
        $status = 'ok';
        $iz = null;
        $du = null;
        $recommend = null;
        if ($c === null) {
            return ['status' => 'unknown', 'notes' => [], 'iz' => null, 'du' => null, 'recommend' => null];
        }
        $phases = ($d['poles'] ?? 1) === 3 || $c['cores'] >= 5 ? 3 : 1;
        $iz = self::iz($c['qs'], $phases, $verlegeart);
        $rb = self::recommendBreaker($c['qs'], $phases, $verlegeart);
        if ($rb !== null) {
            $recommend = 'B' . $rb . ($phases === 3 ? ' 3-pol.' : '');
        }
        if ($d !== null && $d['in'] !== null && $iz !== null && $d['in'] > $iz) {
            $status = 'fail';
            $notes[] = \sprintf('%s A > Iz %s A – Leitung zu schwach', self::n($d['in']), self::n($iz));
        }
        if ($d !== null && $d['in'] !== null && $length !== null && $length > 0) {
            $du = self::voltageDrop($d['in'], $length, $c['qs'], $phases);
            if ($du > 3) {
                $status = $status === 'fail' ? 'fail' : 'warn';
                $notes[] = \sprintf('ΔU %s %% > 3 %%', self::n(round($du, 1)));
            }
        }

        return ['status' => $status, 'notes' => $notes, 'iz' => $iz, 'du' => $du, 'recommend' => $recommend];
    }

    public static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }
}
