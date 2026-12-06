<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Liest ein Foto (handschriftlicher Zettel, Lieferschein, Materialliste) mit der Anthropic-API aus
 * und liefert Positionen zurück. Der API-Key bleibt auf dem Server.
 */
final class AiImport
{
    public function __construct(private readonly HttpClientInterface $client, private readonly Settings $settings)
    {
    }

    public function enabled(): bool
    {
        return trim($this->settings->string('ai_api_key')) !== '';
    }

    /**
     * Kabelliste (z. B. handschriftlicher Block vom Rohbau) für den Verteilerplaner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function cables(string $jpegBase64): array
    {
        $prompt = "Das Foto zeigt eine Kabelliste eines Elektrikers für einen Verteiler (oft handschriftlich).\n"
            . "Antworte NUR mit einem JSON-Array, Format:\n"
            . '[{"text": "Steckdosen Küche", "room": "Küche", "floor": "EG", "typ": "NYM-J", "adern": 3, "qs": "1.5", "length": 18}]' . "\n"
            . "Regeln: text = Stromkreis/Verbraucher; room/floor nur wenn erkennbar, sonst null; typ Standard NYM-J; adern 3/5/7; qs als Text (1.5, 2.5, 4, 6, 10, 16); length in Metern oder null. Unlesbares weglassen.";
        $list = $this->json($this->ask($jpegBase64, $prompt));
        $out = [];
        foreach ($list as $r) {
            if (!\is_array($r) || trim((string) ($r['text'] ?? '')) === '') {
                continue;
            }
            $qs = str_replace(',', '.', (string) ($r['qs'] ?? '1.5'));
            $out[] = [
                'text' => mb_substr(trim((string) $r['text']), 0, 120),
                'room' => isset($r['room']) && $r['room'] !== null ? mb_substr((string) $r['room'], 0, 60) : '',
                'floor' => isset($r['floor']) && $r['floor'] !== null ? mb_substr((string) $r['floor'], 0, 20) : '',
                'typ' => mb_substr((string) ($r['typ'] ?? 'NYM-J'), 0, 20) ?: 'NYM-J',
                'adern' => max(2, min(12, (int) ($r['adern'] ?? 3))),
                'qs' => \in_array($qs, ['1.5', '2.5', '4', '6', '10', '16'], true) ? $qs : '1.5',
                'length' => is_numeric($r['length'] ?? null) ? (float) $r['length'] : null,
            ];
        }

        return \array_slice($out, 0, 80);
    }

    /**
     * @return array<int, mixed>
     */
    private function json(string $text): array
    {
        $a = strpos($text, '[');
        $b = strrpos($text, ']');
        if ($a === false || $b === false || $b < $a) {
            return [];
        }
        $l = json_decode(substr($text, $a, $b - $a + 1), true);

        return \is_array($l) ? $l : [];
    }

    /**
     * @return array<int, array{qty: ?float, unit: ?string, text: string, room: ?string}>
     */
    public function positions(string $jpegBase64, string $kind): array
    {
        $what = $kind === 'aufmass' ? 'ein Aufmaß (verbaute Mengen, z. B. Meter Leitung, Anzahl Dosen)' : 'eine Materialliste bzw. Bestellung oder einen Lieferschein';
        $prompt = "Das Foto zeigt $what eines Elektrikers. Lies alle Positionen aus, auch handschriftliche.\n"
            . "Antworte NUR mit einem JSON-Array, ohne Text davor oder danach, Format:\n"
            . '[{"qty": 15, "unit": "m", "text": "NYM-J 3x1,5", "room": "Küche"}]' . "\n"
            . "Regeln: qty als Zahl oder null; unit kurz (Stk, m, VPE, Rolle, Std., psch.) oder null; text = Artikel/Leistung so wie geschrieben, Abkürzungen nicht erfinden; room nur wenn ein Raum/Ort dabei steht, sonst null. Unlesbares weglassen. Keine Preise.";

        return self::parse($this->ask($jpegBase64, $prompt));
    }

    private function ask(string $jpegBase64, string $prompt): string
    {
        $response = $this->client->request('POST', 'https://api.anthropic.com/v1/messages', [
            'headers' => [
                'x-api-key' => trim($this->settings->string('ai_api_key')),
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ],
            'json' => [
                'model' => trim($this->settings->string('ai_model', 'claude-sonnet-5-5')) ?: 'claude-sonnet-5-5',
                'max_tokens' => 2000,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $jpegBase64]],
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ]],
            ],
            'timeout' => 90,
        ]);
        $status = $response->getStatusCode();
        $data = $response->toArray(false);
        if ($status !== 200) {
            throw new \RuntimeException('KI-Fehler ' . $status . ': ' . ($data['error']['message'] ?? 'unbekannt'));
        }
        $text = '';
        foreach ($data['content'] ?? [] as $c) {
            if (($c['type'] ?? '') === 'text') {
                $text .= $c['text'];
            }
        }

        return $text;
    }

    /**
     * @return array<int, array{qty: ?float, unit: ?string, text: string, room: ?string}>
     */
    public static function parse(string $text): array
    {
        $a = strpos($text, '[');
        $b = strrpos($text, ']');
        if ($a === false || $b === false || $b < $a) {
            return [];
        }
        $list = json_decode(substr($text, $a, $b - $a + 1), true);
        if (!\is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $r) {
            if (!\is_array($r) || trim((string) ($r['text'] ?? '')) === '') {
                continue;
            }
            $q = $r['qty'] ?? null;
            $out[] = [
                'qty' => is_numeric($q) ? (float) $q : (is_numeric(str_replace(',', '.', (string) $q)) ? (float) str_replace(',', '.', (string) $q) : null),
                'unit' => isset($r['unit']) && $r['unit'] !== '' ? mb_substr((string) $r['unit'], 0, 20) : null,
                'text' => mb_substr(trim((string) $r['text']), 0, 500),
                'room' => isset($r['room']) && $r['room'] !== '' ? mb_substr((string) $r['room'], 0, 100) : null,
            ];
            if (\count($out) >= 60) {
                break;
            }
        }

        return $out;
    }
}
