<?php

declare(strict_types=1);

/**
 * Entscheidet, wann die Automatik eines Raums öffnet oder schließt.
 *
 * Modus Zeit und Sonnenstand: Ein Ereignis gilt, wenn sein Zeitpunkt zwischen letzter Prüfung und jetzt
 * liegt. So geht nach einem Neustart kein Ereignis verloren und keines läuft doppelt.
 * Modus Helligkeit: Öffnen, wenn der Wert die Schwelle für die Mindestdauer hält; je Richtung einmal am Tag.
 * Keine IP-Symcon-Funktionen, damit die Regeln ohne Server prüfbar bleiben.
 */
final class RolladenAutomatic
{
    public const MODE_OFF = 0;

    public const MODE_TIME = 1;

    public const MODE_SUN = 2;

    public const MODE_LUX = 3;

    public const OPEN = 'open';

    public const CLOSE = 'close';

    /**
     * Zeitpunkte von heute für Modus Zeit und Sonnenstand.
     *
     * @param array<string, mixed> $config
     * @param array{sunrise?: int, sunset?: int} $sun
     * @return array{open: int|null, close: int|null}
     */
    public static function schedule(array $config, int $now, array $sun): array
    {
        $mode = (int) ($config['mode'] ?? self::MODE_OFF);
        $midnight = (int) strtotime('today', $now);
        if ($mode === self::MODE_TIME) {
            return [
                'open' => $midnight + self::minutes((string) ($config['openTime'] ?? '07:00')) * 60,
                'close' => $midnight + self::minutes((string) ($config['closeTime'] ?? '20:00')) * 60,
            ];
        }
        if ($mode === self::MODE_SUN) {
            $open = null;
            $close = null;
            if (($sun['sunrise'] ?? 0) > 0) {
                $open = (int) $sun['sunrise'] + (int) ($config['sunOpenOffset'] ?? 0) * 60;
                $earliest = $midnight + self::minutes((string) ($config['earliestOpen'] ?? '06:00')) * 60;
                $open = max($open, $earliest);
            }
            if (($sun['sunset'] ?? 0) > 0) {
                $close = (int) $sun['sunset'] + (int) ($config['sunCloseOffset'] ?? 0) * 60;
            }
            return ['open' => $open, 'close' => $close];
        }
        return ['open' => null, 'close' => null];
    }

    /**
     * Ereignisse aus dem Zeitplan, die seit $lastCheck fällig wurden.
     *
     * @param array{open: int|null, close: int|null} $schedule
     * @return list<string>
     */
    public static function dueScheduled(array $schedule, int $lastCheck, int $now): array
    {
        $due = [];
        foreach ([self::OPEN, self::CLOSE] as $kind) {
            $at = $schedule[$kind] ?? null;
            if ($at !== null && $at > $lastCheck && $at <= $now) {
                $due[$kind] = $at;
            }
        }
        asort($due);
        return array_keys($due);
    }

    /**
     * Helligkeit auswerten.
     *
     * @param array<string, mixed> $config
     * @param array{aboveSince?: int, belowSince?: int, openDay?: string, closeDay?: string} $state
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    public static function evaluateLux(array $config, float $lux, int $now, array $state): array
    {
        $openAt = (float) ($config['luxOpen'] ?? 500);
        $closeAt = (float) ($config['luxClose'] ?? 50);
        $hold = max(0, (int) ($config['luxDelay'] ?? 10)) * 60;
        $today = date('Y-m-d', $now);
        $earliest = (int) strtotime('today', $now) + self::minutes((string) ($config['earliestOpen'] ?? '06:00')) * 60;

        if ($lux >= $openAt) {
            $state['aboveSince'] = (int) ($state['aboveSince'] ?? 0) > 0 ? (int) $state['aboveSince'] : $now;
        } else {
            unset($state['aboveSince']);
        }
        if ($lux <= $closeAt) {
            $state['belowSince'] = (int) ($state['belowSince'] ?? 0) > 0 ? (int) $state['belowSince'] : $now;
        } else {
            unset($state['belowSince']);
        }

        if (isset($state['aboveSince']) && $now - (int) $state['aboveSince'] >= $hold
            && ($state['openDay'] ?? '') !== $today && $now >= $earliest) {
            $state['openDay'] = $today;
            return [self::OPEN, $state];
        }
        /* Schließen erst nach dem Öffnen am selben Tag oder ab Mittag, damit der dunkle Morgen nicht schließt. */
        $afterNoon = (int) date('G', $now) >= 12;
        if (isset($state['belowSince']) && $now - (int) $state['belowSince'] >= $hold
            && ($state['closeDay'] ?? '') !== $today && ($afterNoon || ($state['openDay'] ?? '') === $today)) {
            $state['closeDay'] = $today;
            return [self::CLOSE, $state];
        }
        return [null, $state];
    }

    /**
     * Text für die Variable „Nächste Fahrt“.
     *
     * @param array<string, mixed> $config
     * @param array{open: int|null, close: int|null} $schedule
     */
    public static function describe(array $config, bool $enabled, array $schedule, int $now): string
    {
        $mode = (int) ($config['mode'] ?? self::MODE_OFF);
        if ($mode === self::MODE_OFF) {
            return 'Automatik nicht eingerichtet';
        }
        if (!$enabled) {
            return 'Automatik aus';
        }
        $openPos = RolladenMotion::label((int) ($config['openPosition'] ?? 100));
        $closePos = RolladenMotion::label((int) ($config['closePosition'] ?? 0));
        if ($mode === self::MODE_LUX) {
            return sprintf(
                'Hell ab %s lx: %s, dunkel unter %s lx: %s',
                self::number((float) ($config['luxOpen'] ?? 500)),
                $openPos,
                self::number((float) ($config['luxClose'] ?? 50)),
                $closePos
            );
        }
        $next = [];
        foreach ([self::OPEN => $openPos, self::CLOSE => $closePos] as $kind => $label) {
            $at = $schedule[$kind] ?? null;
            if ($at === null) {
                continue;
            }
            if ($at <= $now) {
                $at += 86400;
            }
            $next[$at] = ($kind === self::OPEN ? 'Öffnen ' : 'Schließen ') . date('H:i', $at) . ' (' . $label . ')';
        }
        if ($next === []) {
            return 'Sonnenzeiten fehlen (Standort-Instanz prüfen)';
        }
        ksort($next);
        return implode(', ', $next);
    }

    public static function minutes(string $time): int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', trim($time), $match) !== 1) {
            return 0;
        }
        return max(0, min(23, (int) $match[1])) * 60 + max(0, min(59, (int) $match[2]));
    }

    /** SelectTime liefert {"hour":7,"minute":0,"second":0} als Text. */
    public static function timeText(string $raw, string $fallback): string
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['hour'])) {
            return sprintf('%02d:%02d', (int) $decoded['hour'], (int) ($decoded['minute'] ?? 0));
        }
        return preg_match('/^\d{1,2}:\d{2}/', trim($raw)) === 1 ? trim($raw) : $fallback;
    }

    private static function number(float $value): string
    {
        return number_format($value, $value == floor($value) ? 0 : 1, ',', '.');
    }
}
