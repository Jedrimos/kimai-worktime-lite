<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

/**
 * Ordnet Stromkreise nach FI-Gruppen: Q1 = FI, darunter 1F1, 1F2 …; FI/LS bekommen ein eigenes Q.
 * Versteht auch Q1F1 und reine F-Nummern.
 */
final class CircuitLayout
{
    public static function isFi(?string $device): bool
    {
        return (bool) preg_match('/^\s*(FI|RCD|RCCB)\b/i', (string) $device) && !self::isFiLs($device);
    }

    public static function isFiLs(?string $device): bool
    {
        return (bool) preg_match('/FI\s*\/\s*LS|RCBO|FILS/i', (string) $device);
    }

    /**
     * @return array{type: string, q: ?int, n: int}  type: q (FI-Kopf), child (unter FI q), loose
     */
    public static function parse(?string $pos): array
    {
        $p = strtoupper(str_replace([' ', '-'], '', (string) $pos));
        if (preg_match('/^Q(\d+)$/', $p, $m)) {
            return ['type' => 'q', 'q' => (int) $m[1], 'n' => 0];
        }
        if (preg_match('/^(?:Q)?(\d+)F(\d+)$/', $p, $m)) {
            return ['type' => 'child', 'q' => (int) $m[1], 'n' => (int) $m[2]];
        }
        if (preg_match('/^F?(\d+)$/', $p, $m)) {
            return ['type' => 'loose', 'q' => null, 'n' => (int) $m[1]];
        }

        return ['type' => 'loose', 'q' => null, 'n' => 9999];
    }

    /**
     * Verteiler → Blöcke (FI mit Kindern, FI/LS einzeln, ohne FI).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, array{q: ?int, head: ?array<string, mixed>, kind: string, children: array<int, array<string, mixed>>}>>
     */
    public static function structure(array $rows): array
    {
        $boards = [];
        foreach ($rows as $r) {
            $b = (string) ($r['board'] ?? '');
            $p = self::parse($r['pos'] ?? '');
            $boards[$b] ??= ['blocks' => [], 'loose' => []];
            if ($p['type'] === 'q') {
                $boards[$b]['blocks'][$p['q']] ??= ['q' => $p['q'], 'head' => null, 'kind' => 'fi', 'children' => []];
                if ($boards[$b]['blocks'][$p['q']]['head'] === null) {
                    $boards[$b]['blocks'][$p['q']]['head'] = $r;
                    $boards[$b]['blocks'][$p['q']]['kind'] = self::isFi($r['device'] ?? '') ? 'fi' : (self::isFiLs($r['device'] ?? '') ? 'fils' : 'other');
                } else {
                    $boards[$b]['loose'][] = $r + ['_n' => 9000];
                }
            } elseif ($p['type'] === 'child') {
                $boards[$b]['blocks'][$p['q']] ??= ['q' => $p['q'], 'head' => null, 'kind' => 'fi', 'children' => []];
                $boards[$b]['blocks'][$p['q']]['children'][] = $r + ['_n' => $p['n']];
            } else {
                $boards[$b]['loose'][] = $r + ['_n' => $p['n']];
            }
        }
        $out = [];
        foreach ($boards as $b => $d) {
            ksort($d['blocks']);
            $blocks = [];
            foreach ($d['blocks'] as $blk) {
                usort($blk['children'], fn ($a, $c) => [$a['_n'], $a['id']] <=> [$c['_n'], $c['id']]);
                $blocks[] = $blk;
            }
            if ($d['loose'] !== []) {
                usort($d['loose'], fn ($a, $c) => [$a['_n'], $a['id']] <=> [$c['_n'], $c['id']]);
                $blocks[] = ['q' => null, 'head' => null, 'kind' => 'loose', 'children' => $d['loose']];
            }
            $out[$b] = $blocks;
        }
        uksort($out, 'strnatcasecmp');

        return $out;
    }

    /**
     * Flache, richtig sortierte Liste (für PDF, Beschriftung, QR-Seite).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function sorted(array $rows): array
    {
        $flat = [];
        foreach (self::structure($rows) as $blocks) {
            foreach ($blocks as $blk) {
                if ($blk['head'] !== null) {
                    $flat[] = $blk['head'];
                }
                foreach ($blk['children'] as $c) {
                    $flat[] = $c;
                }
            }
        }

        return $flat;
    }

    /**
     * Nächste freie Position: unter FI q (q → "qF<n>"), neuer FI/FI-LS ("Q<n>") oder ohne FI ("F<n>").
     *
     * @param array<int, array<string, mixed>> $rows Stromkreise desselben Verteilers
     */
    public static function nextPos(array $rows, string $what, ?int $q = null, string $scheme = 'nF'): string
    {
        $maxQ = 0;
        $maxChild = 0;
        $maxLoose = 0;
        $style = 0;
        foreach ($rows as $r) {
            $p = self::parse($r['pos'] ?? '');
            if ($p['type'] === 'child') {
                $style += stripos(trim((string) $r['pos']), 'Q') === 0 ? 1 : -1;
            }
            if ($p['q'] !== null) {
                $maxQ = max($maxQ, $p['q']);
            }
            if ($p['type'] === 'child' && $p['q'] === $q) {
                $maxChild = max($maxChild, $p['n']);
            }
            if ($p['type'] === 'loose' && $p['n'] < 9000) {
                $maxLoose = max($maxLoose, $p['n']);
            }
        }
        if ($what === 'q') {
            return 'Q' . ($maxQ + 1);
        }
        if ($what === 'child' && $q !== null) {
            // Schreibweise des Verteilers übernehmen (1F1 oder Q1F1), sonst die gewohnte
            $useQ = $style !== 0 ? $style > 0 : $scheme === 'QF';

            return ($useQ ? 'Q' : '') . $q . 'F' . ($maxChild + 1);
        }

        return 'F' . ($maxLoose + 1);
    }
}
