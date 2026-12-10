<?php

declare(strict_types=1);

/**
 * Rechnet Fahrten eines Rollladens über die Laufzeit.
 *
 * Position ist der Öffnungsgrad: 100 = offen, 0 = zu. Eine Stufe sind 25 %. Der Rollladen läuft je
 * Stufe die eingestellte Zeit; zu den Endlagen kommt der Nachlauf dazu, damit die Position danach
 * wieder sicher stimmt. Keine IP-Symcon-Funktionen, damit die Rechnung ohne Server prüfbar bleibt.
 */
final class RolladenMotion
{
    public const STEP = 25;

    public const POSITIONS = [100, 75, 50, 25, 0];

    public const STOP = -1;

    public const IDLE = 0;

    public const UP = 1;

    public const DOWN = 2;

    public const MIN_STEP_MS = 200;

    public const MAX_STEP_MS = 120000;

    public const MAX_EXTRA_MS = 60000;

    /** Pause ohne Strom, bevor die Richtung umschaltet, damit der Motor sauber ausläuft. */
    public const REVERSE_PAUSE_MS = 400;

    /** Wartezeit nach dem Umschalten der Richtung, bevor der Strom wieder eingeschaltet wird. */
    public const DIRECTION_SETTLE_MS = 200;

    public const OP_POWER_OFF = 'power_off';

    public const OP_POWER_ON = 'power_on';

    public const OP_PAUSE = 'pause';

    public const OP_SETTLE = 'settle';

    public const OP_DIRECTION = 'direction';

    public static function stepMs(float $seconds): int
    {
        return max(self::MIN_STEP_MS, min(self::MAX_STEP_MS, (int) round($seconds * 1000)));
    }

    public static function extraMs(float $seconds): int
    {
        return max(0, min(self::MAX_EXTRA_MS, (int) round($seconds * 1000)));
    }

    public static function isTarget(int $position): bool
    {
        return in_array($position, self::POSITIONS, true);
    }

    public static function clamp(float $position): float
    {
        return max(0.0, min(100.0, $position));
    }

    /**
     * Plant die Fahrt von $from nach $target.
     *
     * @return array{direction: int, durationMs: int}
     */
    public static function plan(float $from, int $target, int $stepMs, int $extraMs): array
    {
        $from = self::clamp($from);
        $target = (int) self::clamp((float) $target);
        $distance = abs($target - $from);
        $endStop = $target === 0 || $target === 100;
        if ($distance < 0.5 && !$endStop) {
            return ['direction' => self::IDLE, 'durationMs' => 0];
        }
        $duration = (int) round($distance / self::STEP * $stepMs);
        if ($endStop) {
            $duration += $extraMs;
        }
        if ($duration <= 0) {
            return ['direction' => self::IDLE, 'durationMs' => 0];
        }
        $direction = $target > $from || ($distance < 0.5 && $target === 100) ? self::UP : self::DOWN;
        return ['direction' => $direction, 'durationMs' => $duration];
    }

    /**
     * Position einer laufenden Fahrt zum Zeitpunkt $nowMs.
     *
     * @param array{direction: int, from: float, startMs: int, endMs: int, target: int} $run
     */
    public static function estimate(array $run, int $nowMs, int $stepMs): float
    {
        $elapsed = max(0, min($nowMs, (int) $run['endMs']) - (int) $run['startMs']);
        $delta = $elapsed / max(1, $stepMs) * self::STEP;
        $sign = (int) $run['direction'] === self::UP ? 1.0 : -1.0;
        $position = self::clamp((float) $run['from'] + $sign * $delta);
        if ($nowMs >= (int) $run['endMs']) {
            return (float) $run['target'];
        }
        if ($sign > 0) {
            return min($position, max((float) $run['target'], (float) $run['from']));
        }
        return max($position, min((float) $run['target'], (float) $run['from']));
    }

    /** Sicherheitsabschaltung einer Handfahrt (Kalibrierung), falls niemand „Jetzt ist es offen/zu“ drückt. */
    public const MANUAL_MAX_MS = 120000;

    /** Eine Messung gilt nur, wenn die Fahrt an der Gegen-Endlage begann: Runter ab Offen, Hoch ab Zu. */
    public static function isFullTravelStart(int $direction, float $startPosition): bool
    {
        if ($direction === self::DOWN) {
            return $startPosition >= 99.5;
        }
        return $direction === self::UP && $startPosition <= 0.5;
    }

    /** Laufzeit je Stufe in Sekunden aus der Zeit für den vollen Weg (vier Stufen); null bei unplausibler Dauer. */
    public static function stepSecondsFromTravel(int $travelMs): ?float
    {
        $stepMs = $travelMs / intdiv(100, self::STEP);
        if ($stepMs < self::MIN_STEP_MS || $stepMs > self::MAX_STEP_MS) {
            return null;
        }
        return round($stepMs / 1000, 2);
    }

    /**
     * Erste Fahrt ohne bekannte Position: Das Modul rechnet von der Gegen-Endlage aus, damit der Rollladen
     * sicher bis zum Anschlag fährt. Für eine Zwischenstufe fährt er erst ganz auf und danach auf die Stufe.
     *
     * @return array{0: float, 1: int, 2: int|null} angenommener Start, erstes Ziel, Folgeziel
     */
    public static function reference(int $target): array
    {
        if ($target === 0) {
            return [100.0, 0, null];
        }
        if ($target === 100) {
            return [0.0, 100, null];
        }
        return [0.0, 100, $target];
    }

    /**
     * Schaltfolge für einen Motor mit Richtungs- und Stromschalter.
     *
     * Der Richtungsschalter wird nur ohne Strom umgeschaltet. Ob der Motor gerade läuft, ist nicht
     * sicher bekannt (z. B. nach einem Neustart), daher geht vor jeder Richtungsänderung immer
     * erst der Strom aus. Ohne Richtungswechsel läuft der Motor einfach weiter bzw. startet mit Strom.
     *
     * @return list<string>
     */
    public static function switchSteps(bool $directionChange): array
    {
        if (!$directionChange) {
            return [self::OP_POWER_ON];
        }
        return [self::OP_POWER_OFF, self::OP_PAUSE, self::OP_DIRECTION, self::OP_SETTLE, self::OP_POWER_ON];
    }

    /** Nächste Stufe für die Anzeige: 37 % wird 25 %, 63 % wird 75 %. */
    public static function nearestStep(float $position): int
    {
        return (int) (round(self::clamp($position) / self::STEP) * self::STEP);
    }

    public static function label(int $position): string
    {
        if ($position >= 100) {
            return 'Offen';
        }
        if ($position <= 0) {
            return 'Zu';
        }
        return $position . ' %';
    }

    public static function motionLabel(int $motion): string
    {
        return match ($motion) {
            self::UP => 'fährt auf',
            self::DOWN => 'fährt ab',
            default => 'Stillstand',
        };
    }

    /** Sekunden mit Komma, z. B. 2500 ms -> „2,5 s“. */
    public static function secondsLabel(int $ms): string
    {
        $text = number_format($ms / 1000, $ms % 1000 === 0 ? 0 : ($ms % 100 === 0 ? 1 : 2), ',', '');
        return $text . ' s';
    }
}
