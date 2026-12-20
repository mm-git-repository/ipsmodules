<?php

declare(strict_types=1);

/**
 * Rechenregeln der Treppenhaussteuerung. Ohne IP-Symcon, damit sie in tests/treppenhaus_test.php geprüft werden können.
 * Zeiten: Unix-Zeitstempel in Millisekunden. Ausgänge: Schalter als bool, Dimmer als Prozent 0 bis 100.
 */
final class StaircaseLogic
{
    public const STATE_OFF = 0;
    public const STATE_TIMER = 1;
    public const STATE_WARNING = 2;
    public const STATE_PERMANENT = 3;

    public const TYPE_SWITCH = 0;
    public const TYPE_DIM = 1;

    public const WARN_NONE = 0;
    public const WARN_BLINK = 1;
    public const WARN_DIM = 2;

    public const TRIGGER_START = 'start';
    public const TRIGGER_RETRIGGER = 'retrigger';
    public const TRIGGER_KEEP = 'keep';

    public const MIN_BLINK_MS = 100;

    public const EXTERNAL_START = 'start';
    public const EXTERNAL_STOP = 'stop';
    public const EXTERNAL_IGNORE = 'ignore';

    /** So lange nach einem eigenen Schaltbefehl gilt eine Änderung des Ausgangs nicht als extern. */
    public const EXTERNAL_GRACE_MS = 3000;

    /**
     * Skripttext für das Schalten eines Ausgangs. IPS_RunScriptText führt ihn in einem eigenen Thread aus,
     * so warten mehrere Ausgänge nicht aufeinander. Threads können sich überholen: Das Skript schreibt
     * deshalb nur, wenn seine Nummer noch die neueste des Ausgangs ist, und hält dabei ein Semaphor je Ausgang.
     * Ohne Aktion an der Variable wird der Wert gesetzt; mit Aktion bleibt ein Fehler sichtbar.
     */
    public static function writeScript(int $instanceId, int $variableId, bool|int $value, int $sequence, bool $hasAction = true): string
    {
        $literal = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        $key = var_export('THS_OUT_' . $variableId, true);

        return sprintf(
            'if (IPS_SemaphoreEnter(%1$s, 10000)) { try { if (THS_OutputSequence(%2$d, %3$d) === %4$d) { %6$s(%3$d, %5$s); } } finally { IPS_SemaphoreLeave(%1$s); } }',
            $key,
            $instanceId,
            $variableId,
            $sequence,
            $literal,
            $hasAction ? 'RequestAction' : 'SetValue'
        );
    }

    /** Schalter: true ist an. Dimmer: ein Wert über 0 ist an. */
    public static function isOn(bool|int|float $value): bool
    {
        return is_bool($value) ? $value : $value > 0;
    }

    /**
     * Bewertet eine Änderung eines Ausgangs. Extern ist sie, wenn der neue Zustand nicht dem Sollwert entspricht
     * und das Modul den Ausgang nicht kurz zuvor selbst geschaltet hat (Blinken, verzögerte Rückmeldung).
     */
    public static function externalChange(
        bool $automatic,
        int $phase,
        bool|int|float $value,
        bool|int|null $desired,
        int $nowMs,
        int $lastSentMs
    ): string {
        if (!$automatic) {
            return self::EXTERNAL_IGNORE;
        }
        if ($lastSentMs > 0 && $nowMs - $lastSentMs < self::EXTERNAL_GRACE_MS) {
            return self::EXTERNAL_IGNORE;
        }
        $on = self::isOn($value);
        if ($desired !== null && self::isOn($desired) === $on) {
            return self::EXTERNAL_IGNORE;
        }
        if ($on && $phase === self::STATE_OFF) {
            return self::EXTERNAL_START;
        }
        if (!$on && $phase !== self::STATE_OFF) {
            return self::EXTERNAL_STOP;
        }

        return self::EXTERNAL_IGNORE;
    }

    /** Lux-Fenster A..B, Grenzen eingeschlossen. Ohne Messwert ist die Bedingung nicht erfüllt. */
    public static function luxOk(?float $lux, float $min, float $max): bool
    {
        if ($lux === null) {
            return false;
        }

        return $lux >= $min && $lux <= $max;
    }

    /** Automatik ein, und wenn ein Lux-Sensor gewählt ist, liegt der Wert im Fenster. */
    public static function conditionsMet(bool $automatic, bool $luxConfigured, ?float $lux, float $min, float $max): bool
    {
        if (!$automatic) {
            return false;
        }

        return !$luxConfigured || self::luxOk($lux, $min, $max);
    }

    /** Sekunden bis zum Ende, aufgerundet. 0, wenn nichts läuft oder die Zeit abgelaufen ist. */
    public static function remaining(int $endAtMs, int $nowMs): int
    {
        if ($endAtMs <= 0 || $endAtMs <= $nowMs) {
            return 0;
        }

        return (int) ceil(($endAtMs - $nowMs) / 1000);
    }

    /**
     * Reaktion auf einen Auslöser (Bewegung, Schalter, Taste): Start, wenn das Licht aus ist;
     * Neustart der Zeit nur, wenn die Restzeit unter dem Schwellwert liegt; sonst unverändert.
     */
    public static function triggerAction(bool $timerRunning, int $remainingSec, int $retriggerBelowSec): string
    {
        if (!$timerRunning) {
            return self::TRIGGER_START;
        }
        if ($retriggerBelowSec > 0 && $remainingSec < $retriggerBelowSec) {
            return self::TRIGGER_RETRIGGER;
        }

        return self::TRIGGER_KEEP;
    }

    /**
     * Einschalten verlangt alle Bedingungen. Läuft das Licht schon, reicht die Automatik:
     * das eigene Licht hebt oft den Lux-Wert über das Fenster.
     */
    public static function mayTrigger(bool $timerRunning, bool $automatic, bool $conditionsMet): bool
    {
        return $timerRunning ? $automatic : $conditionsMet;
    }

    /** Melder steht weiter auf Bewegung, ohne neue Nachricht: Neustart, sobald die Restzeit unter der Schwelle liegt. */
    public static function motionHold(bool $motionActive, bool $timerRunning, int $remainingSec, int $retriggerBelowSec): bool
    {
        return $motionActive && $timerRunning
            && self::triggerAction(true, $remainingSec, $retriggerBelowSec) === self::TRIGGER_RETRIGGER;
    }

    public static function endAtAfterTrigger(int $nowMs, int $durationSec): int
    {
        return $nowMs + max(0, $durationSec) * 1000;
    }

    /** Nachlauf-Taste: verlängert ab dem späteren von Ende und Jetzt. */
    public static function extend(int $endAtMs, int $nowMs, int $extendSec): int
    {
        return max($endAtMs, $nowMs) + max(0, $extendSec) * 1000;
    }

    /** Vorwarnung läuft in den letzten $warnBeforeSec Sekunden vor dem Ende; 0 schaltet sie ab. */
    public static function warnActive(int $endAtMs, int $nowMs, int $warnBeforeSec): bool
    {
        if ($warnBeforeSec <= 0 || $endAtMs <= 0 || $nowMs >= $endAtMs) {
            return false;
        }

        return $nowMs >= $endAtMs - $warnBeforeSec * 1000;
    }

    public static function phase(bool $permanent, bool $timerRunning, bool $warn): int
    {
        if ($permanent) {
            return self::STATE_PERMANENT;
        }
        if ($timerRunning && $warn) {
            return self::STATE_WARNING;
        }
        if ($timerRunning) {
            return self::STATE_TIMER;
        }

        return self::STATE_OFF;
    }

    /** Blinkphase während der Vorwarnung: an und aus im Takt $blinkMs, beginnend mit „an“. */
    public static function blinkOn(int $nowMs, int $endAtMs, int $warnBeforeSec, int $blinkMs): bool
    {
        $start = $endAtMs - $warnBeforeSec * 1000;
        $elapsed = max(0, $nowMs - $start);

        return intdiv($elapsed, max(self::MIN_BLINK_MS, $blinkMs)) % 2 === 0;
    }

    /**
     * Sollwert eines Ausgangs. Schalter: bool. Dimmer: Prozent.
     *
     * @param array{type: int, brightness: int, warn: int} $output
     * @return bool|int
     */
    public static function outputValue(array $output, int $phase, bool $blinkOn, int $warnDimValue): bool|int
    {
        $dim = $output['type'] === self::TYPE_DIM;
        $warn = $output['warn'];
        if (!$dim && $warn === self::WARN_DIM) {
            $warn = self::WARN_BLINK; /* Schalter können nicht dimmen */
        }
        $off = $dim ? 0 : false;
        if ($phase === self::STATE_OFF) {
            return $off;
        }
        $on = $dim ? max(0, min(100, $output['brightness'])) : true;
        if ($phase === self::STATE_WARNING) {
            if ($warn === self::WARN_BLINK) {
                return $blinkOn ? $on : $off;
            }
            if ($warn === self::WARN_DIM) {
                return max(0, min(100, $warnDimValue));
            }
        }

        return $on;
    }
}
