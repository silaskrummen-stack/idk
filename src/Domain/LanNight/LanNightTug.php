<?php

namespace App\Domain\LanNight;

/**
 * Tauziehen der LAN-Night: alle tippen auf ihrem Handy (oder klicken mit der Maus) so schnell sie können,
 * das Seil auf dem Bildschirm rutscht zum Team, das im Schnitt pro Spieler mehr tippt.
 *
 * Ablauf (tug.phase):  intro → pull → result → pull … → done
 *  - pull:    COUNTDOWN Sekunden 3-2-1, dann `seconds` Sekunden tippen. Jedes Gerät schickt seine Gesamtzahl
 *             (nicht jeden Tap) – geht eine Nachricht verloren, bringt die nächste alles wieder mit.
 *  - result:  GRACE Sekunden nach Schluss rechnet der Server die Runde: mehr Taps pro Spieler gewinnt.
 *  - done:    Best-of: wer mehr Runden gewonnen hat, bekommt `points`, Gleichstand: beide die Hälfte.
 *
 * Die Taps liegen in einer eigenen kleinen Datei (LanNightStore::tugTaps), damit der große Spielstand nicht
 * 60-mal pro Sekunde neu geschrieben wird. MAX_RATE: mehr als so viele Taps pro Sekunde und Gerät zählen nicht.
 * Steht bewusst hoch (1000) – praktisch kein Limit, damit schnelles Mehr-Finger-Tippen nicht abgeschnitten wird.
 */
final class LanNightTug
{
    public const GAME = 'tug';
    public const COUNTDOWN = 3;
    public const GRACE = 1.5;
    public const MAX_RATE = 1000;
    public const BURST = 4;
    public const MAX_DEVICES = 80;

    public static function defaults(): array
    {
        return [
            'seconds' => 15,
            'rounds' => 3,          // Best of 3
            'points' => 3,
            'phase' => 'intro',
            'round' => -1,
            'roundId' => null,
            'startAt' => null,
            'endsAt' => null,
            'results' => [],        // pro Runde: {taps:[a,b], players:[a,b], avg:[a,b], override: null|'0'|'1'|'draw'}
        ];
    }

    public static function normalize(array $s): array
    {
        $s['tug'] = array_merge(self::defaults(), $s['tug'] ?? []);

        return $s;
    }

    public static function needsAdvance(array $s): bool
    {
        $t = $s['tug'] ?? null;

        return $t && $t['phase'] === 'pull' && microtime(true) > $t['endsAt'] + self::GRACE;
    }

    /** Runde vorbei (+ Nachspielzeit für die letzten Zahlen) → auswerten */
    public static function advance(array $s, array $taps): array
    {
        $t = $s['tug'];
        if ($t['phase'] === 'pull' && microtime(true) > $t['endsAt'] + self::GRACE) {
            $t['results'][$t['round']] = self::totals($taps, $t['roundId']) + ['override' => null];
            $t['phase'] = 'result';
        }
        $s['tug'] = $t;

        return $s;
    }

    public static function apply(array $s, string $action, array $in): array
    {
        $t = $s['tug'];

        switch ($action) {
            case 'tug.open':
                $s['screen'] = 'tug';
                break;

            case 'tug.start':
                if ($t['phase'] === 'pull') {
                    throw new \InvalidArgumentException('Die Runde läuft noch');
                }
                if ($t['phase'] === 'done') {
                    $s = self::unbookWin($s);
                }
                $t['round']++;
                $t['roundId'] = bin2hex(random_bytes(6));
                $t['startAt'] = microtime(true) + self::COUNTDOWN;
                $t['endsAt'] = $t['startAt'] + $t['seconds'];
                $t['phase'] = 'pull';
                $s['screen'] = 'tug';
                break;

            case 'tug.stop':
                if ($t['phase'] !== 'pull') {
                    throw new \InvalidArgumentException('Gerade läuft keine Runde');
                }
                $t['endsAt'] = max($t['startAt'], min($t['endsAt'], microtime(true)));
                break;

            case 'tug.set':
                // Korrektur der Spielleitung: wer hat Runde X gewonnen? auto = mehr Taps pro Spieler
                $round = $in['round'] ?? null;
                $winner = $in['winner'] ?? 'auto';
                if (!is_int($round) || !isset($t['results'][$round]) || !in_array($winner, ['auto', '0', '1', 'draw'], true)) {
                    throw new \InvalidArgumentException('Ungültige Korrektur');
                }
                $t['results'][$round]['override'] = $winner === 'auto' ? null : $winner;
                if ($t['phase'] === 'done') {
                    $s['tug'] = $t;
                    $s = self::bookWin($s);
                    $t = $s['tug'];
                }
                break;

            case 'tug.done':
                if ($t['phase'] === 'pull') {
                    throw new \InvalidArgumentException('Die Runde läuft noch');
                }
                if (!$t['results']) {
                    throw new \InvalidArgumentException('Es wurde noch keine Runde gespielt');
                }
                $t['phase'] = 'done';
                $s['screen'] = 'tug';
                $s['tug'] = $t;
                $s = self::bookWin($s);
                $t = $s['tug'];
                break;

            case 'tug.close':
                if ($t['phase'] === 'pull') {
                    // Abgebrochene Runde zählt nicht
                    $t['round']--;
                    $t['phase'] = $t['round'] < 0 ? 'intro' : 'result';
                    $t['roundId'] = null;
                }
                $s['screen'] = 'scoreboard';
                break;

            case 'tug.reset':
                $s = self::unbookWin($s);
                $t = array_merge(self::defaults(), array_intersect_key($t, array_flip(['seconds', 'rounds', 'points'])));
                break;

            case 'tug.config':
                if ($t['phase'] === 'pull') {
                    throw new \InvalidArgumentException('Nicht während einer Runde ändern');
                }
                $t['seconds'] = min(60, max(5, (int) ($in['seconds'] ?? $t['seconds'])));
                $t['rounds'] = min(7, max(1, (int) ($in['rounds'] ?? $t['rounds'])));
                $t['points'] = min(50, max(0, (int) ($in['points'] ?? $t['points'])));
                break;

            default:
                throw new \InvalidArgumentException('Unbekannte Aktion');
        }
        $s['tug'] = $t;

        return $s;
    }

    /**
     * Tap-Stand eines Geräts (öffentlich): {device, team, round, count}. Gibt die neue Tap-Liste zurück.
     * count ist die Gesamtzahl seit Rundenbeginn; gespeichert wird höchstens, was in der Zeit menschlich geht.
     */
    public static function tap(array $s, array $taps, array $in): array
    {
        $t = $s['tug'];
        $device = (string) ($in['device'] ?? '');
        $team = $in['team'] ?? null;
        $count = (int) ($in['count'] ?? 0);
        if (!preg_match('/^[a-z0-9]{8,40}$/i', $device) || !in_array($team, [0, 1], true) || $count < 0) {
            throw new \InvalidArgumentException('Ungültig');
        }
        $now = microtime(true);
        if ($t['phase'] !== 'pull' || ($in['round'] ?? null) !== $t['roundId'] || $now > $t['endsAt'] + self::GRACE) {
            throw new \InvalidArgumentException('Gerade läuft keine Runde');
        }
        if ($now < $t['startAt'] - 0.3) {
            throw new \InvalidArgumentException('Noch nicht – erst nach dem Countdown');
        }
        if (($taps['roundId'] ?? null) !== $t['roundId']) {
            $taps = ['roundId' => $t['roundId'], 'devices' => []];
        }
        $dev = $taps['devices'][$device] ?? null;
        if (!$dev && count($taps['devices']) >= self::MAX_DEVICES) {
            throw new \InvalidArgumentException('Zu viele Geräte');
        }
        $allowed = (int) floor(self::MAX_RATE * max(0, min($now, $t['endsAt']) - $t['startAt'])) + self::BURST;
        $taps['devices'][$device] = [
            'team' => $dev['team'] ?? $team,   // wer einmal gezogen hat, bleibt in seinem Team
            'count' => max($dev['count'] ?? 0, min($count, $allowed)),
        ];

        return $taps;
    }

    /** Summen einer Runde: Taps, aktive Spieler und Taps pro Spieler je Team */
    public static function totals(array $taps, ?string $roundId): array
    {
        $sum = [0, 0];
        $players = [0, 0];
        if ($roundId !== null && ($taps['roundId'] ?? null) === $roundId) {
            foreach ($taps['devices'] ?? [] as $d) {
                if ($d['count'] > 0) {
                    $sum[$d['team']] += $d['count'];
                    $players[$d['team']]++;
                }
            }
        }

        return [
            'taps' => $sum,
            'players' => $players,
            'avg' => [$players[0] ? round($sum[0] / $players[0], 1) : 0, $players[1] ? round($sum[1] / $players[1], 1) : 0],
        ];
    }

    public static function publicView(array $t, array $taps): array
    {
        return [
            'phase' => $t['phase'],
            'round' => $t['round'],
            'rounds' => $t['rounds'],
            'needed' => intdiv($t['rounds'], 2) + 1,
            'seconds' => $t['seconds'],
            'points' => $t['points'],
            'roundId' => $t['phase'] === 'pull' ? $t['roundId'] : null,
            'startAt' => $t['startAt'],
            'endsAt' => $t['endsAt'],
            'live' => $t['phase'] === 'pull' ? self::totals($taps, $t['roundId']) : null,
            'last' => $t['results'][$t['round']] ?? null,
            'lastWinner' => isset($t['results'][$t['round']]) ? self::winner($t['results'][$t['round']]) : null,
            'wins' => self::wins($t),
            'played' => array_map(fn ($r) => ['avg' => $r['avg'], 'players' => $r['players'], 'winner' => self::winner($r)], $t['results']),
        ];
    }

    public static function adminView(array $t, array $taps): array
    {
        return self::publicView($t, $taps) + ['results' => $t['results']];
    }

    /** 0, 1 oder 'draw' */
    public static function winner(array $r): int|string
    {
        if ($r['override'] !== null) {
            return $r['override'] === 'draw' ? 'draw' : (int) $r['override'];
        }
        [$a, $b] = $r['avg'];

        return $a === $b ? 'draw' : ($a > $b ? 0 : 1);
    }

    public static function wins(array $t): array
    {
        $n = [0, 0];
        foreach ($t['results'] as $r) {
            $w = self::winner($r);
            if ($w !== 'draw') {
                $n[$w]++;
            }
        }

        return $n;
    }

    private static function bookWin(array $s): array
    {
        $s = self::unbookWin($s);
        [$a, $b] = self::wins($s['tug']);
        $points = $s['tug']['points'];
        if ($points < 1 || ($a === 0 && $b === 0)) {
            return $s;
        }
        $book = function (int $team, int $delta, string $reason) use (&$s) {
            $s['log'][] = ['id' => bin2hex(random_bytes(6)), 'at' => microtime(true), 'team' => $team, 'delta' => $delta, 'reason' => $reason, 'game' => self::GAME];
        };
        if ($a === $b) {
            $book(0, intdiv($points + 1, 2), sprintf('Tauziehen (Unentschieden %d:%d)', $a, $b));
            $book(1, intdiv($points + 1, 2), sprintf('Tauziehen (Unentschieden %d:%d)', $a, $b));
        } else {
            $book($a > $b ? 0 : 1, $points, sprintf('Tauziehen (%d:%d)', $a, $b));
        }

        return $s;
    }

    private static function unbookWin(array $s): array
    {
        $s['log'] = array_values(array_filter($s['log'], fn ($e) => ($e['game'] ?? null) !== self::GAME));

        return $s;
    }
}
