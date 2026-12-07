<?php

namespace App\Domain\LanNight;

/**
 * Handicaps für Spiele mit „Balance“: wer viele Stunden in dem Spiel hat (ab `hours`), spielt mit einem Handicap.
 *
 * Der Pool: ein Handicap pro Zeile, „🔇 Stumm | Kein Voice-Chat – nur Pings.“ (Icon vorne, Titel, Text).
 * handicap.spin zieht eins für ein Balance-Spiel; der Bildschirm zeigt es wie eine CS:GO-Kistenöffnung:
 * ein Band rauscht vorbei, wird langsamer und rastet ein. Gezogen hat der Server (Band-Inhalt, Treffer,
 * Startzeit) → alle Bildschirme landen gleich, auch nach Neuladen mitten im Drehen.
 */
final class LanNightHandicap
{
    public const STRIP = 50;        // Karten im Band
    public const STOP = 42;         // auf dieser bleibt es stehen (dahinter noch ein paar zum Weiterschauen)
    public const DURATION = 7.5;    // Sekunden bis zum Einrasten
    public const LEAD = 1.0;        // Vorlauf: so bekommen es alle Bildschirme mit, bevor das Band losläuft

    private const DEFAULT_SOURCE = <<<'TXT'
        🔇 Stumm | Kein Voice-Chat – nur Pings und Text-Chat.
        🙃 Invertiert | Y-Achse der Maus umdrehen.
        🐌 Halbe Sensi | Maus-Empfindlichkeit halbieren.
        🗺️ Ohne Minimap | Minimap bzw. Radar abkleben oder ausschalten.
        🔈 Ohne Ton | Komplett ohne Sound spielen.
        🧍 Im Stehen | Die ganze Runde im Stehen spielen.
        🖐️ Falsche Hand | Maus mit der anderen Hand bedienen.
        🧤 Handschuhe | Mit dicken Winterhandschuhen spielen.
        TXT;

    public static function defaults(): array
    {
        return [
            'hours' => 500,
            'source' => self::DEFAULT_SOURCE,
            'mods' => self::parse(self::DEFAULT_SOURCE),
            'spin' => null,
        ];
    }

    public static function normalize(array $s): array
    {
        $s['handicap'] = array_merge(self::defaults(), $s['handicap'] ?? []);

        return $s;
    }

    public static function apply(array $s, string $action, array $in, callable $gameIndex): array
    {
        $h = $s['handicap'];

        switch ($action) {
            case 'handicap.config':
                $mods = self::parse((string) ($in['source'] ?? ''));
                if (!$mods) {
                    throw new \InvalidArgumentException('Mindestens ein Handicap (eins pro Zeile)');
                }
                $hours = (int) ($in['hours'] ?? 0);
                if ($hours < 1) {
                    throw new \InvalidArgumentException('Stunden fehlen');
                }
                $h['hours'] = min($hours, 100000);
                $h['source'] = (string) $in['source'];
                $h['mods'] = $mods;
                break;

            case 'handicap.spin':
                $game = $s['games'][$gameIndex($s, ['id' => $in['game'] ?? null])];
                if (empty($game['balance'])) {
                    throw new \InvalidArgumentException(sprintf('„%s“ hat keine Balance – erst beim Spiel anhaken', $game['name']));
                }
                if (!$h['mods']) {
                    throw new \InvalidArgumentException('Der Handicap-Pool ist leer');
                }
                $pick = random_int(0, count($h['mods']) - 1);
                $hours = (int) ($game['handicapHours'] ?? 0) ?: $h['hours'];   // eigene Grenze des Spiels, sonst Standard
                $h['spin'] = [
                    'id' => bin2hex(random_bytes(6)),
                    'at' => microtime(true) + self::LEAD,
                    'gameId' => $game['id'],
                    'game' => $game['name'],
                    'hours' => $hours,
                    'strip' => self::strip($h['mods'], $pick),
                    'stop' => self::STOP,
                    'jitter' => random_int(-38, 38) / 100,   // wo auf der Karte die Linie stehen bleibt (knapp ist spannender)
                    'duration' => self::DURATION,
                    'result' => $h['mods'][$pick] + ['color' => $pick],
                    'hidden' => false,   // ausgeblendet = steht nur noch klein auf dem Spiel-Bildschirm
                ];
                break;

            case 'handicap.hide':
                if ($h['spin']) {
                    $h['spin']['hidden'] = true;
                }
                break;

            case 'handicap.clear':
                $h['spin'] = null;
                break;

            default:
                throw new \InvalidArgumentException('Unbekannte Aktion');
        }
        $s['handicap'] = $h;

        return $s;
    }

    /**
     * Band-Inhalt: zufällige Handicaps, der Treffer auf STOP, keine zwei gleichen nebeneinander (wenn's geht).
     * `color` = Platz im Pool, daraus macht der Bildschirm die Seltenheitsfarbe der Karte.
     */
    private static function strip(array $mods, int $pick): array
    {
        $n = count($mods);
        $out = [];
        $prev = -1;
        for ($i = 0; $i < self::STRIP; $i++) {
            $k = $i === self::STOP ? $pick : random_int(0, $n - 1);
            for ($tries = 0; $n > 1 && $i !== self::STOP && $tries < 10
                && ($k === $prev || (($i === self::STOP - 1 || $i === self::STOP + 1) && $k === $pick)); $tries++) {
                $k = random_int(0, $n - 1);
            }
            $out[] = ['icon' => $mods[$k]['icon'], 'title' => $mods[$k]['title'], 'color' => $k];
            $prev = $k;
        }

        return $out;
    }

    /** „🔇 Stumm | Text“ – Icon = erstes „Wort“ ohne Buchstaben/Ziffern (sonst 🎲), Text optional. */
    private static function parse(string $source): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $source) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$head, $text] = array_map('trim', array_pad(explode('|', $line, 2), 2, ''));
            $icon = '🎲';
            if (preg_match('/^([^\p{L}\p{N}\s]+)\s+(.+)$/u', $head, $m)) {
                [$icon, $head] = [$m[1], trim($m[2])];
            }
            if ($head === '') {
                continue;
            }
            $out[] = ['icon' => $icon, 'title' => mb_substr($head, 0, 40), 'text' => mb_substr($text, 0, 200)];
        }

        return array_slice($out, 0, 40);
    }
}
