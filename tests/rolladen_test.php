<?php

declare(strict_types=1);

/*
 * Prüft die Rechenregeln der Rolladensteuerung und die Wertprüfung des HomeDisplays ohne IP-Symcon.
 * Aufruf: php tests/rolladen_test.php
 */

date_default_timezone_set('Europe/Berlin');

$root = dirname(__DIR__);
require_once $root . '/Rolladensteuerung/libs/ShutterMotion.php';
require_once $root . '/Rolladensteuerung/libs/ShutterAutomatic.php';
require_once $root . '/HomeDisplay/libs/PanelSchema.php';
require_once $root . '/HomeDisplay/libs/PanelActionGuard.php';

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

function throws(string $name, callable $call): void
{
    global $failures, $checks;
    $checks++;
    try {
        $call();
        $failures++;
        fwrite(STDERR, "FEHLER {$name}: keine Ausnahme\n");
    } catch (InvalidArgumentException) {
    }
}

/* Laufzeiten */
check('stepMs 2,5 s', RolladenMotion::stepMs(2.5), 2500);
check('stepMs Untergrenze', RolladenMotion::stepMs(0.01), RolladenMotion::MIN_STEP_MS);
check('stepMs Obergrenze', RolladenMotion::stepMs(9999), RolladenMotion::MAX_STEP_MS);
check('extraMs negativ', RolladenMotion::extraMs(-3), 0);

check('Offen nach 50', RolladenMotion::plan(100, 50, 2500, 1500), ['direction' => RolladenMotion::DOWN, 'durationMs' => 5000]);
check('50 nach Zu mit Nachlauf', RolladenMotion::plan(50, 0, 2500, 1500), ['direction' => RolladenMotion::DOWN, 'durationMs' => 6500]);
check('Zu nach Offen', RolladenMotion::plan(0, 100, 2500, 1500), ['direction' => RolladenMotion::UP, 'durationMs' => 11500]);
check('50 nach 75', RolladenMotion::plan(50, 75, 2500, 1500), ['direction' => RolladenMotion::UP, 'durationMs' => 2500]);
check('gleiche Stufe', RolladenMotion::plan(50, 50, 2500, 1500), ['direction' => RolladenMotion::IDLE, 'durationMs' => 0]);
check('Zu nochmal: nur Nachlauf', RolladenMotion::plan(0, 0, 2500, 1500), ['direction' => RolladenMotion::DOWN, 'durationMs' => 1500]);
check('Offen nochmal: nur Nachlauf', RolladenMotion::plan(100, 100, 2500, 1500), ['direction' => RolladenMotion::UP, 'durationMs' => 1500]);
check('Endlage ohne Nachlauf', RolladenMotion::plan(0, 0, 2500, 0), ['direction' => RolladenMotion::IDLE, 'durationMs' => 0]);
check('aus Zwischenstand', RolladenMotion::plan(62.5, 25, 2000, 0), ['direction' => RolladenMotion::DOWN, 'durationMs' => 3000]);

/* Unterbrechung: Position während der Fahrt */
$run = ['direction' => RolladenMotion::DOWN, 'from' => 100.0, 'target' => 0, 'startMs' => 0, 'endMs' => 11500];
check('nach 0 s', RolladenMotion::estimate($run, 0, 2500), 100.0);
check('nach 5 s', RolladenMotion::estimate($run, 5000, 2500), 50.0);
check('nach 10 s', RolladenMotion::estimate($run, 10000, 2500), 0.0);
check('im Nachlauf', RolladenMotion::estimate($run, 11000, 2500), 0.0);
check('nach dem Ende', RolladenMotion::estimate($run, 20000, 2500), 0.0);
$up = ['direction' => RolladenMotion::UP, 'from' => 25.0, 'target' => 75, 'startMs' => 1000, 'endMs' => 6000];
check('auf nach 1,25 s', RolladenMotion::estimate($up, 2250, 2500), 37.5);
check('auf nicht über Ziel', RolladenMotion::estimate($up, 5999, 2500) <= 75.0, true);

check('nearestStep 37', RolladenMotion::nearestStep(37), 25);
check('nearestStep 63', RolladenMotion::nearestStep(63), 75);
check('nearestStep über 100', RolladenMotion::nearestStep(130), 100);
check('label Offen', RolladenMotion::label(100), 'Offen');
check('label Zu', RolladenMotion::label(0), 'Zu');
check('label 75', RolladenMotion::label(75), '75 %');
check('secondsLabel 2,5', RolladenMotion::secondsLabel(2500), '2,5 s');
check('secondsLabel 3', RolladenMotion::secondsLabel(3000), '3 s');
check('secondsLabel 1,25', RolladenMotion::secondsLabel(1250), '1,25 s');
check('isTarget 50', RolladenMotion::isTarget(50), true);
check('isTarget 40', RolladenMotion::isTarget(40), false);

/* Referenzfahrt bei unbekannter Position */
check('Referenz Zu', RolladenMotion::reference(0), [100.0, 0, null]);
check('Referenz Offen', RolladenMotion::reference(100), [0.0, 100, null]);
check('Referenz Zwischenstufe', RolladenMotion::reference(50), [0.0, 100, 50]);
check('Referenz Zu fährt voll', RolladenMotion::plan(100.0, 0, 2500, 1500), ['direction' => RolladenMotion::DOWN, 'durationMs' => 11500]);

/* Kalibrierung: Laufzeit aus der Zeit für den vollen Weg */
check('Messung 10,4 s', RolladenMotion::stepSecondsFromTravel(10400), 2.6);
check('Messung 10 s', RolladenMotion::stepSecondsFromTravel(10000), 2.5);
check('Messung zu kurz', RolladenMotion::stepSecondsFromTravel(400), null);
check('Messung zu lang', RolladenMotion::stepSecondsFromTravel(600000), null);
check('Runter ab Offen', RolladenMotion::isFullTravelStart(RolladenMotion::DOWN, 100.0), true);
check('Runter ab 75', RolladenMotion::isFullTravelStart(RolladenMotion::DOWN, 75.0), false);
check('Hoch ab Zu', RolladenMotion::isFullTravelStart(RolladenMotion::UP, 0.0), true);
check('Hoch ab 25', RolladenMotion::isFullTravelStart(RolladenMotion::UP, 25.0), false);
check('Stillstand misst nicht', RolladenMotion::isFullTravelStart(RolladenMotion::IDLE, 0.0), false);

/* Schaltfolge: Richtung nur ohne Strom umschalten */
check('Start ohne Richtungswechsel', RolladenMotion::switchSteps(false), ['power_on']);
check('Richtungswechsel immer ohne Strom', RolladenMotion::switchSteps(true), ['power_off', 'pause', 'direction', 'settle', 'power_on']);
foreach ([false, true] as $change) {
    $steps = RolladenMotion::switchSteps($change);
    check('endet mit Strom an', end($steps), 'power_on');
    $powerOn = false;
    $directionSafe = true;
    foreach ($steps as $step) {
        if ($step === 'power_on') {
            $powerOn = true;
        }
        if ($step === 'power_off') {
            $powerOn = false;
        }
        if ($step === 'direction' && $powerOn) {
            $directionSafe = false;
        }
    }
    check('Richtung nie unter Strom', $directionSafe, true);
}

/* Zeitplan */
$day = (int) strtotime('2026-06-15 00:00:00');
check('minutes', RolladenAutomatic::minutes('07:30'), 450);
check('minutes ungültig', RolladenAutomatic::minutes('x'), 0);
check('timeText SelectTime', RolladenAutomatic::timeText('{"hour":7,"minute":5,"second":0}', '06:00'), '07:05');
check('timeText Text', RolladenAutomatic::timeText('21:15', '06:00'), '21:15');
check('timeText Rückfall', RolladenAutomatic::timeText('', '06:00'), '06:00');

$timeConfig = ['mode' => RolladenAutomatic::MODE_TIME, 'openTime' => '07:00', 'closeTime' => '20:00'];
$schedule = RolladenAutomatic::schedule($timeConfig, $day + 3600, []);
check('Zeit öffnen', $schedule['open'], $day + 7 * 3600);
check('Zeit schließen', $schedule['close'], $day + 20 * 3600);
check('fällig öffnen', RolladenAutomatic::dueScheduled($schedule, $day + 7 * 3600 - 60, $day + 7 * 3600), [RolladenAutomatic::OPEN]);
check('nicht doppelt', RolladenAutomatic::dueScheduled($schedule, $day + 7 * 3600, $day + 7 * 3600 + 60), []);
check('Nachholen in Reihenfolge', RolladenAutomatic::dueScheduled($schedule, $day, $day + 21 * 3600), [RolladenAutomatic::OPEN, RolladenAutomatic::CLOSE]);

$sunConfig = ['mode' => RolladenAutomatic::MODE_SUN, 'sunOpenOffset' => 30, 'sunCloseOffset' => -15, 'earliestOpen' => '06:30'];
$sun = ['sunrise' => $day + 5 * 3600, 'sunset' => $day + 21 * 3600 + 30 * 60];
$sunSchedule = RolladenAutomatic::schedule($sunConfig, $day + 3600, $sun);
check('Sonne frühestens', $sunSchedule['open'], $day + 6 * 3600 + 30 * 60);
check('Sonne schließen mit Versatz', $sunSchedule['close'], $day + 21 * 3600 + 15 * 60);
$late = RolladenAutomatic::schedule($sunConfig, $day, ['sunrise' => $day + 7 * 3600]);
check('Sonne öffnen mit Versatz', $late['open'], $day + 7 * 3600 + 30 * 60);
check('Sonne ohne Untergang', $late['close'], null);
check('Modus aus', RolladenAutomatic::schedule(['mode' => 0], $day, $sun), ['open' => null, 'close' => null]);

/* Helligkeit mit Haltezeit und Hysterese */
$luxConfig = ['luxOpen' => 500, 'luxClose' => 50, 'luxDelay' => 10, 'earliestOpen' => '06:00'];
$state = [];
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 800, $day + 5 * 3600, $state);
check('hell vor frühestens', $event, null);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 800, $day + 6 * 3600, $state);
check('hell nach Haltezeit', $event, RolladenAutomatic::OPEN);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 900, $day + 7 * 3600, $state);
check('nur einmal öffnen', $event, null);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 200, $day + 13 * 3600, $state);
check('Zwischenbereich', $event, null);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 30, $day + 20 * 3600, $state);
check('dunkel beginnt', $event, null);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 60, $day + 20 * 3600 + 300, $state);
check('Hysterese setzt zurück', $event, null);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 30, $day + 20 * 3600 + 360, $state);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 30, $day + 20 * 3600 + 960, $state);
check('dunkel nach Haltezeit', $event, RolladenAutomatic::CLOSE);
[$event, $state] = RolladenAutomatic::evaluateLux($luxConfig, 10, $day + 22 * 3600, $state);
check('nur einmal schließen', $event, null);

$morning = [];
[$event, $morning] = RolladenAutomatic::evaluateLux($luxConfig, 5, $day + 3600, $morning);
[$event, $morning] = RolladenAutomatic::evaluateLux($luxConfig, 5, $day + 3 * 3600, $morning);
check('dunkler Morgen schließt nicht', $event, null);

/* Text der nächsten Fahrt */
check('describe aus', RolladenAutomatic::describe(['mode' => 0], true, [], $day), 'Automatik nicht eingerichtet');
check('describe abgeschaltet', RolladenAutomatic::describe($timeConfig, false, $schedule, $day), 'Automatik aus');
check('describe Zeit', RolladenAutomatic::describe($timeConfig, true, $schedule, $day + 8 * 3600), 'Schließen 20:00 (Zu), Öffnen 07:00 (Offen)');
check('describe Lux', RolladenAutomatic::describe(['mode' => 3, 'luxOpen' => 1500, 'luxClose' => 50, 'closePosition' => 25], true, [], $day), 'Hell ab 1.500 lx: Offen, dunkel unter 50 lx: 25 %');
check('describe ohne Sonne', RolladenAutomatic::describe($sunConfig, true, ['open' => null, 'close' => null], $day), 'Sonnenzeiten fehlen (Standort-Instanz prüfen)');

/* HomeDisplay: nur die fünf Stufen, Stopp nur bei Rolladensteuerung */
foreach ([0, 25, 50, 75, 100] as $step) {
    check("Stufe {$step}", HomeDisplayPanelActionGuard::shutterValue($step, false), $step);
}
check('Stufe als Text', HomeDisplayPanelActionGuard::shutterValue('75', false), 75);
check('Stopp erlaubt', HomeDisplayPanelActionGuard::shutterValue(-1, true), -1);
throws('Stopp ohne Modul', static fn () => HomeDisplayPanelActionGuard::shutterValue(-1, false));
throws('Zwischenwert', static fn () => HomeDisplayPanelActionGuard::shutterValue(40, true));
throws('über 100', static fn () => HomeDisplayPanelActionGuard::shutterValue(125, true));
throws('kein Wert', static fn () => HomeDisplayPanelActionGuard::shutterValue(null, true));

echo $failures === 0 ? "OK: {$checks} Prüfungen\n" : "{$failures} von {$checks} Prüfungen fehlgeschlagen\n";
exit($failures === 0 ? 0 : 1);
