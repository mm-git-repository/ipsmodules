<?php

declare(strict_types=1);

/*
 * Prüft die Rechenregeln der Treppenhaussteuerung ohne IP-Symcon.
 * Aufruf: php tests/treppenhaus_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/Treppenhaussteuerung/libs/StaircaseLogic.php';

$failures = 0;
$checks = 0;

function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FEHLER {$name}: erwartet " . var_export($expected, true) . ', erhalten ' . var_export($actual, true) . "\n");
    }
}

$S = StaircaseLogic::class;

/* Lux-Fenster A..B, Grenzen eingeschlossen */
check('lux innerhalb', $S::luxOk(30.0, 0.0, 50.0), true);
check('lux untere Grenze', $S::luxOk(0.0, 0.0, 50.0), true);
check('lux obere Grenze', $S::luxOk(50.0, 0.0, 50.0), true);
check('lux darüber', $S::luxOk(50.1, 0.0, 50.0), false);
check('lux ohne Messwert', $S::luxOk(null, 0.0, 50.0), false);

/* Bedingungen: Automatik und Lux */
check('Bedingung: Automatik aus', $S::conditionsMet(false, false, null, 0.0, 50.0), false);
check('Bedingung: Automatik an ohne Lux-Sensor', $S::conditionsMet(true, false, null, 0.0, 50.0), true);
check('Bedingung: Lux im Fenster', $S::conditionsMet(true, true, 20.0, 0.0, 50.0), true);
check('Bedingung: Lux zu hell', $S::conditionsMet(true, true, 80.0, 0.0, 50.0), false);
check('Bedingung: Lux-Sensor ohne Wert', $S::conditionsMet(true, true, null, 0.0, 50.0), false);

/* Restzeit */
check('Restzeit 0 ohne Ende', $S::remaining(0, 1000), 0);
check('Restzeit abgelaufen', $S::remaining(1000, 5000), 0);
check('Restzeit aufgerundet', $S::remaining(10_500, 0), 11);
check('Restzeit genau', $S::remaining(10_000, 0), 10);

/* Auslöser: Start, Neustart nur unter Schwelle, sonst unverändert */
check('Auslöser startet bei aus', $S::triggerAction(false, 0, 30), StaircaseLogic::TRIGGER_START);
check('Auslöser unter Schwelle: Neustart', $S::triggerAction(true, 12, 30), StaircaseLogic::TRIGGER_RETRIGGER);
check('Auslöser über Schwelle: unverändert', $S::triggerAction(true, 90, 30), StaircaseLogic::TRIGGER_KEEP);
check('Schwelle 0: nie Neustart', $S::triggerAction(true, 1, 0), StaircaseLogic::TRIGGER_KEEP);
check('Ende nach Auslöser', $S::endAtAfterTrigger(1_000_000, 120), 1_000_000 + 120_000);
check('Nachlauf ab Ende', $S::extend(10_000, 5_000, 60), 10_000 + 60_000);
check('Nachlauf ab Jetzt, wenn abgelaufen', $S::extend(5_000, 9_000, 60), 9_000 + 60_000);

/* Vorwarnung */
check('Vorwarnung aus bei 0', $S::warnActive(100_000, 95_000, 0), false);
check('Vorwarnung vor Beginn', $S::warnActive(100_000, 85_000, 10), false);
check('Vorwarnung ab Beginn', $S::warnActive(100_000, 90_000, 10), true);
check('Vorwarnung nach Ende', $S::warnActive(100_000, 100_000, 10), false);

/* Zustand */
check('Phase Aus', $S::phase(false, false, false), StaircaseLogic::STATE_OFF);
check('Phase Timer', $S::phase(false, true, false), StaircaseLogic::STATE_TIMER);
check('Phase Vorwarnung', $S::phase(false, true, true), StaircaseLogic::STATE_WARNING);
check('Phase Dauerlicht gewinnt', $S::phase(true, true, true), StaircaseLogic::STATE_PERMANENT);
check('Phase Dauerlicht ohne Timer', $S::phase(true, false, false), StaircaseLogic::STATE_PERMANENT);

/* Blinktakt: beginnt mit „an“, wechselt je Takt */
check('Blink Start an', $S::blinkOn(90_000, 100_000, 10, 500), true);
check('Blink nach 0,5 s aus', $S::blinkOn(90_500, 100_000, 10, 500), false);
check('Blink nach 1 s wieder an', $S::blinkOn(91_000, 100_000, 10, 500), true);
check('Blink Mindesttakt', $S::blinkOn(90_050, 100_000, 10, 10), true);

/* Ausgänge: Schalter */
$switch = ['type' => StaircaseLogic::TYPE_SWITCH, 'brightness' => 100, 'warn' => StaircaseLogic::WARN_NONE];
$switchBlink = ['type' => StaircaseLogic::TYPE_SWITCH, 'brightness' => 100, 'warn' => StaircaseLogic::WARN_BLINK];
$switchDim = ['type' => StaircaseLogic::TYPE_SWITCH, 'brightness' => 100, 'warn' => StaircaseLogic::WARN_DIM];
check('Schalter aus', $S::outputValue($switch, StaircaseLogic::STATE_OFF, true, 20), false);
check('Schalter Timer an', $S::outputValue($switch, StaircaseLogic::STATE_TIMER, true, 20), true);
check('Schalter Dauerlicht an', $S::outputValue($switch, StaircaseLogic::STATE_PERMANENT, true, 20), true);
check('Schalter Vorwarnung ohne Blinken an', $S::outputValue($switch, StaircaseLogic::STATE_WARNING, false, 20), true);
check('Schalter blinkt aus', $S::outputValue($switchBlink, StaircaseLogic::STATE_WARNING, false, 20), false);
check('Schalter blinkt an', $S::outputValue($switchBlink, StaircaseLogic::STATE_WARNING, true, 20), true);
check('Schalter „Dimmen“ wird zu Blinken', $S::outputValue($switchDim, StaircaseLogic::STATE_WARNING, false, 20), false);
check('Blinken nur in Vorwarnung', $S::outputValue($switchBlink, StaircaseLogic::STATE_TIMER, false, 20), true);

/* Ausgänge: Dimmer in Prozent */
$dim = ['type' => StaircaseLogic::TYPE_DIM, 'brightness' => 70, 'warn' => StaircaseLogic::WARN_NONE];
$dimBlink = ['type' => StaircaseLogic::TYPE_DIM, 'brightness' => 70, 'warn' => StaircaseLogic::WARN_BLINK];
$dimDim = ['type' => StaircaseLogic::TYPE_DIM, 'brightness' => 70, 'warn' => StaircaseLogic::WARN_DIM];
check('Dimmer aus', $S::outputValue($dim, StaircaseLogic::STATE_OFF, true, 20), 0);
check('Dimmer Helligkeit', $S::outputValue($dim, StaircaseLogic::STATE_TIMER, true, 20), 70);
check('Dimmer Vorwarnung ohne Warnart', $S::outputValue($dim, StaircaseLogic::STATE_WARNING, false, 20), 70);
check('Dimmer blinkt an', $S::outputValue($dimBlink, StaircaseLogic::STATE_WARNING, true, 20), 70);
check('Dimmer blinkt aus', $S::outputValue($dimBlink, StaircaseLogic::STATE_WARNING, false, 20), 0);
check('Dimmer dimmt auf Vorwarnwert', $S::outputValue($dimDim, StaircaseLogic::STATE_WARNING, true, 20), 20);
check('Dimmer dimmt nur in Vorwarnung', $S::outputValue($dimDim, StaircaseLogic::STATE_TIMER, true, 20), 70);
check('Dimmer Helligkeit wird begrenzt', $S::outputValue(['type' => 1, 'brightness' => 250, 'warn' => 0], StaircaseLogic::STATE_TIMER, true, 20), 100);

/* Gemischte Ausgänge: je Ausgang eigener Wert in derselben Phase */
$mix = [$switch, $dim];
$values = array_map(fn (array $o) => $S::outputValue($o, StaircaseLogic::STATE_PERMANENT, true, 20), $mix);
check('gemischt Dauerlicht', $values, [true, 70]);

/* Auslöser: Einschalten braucht alle Bedingungen, Nachtriggern nur die Automatik */
check('Einschalten mit Bedingungen', $S::mayTrigger(false, true, true), true);
check('Einschalten ohne Lux-Bedingung', $S::mayTrigger(false, true, false), false);
check('Nachtriggern trotz Lux außerhalb', $S::mayTrigger(true, true, false), true);
check('Nachtriggern ohne Automatik', $S::mayTrigger(true, false, false), false);

/* Anhaltende Bewegung ohne neue Nachricht */
check('Halten unter Schwelle', $S::motionHold(true, true, 20, 30), true);
check('Halten über Schwelle', $S::motionHold(true, true, 60, 30), false);
check('Halten ohne Bewegung', $S::motionHold(false, true, 20, 30), false);
check('Halten bei aus', $S::motionHold(true, false, 0, 30), false);
check('Halten bei Schwelle 0', $S::motionHold(true, true, 1, 0), false);

/* Schreibskript: ein Thread je Ausgang, schreibt nur mit der neuesten Nummer */
check(
    'Skript Schalter an',
    $S::writeScript(555, 12345, true, 3),
    "if (IPS_SemaphoreEnter('THS_OUT_12345', 10000)) { try { if (THS_OutputSequence(555, 12345) === 3) { RequestAction(12345, true); } } finally { IPS_SemaphoreLeave('THS_OUT_12345'); } }"
);
check(
    'Skript Dimmer 0',
    $S::writeScript(555, 99, 0, 1),
    "if (IPS_SemaphoreEnter('THS_OUT_99', 10000)) { try { if (THS_OutputSequence(555, 99) === 1) { RequestAction(99, 0); } } finally { IPS_SemaphoreLeave('THS_OUT_99'); } }"
);
check(
    'Skript ohne Aktion setzt Wert',
    $S::writeScript(555, 7, false, 2, false),
    "if (IPS_SemaphoreEnter('THS_OUT_7', 10000)) { try { if (THS_OutputSequence(555, 7) === 2) { SetValue(7, false); } } finally { IPS_SemaphoreLeave('THS_OUT_7'); } }"
);
check('Skript ohne Rückfall bei Aktion', str_contains($S::writeScript(555, 7, true, 2), 'SetValue'), false);

/* An/Aus eines Ausgangs */
check('isOn true', $S::isOn(true), true);
check('isOn false', $S::isOn(false), false);
check('isOn Dimmer 70', $S::isOn(70), true);
check('isOn Dimmer 0', $S::isOn(0), false);
check('isOn Dimmer 0.5', $S::isOn(0.5), true);

/* Extern geschaltet: an startet, aus stoppt, eigene Befehle und Automatik aus zählen nicht */
$OFF = StaircaseLogic::STATE_OFF;
$TIMER = StaircaseLogic::STATE_TIMER;
$PERM = StaircaseLogic::STATE_PERMANENT;
check('extern an bei aus', $S::externalChange(true, $OFF, true, false, 100_000, 10_000), StaircaseLogic::EXTERNAL_START);
check('extern an ohne Sollwert', $S::externalChange(true, $OFF, true, null, 100_000, 0), StaircaseLogic::EXTERNAL_START);
check('extern Dimmer an bei aus', $S::externalChange(true, $OFF, 40.0, 0, 100_000, 10_000), StaircaseLogic::EXTERNAL_START);
check('extern aus bei Timer', $S::externalChange(true, $TIMER, false, true, 100_000, 10_000), StaircaseLogic::EXTERNAL_STOP);
check('extern aus bei Dauerlicht', $S::externalChange(true, $PERM, 0, 70, 100_000, 10_000), StaircaseLogic::EXTERNAL_STOP);
check('extern bei Automatik aus', $S::externalChange(false, $OFF, true, false, 100_000, 10_000), StaircaseLogic::EXTERNAL_IGNORE);
check('Rückmeldung eigener Befehl', $S::externalChange(true, $OFF, true, false, 100_000, 98_000), StaircaseLogic::EXTERNAL_IGNORE);
check('Grenze Schonzeit', $S::externalChange(true, $OFF, true, false, 100_000, 97_000), StaircaseLogic::EXTERNAL_START);
check('Wert wie Soll', $S::externalChange(true, $TIMER, true, true, 100_000, 10_000), StaircaseLogic::EXTERNAL_IGNORE);
check('Dimmer anderer Wert, gleicher Zustand', $S::externalChange(true, $TIMER, 50, 70, 100_000, 10_000), StaircaseLogic::EXTERNAL_IGNORE);
check('extern aus bei aus', $S::externalChange(true, $OFF, false, true, 100_000, 10_000), StaircaseLogic::EXTERNAL_IGNORE);
check('extern an bei Timer', $S::externalChange(true, $TIMER, true, false, 100_000, 10_000), StaircaseLogic::EXTERNAL_IGNORE);

echo $failures === 0 ? "OK: {$checks} Prüfungen\n" : "{$failures} von {$checks} Prüfungen fehlgeschlagen\n";
exit($failures === 0 ? 0 : 1);
