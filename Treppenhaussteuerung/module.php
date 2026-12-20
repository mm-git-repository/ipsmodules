<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/StaircaseLogic.php';

/**
 * Treppenhaussteuerung: schaltet Licht für eine einstellbare Zeit, ausgelöst durch Schalter oder Bewegung.
 *
 * Schalter wechseln bei laufendem Licht (Toggle), Bewegung startet oder verlängert nur unter der Restzeit-Schwelle.
 * Lux-Fenster und Automatik sind Bedingungen für Auslöser; Dauerlicht umgeht sie. Vor dem Ende blinkt
 * oder dimmt der Ausgang kurz als Hinweis. Ausgänge: Schalter (An/Aus) oder Dimmer (Prozent).
 */
class Treppenhaussteuerung extends IPSModuleStrict
{
    private const MODULE_VERSION = '1.0';
    private const MODULE_BUILD = 5;
    private const MAX_OUTPUTS = 8;
    private const MAX_TRIGGERS = 8;
    private const TICK_MS = 1000;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('SwitchTriggers', '[]');
        $this->RegisterPropertyString('MotionTriggers', '[]');
        $this->RegisterPropertyInteger('DurationSec', 120);
        $this->RegisterPropertyInteger('RetriggerBelowSec', 30);
        $this->RegisterPropertyInteger('ExtendSec', 60);
        $this->RegisterPropertyString('Outputs', '[]');
        $this->RegisterPropertyInteger('LuxVariable', 0);
        $this->RegisterPropertyFloat('LuxMin', 0.0);
        $this->RegisterPropertyFloat('LuxMax', 50.0);
        $this->RegisterPropertyInteger('WarnBeforeSec', 10);
        $this->RegisterPropertyInteger('WarnBlinkMs', 500);
        $this->RegisterPropertyInteger('WarnDimValue', 20);

        $this->RegisterAttributeInteger('EndAt', 0);

        $this->RegisterTimer('StairTick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Tick\', \'\');');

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

        $automaticNew = $this->variableId('Automatic') <= 0;
        $this->MaintainVariable('Automatic', 'Automatik', VARIABLETYPE_BOOLEAN, '~Switch', 0, true);
        $this->EnableAction('Automatic');
        if ($automaticNew) {
            $this->SetValue('Automatic', true);
        }
        $this->MaintainVariable('PermanentLight', 'Dauerlicht', VARIABLETYPE_BOOLEAN, '~Switch', 1, true);
        $this->EnableAction('PermanentLight');
        $this->MaintainVariable('LightState', 'Licht-Status', VARIABLETYPE_INTEGER, 'THS.State', 2, true);
        $this->MaintainVariable('Countdown', 'Sekunden bis Aus', VARIABLETYPE_INTEGER, 'THS.Countdown', 3, true);
        $this->MaintainVariable('ConditionsMet', 'Bedingungen', VARIABLETYPE_BOOLEAN, 'THS.Conditions', 4, true);
        $this->MaintainVariable('ModuleVersion', 'Modulversion', VARIABLETYPE_STRING, '', 999, true);
        $this->SetValue('ModuleVersion', self::MODULE_VERSION . ' (Build ' . self::MODULE_BUILD . ')');

        foreach ($this->GetMessageList() as $senderId => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderId, $message);
            }
        }
        $watched = array_merge(
            $this->triggerVariables('SwitchTriggers'),
            $this->triggerVariables('MotionTriggers'),
            array_column($this->outputs(), 'variable')
        );
        foreach (array_unique($watched) as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
        $lux = $this->luxVariableId();
        if ($lux > 0) {
            $this->RegisterMessage($lux, VM_UPDATE);
        }

        $this->SetStatus($this->outputs() === [] ? 201 : 102);
        $this->SetSummary(count($this->outputs()) . ' Ausgang' . (count($this->outputs()) === 1 ? '' : 'e'));
        $this->locked(fn () => $this->evaluate());
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE || !IPS_ObjectExists($SenderID)) {
            return;
        }
        $this->locked(fn () => $this->handleMessage($SenderID, $Data));
    }

    /** @param array<int, mixed> $Data */
    private function handleMessage(int $SenderID, array $Data): void
    {
        $this->SendDebug('Nachricht', IPS_GetName($SenderID) . ' (' . $SenderID . ') = ' . var_export($Data[0] ?? null, true), 0);
        $value = (bool) ($Data[0] ?? false);
        /* Ohne Änderung kein Auslöser: so löst ein Schalter nur bei der steigenden Flanke aus. */
        $changed = (bool) ($Data[1] ?? true);
        if ($this->luxVariableId() === $SenderID) {
            $this->evaluate();
            return;
        }
        if (in_array($SenderID, array_column($this->outputs(), 'variable'), true)) {
            if ($changed) {
                $this->outputChanged($SenderID, $Data[0] ?? false);
            }
            return;
        }
        /* Öffner (invertiert) melden im Ruhezustand true und beim Drücken false: dann zählt die fallende Flanke. */
        if (in_array($SenderID, $this->triggerVariables('SwitchTriggers'), true)
            && $changed && $value !== $this->switchInverted($SenderID)) {
            $this->switchPressed();
            return;
        }
        if (in_array($SenderID, $this->triggerVariables('MotionTriggers'), true) && $value) {
            $this->fireTrigger('Bewegung');
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $this->locked(fn () => $this->handleAction($Ident, $Value));
    }

    private function handleAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Automatic':
                $this->SetValue('Automatic', $this->flag($Value));
                $this->evaluate();
                return;
            case 'PermanentLight':
                $this->setPermanent($this->flag($Value));
                return;
            case 'Tick':
                $this->evaluate();
                return;
            case 'Tile':
                $this->tileAction($this->payload($Value));
                return;
            case 'Refresh':
                $this->pushTile();
                return;
        }
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    /** Licht über den Auslöser einschalten oder bei laufender Zeit nachtriggern (siehe Restzeit-Schwelle). */
    public function Trigger(): void
    {
        $this->locked(fn () => $this->fireTrigger('Taste'));
    }

    /** Licht sofort aus, Dauerlicht eingeschlossen. */
    public function Off(): void
    {
        $this->locked(fn () => $this->switchOff());
    }

    /** Verlängert die laufende Zeit um die Nachlauf-Dauer. */
    public function Extend(): void
    {
        $this->locked(fn () => $this->extendTimer());
    }

    /**
     * Ein Aufruf zur Zeit je Instanz: Meldungen, Aktionen, Zeitgeber und öffentliche Funktionen laufen in
     * eigenen Threads und dürfen Endzeit und Sollwerte nicht gegenseitig überschreiben.
     */
    private function locked(callable $action): void
    {
        $key = 'THS_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($key, 5000)) {
            $this->SendDebug('Sperre', 'Zeitüberschreitung, Aufruf übersprungen', 0);
            return;
        }
        try {
            $action();
        } finally {
            IPS_SemaphoreLeave($key);
        }
    }

    private function extendTimer(): void
    {
        $now = $this->nowMs();
        $endAt = $this->endAt();
        if ($endAt <= $now) {
            return;
        }
        $this->saveEndAt(StaircaseLogic::extend($endAt, $now, $this->ReadPropertyInteger('ExtendSec')));
        $this->evaluate();
    }

    /** Schalter gedrückt: läuft das Licht oder ist Dauerlicht an, geht es aus; sonst startet es. */
    private function switchPressed(): void
    {
        if ($this->permanent() || $this->endAt() > $this->nowMs()) {
            $this->switchOff();
            return;
        }
        $this->fireTrigger('Schalter');
    }

    private function fireTrigger(string $source): void
    {
        if ($this->permanent()) {
            $this->SendDebug('Auslöser', $source . ': ignoriert, Dauerlicht ist an', 0);
            return;
        }
        $now = $this->nowMs();
        $endAt = $this->endAt();
        $timerRunning = $endAt > $now;
        if (!StaircaseLogic::mayTrigger($timerRunning, $this->automatic(), $this->conditionsMet())) {
            $this->SendDebug('Auslöser', $source . ': ignoriert, ' . $this->conditionsReason(), 0);
            return;
        }
        $action = StaircaseLogic::triggerAction(
            $timerRunning,
            StaircaseLogic::remaining($endAt, $now),
            $this->ReadPropertyInteger('RetriggerBelowSec')
        );
        if ($action === StaircaseLogic::TRIGGER_KEEP) {
            $this->SendDebug('Auslöser', $source . ': Restzeit reicht, keine Änderung', 0);
            return;
        }
        $this->saveEndAt(StaircaseLogic::endAtAfterTrigger($now, $this->ReadPropertyInteger('DurationSec')));
        $this->SendDebug('Auslöser', $source . ': ' . $action, 0);
        $this->evaluate();
    }

    /**
     * Ein Ausgang hat sich geändert. Hat jemand das Licht außerhalb des Moduls eingeschaltet (z. B. direkt
     * am LCN-Taster), läuft die volle Nachlaufzeit ohne Lux-Prüfung; ausgeschaltet geht alles aus.
     */
    private function outputChanged(int $id, mixed $raw): void
    {
        $value = is_bool($raw) ? $raw : (is_numeric($raw) ? $raw + 0 : (bool) $raw);
        $entry = $this->outputState()[$id] ?? [];
        $now = $this->nowMs();
        $decision = StaircaseLogic::externalChange(
            $this->automatic(),
            $this->currentPhase($now),
            $value,
            $entry['desired'] ?? null,
            $now,
            (int) ($entry['sentMs'] ?? 0)
        );
        if ($decision === StaircaseLogic::EXTERNAL_START) {
            $this->SendDebug('Extern', IPS_GetName($id) . ' eingeschaltet: Nachlauf startet', 0);
            $this->saveEndAt(StaircaseLogic::endAtAfterTrigger($now, $this->ReadPropertyInteger('DurationSec')));
            $this->evaluate();
        } elseif ($decision === StaircaseLogic::EXTERNAL_STOP) {
            $this->SendDebug('Extern', IPS_GetName($id) . ' ausgeschaltet: alles aus', 0);
            $this->switchOff();
        }
    }

    private function currentPhase(int $now): int
    {
        if ($this->permanent()) {
            return StaircaseLogic::STATE_PERMANENT;
        }

        return $this->endAt() > $now ? StaircaseLogic::STATE_TIMER : StaircaseLogic::STATE_OFF;
    }

    private function switchOff(): void
    {
        $this->saveEndAt(0);
        if ($this->variableId('PermanentLight') > 0) {
            $this->SetValue('PermanentLight', false);
        }
        $this->evaluate();
    }

    private function setPermanent(bool $on): void
    {
        if ($on) {
            $this->saveEndAt(0);
        }
        $this->SetValue('PermanentLight', $on);
        $this->evaluate();
    }

    /** @param array<string, mixed> $payload */
    private function tileAction(array $payload): void
    {
        switch ((string) ($payload['action'] ?? '')) {
            case 'trigger':
                $this->fireTrigger('Kachel');
                return;
            case 'extend':
                $this->extendTimer();
                return;
            case 'off':
                $this->switchOff();
                return;
            case 'permanent':
                $this->setPermanent($this->flag($payload['value'] ?? false));
                return;
            case 'automatic':
                $this->SetValue('Automatic', $this->flag($payload['value'] ?? false));
                $this->evaluate();
                return;
            case 'refresh':
                $this->pushTile();
                return;
        }
        throw new Exception('Unbekannte Kachelaktion.');
    }

    /**
     * Gleicht Licht, Anzeige und Zeitgeber mit dem Zustand ab. Ein Aufruf je Sekunde (Zähler) oder im
     * Blinktakt während der Vorwarnung.
     */
    private function evaluate(): void
    {
        $now = $this->nowMs();
        $endAt = $this->endAt();
        if ($endAt > 0 && $endAt <= $now) {
            $endAt = 0;
            $this->saveEndAt(0);
        }
        $permanent = $this->permanent();
        $retriggerBelow = $this->ReadPropertyInteger('RetriggerBelowSec');
        if ($endAt > 0 && !$permanent && $this->automatic()
            && StaircaseLogic::motionHold($this->motionActive(), true, StaircaseLogic::remaining($endAt, $now), $retriggerBelow)) {
            $endAt = StaircaseLogic::endAtAfterTrigger($now, $this->ReadPropertyInteger('DurationSec'));
            $this->saveEndAt($endAt);
            $this->SendDebug('Auslöser', 'Bewegung hält an: Neustart', 0);
        }
        $timerRunning = $endAt > 0;
        $warnBefore = max(0, $this->ReadPropertyInteger('WarnBeforeSec'));
        $blinkMs = max(StaircaseLogic::MIN_BLINK_MS, $this->ReadPropertyInteger('WarnBlinkMs'));
        $dimWarn = $this->ReadPropertyInteger('WarnDimValue');
        $warn = $timerRunning && !$permanent && StaircaseLogic::warnActive($endAt, $now, $warnBefore);
        $phase = StaircaseLogic::phase($permanent, $timerRunning, $warn);
        $blinkOn = $warn ? StaircaseLogic::blinkOn($now, $endAt, $warnBefore, $blinkMs) : true;

        $blinking = false;
        foreach ($this->outputs() as $output) {
            $value = StaircaseLogic::outputValue($output, $phase, $blinkOn, $dimWarn);
            $this->writeOutput($output['variable'], $value);
            $blinking = $blinking || ($warn && $output['warn'] === StaircaseLogic::WARN_BLINK);
        }

        $this->setIfChanged('LightState', $phase);
        $this->setIfChanged('Countdown', $timerRunning && !$permanent ? StaircaseLogic::remaining($endAt, $now) : 0);
        $this->setIfChanged('ConditionsMet', $this->conditionsMet());

        if ($endAt <= 0) {
            $interval = 0;
        } elseif ($blinking) {
            $interval = $blinkMs;
        } else {
            $interval = self::TICK_MS;
        }
        $this->SetTimerInterval('StairTick', $interval);
        $this->pushTile();
    }

    /** Schreibt nur bei Änderung, sonst entstünde jede Sekunde ein Archiv- und Ereigniseintrag. */
    private function setIfChanged(string $ident, bool|int $value): void
    {
        $id = $this->variableId($ident);
        if ($id > 0 && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /** Laufende Nummer des neuesten Schaltbefehls für einen Ausgang. Das Schreibskript schreibt nur mit dieser Nummer. */
    public function OutputSequence(int $VariableID): int
    {
        return (int) ($this->outputState()[$VariableID]['seq'] ?? 0);
    }

    /**
     * Schreibt nur, wenn sich der Sollwert gegenüber dem zuletzt gesendeten ändert; der Ist-Wert zählt nicht,
     * weil ein älterer Befehl noch unterwegs sein kann. Ausgänge mit Aktion schalten je in einem eigenen
     * Thread (IPS_RunScriptText), damit mehrere Ausgänge parallel und nicht nacheinander schalten.
     */
    private function writeOutput(int $id, bool|int $value): void
    {
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return;
        }
        $state = $this->outputState();
        $entry = $state[$id] ?? null;
        if (is_array($entry) && array_key_exists('desired', $entry) && $entry['desired'] === $value) {
            return;
        }
        $sequence = (int) ($entry['seq'] ?? 0) + 1;
        $state[$id] = ['desired' => $value, 'seq' => $sequence, 'sentMs' => $this->nowMs()];
        $this->saveOutputState($state);
        $this->SendDebug('Ausgang', $id . ' = ' . var_export($value, true) . ' (Nr. ' . $sequence . ')', 0);
        IPS_RunScriptText(StaircaseLogic::writeScript($this->InstanceID, $id, $value, $sequence, $this->hasAction($id)));
    }

    /** Variable mit eigener oder Standard-Aktion. VariableCustomAction 1 bedeutet: Aktion abgeschaltet. */
    private function hasAction(int $id): bool
    {
        $variable = IPS_GetVariable($id);
        $custom = (int) ($variable['VariableCustomAction'] ?? 0);
        if ($custom === 1) {
            return false;
        }

        return $custom > 1 || (int) ($variable['VariableAction'] ?? 0) > 0;
    }

    /** @return array<int, array{desired?: bool|int, seq?: int, sentMs?: int}> */
    private function outputState(): array
    {
        $state = json_decode($this->GetBuffer('Outputs'), true);
        if (!is_array($state)) {
            return [];
        }
        $list = [];
        foreach ($state as $id => $entry) {
            if (is_array($entry)) {
                $list[(int) $id] = $entry;
            }
        }

        return $list;
    }

    /** @param array<int, array<string, mixed>> $state */
    private function saveOutputState(array $state): void
    {
        $this->SetBuffer('Outputs', (string) json_encode((object) $state));
    }

    /** @return list<array{variable: int, type: int, brightness: int, warn: int}> */
    private function outputs(): array
    {
        $rows = json_decode($this->ReadPropertyString('Outputs'), true);
        if (!is_array($rows)) {
            return [];
        }
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($list) >= self::MAX_OUTPUTS) {
                continue;
            }
            $variable = (int) ($row['Variable'] ?? 0);
            if ($variable <= 0 || !IPS_VariableExists($variable)) {
                continue;
            }
            $type = (int) ($row['Type'] ?? StaircaseLogic::TYPE_SWITCH);
            $list[] = [
                'variable' => $variable,
                'type' => $type === StaircaseLogic::TYPE_DIM ? StaircaseLogic::TYPE_DIM : StaircaseLogic::TYPE_SWITCH,
                'brightness' => max(0, min(100, (int) ($row['Brightness'] ?? 100))),
                'warn' => max(0, min(StaircaseLogic::WARN_DIM, (int) ($row['Warn'] ?? StaircaseLogic::WARN_NONE))),
            ];
        }

        return $list;
    }

    /** @return list<int> */
    private function triggerVariables(string $property): array
    {
        $rows = json_decode($this->ReadPropertyString($property), true);
        if (!is_array($rows)) {
            return [];
        }
        $list = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? (int) ($row['Variable'] ?? 0) : 0;
            if ($id > 0 && IPS_VariableExists($id) && count($list) < self::MAX_TRIGGERS) {
                $list[] = $id;
            }
        }

        return $list;
    }

    /** Öffner-Schalter: Die Zeile mit dieser Variable ist als invertiert markiert. */
    private function switchInverted(int $id): bool
    {
        $rows = json_decode($this->ReadPropertyString('SwitchTriggers'), true);
        if (!is_array($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (is_array($row) && (int) ($row['Variable'] ?? 0) === $id) {
                return (bool) ($row['Inverted'] ?? false);
            }
        }

        return false;
    }

    private function luxVariableId(): int
    {
        $id = $this->ReadPropertyInteger('LuxVariable');

        return $id > 0 && IPS_VariableExists($id) ? $id : 0;
    }

    private function luxValue(): ?float
    {
        $id = $this->luxVariableId();

        return $id > 0 ? (float) GetValue($id) : null;
    }

    private function conditionsMet(): bool
    {
        return StaircaseLogic::conditionsMet(
            $this->automatic(),
            $this->luxVariableId() > 0,
            $this->luxValue(),
            $this->ReadPropertyFloat('LuxMin'),
            $this->ReadPropertyFloat('LuxMax')
        );
    }

    /** Grund, warum ein Auslöser nicht wirkt, für das Debug-Fenster. */
    private function conditionsReason(): string
    {
        if (!$this->automatic()) {
            return 'Automatik ist aus';
        }
        if ($this->luxVariableId() > 0) {
            $lux = $this->luxValue();
            if ($lux === null) {
                return 'Lux-Sensor ohne Wert';
            }

            return sprintf(
                'Lux %s außerhalb %s bis %s',
                round($lux, 1),
                round($this->ReadPropertyFloat('LuxMin'), 1),
                round($this->ReadPropertyFloat('LuxMax'), 1)
            );
        }

        return 'Bedingungen nicht erfüllt';
    }

    private function motionActive(): bool
    {
        foreach ($this->triggerVariables('MotionTriggers') as $id) {
            if ((bool) GetValue($id)) {
                return true;
            }
        }

        return false;
    }

    private function automatic(): bool
    {
        return $this->variableId('Automatic') > 0 && (bool) GetValue($this->variableId('Automatic'));
    }

    private function permanent(): bool
    {
        return $this->variableId('PermanentLight') > 0 && (bool) GetValue($this->variableId('PermanentLight'));
    }

    private function endAt(): int
    {
        return $this->ReadAttributeInteger('EndAt');
    }

    private function saveEndAt(int $endAt): void
    {
        $this->WriteAttributeInteger('EndAt', $endAt);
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

    /** @return array<string, mixed> */
    private function tilePayload(): array
    {
        $now = $this->nowMs();
        $luxId = $this->luxVariableId();

        return [
            'name' => IPS_GetName($this->InstanceID),
            'instanceId' => $this->InstanceID,
            'phase' => $this->variableId('LightState') > 0 ? (int) GetValue($this->variableId('LightState')) : StaircaseLogic::STATE_OFF,
            'permanent' => $this->permanent(),
            'automatic' => $this->automatic(),
            'conditionsMet' => $this->conditionsMet(),
            'secondsLeft' => $this->permanent() ? 0 : StaircaseLogic::remaining($this->endAt(), $now),
            'durationSec' => $this->ReadPropertyInteger('DurationSec'),
            'extendSec' => $this->ReadPropertyInteger('ExtendSec'),
            'warnBeforeSec' => $this->ReadPropertyInteger('WarnBeforeSec'),
            'lux' => $this->luxValue(),
            'luxConfigured' => $luxId > 0,
            'luxMin' => $this->ReadPropertyFloat('LuxMin'),
            'luxMax' => $this->ReadPropertyFloat('LuxMax'),
            'hasOutputs' => $this->outputs() !== [],
        ];
    }

    private function variableId(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);

        return is_int($id) ? $id : 0;
    }

    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /** Schalterwert aus der Visualisierung; dort kann ein Wahrheitswert auch als Text „false“ ankommen. */
    private function flag(mixed $value): bool
    {
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return (bool) $value;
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
        if (!IPS_VariableProfileExists('THS.State')) {
            IPS_CreateVariableProfile('THS.State', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('THS.State', 'Bulb');
        IPS_SetVariableProfileAssociation('THS.State', StaircaseLogic::STATE_OFF, 'Aus', '', 0x9E9E9E);
        IPS_SetVariableProfileAssociation('THS.State', StaircaseLogic::STATE_TIMER, 'Timer läuft', '', 0x2F9E44);
        IPS_SetVariableProfileAssociation('THS.State', StaircaseLogic::STATE_WARNING, 'Vorwarnung', '', 0xFFB547);
        IPS_SetVariableProfileAssociation('THS.State', StaircaseLogic::STATE_PERMANENT, 'Dauerlicht', '', 0x1C7ED6);

        if (!IPS_VariableProfileExists('THS.Countdown')) {
            IPS_CreateVariableProfile('THS.Countdown', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('THS.Countdown', 'Clock');
        IPS_SetVariableProfileText('THS.Countdown', '', ' s');
        IPS_SetVariableProfileValues('THS.Countdown', 0, 3600, 1);

        if (!IPS_VariableProfileExists('THS.Conditions')) {
            IPS_CreateVariableProfile('THS.Conditions', VARIABLETYPE_BOOLEAN);
        }
        IPS_SetVariableProfileIcon('THS.Conditions', 'Eye');
        IPS_SetVariableProfileAssociation('THS.Conditions', false, 'Inaktiv', '', 0x9E9E9E);
        IPS_SetVariableProfileAssociation('THS.Conditions', true, 'Aktiv', '', 0x2F9E44);
    }
}
