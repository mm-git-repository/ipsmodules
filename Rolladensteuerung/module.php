<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/ShutterMotion.php';
require_once __DIR__ . '/libs/ShutterAutomatic.php';

/**
 * Rollläden eines Raums über je einen Richtungs- und einen Stromschalter.
 * Der Richtungsschalter wählt Auf oder Ab, der Stromschalter schaltet den Motor ein oder aus.
 *
 * Jeder Rollladen hat die Variable „Pos<n>“ (0 = zu bis 100 = offen in 25-%-Schritten) mit Aktion.
 * Hausanzeige, IPS-Kachel und Automatik schreiben nur Zielwerte; die Fahrt über die Laufzeit
 * erledigt dieses Modul. -1 hält den Rollladen an.
 */
class Rolladensteuerung extends IPSModuleStrict
{
    private const MODULE_VERSION = '1.0';
    private const MODULE_BUILD = 3;
    private const LOCATION_MODULE = '{45E97A63-F870-408A-B259-2933F7EABF74}';
    private const MAX_SHUTTERS = 16;
    private const LIVE_TICK_MS = 1000;
    private const CATCH_UP_SEC = 900;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Shutters', '[]');
        $this->RegisterPropertyInteger('AutoMode', RolladenAutomatic::MODE_OFF);
        $this->RegisterPropertyInteger('OpenPosition', 100);
        $this->RegisterPropertyInteger('ClosePosition', 0);
        $this->RegisterPropertyString('OpenTime', '{"hour":7,"minute":0,"second":0}');
        $this->RegisterPropertyString('CloseTime', '{"hour":20,"minute":0,"second":0}');
        $this->RegisterPropertyString('EarliestOpen', '{"hour":6,"minute":0,"second":0}');
        $this->RegisterPropertyInteger('SunOpenOffset', 0);
        $this->RegisterPropertyInteger('SunCloseOffset', 0);
        $this->RegisterPropertyInteger('LuxVariable', 0);
        $this->RegisterPropertyFloat('LuxOpen', 500.0);
        $this->RegisterPropertyFloat('LuxClose', 50.0);
        $this->RegisterPropertyInteger('LuxDelay', 10);

        $this->RegisterAttributeString('Runs', '{}');
        $this->RegisterAttributeString('Positions', '{}');
        $this->RegisterAttributeString('LuxState', '{}');
        $this->RegisterAttributeInteger('LastCheck', 0);

        $this->RegisterTimer('MotionTick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'MotionTick\', \'\');');
        $this->RegisterTimer('AutoTick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'AutoTick\', \'\');');

        $this->ensureProfiles();
        $this->RegisterVariableBoolean('Automatic', 'Automatik', '~Switch', 1);
        $this->EnableAction('Automatic');
        $this->RegisterVariableString('NextEvent', 'Nächste Fahrt', '', 2);
        $this->RegisterVariableString('LastEvent', 'Letzte Fahrt', '', 3);
        $this->RegisterVariableString('ModuleVersion', 'Modulversion', '', 999);

        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
        $this->ensureProfiles();
        $this->SetValue('ModuleVersion', self::MODULE_VERSION . ' (Build ' . self::MODULE_BUILD . ')');

        $shutters = $this->shutters();
        foreach ($shutters as $index => $shutter) {
            $this->MaintainVariable('Pos' . $index, $shutter['name'], VARIABLETYPE_INTEGER, 'RLS.Position', $index * 10, true);
            $this->EnableAction('Pos' . $index);
            $this->MaintainVariable('Motion' . $index, $shutter['name'] . ' Fahrt', VARIABLETYPE_INTEGER, 'RLS.Motion', $index * 10 + 1, true);
            $this->renameVariable('Pos' . $index, $shutter['name']);
            $this->renameVariable('Motion' . $index, $shutter['name'] . ' Fahrt');
        }
        for ($index = count($shutters) + 1; $index <= self::MAX_SHUTTERS; $index++) {
            if ($this->variableId('Pos' . $index) > 0) {
                $this->MaintainVariable('Pos' . $index, '', VARIABLETYPE_INTEGER, '', 0, false);
            }
            if ($this->variableId('Motion' . $index) > 0) {
                $this->MaintainVariable('Motion' . $index, '', VARIABLETYPE_INTEGER, '', 0, false);
            }
        }

        if ($shutters === []) {
            $this->SetStatus(104);
        } elseif ($this->missingRelay($shutters)) {
            $this->SetStatus(201);
        } else {
            $this->SetStatus(102);
        }
        $this->SetSummary(count($shutters) === 1 ? '1 Rollladen' : count($shutters) . ' Rollläden');

        $mode = $this->ReadPropertyInteger('AutoMode');
        $this->SetTimerInterval('AutoTick', $mode === RolladenAutomatic::MODE_OFF ? 0 : 60000);
        if ($this->ReadAttributeInteger('LastCheck') <= 0) {
            $this->WriteAttributeInteger('LastCheck', time());
        }
        $runs = $this->runs();
        foreach ($shutters as $index => $shutter) {
            if (!isset($runs[$index])) {
                $this->stopMotor($shutter);
            }
        }
        if ($runs !== []) {
            $this->tick();
        }
        $this->updateNextEvent();
        $this->pushTile();
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        if (!is_array($form)) {
            return '{}';
        }
        $mode = $this->ReadPropertyInteger('AutoMode');
        $this->formVisibility($form['elements'], $mode);
        return (string) json_encode($form, JSON_UNESCAPED_UNICODE);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if (preg_match('/^Pos(\d+)$/', $Ident, $match) === 1) {
            $this->Move((int) $match[1], (int) $Value);
            return;
        }
        switch ($Ident) {
            case 'Automatic':
                $this->SetValue('Automatic', (bool) $Value);
                $this->WriteAttributeInteger('LastCheck', time());
                $this->updateNextEvent();
                $this->pushTile();
                return;
            case 'MotionTick':
                $this->tick();
                return;
            case 'AutoTick':
                $this->autoTick();
                return;
            case 'Move':
                $payload = $this->payload($Value);
                $ok = $this->Move((int) ($payload['shutter'] ?? 0), (int) ($payload['position'] ?? RolladenMotion::STOP));
                echo json_encode(['ok' => $ok]);
                return;
            case 'Stop':
                $payload = $this->payload($Value);
                $shutter = (int) ($payload['shutter'] ?? 0);
                $ok = $shutter > 0 ? $this->Stop($shutter) : $this->StopAll();
                echo json_encode(['ok' => $ok]);
                return;
            case 'MoveAll':
                $payload = $this->payload($Value);
                echo json_encode(['ok' => $this->MoveAll((int) ($payload['position'] ?? RolladenMotion::STOP))]);
                return;
            case 'FormMode':
                $this->updateFormVisibility((int) $Value);
                return;
        }
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    /** Fährt Rollladen $Shutter (ab 1) auf $Position (0, 25, 50, 75, 100) oder hält ihn mit -1 an. */
    public function Move(int $Shutter, int $Position): bool
    {
        $shutters = $this->shutters();
        if (!isset($shutters[$Shutter])) {
            return false;
        }
        if ($Position !== RolladenMotion::STOP && !RolladenMotion::isTarget($Position)) {
            return false;
        }
        if (!$this->lock()) {
            return false;
        }
        try {
            $this->moveLocked($Shutter, $shutters[$Shutter], $Position);
        } finally {
            $this->unlock();
        }
        $this->pushTile();
        return true;
    }

    public function Stop(int $Shutter): bool
    {
        return $this->Move($Shutter, RolladenMotion::STOP);
    }

    public function StopAll(): bool
    {
        $ok = true;
        foreach (array_keys($this->shutters()) as $index) {
            $ok = $this->Move($index, RolladenMotion::STOP) && $ok;
        }
        return $ok;
    }

    public function MoveAll(int $Position): bool
    {
        $ok = true;
        foreach (array_keys($this->shutters()) as $index) {
            $ok = $this->Move($index, $Position) && $ok;
        }
        return $ok;
    }

    /** Für die Hausanzeige: Name, Laufzeit, Position und Fahrt eines Rollladens als JSON. */
    public function GetShutterInfo(int $Shutter): string
    {
        $shutters = $this->shutters();
        if (!isset($shutters[$Shutter])) {
            return '{}';
        }
        return (string) json_encode($this->shutterPayload($Shutter, $shutters[$Shutter]), JSON_UNESCAPED_UNICODE);
    }

    public function GetVisualizationTile(): string
    {
        $html = @file_get_contents(__DIR__ . '/web/tile.html');
        $css = @file_get_contents(__DIR__ . '/web/tile.css');
        $js = @file_get_contents(__DIR__ . '/web/tile.js');
        if (!is_string($html) || !is_string($css) || !is_string($js)) {
            return '<div>Kachel fehlt</div>';
        }
        $json = json_encode($this->tilePayload(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
        return str_replace(
            ['{{INLINE_CSS}}', '{{INLINE_JS}}', '{{INITIAL_JSON}}'],
            [$css, $js, is_string($json) ? $json : '{}'],
            $html
        );
    }

    /** @param array<string, mixed> $shutter */
    private function moveLocked(int $index, array $shutter, int $target): void
    {
        $nowMs = $this->nowMs();
        $runs = $this->runs();
        $positions = $this->positions();
        $run = $runs[$index] ?? null;
        $current = is_array($run)
            ? RolladenMotion::estimate($run, $nowMs, $shutter['stepMs'])
            : (float) ($positions[$index] ?? $this->currentValue($index));

        if ($target === RolladenMotion::STOP) {
            $this->stopMotor($shutter);
            unset($runs[$index]);
            $this->settle($index, $current, $runs, $positions);
            return;
        }

        $plan = RolladenMotion::plan($current, $target, $shutter['stepMs'], $shutter['extraMs']);
        if ($plan['direction'] === RolladenMotion::IDLE) {
            if (is_array($run)) {
                $this->stopMotor($shutter);
                unset($runs[$index]);
            }
            $this->settle($index, (float) $target, $runs, $positions);
            return;
        }

        $previous = is_array($run) ? (int) $run['direction'] : RolladenMotion::IDLE;
        if ($previous !== $plan['direction']) {
            $this->startMotor($shutter, $plan['direction']);
            $nowMs = $this->nowMs();
        }
        $runs[$index] = [
            'direction' => $plan['direction'],
            'from' => $current,
            'target' => $target,
            'startMs' => $nowMs,
            'endMs' => $nowMs + $plan['durationMs'],
        ];
        $positions[$index] = $current;
        $this->saveRuns($runs);
        $this->savePositions($positions);
        $this->SetValue('Motion' . $index, $plan['direction']);
        $this->SendDebug('Fahrt', sprintf(
            '%s: %s von %d %% nach %d %%, %s',
            $shutter['name'],
            RolladenMotion::motionLabel($plan['direction']),
            (int) round($current),
            $target,
            RolladenMotion::secondsLabel($plan['durationMs'])
        ), 0);
        $this->scheduleTick($runs);
    }

    /**
     * @param array<int, array<string, mixed>> $runs
     * @param array<int, float> $positions
     */
    private function settle(int $index, float $position, array $runs, array $positions): void
    {
        $positions[$index] = RolladenMotion::clamp($position);
        $this->saveRuns($runs);
        $this->savePositions($positions);
        $this->SetValue('Pos' . $index, (int) round($positions[$index]));
        $this->SetValue('Motion' . $index, RolladenMotion::IDLE);
        $this->scheduleTick($runs);
    }

    private function tick(): void
    {
        if (!$this->lock()) {
            $this->SetTimerInterval('MotionTick', 200);
            return;
        }
        try {
            $shutters = $this->shutters();
            $runs = $this->runs();
            $positions = $this->positions();
            $nowMs = $this->nowMs();
            foreach ($runs as $index => $run) {
                $shutter = $shutters[$index] ?? null;
                if ($shutter === null) {
                    unset($runs[$index]);
                    continue;
                }
                if ((int) $run['endMs'] <= $nowMs + 20) {
                    $this->stopMotor($shutter);
                    unset($runs[$index]);
                    $positions[$index] = (float) $run['target'];
                    $this->SetValue('Pos' . $index, (int) $run['target']);
                    $this->SetValue('Motion' . $index, RolladenMotion::IDLE);
                    continue;
                }
                $live = (int) round(RolladenMotion::estimate($run, $nowMs, $shutter['stepMs']));
                if ($this->currentValue($index) !== $live) {
                    $this->SetValue('Pos' . $index, $live);
                }
            }
            $this->saveRuns($runs);
            $this->savePositions($positions);
            $this->scheduleTick($runs);
        } finally {
            $this->unlock();
        }
        $this->pushTile();
    }

    /** @param array<int, array<string, mixed>> $runs */
    private function scheduleTick(array $runs): void
    {
        if ($runs === []) {
            $this->SetTimerInterval('MotionTick', 0);
            return;
        }
        $nowMs = $this->nowMs();
        $next = PHP_INT_MAX;
        foreach ($runs as $run) {
            $next = min($next, (int) $run['endMs'] - $nowMs);
        }
        $this->SetTimerInterval('MotionTick', max(50, min(self::LIVE_TICK_MS, $next)));
    }

    /** Strom aus; die Richtung bleibt stehen. @param array<string, mixed> $shutter */
    private function stopMotor(array $shutter): void
    {
        $this->writeSwitch($shutter['power'], false);
    }

    /**
     * Startet den Motor in $direction. Die Richtung wechselt nur ohne Strom (siehe RolladenMotion::switchSteps).
     *
     * @param array<string, mixed> $shutter
     */
    private function startMotor(array $shutter, int $direction): void
    {
        $wanted = $this->directionOn($shutter, $direction);
        $current = $this->readSwitch($shutter['direction']);
        $directionChange = $current !== $wanted;
        foreach (RolladenMotion::switchSteps($directionChange) as $step) {
            match ($step) {
                RolladenMotion::OP_POWER_OFF => $this->writeSwitch($shutter['power'], false),
                RolladenMotion::OP_PAUSE => IPS_Sleep(RolladenMotion::REVERSE_PAUSE_MS),
                RolladenMotion::OP_DIRECTION => $this->writeSwitch($shutter['direction'], $wanted),
                RolladenMotion::OP_SETTLE => IPS_Sleep(RolladenMotion::DIRECTION_SETTLE_MS),
                RolladenMotion::OP_POWER_ON => $this->writeSwitch($shutter['power'], true),
            };
        }
    }

    /** Wert des Richtungsschalters, der die Laufrichtung $direction wählt. @param array<string, mixed> $shutter */
    private function directionOn(array $shutter, int $direction): bool
    {
        $upIsOn = (bool) $shutter['directionOnIsUp'];
        return $direction === RolladenMotion::UP ? $upIsOn : !$upIsOn;
    }

    /** Liest einen Schalter; null, wenn die Variable fehlt. */
    private function readSwitch(int $variableId): ?bool
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return null;
        }
        return (bool) GetValue($variableId);
    }

    private function writeSwitch(int $variableId, bool $on): void
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return;
        }
        $variable = IPS_GetVariable($variableId);
        $type = (int) $variable['VariableType'];
        $value = match ($type) {
            VARIABLETYPE_BOOLEAN => $on,
            VARIABLETYPE_INTEGER => $on ? 1 : 0,
            VARIABLETYPE_FLOAT => $on ? 1.0 : 0.0,
            default => $on ? '1' : '0',
        };
        $hasAction = (int) ($variable['VariableCustomAction'] ?? 0) > 0 || (int) ($variable['VariableAction'] ?? 0) > 0;
        try {
            if ($hasAction) {
                RequestAction($variableId, $value);
            } else {
                SetValue($variableId, $value);
            }
        } catch (Throwable $error) {
            $this->LogMessage('Relais ' . $variableId . ': ' . $error->getMessage(), KL_WARNING);
        }
    }

    private function autoTick(): void
    {
        $mode = $this->ReadPropertyInteger('AutoMode');
        $now = time();
        $lastCheck = max($this->ReadAttributeInteger('LastCheck'), $now - self::CATCH_UP_SEC);
        $this->WriteAttributeInteger('LastCheck', $now);
        if ($mode === RolladenAutomatic::MODE_OFF || !$this->GetValue('Automatic')) {
            $this->updateNextEvent();
            return;
        }
        $config = $this->autoConfig();
        if ($mode === RolladenAutomatic::MODE_LUX) {
            $luxId = $this->ReadPropertyInteger('LuxVariable');
            if ($luxId <= 0 || !IPS_VariableExists($luxId)) {
                return;
            }
            $state = json_decode($this->ReadAttributeString('LuxState'), true);
            [$event, $state] = RolladenAutomatic::evaluateLux($config, (float) GetValue($luxId), $now, is_array($state) ? $state : []);
            $this->WriteAttributeString('LuxState', (string) json_encode($state));
            if ($event !== null) {
                $this->runAutomatic($event, 'Helligkeit');
            }
        } else {
            $schedule = RolladenAutomatic::schedule($config, $now, $this->sunTimes($now));
            foreach (RolladenAutomatic::dueScheduled($schedule, $lastCheck, $now) as $event) {
                $this->runAutomatic($event, $mode === RolladenAutomatic::MODE_SUN ? 'Sonnenstand' : 'Zeit');
            }
        }
        $this->updateNextEvent();
    }

    private function runAutomatic(string $event, string $source): void
    {
        $position = $event === RolladenAutomatic::OPEN
            ? $this->ReadPropertyInteger('OpenPosition')
            : $this->ReadPropertyInteger('ClosePosition');
        if (!RolladenMotion::isTarget($position)) {
            return;
        }
        $moved = 0;
        foreach ($this->shutters() as $index => $shutter) {
            if ($shutter['automatic'] && $this->Move($index, $position)) {
                $moved++;
            }
        }
        $this->SetValue('LastEvent', sprintf(
            '%s %s: %s (%s, %d Rollläden)',
            date('d.m. H:i'),
            $event === RolladenAutomatic::OPEN ? 'Öffnen' : 'Schließen',
            RolladenMotion::label($position),
            $source,
            $moved
        ));
    }

    /** @return array{sunrise?: int, sunset?: int} */
    private function sunTimes(int $now): array
    {
        $locations = IPS_GetInstanceListByModuleID(self::LOCATION_MODULE);
        if ($locations === []) {
            return [];
        }
        $location = (int) $locations[0];
        [$latitude, $longitude] = $this->coordinates($location);
        if ($latitude !== null && $longitude !== null) {
            $info = date_sun_info((int) strtotime('today 12:00', $now), $latitude, $longitude);
            if (is_array($info) && is_int($info['sunrise'] ?? null) && is_int($info['sunset'] ?? null)) {
                return ['sunrise' => $info['sunrise'], 'sunset' => $info['sunset']];
            }
        }
        $times = [];
        foreach (['sunrise' => 'Sunrise', 'sunset' => 'Sunset'] as $key => $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $location);
            if (is_int($id) && $id > 0) {
                $stamp = (int) GetValue($id);
                if ($stamp > 0) {
                    $times[$key] = (int) strtotime('today', $now) + ($stamp - (int) strtotime('today', $stamp));
                }
            }
        }
        return $times;
    }

    /** @return array{0: float|null, 1: float|null} */
    private function coordinates(int $location): array
    {
        $raw = @IPS_GetProperty($location, 'Location');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['latitude'], $decoded['longitude'])) {
                return [(float) $decoded['latitude'], (float) $decoded['longitude']];
            }
        }
        $latitude = @IPS_GetProperty($location, 'Latitude');
        $longitude = @IPS_GetProperty($location, 'Longitude');
        if (is_numeric($latitude) && is_numeric($longitude)) {
            return [(float) $latitude, (float) $longitude];
        }
        return [null, null];
    }

    /** @return array<string, mixed> */
    private function autoConfig(): array
    {
        return [
            'mode' => $this->ReadPropertyInteger('AutoMode'),
            'openPosition' => $this->ReadPropertyInteger('OpenPosition'),
            'closePosition' => $this->ReadPropertyInteger('ClosePosition'),
            'openTime' => RolladenAutomatic::timeText($this->ReadPropertyString('OpenTime'), '07:00'),
            'closeTime' => RolladenAutomatic::timeText($this->ReadPropertyString('CloseTime'), '20:00'),
            'earliestOpen' => RolladenAutomatic::timeText($this->ReadPropertyString('EarliestOpen'), '06:00'),
            'sunOpenOffset' => $this->ReadPropertyInteger('SunOpenOffset'),
            'sunCloseOffset' => $this->ReadPropertyInteger('SunCloseOffset'),
            'luxOpen' => $this->ReadPropertyFloat('LuxOpen'),
            'luxClose' => $this->ReadPropertyFloat('LuxClose'),
            'luxDelay' => $this->ReadPropertyInteger('LuxDelay'),
        ];
    }

    private function updateNextEvent(): void
    {
        $now = time();
        $config = $this->autoConfig();
        $schedule = RolladenAutomatic::schedule($config, $now, $this->sunTimes($now));
        $text = RolladenAutomatic::describe($config, (bool) $this->GetValue('Automatic'), $schedule, $now);
        if ((string) $this->GetValue('NextEvent') !== $text) {
            $this->SetValue('NextEvent', $text);
            $this->pushTile();
        }
    }

    /** @return array<int, array{name: string, power: int, direction: int, directionOnIsUp: bool, stepMs: int, extraMs: int, automatic: bool}> */
    private function shutters(): array
    {
        $rows = json_decode($this->ReadPropertyString('Shutters'), true);
        if (!is_array($rows)) {
            return [];
        }
        $list = [];
        $index = 1;
        foreach ($rows as $row) {
            if (!is_array($row) || $index > self::MAX_SHUTTERS) {
                continue;
            }
            $name = trim((string) ($row['Name'] ?? ''));
            $list[$index] = [
                'name' => $name !== '' ? $name : 'Rollladen ' . $index,
                'power' => (int) ($row['PowerVariable'] ?? 0),
                'direction' => (int) ($row['DirectionVariable'] ?? 0),
                'directionOnIsUp' => !array_key_exists('DirectionOnIsUp', $row) || (bool) $row['DirectionOnIsUp'],
                'stepMs' => RolladenMotion::stepMs((float) ($row['StepSeconds'] ?? 2.5)),
                'extraMs' => RolladenMotion::extraMs((float) ($row['EndExtraSeconds'] ?? 1.5)),
                'automatic' => !array_key_exists('Automatic', $row) || (bool) $row['Automatic'],
            ];
            $index++;
        }
        return $list;
    }

    /** @param array<int, array<string, mixed>> $shutters */
    private function missingRelay(array $shutters): bool
    {
        foreach ($shutters as $shutter) {
            foreach (['power', 'direction'] as $key) {
                if ($shutter[$key] <= 0 || !IPS_VariableExists($shutter[$key])) {
                    return true;
                }
            }
            if ($shutter['power'] === $shutter['direction']) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function tilePayload(): array
    {
        $list = [];
        foreach ($this->shutters() as $index => $shutter) {
            $list[] = $this->shutterPayload($index, $shutter);
        }
        return [
            'name' => IPS_GetName($this->InstanceID),
            'instanceId' => $this->InstanceID,
            'autoMode' => $this->ReadPropertyInteger('AutoMode'),
            'automatic' => (bool) $this->GetValue('Automatic'),
            'nextEvent' => (string) $this->GetValue('NextEvent'),
            'lastEvent' => (string) $this->GetValue('LastEvent'),
            'shutters' => $list,
        ];
    }

    /**
     * @param array<string, mixed> $shutter
     * @return array<string, mixed>
     */
    private function shutterPayload(int $index, array $shutter): array
    {
        $run = $this->runs()[$index] ?? null;
        return [
            'index' => $index,
            'name' => $shutter['name'],
            'position' => $this->currentValue($index),
            'motion' => $this->variableId('Motion' . $index) > 0 ? (int) $this->GetValue('Motion' . $index) : 0,
            'target' => is_array($run) ? (int) $run['target'] : null,
            'stepMs' => $shutter['stepMs'],
            'stepLabel' => RolladenMotion::secondsLabel($shutter['stepMs']),
            'automatic' => $shutter['automatic'],
        ];
    }

    private function pushTile(): void
    {
        if (!method_exists($this, 'UpdateVisualizationValue')) {
            return;
        }
        $json = json_encode($this->tilePayload(), JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }
        try {
            $this->UpdateVisualizationValue($json);
        } catch (Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
        }
    }

    private function currentValue(int $index): int
    {
        return $this->variableId('Pos' . $index) > 0 ? (int) $this->GetValue('Pos' . $index) : 0;
    }

    private function variableId(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return is_int($id) ? $id : 0;
    }

    private function renameVariable(string $ident, string $name): void
    {
        $id = $this->variableId($ident);
        if ($id > 0 && IPS_GetName($id) !== $name) {
            IPS_SetName($id, $name);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function runs(): array
    {
        $runs = json_decode($this->ReadAttributeString('Runs'), true);
        if (!is_array($runs)) {
            return [];
        }
        $list = [];
        foreach ($runs as $index => $run) {
            if (is_array($run) && isset($run['direction'], $run['from'], $run['target'], $run['startMs'], $run['endMs'])) {
                $list[(int) $index] = $run;
            }
        }
        return $list;
    }

    /** @param array<int, array<string, mixed>> $runs */
    private function saveRuns(array $runs): void
    {
        $this->WriteAttributeString('Runs', (string) json_encode((object) $runs));
    }

    /** @return array<int, float> */
    private function positions(): array
    {
        $positions = json_decode($this->ReadAttributeString('Positions'), true);
        if (!is_array($positions)) {
            return [];
        }
        $list = [];
        foreach ($positions as $index => $value) {
            $list[(int) $index] = (float) $value;
        }
        return $list;
    }

    /** @param array<int, float> $positions */
    private function savePositions(array $positions): void
    {
        $this->WriteAttributeString('Positions', (string) json_encode((object) $positions));
    }

    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    private function lock(): bool
    {
        return IPS_SemaphoreEnter('RLS_' . $this->InstanceID, 5000);
    }

    private function unlock(): void
    {
        IPS_SemaphoreLeave('RLS_' . $this->InstanceID);
    }

    /** @return array<string, mixed> */
    private function payload(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = is_string($value) ? json_decode($value, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    private function ensureProfiles(): void
    {
        if (!IPS_VariableProfileExists('RLS.Position')) {
            IPS_CreateVariableProfile('RLS.Position', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('RLS.Position', 'Jalousie');
        IPS_SetVariableProfileValues('RLS.Position', 0, 100, 25);
        IPS_SetVariableProfileText('RLS.Position', '', '');
        IPS_SetVariableProfileAssociation('RLS.Position', 0, 'Zu', '', 0x37474F);
        IPS_SetVariableProfileAssociation('RLS.Position', 25, '25 %', '', 0x546E7A);
        IPS_SetVariableProfileAssociation('RLS.Position', 50, '50 %', '', 0x78909C);
        IPS_SetVariableProfileAssociation('RLS.Position', 75, '75 %', '', 0x90A4AE);
        IPS_SetVariableProfileAssociation('RLS.Position', 100, 'Offen', '', 0xFFB547);

        if (!IPS_VariableProfileExists('RLS.Motion')) {
            IPS_CreateVariableProfile('RLS.Motion', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('RLS.Motion', 'Jalousie');
        IPS_SetVariableProfileValues('RLS.Motion', 0, 2, 1);
        IPS_SetVariableProfileAssociation('RLS.Motion', RolladenMotion::IDLE, 'Stillstand', '', -1);
        IPS_SetVariableProfileAssociation('RLS.Motion', RolladenMotion::UP, 'fährt auf', 'HollowArrowUp', 0x2F9E44);
        IPS_SetVariableProfileAssociation('RLS.Motion', RolladenMotion::DOWN, 'fährt ab', 'HollowArrowDown', 0x1C7ED6);
    }

    /** @param array<int, array<string, mixed>> $elements */
    private function formVisibility(array &$elements, int $mode): void
    {
        foreach ($elements as &$element) {
            if (!is_array($element)) {
                continue;
            }
            $name = (string) ($element['name'] ?? '');
            $visible = $this->fieldVisible($name, $mode);
            if ($visible !== null) {
                $element['visible'] = $visible;
            }
            if (isset($element['items']) && is_array($element['items'])) {
                $this->formVisibility($element['items'], $mode);
            }
        }
        unset($element);
    }

    private function updateFormVisibility(int $mode): void
    {
        foreach (['OpenTime', 'CloseTime', 'SunOpenOffset', 'SunCloseOffset', 'EarliestOpen', 'LuxVariable', 'LuxOpen', 'LuxClose', 'LuxDelay', 'OpenPosition', 'ClosePosition', 'SunHint'] as $name) {
            $this->UpdateFormField($name, 'visible', (bool) $this->fieldVisible($name, $mode));
        }
    }

    private function fieldVisible(string $name, int $mode): ?bool
    {
        return match ($name) {
            'OpenTime', 'CloseTime' => $mode === RolladenAutomatic::MODE_TIME,
            'SunOpenOffset', 'SunCloseOffset', 'SunHint' => $mode === RolladenAutomatic::MODE_SUN,
            'EarliestOpen' => $mode === RolladenAutomatic::MODE_SUN || $mode === RolladenAutomatic::MODE_LUX,
            'LuxVariable', 'LuxOpen', 'LuxClose', 'LuxDelay' => $mode === RolladenAutomatic::MODE_LUX,
            'OpenPosition', 'ClosePosition' => $mode !== RolladenAutomatic::MODE_OFF,
            default => null,
        };
    }
}
