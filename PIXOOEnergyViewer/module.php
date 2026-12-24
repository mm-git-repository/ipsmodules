<?php

declare(strict_types=1);

class PIXOOEnergyViewer extends IPSModuleStrict
{
    private const LIBRARY_ID = '{078F2CCC-248B-E9F8-37A2-89E15868706B}';
    /** SemVer — bei funktionalen Änderungen anheben; parallel library.json pflegen */
    private const MODULE_VERSION = '1.10';
    /** Build-Zähler — bei jedem Deploy +1; parallel library.json pflegen */
    private const MODULE_BUILD = 71;

    /** Persistiert die sechs Quellvariablen-IDs (überlebt IPS-Neustart). */
    private const SOURCE_VAR_ID_BACKUP_BUFFER = 'SourceVariableIdBackup';

    /** Symcon Instanz-Status (IS_SBASE 100 + Offset) */
    private const IS_CREATING = 101;
    private const IS_ACTIVE = 102;
    private const IS_INACTIVE = 104;
    private const IS_NOTCREATED = 105;

    /** Nach IPS-Start: Objektbaum lädt — „existiert nicht“ kurz ignorieren wenn alle IDs gesetzt */
    private const CONFIG_VALIDATION_GRACE_SEC = 180;

    /** Verhindert Rekursion ensureInstanceOperational → ApplyChanges */
    private bool $applyChangesInProgress = false;
    private int $pixooLockDepth = 0;

    private const PIXEL_SIZE = 64;
    private const LEFT_PAD = 2;
    private const FONT_LABEL = 26;
    /**
     * Dieselbe kleine Schrift wie die Überschriften. Font 2 braucht etwa 16 Pixel Höhe
     * und passt nicht viermal untereinander. Font 1 mit Höhe 8 zeichnet das Pixoo oft gar nicht.
     */
    private const FONT_VALUE = 26;
    /** Höhe 7 zeigt Font 26 vollständig. Höhe 6 schneidet die Überschrift ab. */
    private const LABEL_HEIGHT = 7;
    private const VALUE_HEIGHT = 8;
    private const ROW_STEP = 16;
    /** Wert beginnt unter der Überschrift, ohne in die nächste Zeile zu ragen. */
    private const VALUE_OFFSET = 8;
    /**
     * Divoom ItemList: Font 0 / sehr kleine Höhen werden oft gar nicht gezeichnet.
     * Font 26 = gleiche kleine Label-Schrift wie „VERBRAUCH“ (standalone/sma_pixoo_display.py).
     */
    /** Textfeld ab X; SMARD-Eck mit align=3 und voller Breite rechtsbündig */
    private const DATETIME_X = 0;

    /** SMARD-Zeitstempel auf dem Pixoo: PHP date()-Format (fest, kein Formularfeld mehr) */
    private const SMARD_TIME_PHP_FORMAT = 'H:i';

    /** 1 = links, 2 = mitte, 3 = rechts — fest für SMARD-Eck */
    private const SMARD_CORNER_TEXT_ALIGN = 3;

    /** Unterste Zeile: „NETZ“ (und optional SMARD rechts daneben). */
    private const NETZ_LABEL_Y = 48;
    private const BATTERY_TEXT_ID = 8;
    private const BATTERY_POWER_TEXT_ID = 9;

    /**
     * Grafikmodus: Fluss gilt erst ab dieser Leistung als aktiv.
     * Jeder Richtungswechsel sendet ein neues Hintergrundbild, deshalb nicht zu klein.
     */
    private const FLOW_ACTIVE_W = 30.0;
    /**
     * Schritte des hellen Abschnitts. Alle 2 Sekunden geht genau ein Bild,
     * dieselbe Größe wie das Standbild bei ausgeschalteter Animation.
     */
    private const FLOW_FRAMES = 8;
    /** Gefülltes Dreieck: 2 = Spitze plus eine Reihe (3 Pixel breit). */
    private const FLOW_ARROW_DEPTH = 2;
    private const FLOW_STEP_SEC = 2;
    /** Zahlen, Richtungen und die Batteriefüllung stehen im Bild und wechseln höchstens alle 3 Sekunden. */
    private const FLOW_VALUE_SEC = 3;
    /**
     * Kleinster Abstand zwischen zwei Bildern.
     * Alle 3 Sekunden ein Vollbild füllt den HTTP-Dienst; nach etwa zwei Stunden setzt er Verbindungen zurück.
     */
    private const PIXOO_MIN_FRAME_SEC = 30;
    /** Freie Pixel im Batteriesymbol: 9 Zeilen mal 6 Spalten. Die Anzahl folgt dem Ladestand, die Farbe gilt für alle gesetzten Pixel. */
    private const BATTERY_FILL_PIXELS = 54;
    private const BATTERY_FILL_RED = 18;
    private const BATTERY_FILL_YELLOW = 36;
    /**
     * Der Grafikmodus sendet bei Wertänderungen ein Bild. Das Pixoo hängt sich auf,
     * wenn die GIF-ID ohne ResetHttpGifId weiterzählt.
     */
    private const PIXOO_GIF_ID_RESET_ABOVE = 32;

    /** |Netz| unter diesem Wert (W) gilt auf dem Pixoo als „0“ → gelb */
    private const NET_ZERO_EPSILON_W = 0.5;

    /** Display-Refresh-Timer: Mindestintervall und Standard (Minuten) */
    private const DISPLAY_REFRESH_MIN_MINUTES = 15;
    private const DISPLAY_REFRESH_DEFAULT_MINUTES = 30;

    /** Lücke, ab der ein Tageszähler den Abschnitt nicht mehr addiert. */
    private const DAY_ENERGY_GAP_MAX_SEC = 120;
    private const SMARD_FETCH_MS = 900000;

    /** Kurz-Debounce: identischer Pixoo-Inhalt nicht zweimal innerhalb 1 s (z. B. SMARD direkt nach Update-Timer) */
    private const PIXOO_SYNC_DEBOUNCE_SEC = 1.0;

    /**
     * Prüft, ob die Instanz noch lebt (Werte-Timer, Puffer). Symcon-Modul-Timer laufen im selben Worker —
     * blockiert ein HTTP-Aufruf den Worker, feuern keine anderen Timer mehr (wirkt nach ~24 h wie „Totstellung“).
     */
    private const HEALTH_WATCHDOG_MS = 180000;

    /** HTTP-Timeout Pixoo (Sekunden); zu hoch → Timer-Zyklen stapeln sich bei Ausfall */
    private const PIXOO_HTTP_TIMEOUT_SEC = 4.0;

    /** SendHttpGif (großes Payload) — längeres Timeout nach langer Laufzeit */
    private const PIXOO_GIF_HTTP_TIMEOUT_SEC = 10.0;

    /** Divoom: 0 = Faces/Uhr, 1 = Cloud, 2 = Visualizer, 3 = Custom (HTTP-Draw) */
    private const PIXOO_CHANNEL_CUSTOM = 3;

    /** Custom-Seite 1–3 auf dem Pixoo (HTTP-Anzeige) */
    private const PIXOO_CUSTOM_PAGE = 1;

    /** Nach IPS-Neustart: RegisterMessage fehlt — Update-Timer per Guard nachziehen (ms) */
    private const STARTUP_GUARD_MS = 30000;

    /** Erstes StartupGuard-Intervall nach Übernehmen/Aktivieren (schneller erster Check) */
    private const STARTUP_GUARD_FAST_MS = 10000;

    /** Doppelstart durch KR_READY + KERNELSTARTED vermeiden (Sekunden) */
    private const KERNEL_RUNTIME_START_DEBOUNCE_SEC = 3.0;

    /** Watchdog: Display-Recovery wenn kein erfolgreicher Pixoo-Sync mindestens so lange */
    private const PIXOO_DISPLAY_STALE_MIN_SEC = 600;

    /** TCP-Verbindungsaufbau Pixoo (Sekunden); verhindert endloses Hängen bei „schwarzem Loch“-Sockets */
    private const PIXOO_HTTP_CONNECT_TIMEOUT_SEC = 2.0;

    /** HTTP-Timeout SMARD (Sekunden); mehrere Requests hintereinander → Gesamtblockade begrenzen */
    private const SMARD_HTTP_TIMEOUT_SEC = 8.0;

    /** TCP-Verbindungsaufbau SMARD (Sekunden) */
    private const SMARD_HTTP_CONNECT_TIMEOUT_SEC = 4.0;

    /** Max. SMARD-Chunk-GETs pro Lauf (jeder blockiert den Modul-Worker); zu wenig → kein Preis in der Ecke */
    private const SMARD_MAX_CHUNK_REQUESTS = 5;

    /** Nach so vielen Fehlern in Folge gilt das Pixoo als offline. */
    private const PIXOO_MAX_CONSECUTIVE_FAILS = 3;
    /** Abstände der Erreichbarkeitsprobe im Offline-Zustand (Sekunden); der letzte gilt danach dauerhaft. */
    private const PIXOO_OFFLINE_PROBE_SEC = [30, 60, 120, 300];
    /** Wartezeit auf die Sperre für Neuaufbau und Formular (ms); der Werte-Takt wartet nicht. */
    private const PIXOO_LOCK_WAIT_MS = 5000;

    /** cURL: Transfer abbrechen, wenn zu lange keine Bytes ankommen (hängende Leseposition trotz CONNECT) */
    private const HTTP_LOW_SPEED_BYTES_PER_SEC = 1;
    private const HTTP_LOW_SPEED_TIME_SEC = 5;

    /** SMARD Marktpreis Day-Ahead DE/LU, EUR/MWh → Anzeige als Zahl in € (= Wert / 1000) */
    private const SMARD_FILTER_ID = 4169;
    private const SMARD_REGION = 'DE';
    private const SMARD_TIME_TEXT_ID = 18;
    private const SMARD_TEXT_ID = 20;

    /** Pro Wechselrichter (Summe seiner Strings): Leistung strikt darüber → Anteil dieses WR = 0 (Messfehler) */
    private const GENERATION_INVALID_ABOVE_W = 12000.0;

    /** IPS_VARIABLEMESSAGE + VM_UPDATE — Variable geändert (Symcon Messages-Doku) */
    private const VM_UPDATE_MESSAGE = 10603;

    /** IPS_KERNELMESSAGE — Kernel-Status (Symcon: RegisterMessage(0, 10100)) */
    private const IPS_KERNEL_MESSAGE = 10100;

    /** KR_INIT — Runlevel in MessageSink $Data[0] (Module werden geladen) */
    private const KR_INIT_RUNLEVEL = 10102;

    /** KR_READY — Runlevel in MessageSink $Data[0] bzw. IPS_GetKernelRunlevel() */
    private const KR_READY_RUNLEVEL = 10103;

    /** IPS_KERNELSTARTED — nach KR_READY, synchron verarbeitet (ab 4.2) */
    private const IPS_KERNEL_STARTED_MESSAGE = 10001;

    /** Mindest-Timerintervall Werte + Pixoo (Sekunden) */
    private const UPDATE_INTERVAL_MIN_SEC = 1;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('PixooIp', '172.18.1.167');
        $this->RegisterPropertyInteger('UpdateIntervalSeconds', self::UPDATE_INTERVAL_MIN_SEC);
        $this->RegisterPropertyInteger('DefaultBrightness', 80);
        $this->RegisterPropertyBoolean('PixooNightBrightnessUse', false);
        $this->RegisterPropertyInteger('PixooNightBrightness', 25);
        $this->RegisterPropertyInteger('PixooNightHourFrom', 22);
        $this->RegisterPropertyInteger('PixooNightHourTo', 6);
        $this->RegisterPropertyBoolean('PixooHourlyReinit', true);
        $this->RegisterPropertyInteger('PixooDisplayRefreshMinutes', self::DISPLAY_REFRESH_DEFAULT_MINUTES);
        $this->RegisterPropertyInteger('PixooMinFrameSec', self::PIXOO_MIN_FRAME_SEC);

        $this->RegisterPropertyInteger('HmRealPowerPlusVar', 0);
        $this->RegisterPropertyInteger('HmRealPowerMinusVar', 0);

        $this->RegisterPropertyInteger('Wr1String1Var', 0);
        $this->RegisterPropertyInteger('Wr1String2Var', 0);
        $this->RegisterPropertyInteger('Wr2String1Var', 0);
        $this->RegisterPropertyInteger('Wr2String2Var', 0);
        $this->RegisterPropertyInteger('BatterySocVar', 0);
        $this->RegisterPropertyInteger('BatteryChargeVar', 0);
        $this->RegisterPropertyInteger('BatteryDischargeVar', 0);

        $this->RegisterPropertyBoolean('PixooShowSmardPrice', true);
        $this->RegisterPropertyBoolean('PixooSmardShowUnit', true);
        $this->RegisterPropertyBoolean('PixooSmardShowTime', false);
        $this->RegisterPropertyBoolean('PixooShowWeather', false);
        $this->RegisterPropertyInteger('PixooWeatherVar', 0);
        $this->RegisterPropertyBoolean('PixooShowTemperature', false);
        $this->RegisterPropertyInteger('PixooTemperatureVar', 0);
        $this->RegisterPropertyBoolean('PixooShowClock', false);
        $this->RegisterPropertyBoolean('PixooShowDate', false);
        $this->RegisterPropertyInteger('PixooDateFormat', 0);

        if (!IPS_VariableProfileExists('SMAPX.Watt')) {
            IPS_CreateVariableProfile('SMAPX.Watt', 2);
            IPS_SetVariableProfileText('SMAPX.Watt', '', ' W');
        }
        if (!IPS_VariableProfileExists('SMAPX.EurKWh')) {
            IPS_CreateVariableProfile('SMAPX.EurKWh', 2);
            IPS_SetVariableProfileText('SMAPX.EurKWh', '', ' €');
        }
        if (!IPS_VariableProfileExists('SMAPX.Percent')) {
            IPS_CreateVariableProfile('SMAPX.Percent', 2);
            IPS_SetVariableProfileText('SMAPX.Percent', '', ' %');
        }
        if (!IPS_VariableProfileExists('SMAPX.Text')) {
            IPS_CreateVariableProfile('SMAPX.Text', 3);
        }
        self::ensureKwhProfile();

        $usePresArray = false;
        if (function_exists('IPS_GetKernelVersion')) {
            $kv = IPS_GetKernelVersion();
            $usePresArray = is_string($kv) && $kv !== '' && version_compare($kv, '8.0', '>=');
        }
        if ($usePresArray) {
            $wattPres = ['PROFILE' => 'SMAPX.Watt'];
            $eurPres = ['PROFILE' => 'SMAPX.EurKWh'];
            $textPres = ['PROFILE' => 'SMAPX.Text'];
            $percentPres = ['PROFILE' => 'SMAPX.Percent'];
        } else {
            $wattPres = 'SMAPX.Watt';
            $eurPres = 'SMAPX.EurKWh';
            $textPres = 'SMAPX.Text';
            $percentPres = 'SMAPX.Percent';
        }
        $this->RegisterVariableFloat('Consumption', 'Verbrauch', $wattPres, 0);
        $this->RegisterVariableFloat('Generation', 'Erzeugung', $wattPres, 1);
        $this->RegisterVariableFloat('Net', 'Netz', $wattPres, 2);
        $this->RegisterVariableFloat('SmardSpotCt', 'SMARD Spot (€)', $eurPres, 3);
        $this->RegisterVariableString('ModuleVersion', 'Modulversion', $textPres, 4);
        $this->RegisterVariableFloat('BatteryPercent', 'Batterieladestand', $percentPres, 5);
        $this->RegisterVariableFloat('BatteryCharge', 'Batterieladung', $wattPres, 6);
        $this->RegisterVariableFloat('BatteryDischarge', 'Batterieentladung', $wattPres, 7);
        $switchPres = $usePresArray ? ['PROFILE' => '~Switch'] : '~Switch';
        $this->RegisterVariableBoolean('GraphicMode', 'Grafikmodus (Energiefluss)', $switchPres, 8);
        $this->EnableAction('GraphicMode');
        $flowFresh = !is_int(@IPS_GetObjectIDByIdent('FlowAnimation', $this->InstanceID))
            || @IPS_GetObjectIDByIdent('FlowAnimation', $this->InstanceID) <= 0;
        $this->RegisterVariableBoolean('FlowAnimation', 'Flussanimation', $switchPres, 9);
        $this->EnableAction('FlowAnimation');
        if ($flowFresh) {
            $this->SetValue('FlowAnimation', true);
        }

        // SMAPX_*: Symcon erzeugt globale Funktionen aus public-Methoden (scripts/__generated.inc.php).
        $this->RegisterTimer('Update', 0, 'SMAPX_UpdateValues($_IPS[\'TARGET\']);');
        $this->RegisterTimer('PixooSync', 0, 'SMAPX_SyncPixoo($_IPS[\'TARGET\']);');
        $this->RegisterTimer('HourlyReinit', 0, 'SMAPX_ReinitDisplay($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SmardFetch', 0, 'SMAPX_UpdateSmardPrice($_IPS[\'TARGET\']);');
        $this->RegisterTimer('HealthWatchdog', 0, 'SMAPX_HealthWatchdog($_IPS[\'TARGET\']);');
        $this->RegisterTimer('StartupGuard', self::STARTUP_GUARD_FAST_MS, 'SMAPX_StartupGuardRecovery($_IPS[\'TARGET\']);');
        $this->ensureDisplayOptionVariables();
        $this->ensureKernelLifecycleMessages();
    }

    /** @return list<string> */
    private static function obsoleteConfigurationKeys(): array
    {
        return [
            'PixooShowDateTime',
            'PixooDateTimeTwoLines',
            'PixooDateTimeFormatDate',
            'PixooDateTimeFormatTime',
            'PixooDateTimeFormatCombined',
            'PixooDateTimeFont',
            'PixooDateTimeTextHeight',
            'PixooDateTimeAlign',
            'BatteryPowerVar',
            'PixooGraphicModeSwitch',
        ];
    }

    /**
     * Alte Instanzen: fehlende Keys in der persistierten Konfiguration → IPSModuleStrict:
     * ReadProperty* wirft „Property not found“, Instanz / Konfigurationsformular lädt nicht.
     * Alle RegisterProperty-*-Defaults aus Create() hier spiegeln (nur ergänzen, nie überschreiben).
     *
     * @return array<string, bool|int|string>
     */
    private function migrateDefaultConfiguration(): array
    {
        return [
            'Active' => true,
            'PixooIp' => '172.18.1.167',
            'UpdateIntervalSeconds' => self::UPDATE_INTERVAL_MIN_SEC,
            'DefaultBrightness' => 80,
            'PixooNightBrightnessUse' => false,
            'PixooNightBrightness' => 25,
            'PixooNightHourFrom' => 22,
            'PixooNightHourTo' => 6,
            'PixooHourlyReinit' => true,
            'PixooDisplayRefreshMinutes' => self::DISPLAY_REFRESH_DEFAULT_MINUTES,
            'PixooMinFrameSec' => self::PIXOO_MIN_FRAME_SEC,
            'HmRealPowerPlusVar' => 0,
            'HmRealPowerMinusVar' => 0,
            'Wr1String1Var' => 0,
            'Wr1String2Var' => 0,
            'Wr2String1Var' => 0,
            'Wr2String2Var' => 0,
            'BatterySocVar' => 0,
            'BatteryChargeVar' => 0,
            'BatteryDischargeVar' => 0,
            'PixooShowSmardPrice' => true,
            'PixooSmardShowUnit' => true,
            'PixooSmardShowTime' => false,
            'PixooShowWeather' => false,
            'PixooWeatherVar' => 0,
            'PixooShowTemperature' => false,
            'PixooTemperatureVar' => 0,
            'PixooShowClock' => false,
            'PixooShowDate' => false,
            'PixooDateFormat' => 0,
        ];
    }

    public function Migrate(string $JSONData): string
    {
        parent::Migrate($JSONData);

        $data = json_decode($JSONData, true);
        if (!is_array($data)) {
            return $JSONData;
        }
        if (!isset($data['configuration']) || !is_array($data['configuration'])) {
            $data['configuration'] = [];
        }
        foreach ($this->migrateDefaultConfiguration() as $key => $default) {
            if (!array_key_exists($key, $data['configuration'])) {
                $data['configuration'][$key] = $default;
                continue;
            }
            $v = $data['configuration'][$key];
            if ($v === null) {
                $data['configuration'][$key] = $default;
                continue;
            }
            if (is_bool($default)) {
                $data['configuration'][$key] = self::migrateCoerceBool($v);
            } elseif (is_int($default)) {
                $data['configuration'][$key] = self::migrateCoerceInt($v);
            } else {
                $data['configuration'][$key] = is_string($v) ? $v : (string) $v;
            }
        }
        if (array_key_exists('UpdateIntervalSeconds', $data['configuration'])) {
            $u = self::migrateCoerceInt($data['configuration']['UpdateIntervalSeconds']);
            $data['configuration']['UpdateIntervalSeconds'] = max(self::UPDATE_INTERVAL_MIN_SEC, $u);
        }
        if (array_key_exists('PixooMinFrameSec', $data['configuration'])) {
            $f = self::migrateCoerceInt($data['configuration']['PixooMinFrameSec']);
            $data['configuration']['PixooMinFrameSec'] = max(self::PIXOO_MIN_FRAME_SEC, $f);
        }
        foreach (self::obsoleteConfigurationKeys() as $k) {
            unset($data['configuration'][$k]);
        }

        $out = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($out === false || $out === '') {
            return $JSONData;
        }

        return $out;
    }

    /** @param mixed $v */
    private static function migrateCoerceBool($v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v !== 0;
        }
        if (is_float($v)) {
            return ((int) $v) !== 0;
        }
        if (is_string($v)) {
            $s = strtolower(trim($v));

            return in_array($s, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    /** @param mixed $v */
    private static function migrateCoerceInt($v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) round($v);
        }
        if (is_string($v) && is_numeric(trim($v))) {
            return (int) round((float) $v);
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }

        return 0;
    }

    private function getInstanceStatus(): int
    {
        if (!function_exists('IPS_GetInstance')) {
            return self::IS_ACTIVE;
        }

        return (int) (IPS_GetInstance($this->InstanceID)['InstanceStatus'] ?? 0);
    }

    /**
     * Fehlende Properties aus migrateDefaultConfiguration() in der Instanz-Konfiguration ergänzen
     * (verhindert ReadProperty-Exception bei Modul-Updates).
     */
    private function ensureConfigurationDefaults(): void
    {
        if (!function_exists('IPS_GetConfiguration') || !function_exists('IPS_SetProperty')) {
            return;
        }
        $values = $this->getPersistedConfigurationValues();
        if ($values === null) {
            return;
        }
        foreach ($this->migrateDefaultConfiguration() as $key => $default) {
            if (array_key_exists($key, $values)) {
                continue;
            }
            IPS_SetProperty($this->InstanceID, $key, $default);
        }
    }

    /**
     * Instanz aus „creating“ (101) holen — sonst feuern Modul-Timer nicht.
     *
     * @return bool true wenn Laufzeit-Code ausgeführt werden darf
     */
    private function ensureInstanceOperational(): bool
    {
        $status = $this->getInstanceStatus();
        if ($status !== self::IS_CREATING && $status !== self::IS_NOTCREATED) {
            return true;
        }
        if ($this->applyChangesInProgress) {
            return false;
        }
        $this->SendDebug(
            'Start',
            'Instanz-Status ' . $status . ' (creating) — ApplyChanges wird nachgezogen.',
            0
        );
        $this->applyChangesInProgress = true;
        try {
            $this->ensureConfigurationDefaults();
            $this->runApplyChangesBody();
        } catch (\Throwable $e) {
            $this->SendDebug('Start', 'ensureInstanceOperational: ' . $e->getMessage(), 0);

            return false;
        } finally {
            $this->applyChangesInProgress = false;
        }
        $after = $this->getInstanceStatus();

        return $after !== self::IS_CREATING && $after !== self::IS_NOTCREATED;
    }

    /**
     * Standard-Einstieg für Timer: operational → Guard/Kernel → Post-Neustart.
     *
     * @return bool false wenn Zyklus nicht nötig (z. B. Post-Neustart hat alles erledigt)
     */
    private function prepareModuleTimerCycle(): bool
    {
        if (!$this->ensureInstanceOperational()) {
            return false;
        }
        $this->recoverConfigStatusIfDeferred();
        $this->armStartupGuardTimer();
        $this->ensureKernelLifecycleMessages();
        if ($this->handlePostKernelRestartIfNeeded()) {
            return false;
        }

        return true;
    }

    public function ApplyChanges(): void
    {
        if ($this->applyChangesInProgress) {
            return;
        }
        $this->applyChangesInProgress = true;
        try {
            $this->runApplyChangesBody();
        } finally {
            $this->applyChangesInProgress = false;
        }
    }

    private function runApplyChangesBody(): void
    {
        try {
            $configSnapshot = $this->takeSourceVariableConfigurationSnapshot();
            $this->ensureConfigurationDefaults();
            $creating = $this->getInstanceStatus() === self::IS_CREATING;
            $invokeParent = $this->shouldInvokeParentApplyChanges();
            if ($invokeParent) {
                parent::ApplyChanges();
                $restoredFromSnapshot = $this->restoreSourceVariableIdsFromSnapshot($configSnapshot);
                if ($restoredFromSnapshot > 0) {
                    parent::ApplyChanges();
                    $this->SendDebug(
                        'Konfiguration',
                        $restoredFromSnapshot . ' Quellvariablen-Property(s) aus Konfigurations-Snapshot wiederhergestellt.',
                        0
                    );
                }
            } else {
                $this->SendDebug(
                    'Konfiguration',
                    'parent::ApplyChanges() übersprungen (gespeichertes Quellvariablen-Backup, keine offenen Konfig-Änderungen).',
                    0
                );
            }
            $restoredFromBackup = $this->restoreSourceVariableIdsFromSnapshot(
                $this->loadSourceVariableIdBackup(),
                $configSnapshot
            );
            if ($restoredFromBackup > 0) {
                // Zurückgeschriebene Variablen müssen übernommen werden, sonst bleibt Status 201 stehen.
                parent::ApplyChanges();
                $this->SendDebug(
                    'Konfiguration',
                    $restoredFromBackup . ' Quellvariablen-Property(s) aus Backup-Datei/Puffer wiederhergestellt.',
                    0
                );
            }
            $captured = $this->captureSourceVariableIdsFromAllSources();
            if ($this->backupHasRequiredSourceVariables($captured)) {
                $this->writeSourceVariableIdBackup($this->completeSourceVariableBackup($captured));
            }
            $this->ensureTimerDefinitions();
            $this->ensureModuleVersionVariable();
            $this->ensureBatteryVariables();
            $this->ensureGraphicModeVariable();
            $this->ensureDisplayOptionVariables();
            $this->applyModuleVersionInfo();
            $this->ensureKernelLifecycleMessages();

            if (!$this->ReadPropertyBoolean('Active')) {
                $this->SetStatus(self::IS_INACTIVE);
                $this->stopAllTimers();
                $this->clearVariableMessageSubscriptions();
                $this->SendDebug('Start', 'ApplyChanges abgeschlossen, Status=' . $this->getInstanceStatus(), 0);

                return;
            }

            $this->logConfiguredSourceVariableIds();
            $blockingIssues = $this->collectBlockingConfigIssues();
            $configWarnings = $this->collectConfigWarnings();
            if ($blockingIssues !== []) {
                $this->SetStatus(201);
                $this->stopRuntimeTimers();
                $this->armStartupGuardTimer(true);
                $this->clearVariableMessageSubscriptions();
                foreach (array_merge($blockingIssues, $configWarnings) as $line) {
                    $this->SendDebug('Konfiguration', $line, 0);
                }
                $this->logRawConfigurationSnapshot();
                $this->logConfigValidationDiagnostic($blockingIssues, $configWarnings);
                $this->SendDebug('Start', 'ApplyChanges abgeschlossen, Status=' . $this->getInstanceStatus(), 0);

                return;
            }
            foreach ($configWarnings as $line) {
                $this->SendDebug('Konfiguration', $line, 0);
            }
            if ($configWarnings !== []) {
                $this->SendDebug(
                    'Konfiguration',
                    'Hinweise zur Quellkonfiguration (Status bleibt aktiv) — erneute Prüfung im StartupGuard.',
                    0
                );
            }

            $this->SetStatus(self::IS_ACTIVE);
            $this->SetBuffer('PixooShownValues', '');
            $this->SetBuffer('PixooShownAt', '0');
            $this->SetBuffer('PixooFrameKey', '');
            $this->SetBuffer('PixooFlowKey', '');
            $this->SetBuffer('PixooHttpTextCleared', '0');
            $this->SetBuffer('PixooInited', '0');
            $this->logDisplayDiagnostics();
            $this->SetBuffer('PixooGifReady', '0');
            $this->startInstanceRuntime(!$creating);
            if (!function_exists('IPS_GetKernelRunlevel')
                || IPS_GetKernelRunlevel() === $this->getKrReadyRunlevel()) {
                $this->triggerInstanceRuntimeFromKernel('ApplyChanges');
            }
            $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_FAST_MS);
            $this->SendDebug('Start', 'ApplyChanges abgeschlossen, Status=' . $this->getInstanceStatus(), 0);
        } catch (\Throwable $e) {
            $this->SendDebug('Start', 'ApplyChanges: ' . $e->getMessage(), 0);
        }
    }

    /**
     * Timer und VM_UPDATE-Abos starten. Bei IPS-Neustart erst nach KR_READY, nicht nur bei Aktivieren.
     *
     * @param bool $runInitialCycle direkt einen Update-Zyklus (nach Neustart / Übernehmen)
     */
    private function startInstanceRuntime(bool $runInitialCycle = true): void
    {
        if (!$this->ReadPropertyBoolean('Active') || $this->hasBlockingConfigIssues()) {
            return;
        }
        if (!$this->isIpsKernelReady()) {
            $this->SendDebug(
                'Start',
                'IPS-Kernel noch nicht bereit (KR_READY) — Timer starten automatisch nach Dienst-Neustart.',
                0
            );
            return;
        }
        $this->ensureTimerDefinitions();
        $this->startActiveTimers();
        $this->syncMessageSubscriptions();
        if (!$runInitialCycle) {
            return;
        }
        if ($this->needsSmardRefresh()) {
            $this->fetchAndApplySmardIfEnabled(true);
        }
        try {
            $this->runUpdateCycle(false);
        } catch (\Throwable $e) {
            $this->SendDebug('Start', 'Erster Lauf: ' . $e->getMessage(), 0);
        }
    }

    private function isIpsKernelReady(): bool
    {
        if (!function_exists('IPS_GetKernelRunlevel')) {
            return true;
        }
        return IPS_GetKernelRunlevel() >= $this->getKrReadyRunlevel();
    }

    private function getIpsKernelMessageId(): int
    {
        return defined('IPS_KERNELMESSAGE') ? (int) IPS_KERNELMESSAGE : self::IPS_KERNEL_MESSAGE;
    }

    private function getKrReadyRunlevel(): int
    {
        return defined('KR_READY') ? (int) KR_READY : self::KR_READY_RUNLEVEL;
    }

    private function getKrInitRunlevel(): int
    {
        return defined('KR_INIT') ? (int) KR_INIT : self::KR_INIT_RUNLEVEL;
    }

    /**
     * Kernel-Meldungen (nicht persistent über Neustart) + StartupGuard armen.
     */
    private function ensureKernelLifecycleMessages(): void
    {
        $this->registerKernelMessageIfMissing($this->getIpsKernelMessageId());
        $this->armStartupGuardTimer();
    }

    private function getKernelStartTime(): int
    {
        if (!function_exists('IPS_GetKernelStartTime')) {
            return 0;
        }

        return (int) IPS_GetKernelStartTime();
    }

    /**
     * Einmaliger Lauf nach IPS-Dienst-Neustart: Timer, Heavy-Display-Init, SMARD, Werte.
     *
     * @return bool true wenn dieser Kernel-Start gerade behandelt wurde
     */
    private function handlePostKernelRestartIfNeeded(): bool
    {
        if (!$this->ReadPropertyBoolean('Active') || $this->hasBlockingConfigIssues()) {
            return false;
        }
        if (!$this->isIpsKernelReady()) {
            return false;
        }
        $this->markConfigValidationGrace();
        $kernelStart = $this->getKernelStartTime();
        if ($kernelStart <= 0) {
            return false;
        }
        $handledRaw = $this->GetBuffer('HandledKernelStartAt');
        $handled = is_numeric($handledRaw) ? (int) $handledRaw : 0;
        if ($handled === $kernelStart) {
            return false;
        }

        $this->SetStatus(self::IS_ACTIVE);
        $this->registerKernelMessageIfMissing($this->getIpsKernelMessageId());
        $this->ensureTimerDefinitions();
        $this->startActiveTimers();
        $this->syncMessageSubscriptions();

        $pixooIp = trim($this->ReadPropertyString('PixooIp'));
        if ($pixooIp !== '') {
            $this->SetBuffer('PixooInited', '0');
            try {
                $this->runHeavyReinitCore();
            } catch (\Throwable $e) {
                $this->SendDebug('Start', 'Display-Init nach Neustart: ' . $e->getMessage(), 0);
            }
        }

        $this->fetchAndApplySmardIfEnabled(false);

        try {
            $this->runUpdateCycle(false);
        } catch (\Throwable $e) {
            $this->SendDebug('Start', 'Werte nach Neustart: ' . $e->getMessage(), 0);
        }

        $this->SetBuffer('HandledKernelStartAt', (string) $kernelStart);
        $this->SendDebug('Start', 'IPS-Neustart abgeschlossen (Timer, Display-Init, SMARD, Werte)', 0);

        return true;
    }

    private function needsSmardRefresh(): bool
    {
        if (!$this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            return false;
        }
        $lastRaw = $this->GetBuffer('LastSmardFetchAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        if ($last <= 0) {
            return true;
        }
        $kernelStart = $this->getKernelStartTime();
        if ($kernelStart > 0 && $last < $kernelStart) {
            return true;
        }

        return (time() - $last) > (int) (self::SMARD_FETCH_MS / 1000);
    }

    private function fetchAndApplySmardIfEnabled(bool $syncPixooAfter = true): void
    {
        if (!$this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            return;
        }
        if (!$this->requireCurlExtension('SMARD')) {
            return;
        }
        try {
            $row = $this->fetchSmardSpotRow();
            if ($row === null) {
                $this->SendDebug('SMARD', 'Kein gültiger Preis (API/Zeitreihe) — letzter Wert bleibt.', 0);

                return;
            }
            $this->applySmardSpotRow($row);
            if ($syncPixooAfter && trim($this->ReadPropertyString('PixooIp')) !== '') {
                $this->syncPixooDisplay($this->getCachedEnergyValuesForPixoo(), true, false);
            }
        } catch (\Throwable $e) {
            $this->SendDebug('SMARD', 'fetchAndApplySmardIfEnabled: ' . $e->getMessage(), 0);
        }
    }

    /**
     * StartupGuard mit Intervall > 0 — auch bei Status 201, damit Konfiguration/Neustart-Recovery läuft.
     *
     * @param bool $forceFast nach Konfig-Fehler oder KR_INIT schneller erneut prüfen
     */
    private function armStartupGuardTimer(bool $forceFast = false): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $this->ensureTimerDefinitions();
        $ms = $forceFast ? self::STARTUP_GUARD_FAST_MS : self::STARTUP_GUARD_MS;
        if ($forceFast || $this->GetTimerInterval('StartupGuard') <= 0) {
            $this->setTimerIntervalSafe('StartupGuard', $ms);
        }
    }

    /**
     * Letzte Werteaktualisierung liegt vor dem letzten IPS-Dienststart → Laufzeit nach Neustart nicht gestartet.
     */
    private function needsRecoveryAfterKernelRestart(): bool
    {
        if (!function_exists('IPS_GetKernelStartTime')) {
            return false;
        }
        $kernelStart = (int) IPS_GetKernelStartTime();
        if ($kernelStart <= 0) {
            return false;
        }
        $lastRaw = $this->GetBuffer('LastValuesAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;

        return $last > 0 && $last < $kernelStart;
    }

    private function describeKernelRestartRecoveryReason(): string
    {
        if (!function_exists('IPS_GetKernelStartTime')) {
            return 'Kernel-Neustart';
        }
        $kernelStart = (int) IPS_GetKernelStartTime();
        $lastRaw = $this->GetBuffer('LastValuesAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $lastTs = $last > 0 ? date('Y-m-d H:i:s', $last) : '?';
        $startTs = $kernelStart > 0 ? date('Y-m-d H:i:s', $kernelStart) : '?';

        return 'Kernel-Neustart, letzte Werte vor ' . $lastTs . ' (IPS-Start ' . $startTs . ')';
    }

    private function kernelRunlevelFromMessageData(array $data): ?int
    {
        if ($data === [] || !isset($data[0]) || !is_numeric($data[0])) {
            return null;
        }

        return (int) $data[0];
    }

    private function isKernelReadyMessage(int $message, array $data): bool
    {
        if ($message === $this->getKrReadyRunlevel()) {
            return true;
        }
        if ($message !== $this->getIpsKernelMessageId()) {
            return false;
        }
        $runlevel = $this->kernelRunlevelFromMessageData($data);
        if ($runlevel === null) {
            return $this->isIpsKernelReady();
        }

        return $runlevel === $this->getKrReadyRunlevel();
    }

    private function isKernelInitMessage(int $message, array $data): bool
    {
        if ($message !== $this->getIpsKernelMessageId()) {
            return false;
        }

        return $this->kernelRunlevelFromMessageData($data) === $this->getKrInitRunlevel();
    }

    private function isKernelStartedMessage(int $message, array $data): bool
    {
        if ($message === self::IPS_KERNEL_STARTED_MESSAGE) {
            return true;
        }
        if ($message !== $this->getIpsKernelMessageId()) {
            return false;
        }

        return $this->kernelRunlevelFromMessageData($data) === self::IPS_KERNEL_STARTED_MESSAGE;
    }

    private function handleKernelMessage(int $message, array $data): void
    {
        $this->ensureInstanceOperational();
        if ($this->isKernelInitMessage($message, $data)) {
            $this->markConfigValidationGrace();
            $this->registerKernelMessageIfMissing($this->getIpsKernelMessageId());
            $this->armStartupGuardTimer(true);

            return;
        }
        if ($this->isKernelReadyMessage($message, $data)) {
            $this->recoverConfigStatusIfDeferred();
            $this->onIpsKernelReady();

            return;
        }
        if ($this->isKernelStartedMessage($message, $data)) {
            $this->onIpsKernelStarted();
        }
    }

    private function registerKernelMessageIfMissing(int $messageId): void
    {
        $list = $this->GetMessageList();
        if (is_array($list) && isset($list[0]) && is_array($list[0])) {
            if (in_array($messageId, $list[0], true)) {
                return;
            }
        }
        $this->RegisterMessage(0, $messageId);
    }

    private function shouldSkipRuntimeStartDebounce(string $source): bool
    {
        if ($source === 'KR_READY' || $source === 'Bootstrap') {
            return true;
        }
        if (strncmp($source, 'StartupGuard', strlen('StartupGuard')) === 0) {
            return true;
        }
        if (strncmp($source, 'Kernel-Neustart', strlen('Kernel-Neustart')) === 0) {
            return true;
        }
        if (strncmp($source, 'IPS-Neustart', strlen('IPS-Neustart')) === 0) {
            return true;
        }

        return false;
    }

    private function triggerInstanceRuntimeFromKernel(string $source): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if ($this->hasBlockingConfigIssues()) {
            return;
        }
        if (!$this->shouldSkipRuntimeStartDebounce($source)) {
            $lastRaw = $this->GetBuffer('LastRuntimeStartAt');
            $last = is_numeric($lastRaw) ? (float) $lastRaw : 0.0;
            if ($last > 0.0 && (microtime(true) - $last) < self::KERNEL_RUNTIME_START_DEBOUNCE_SEC) {
                return;
            }
        }
        $this->SetBuffer('LastRuntimeStartAt', (string) microtime(true));
        $this->SetStatus(self::IS_ACTIVE);
        $this->SendDebug('Start', 'Laufzeit gestartet (Grund: ' . $source . ')', 0);
        $this->startInstanceRuntime(true);
    }

    /** KR_READY — ApplyChanges() läuft nach Neustart oft nicht. */
    private function onIpsKernelReady(): void
    {
        if ($this->handlePostKernelRestartIfNeeded()) {
            return;
        }
        $this->triggerInstanceRuntimeFromKernel('KR_READY');
    }

    /** IPS_KERNELSTARTED — synchron nach KR_READY. */
    private function onIpsKernelStarted(): void
    {
        $this->triggerInstanceRuntimeFromKernel('KERNELSTARTED');
    }

    /**
     * Update-Timer aus oder Werte veraltet — typisch nach IPS-Dienst-Neustart ohne ApplyChanges.
     */
    private function instanceNeedsRuntimeRecovery(): bool
    {
        if (!$this->ReadPropertyBoolean('Active') || $this->hasBlockingConfigIssues()) {
            return false;
        }
        if ($this->needsRecoveryAfterKernelRestart()) {
            return true;
        }
        if ($this->needsSmardRefresh()) {
            return true;
        }
        if ($this->GetTimerInterval('Update') <= 0) {
            return true;
        }
        $intervalSec = $this->getUpdateIntervalSec();
        $staleSec = max(60, $intervalSec * 2);
        $lastRaw = $this->GetBuffer('LastValuesAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $now = time();
        if ($last <= 0 || $last > $now) {
            return true;
        }

        return ($now - $last) > $staleSec;
    }

    private function describeRuntimeRecoveryReason(): string
    {
        if ($this->needsRecoveryAfterKernelRestart()) {
            return $this->describeKernelRestartRecoveryReason();
        }
        if ($this->needsSmardRefresh()) {
            return 'SMARD-Preis veraltet oder noch nicht geladen';
        }
        if ($this->GetTimerInterval('Update') <= 0) {
            return 'Aktualisierung aus';
        }
        $lastRaw = $this->GetBuffer('LastValuesAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $age = $last > 0 ? (string) (time() - $last) : '?';

        return 'Werte veraltet (letzte Aktualisierung vor ' . $age . ' s)';
    }

    /**
     * Timer/Abos nachziehen wenn Laufzeit eingefroren wirkt (UpdateValues, StartupGuard).
     */
    private function bootstrapRuntimeIfNeeded(string $source = 'Bootstrap'): void
    {
        if (!$this->instanceNeedsRuntimeRecovery()) {
            return;
        }
        if (!$this->isIpsKernelReady()) {
            return;
        }
        if (!$this->ReadPropertyBoolean('Active') || $this->hasBlockingConfigIssues()) {
            return;
        }
        if ($this->needsRecoveryAfterKernelRestart()) {
            $source = $this->describeKernelRestartRecoveryReason();
        }
        $this->ensureKernelLifecycleMessages();
        $this->triggerInstanceRuntimeFromKernel($source);
    }

    /**
     * Unabhängig von RegisterMessage: eingefrorene Laufzeit nach IPS-Neustart erkennen und starten.
     */
    public function StartupGuardRecovery(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if (!$this->isIpsKernelReady()) {
            $this->armStartupGuardTimer(true);

            return;
        }
        if (!$this->ensureInstanceOperational()) {
            $this->armStartupGuardTimer(true);

            return;
        }
        $this->restoreSourceVariableIdsFromBackup();
        $this->recoverConfigStatusIfDeferred();
        $this->armStartupGuardTimer();
        $this->ensureKernelLifecycleMessages();
        if ($this->hasBlockingConfigIssues()) {
            $this->logConfigValidationDiagnostic(
                $this->collectBlockingConfigIssues(),
                $this->collectConfigWarnings()
            );
            $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_FAST_MS);

            return;
        }
        if ($this->handlePostKernelRestartIfNeeded()) {
            $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_MS);

            return;
        }
        if (!$this->instanceNeedsRuntimeRecovery()) {
            $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_MS);

            return;
        }
        $this->bootstrapRuntimeIfNeeded('StartupGuard: ' . $this->describeRuntimeRecoveryReason());
        $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_MS);
    }

    /** Beschriftung und Sperre einer Schaltfläche, auch in Zeilen verschachtelt. */
    private function setFormButtonState(array &$elements, string $name, string $caption, bool $enabled): void
    {
        foreach ($elements as &$element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['name'] ?? '') === $name) {
                $element['caption'] = $caption;
                $element['enabled'] = $enabled;
            }
            if (isset($element['items']) && is_array($element['items'])) {
                $this->setFormButtonState($element['items'], $name, $caption, $enabled);
            }
        }
        unset($element);
    }

    /** Vom Formular-Knopf „Text“ oder „Grafik“ aufgerufen. Setzt den Modus direkt. */
    public function SetGraphicModeFromForm(bool $enabled): void
    {
        $this->setGraphicMode($enabled);
        $this->UpdateFormField('GraphicModeTextButton', 'caption', $enabled ? 'Text' : '✔ Text');
        $this->UpdateFormField('GraphicModeTextButton', 'enabled', $enabled);
        $this->UpdateFormField('GraphicModeGraphicButton', 'caption', $enabled ? '✔ Grafik' : 'Grafik');
        $this->UpdateFormField('GraphicModeGraphicButton', 'enabled', !$enabled);
    }

    public function GetConfigurationForm(): string
    {
        $this->ensureInstanceOperational();
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'form.json';
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return parent::GetConfigurationForm();
        }
        $form = json_decode($raw, true);
        if (!is_array($form)) {
            return parent::GetConfigurationForm();
        }
        if (!isset($form['elements']) || !is_array($form['elements'])) {
            $form['elements'] = [];
        }
        $graphic = $this->isGraphicMode();
        $this->setFormButtonState($form['elements'], 'GraphicModeTextButton', $graphic ? 'Text' : '✔ Text', $graphic);
        $this->setFormButtonState($form['elements'], 'GraphicModeGraphicButton', $graphic ? '✔ Grafik' : 'Grafik', !$graphic);
        $this->applyDisplayOptionFormState($form['elements']);
        $versionAt = count($form['elements']);
        foreach ($form['elements'] as $index => $element) {
            if (!is_array($element) || ($element['type'] ?? '') !== 'RowLayout') {
                continue;
            }
            foreach ($element['items'] ?? [] as $item) {
                if (is_array($item) && ($item['name'] ?? '') === 'GraphicModeTextButton') {
                    $versionAt = $index + 1;
                    break 2;
                }
            }
        }
        array_splice($form['elements'], $versionAt, 0, [[
            'type' => 'Label',
            'caption' => 'Modulversion: ' . $this->formatModuleVersionLabel(),
        ]]);
        $out = json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($out === false || $out === '') {
            return parent::GetConfigurationForm();
        }
        return $out;
    }

    private function applyModuleVersionInfo(): void
    {
        $label = $this->formatModuleVersionLabel();
        $prevLabel = $this->GetBuffer('LastAppliedModuleVersionLabel');
        $this->SetValue('ModuleVersion', $label);
        $this->lockModuleVersionVariable();
        $build = $this->resolveModuleBuild();
        $this->SetBuffer('LastAppliedModuleBuild', (string) $build);
        if ($prevLabel !== $label) {
            $this->SetBuffer('LastAppliedModuleVersionLabel', $label);
            $this->SendDebug('Modul', 'Version ' . $label . ' angewendet', 0);
            $this->ReloadForm();
        }
    }

    private function formatModuleVersionLabel(): string
    {
        $version = self::MODULE_VERSION;
        $build = self::MODULE_BUILD;
        if (IPS_LibraryExists(self::LIBRARY_ID)) {
            $lib = IPS_GetLibrary(self::LIBRARY_ID);
            if (isset($lib['Build']) && is_numeric($lib['Build'])) {
                $build = max($build, (int) $lib['Build']);
            }
            if (isset($lib['Version'])) {
                if (is_string($lib['Version']) && $lib['Version'] !== '') {
                    $version = $lib['Version'];
                } elseif (is_int($lib['Version'])) {
                    $major = ($lib['Version'] >> 8) & 0xFF;
                    $minor = $lib['Version'] & 0xFF;
                    $version = $major . '.' . $minor;
                }
            }
        }
        return $version . ' (Build ' . $build . ')';
    }

    private function resolveModuleBuild(): int
    {
        $build = self::MODULE_BUILD;
        if (IPS_LibraryExists(self::LIBRARY_ID)) {
            $lib = IPS_GetLibrary(self::LIBRARY_ID);
            if (isset($lib['Build']) && is_numeric($lib['Build'])) {
                $build = max($build, (int) $lib['Build']);
            }
        }
        return $build;
    }

    /** Bestehende Instanzen: Variable nachziehen, wenn Modul aktualisiert wurde. */
    private function ensureModuleVersionVariable(): void
    {
        $vid = @IPS_GetVariableIDByName('ModuleVersion', $this->InstanceID);
        if (is_int($vid) && $vid > 0) {
            return;
        }
        if (!IPS_VariableProfileExists('SMAPX.Text')) {
            IPS_CreateVariableProfile('SMAPX.Text', 3);
        }
        $usePresArray = false;
        if (function_exists('IPS_GetKernelVersion')) {
            $kv = IPS_GetKernelVersion();
            $usePresArray = is_string($kv) && $kv !== '' && version_compare($kv, '8.0', '>=');
        }
        $textPres = $usePresArray ? ['PROFILE' => 'SMAPX.Text'] : 'SMAPX.Text';
        $this->RegisterVariableString('ModuleVersion', 'Modulversion', $textPres, 4);
    }

    /** Bestehende Instanzen: Batterie-Variablen nach Modul-Update anlegen. */
    private function ensureBatteryVariables(): void
    {
        if (!IPS_VariableProfileExists('SMAPX.Percent')) {
            IPS_CreateVariableProfile('SMAPX.Percent', 2);
            IPS_SetVariableProfileText('SMAPX.Percent', '', ' %');
        }
        if (!IPS_VariableProfileExists('SMAPX.Watt')) {
            IPS_CreateVariableProfile('SMAPX.Watt', 2);
            IPS_SetVariableProfileText('SMAPX.Watt', '', ' W');
        }
        $usePresArray = false;
        if (function_exists('IPS_GetKernelVersion')) {
            $kv = IPS_GetKernelVersion();
            $usePresArray = is_string($kv) && $kv !== '' && version_compare($kv, '8.0', '>=');
        }
        $percentPres = $usePresArray ? ['PROFILE' => 'SMAPX.Percent'] : 'SMAPX.Percent';
        $wattPres = $usePresArray ? ['PROFILE' => 'SMAPX.Watt'] : 'SMAPX.Watt';
        $this->dropModuleVariable('BatteryPower');
        $this->RegisterVariableFloat('BatteryPercent', 'Batterieladestand', $percentPres, 5);
        $this->RegisterVariableFloat('BatteryCharge', 'Batterieladung', $wattPres, 6);
        $this->RegisterVariableFloat('BatteryDischarge', 'Batterieentladung', $wattPres, 7);
    }

    /** Bestehende Instanzen: Schalter für den Grafikmodus nach Modul-Update anlegen. */
    private function ensureGraphicModeVariable(): void
    {
        $usePresArray = false;
        if (function_exists('IPS_GetKernelVersion')) {
            $kv = IPS_GetKernelVersion();
            $usePresArray = is_string($kv) && $kv !== '' && version_compare($kv, '8.0', '>=');
        }
        $switchPres = $usePresArray ? ['PROFILE' => '~Switch'] : '~Switch';
        $this->RegisterVariableBoolean('GraphicMode', 'Grafikmodus (Energiefluss)', $switchPres, 8);
        $this->EnableAction('GraphicMode');
        $fresh = !is_int(@IPS_GetObjectIDByIdent('FlowAnimation', $this->InstanceID))
            || @IPS_GetObjectIDByIdent('FlowAnimation', $this->InstanceID) <= 0;
        $this->RegisterVariableBoolean('FlowAnimation', 'Flussanimation', $switchPres, 9);
        $this->EnableAction('FlowAnimation');
        if ($fresh) {
            $this->SetValue('FlowAnimation', true);
        }
    }

    /**
     * Uhr, Datum, Temperatur, Wetter und Datumsformat als Modulvariablen.
     * Die Instanz-Eigenschaften behalten den letzten Stand, die Anzeige liest sie nicht mehr.
     * Eine neue Variable übernimmt den alten Wert einmalig. Bei den Schaltern gewinnt „an“.
     */
    private function ensureDisplayOptionVariables(): void
    {
        $usePresArray = false;
        if (function_exists('IPS_GetKernelVersion')) {
            $kv = IPS_GetKernelVersion();
            $usePresArray = is_string($kv) && $kv !== '' && version_compare($kv, '8.0', '>=');
        }
        $switchPres = $usePresArray ? ['PROFILE' => '~Switch'] : '~Switch';
        $options = [
            'ShowWeather' => ['Wetter-Icon', 'PixooShowWeather', 10],
            'ShowTemperature' => ['Temperatur', 'PixooShowTemperature', 11],
            'ShowClock' => ['Uhrzeit', 'PixooShowClock', 12],
            'ShowDate' => ['Datum', 'PixooShowDate', 13],
        ];
        foreach ($options as $ident => [$name, $legacy, $position]) {
            $fresh = $this->moduleVariableMissing($ident);
            $this->RegisterVariableBoolean($ident, $name, $switchPres, $position);
            $this->EnableAction($ident);
            if ($fresh) {
                $enabled = $this->legacyDisplayBool($legacy);
                $this->SetValue($ident, $enabled);
                $this->SendDebug('Anzeige', $ident . ' übernommen: ' . ($enabled ? 'an' : 'aus'), 0);
            }
        }
        $this->ensureDateFormatProfile();
        $datePres = $usePresArray ? ['PROFILE' => 'SMAPX.DateFormat'] : 'SMAPX.DateFormat';
        $freshFormat = $this->moduleVariableMissing('DateFormat');
        $this->RegisterVariableInteger('DateFormat', 'Datumsformat', $datePres, 14);
        $this->EnableAction('DateFormat');
        if ($freshFormat) {
            $format = $this->legacyDateFormat();
            $this->SetValue('DateFormat', $format);
            $this->SendDebug('Anzeige', 'DateFormat übernommen: ' . $format, 0);
        }
        $dayOptions = [
            'ShowHouseTotal' => ['Hausverbrauch heute anzeigen', 15],
            'ShowGridTotal' => ['Netzbezug heute anzeigen', 16],
        ];
        foreach ($dayOptions as $ident => [$name, $position]) {
            $this->RegisterVariableBoolean($ident, $name, $switchPres, $position);
            $this->EnableAction($ident);
        }
        self::ensureKwhProfile();
        $kwhPres = $usePresArray ? ['PROFILE' => 'SMAPX.kWh'] : 'SMAPX.kWh';
        $this->RegisterVariableFloat('HouseDayKwh', 'Hausverbrauch heute', $kwhPres, 17);
        $this->RegisterVariableFloat('GridDayKwh', 'Netzbezug heute', $kwhPres, 18);
        $freshHolidays = $this->moduleVariableMissing('ShowHolidays');
        $this->RegisterVariableBoolean('ShowHolidays', 'Feiertags-Deko anzeigen', $switchPres, 19);
        $this->EnableAction('ShowHolidays');
        if ($freshHolidays) {
            $this->SetValue('ShowHolidays', true);
        }
    }

    private static function ensureKwhProfile(): void
    {
        if (!function_exists('IPS_VariableProfileExists') || IPS_VariableProfileExists('SMAPX.kWh')) {
            return;
        }
        IPS_CreateVariableProfile('SMAPX.kWh', 2);
        IPS_SetVariableProfileText('SMAPX.kWh', '', ' kWh');
        IPS_SetVariableProfileDigits('SMAPX.kWh', 1);
    }

    private function moduleVariableMissing(string $ident): bool
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);

        return !is_int($id) || $id <= 0;
    }

    private function ensureDateFormatProfile(): void
    {
        if (!IPS_VariableProfileExists('SMAPX.DateFormat')) {
            IPS_CreateVariableProfile('SMAPX.DateFormat', 1);
        }
        $labels = [
            0 => '01.01.2025',
            1 => '01.01.25',
            2 => 'DO 01.01.25',
            3 => '01.01',
            4 => 'DO 01.01',
        ];
        foreach ($labels as $value => $label) {
            IPS_SetVariableProfileAssociation('SMAPX.DateFormat', $value, $label, '', -1);
        }
    }

    /** Alter Schalter: Datei, gespeicherte Konfiguration und Property. Ein „an“ genügt. */
    private function legacyDisplayBool(string $key): bool
    {
        $file = $this->loadConfigurationFromInstanceStorageFile();
        if (is_array($file) && array_key_exists($key, $file) && self::migrateCoerceBool($file[$key])) {
            return true;
        }
        $values = $this->getPersistedConfigurationValues();
        if (is_array($values) && array_key_exists($key, $values) && self::migrateCoerceBool($values[$key])) {
            return true;
        }
        try {
            if ($this->ReadPropertyBoolean($key)) {
                return true;
            }
        } catch (\Throwable) {
        }
        if (function_exists('IPS_GetProperty')) {
            $raw = @IPS_GetProperty($this->InstanceID, $key);
            if ((is_bool($raw) || is_int($raw) || is_float($raw) || is_string($raw)) && self::migrateCoerceBool($raw)) {
                return true;
            }
        }

        return false;
    }

    /** Altes Datumsformat. Die Instanzdatei hat Vorrang, weil sie das Neuladen übersteht. */
    private function legacyDateFormat(): int
    {
        $file = $this->loadConfigurationFromInstanceStorageFile();
        if (is_array($file) && array_key_exists('PixooDateFormat', $file)) {
            return max(0, min(4, self::migrateCoerceInt($file['PixooDateFormat'])));
        }
        $values = $this->getPersistedConfigurationValues();
        if (is_array($values) && array_key_exists('PixooDateFormat', $values)) {
            return max(0, min(4, self::migrateCoerceInt($values['PixooDateFormat'])));
        }
        try {
            return max(0, min(4, $this->ReadPropertyInteger('PixooDateFormat')));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Anzeigeschalter aus der Modulvariable. */
    private function displayOption(string $ident): bool
    {
        try {
            return (bool) $this->GetValue($ident);
        } catch (\Throwable) {
            return false;
        }
    }

    private function displayDateFormat(): int
    {
        try {
            return max(0, min(4, (int) $this->GetValue('DateFormat')));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @param array<int, mixed> $elements */
    private function applyDisplayOptionFormState(array &$elements): void
    {
        foreach ($this->displayOptionButtons() as $button => [$ident, $caption]) {
            $on = $this->displayOption($ident);
            $this->setFormButtonState($elements, $button, ($on ? '✔ ' : '') . $caption, true);
        }
        $this->setFormButtonState($elements, 'HolidayPreviewButton', $this->holidayPreviewButtonCaption(), true);
        $format = $this->displayDateFormat();
        foreach ($this->dateFormatLabels() as $index => $label) {
            $selected = $format === $index;
            $this->setFormButtonState($elements, 'DateFormat' . $index . 'Button', ($selected ? '✔ ' : '') . $label, !$selected);
        }
    }

    private function refreshDisplayOptionForm(): void
    {
        foreach ($this->displayOptionButtons() as $button => [$ident, $caption]) {
            $on = $this->displayOption($ident);
            $this->UpdateFormField($button, 'caption', ($on ? '✔ ' : '') . $caption);
            $this->UpdateFormField($button, 'enabled', true);
        }
        $this->UpdateFormField('HolidayPreviewButton', 'caption', $this->holidayPreviewButtonCaption());
        $this->UpdateFormField('HolidayPreviewButton', 'enabled', true);
        $format = $this->displayDateFormat();
        foreach ($this->dateFormatLabels() as $index => $label) {
            $selected = $format === $index;
            $this->UpdateFormField('DateFormat' . $index . 'Button', 'caption', ($selected ? '✔ ' : '') . $label);
            $this->UpdateFormField('DateFormat' . $index . 'Button', 'enabled', !$selected);
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function displayOptionButtons(): array
    {
        return [
            'ShowWeatherButton' => ['ShowWeather', 'Wetter-Icon'],
            'ShowTemperatureButton' => ['ShowTemperature', 'Temperatur'],
            'ShowClockButton' => ['ShowClock', 'Uhrzeit'],
            'ShowDateButton' => ['ShowDate', 'Datum'],
            'ShowHouseTotalButton' => ['ShowHouseTotal', 'Hausverbrauch heute'],
            'ShowGridTotalButton' => ['ShowGridTotal', 'Netzbezug heute'],
            'ShowHolidaysButton' => ['ShowHolidays', 'Feiertags-Deko'],
            'FlowAnimationButton' => ['FlowAnimation', 'Flussanimation'],
        ];
    }

    /** @return array<int, string> */
    private function dateFormatLabels(): array
    {
        return [
            0 => '01.01.2025',
            1 => '01.01.25',
            2 => 'DO 01.01.25',
            3 => '01.01',
            4 => 'DO 01.01',
        ];
    }

    /** Formular-Knopf schaltet den Schalter um und schickt das Bild sofort neu. */
    public function ToggleDisplayOptionFromForm(string $ident): void
    {
        if (!in_array($ident, ['ShowWeather', 'ShowTemperature', 'ShowClock', 'ShowDate', 'ShowHouseTotal', 'ShowGridTotal', 'ShowHolidays', 'FlowAnimation'], true)) {
            return;
        }
        $this->setDisplayOption($ident, !$this->displayOption($ident));
        $this->refreshDisplayOptionForm();
    }

    /** Formular-Knopf schaltet die Feiertags-Motive unabhängig vom Datum durch und danach zurück auf Automatik. */
    public function CycleHolidayPreviewFromForm(): void
    {
        $order = self::holidayPreviewOrder();
        $current = trim($this->GetBuffer('HolidayPreviewTheme'));
        $index = array_search($current, $order, true);
        if ($index === false) {
            $next = $order[0];
        } elseif ($index + 1 < count($order)) {
            $next = $order[$index + 1];
        } else {
            $next = '';
        }
        $this->SetBuffer('HolidayPreviewTheme', $next);
        $this->refreshDisplayOptionForm();
        $this->repaintAfterDisplayOptionChange();
    }

    private function holidayPreviewButtonCaption(): string
    {
        $preview = trim($this->GetBuffer('HolidayPreviewTheme'));
        if ($preview === '') {
            return 'Deko-Vorschau';
        }
        $labels = self::holidayThemeLabels();

        return 'Deko-Vorschau: ' . ($labels[$preview] ?? $preview);
    }

    /** Formular-Knopf wählt das Datumsformat und schickt das Bild sofort neu. */
    public function SetDateFormatFromForm(int $format): void
    {
        $this->setDateFormat($format);
        $this->refreshDisplayOptionForm();
    }

    private function setDisplayOption(string $ident, bool $enabled): void
    {
        $this->SetValue($ident, $enabled);
        $this->repaintAfterDisplayOptionChange();
    }

    private function setDateFormat(int $format): void
    {
        $this->SetValue('DateFormat', max(0, min(4, $format)));
        $this->repaintAfterDisplayOptionChange();
    }

    private function repaintAfterDisplayOptionChange(): void
    {
        $this->SetBuffer('PixooFrameKey', '');
        $this->SetBuffer('PixooShownValues', '');
        $this->SetBuffer('PixooShownAt', '0');
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        try {
            $this->syncPixooDisplay($this->getCachedEnergyValuesForPixoo(), false, true, true);
        } catch (\Throwable $e) {
            $this->SendDebug('Anzeige', 'Umschalten: ' . $e->getMessage(), 0);
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'GraphicMode') {
            $this->setGraphicMode((bool) $Value);
            return;
        }
        if ($Ident === 'FlowAnimation') {
            $this->setFlowAnimation((bool) $Value);
            return;
        }
        if (in_array($Ident, ['ShowWeather', 'ShowTemperature', 'ShowClock', 'ShowDate', 'ShowHouseTotal', 'ShowGridTotal', 'ShowHolidays'], true)) {
            $this->setDisplayOption($Ident, (bool) $Value);
            return;
        }
        if ($Ident === 'DateFormat') {
            $this->setDateFormat((int) $Value);
            return;
        }
        throw new \Exception('Ungültige Aktion: ' . $Ident);
    }

    /** Formular-Knopf: zwischen Textansicht und Energiefluss wechseln. */
    public function ToggleGraphicMode(): string
    {
        $this->setGraphicMode(!$this->isGraphicMode());

        return $this->isGraphicMode() ? 'Grafikmodus (Energiefluss) aktiv' : 'Textansicht aktiv';
    }

    private function setGraphicMode(bool $enabled): void
    {
        $this->SetValue('GraphicMode', $enabled);
        $this->SetBuffer('PixooFrameKey', '');
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        try {
            $this->syncPixooDisplay($this->getCachedEnergyValuesForPixoo(), false, true, true);
        } catch (\Throwable $e) {
            $this->SendDebug('Grafikmodus', 'Umschalten: ' . $e->getMessage(), 0);
        }
    }

    private function isGraphicMode(): bool
    {
        try {
            return (bool) $this->GetValue('GraphicMode');
        } catch (\Throwable) {
            return false;
        }
    }

    private function setFlowAnimation(bool $enabled): void
    {
        $this->SetValue('FlowAnimation', $enabled);
        $this->SetBuffer('PixooFrameKey', '');
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        try {
            $this->syncPixooDisplay($this->getCachedEnergyValuesForPixoo(), false, true, true);
        } catch (\Throwable $e) {
            $this->SendDebug('Flussanimation', 'Umschalten: ' . $e->getMessage(), 0);
        }
    }

    private function isFlowAnimation(): bool
    {
        try {
            return (bool) $this->GetValue('FlowAnimation');
        } catch (\Throwable) {
            return true;
        }
    }

    /** Alte Modulvariable entfernen, falls sie noch an der Instanz hängt. */
    private function dropModuleVariable(string $ident): void
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if (!is_int($id) || $id <= 0) {
            return;
        }
        try {
            $this->UnregisterVariable($ident);
        } catch (\Throwable $e) {
            $this->SendDebug('Batterie', 'Variable ' . $ident . ' konnte nicht entfernt werden: ' . $e->getMessage(), 0);
        }
    }

    /** Modulversion nur anzeigen, nicht manuell editierbar. */
    private function lockModuleVersionVariable(): void
    {
        $vid = @IPS_GetVariableIDByName('ModuleVersion', $this->InstanceID);
        if (!is_int($vid) || $vid <= 0) {
            return;
        }
        if (function_exists('IPS_SetVariableAction')) {
            IPS_SetVariableAction($vid, false);
        }
    }

    /** Bestehende Instanzen: fehlende Timer nach Modul-Update registrieren (Create() legt sie bei Neuanlage an). */
    private function ensureTimerDefinitions(): void
    {
        $timers = [
            'Update' => 'SMAPX_UpdateValues($_IPS[\'TARGET\']);',
            'PixooSync' => 'SMAPX_SyncPixoo($_IPS[\'TARGET\']);',
            'HourlyReinit' => 'SMAPX_ReinitDisplay($_IPS[\'TARGET\']);',
            'SmardFetch' => 'SMAPX_UpdateSmardPrice($_IPS[\'TARGET\']);',
            'HealthWatchdog' => 'SMAPX_HealthWatchdog($_IPS[\'TARGET\']);',
            'StartupGuard' => 'SMAPX_StartupGuardRecovery($_IPS[\'TARGET\']);',
        ];
        foreach ($timers as $name => $script) {
            $this->registerTimerIfMissing($name, $script);
        }
    }

    /** RegisterTimer nur wenn der Ident noch nicht existiert (kein „Timer already exists“). */
    private function registerTimerIfMissing(string $ident, string $script): void
    {
        if ($this->timerIdentExists($ident)) {
            return;
        }
        $this->RegisterTimer($ident, 0, $script);
    }

    private function timerIdentExists(string $ident): bool
    {
        $missing = false;
        set_error_handler(static function (int $errno, string $errstr) use (&$missing): bool {
            unset($errno);
            if (stripos($errstr, 'not registered') !== false
                || stripos($errstr, 'does not exist') !== false) {
                $missing = true;

                return true;
            }

            return false;
        });
        try {
            $this->GetTimerInterval($ident);
        } catch (\Throwable $e) {
            $missing = true;
        }
        restore_error_handler();

        return !$missing;
    }

    /** Laufzeit-Timer aus; StartupGuard bleibt für Recovery nach IPS-Neustart / Status 201. */
    private function stopRuntimeTimers(): void
    {
        $this->setTimerIntervalSafe('Update', 0);
        $this->setTimerIntervalSafe('PixooSync', 0);
        $this->setTimerIntervalSafe('HourlyReinit', 0);
        $this->setTimerIntervalSafe('SmardFetch', 0);
        $this->setTimerIntervalSafe('HealthWatchdog', 0);
    }

    private function stopAllTimers(): void
    {
        $this->stopRuntimeTimers();
        $this->setTimerIntervalSafe('StartupGuard', 0);
    }

    private function setTimerIntervalSafe(string $ident, int $intervalMs): void
    {
        if (!$this->timerIdentExists($ident)) {
            return;
        }
        $this->SetTimerInterval($ident, $intervalMs);
    }

    /** Timer-Intervalle gemäß Konfiguration setzen (auch vom Watchdog bei Ausfall). */
    private function startActiveTimers(): void
    {
        $sec = $this->getUpdateIntervalSec();
        $this->setTimerIntervalSafe('Update', $sec * 1000);
        /* Pixoo läuft im selben Zyklus wie UpdateValues() — kein zweiter Timer (Worker-Stau) */
        $this->setTimerIntervalSafe('PixooSync', 0);
        $pixooIp = trim($this->ReadPropertyString('PixooIp'));
        $this->SendDebug(
            'Timer',
            'Aktualisierung alle ' . $sec . ' s (Werte'
            . ($pixooIp !== '' ? ' + Pixoo in der Aktualisierung' : ', Pixoo aus')
            . ', UpdateIntervalSeconds=' . $this->ReadPropertyInteger('UpdateIntervalSeconds') . ')',
            0
        );
        if ($this->ReadPropertyBoolean('PixooHourlyReinit')) {
            $refreshMin = $this->getDisplayRefreshIntervalMinutes();
            $this->setTimerIntervalSafe('HourlyReinit', $refreshMin * 60000);
        } else {
            $this->setTimerIntervalSafe('HourlyReinit', 0);
        }
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $this->setTimerIntervalSafe('SmardFetch', self::SMARD_FETCH_MS);
        } else {
            $this->setTimerIntervalSafe('SmardFetch', 0);
        }
        $this->setTimerIntervalSafe('HealthWatchdog', self::HEALTH_WATCHDOG_MS);
        $this->setTimerIntervalSafe('StartupGuard', self::STARTUP_GUARD_MS);
    }

    /**
     * Erkennt „eingefrorene“ Instanzen: keine Werteaktualisierung oder Update-Timer aus.
     * Setzt Timer neu und erzwingt einen Refresh-Zyklus (ohne Instanz-Neustart).
     */
    public function HealthWatchdog(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if (!$this->ensureInstanceOperational()) {
            return;
        }
        $this->armStartupGuardTimer();
        $this->ensureKernelLifecycleMessages();
        if ($this->hasBlockingConfigIssues()) {
            return;
        }
        if ($this->handlePostKernelRestartIfNeeded()) {
            return;
        }

        $intervalSec = $this->getUpdateIntervalSec();
        $staleSec = $this->needsRecoveryAfterKernelRestart()
            ? max(60, $intervalSec * 2)
            : max(120, $intervalSec * 4);
        $lastRaw = $this->GetBuffer('LastValuesAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $now = time();
        if ($this->needsRecoveryAfterKernelRestart()) {
            $valuesStale = true;
        } elseif ($last <= 0) {
            $valuesStale = true;
        } elseif ($last > $now) {
            /* z. B. Uhrenkorrektur / Winterzeit: „LastValuesAt“ liegt in der Zukunft — nicht als frisch werten */
            $valuesStale = true;
        } else {
            $valuesStale = ($now - $last) > $staleSec;
        }
        $updateMs = $this->GetTimerInterval('Update');
        $timerOff = $updateMs <= 0;

        $pixooIp = trim($this->ReadPropertyString('PixooIp'));
        $pixooRecovery = null;
        if ($pixooIp !== '' && !$this->isPixooOffline()) {
            $this->withPixooLock(0, function () use (&$pixooRecovery, $pixooIp, $intervalSec): void {
                $pixooRecovery = $this->evaluatePixooDisplayRecovery($pixooIp, $intervalSec);
            });
        }

        if (!$valuesStale && !$timerOff && ($pixooRecovery === null || !$pixooRecovery['needs'])) {
            return;
        }

        $reasons = [];
        if ($timerOff) {
            $reasons[] = 'Aktualisierung aus (Intervall 0)';
        }
        if ($valuesStale) {
            $reasons[] = 'keine Werte seit ' . ($last > 0 ? (string) ($now - $last) : '?')
                . ' s (Schwelle ' . $staleSec . ' s)';
        }
        if ($pixooRecovery !== null && $pixooRecovery['needs']) {
            $reasons[] = $pixooRecovery['reason'];
        }
        $this->SendDebug('Watchdog', 'Wiederherstellung: ' . implode('; ', $reasons), 0);

        $this->ensureTimerDefinitions();
        $this->ensureKernelLifecycleMessages();
        $this->startActiveTimers();
        $this->syncMessageSubscriptions();
        try {
            if ($pixooRecovery !== null && $pixooRecovery['needs']) {
                $values = $this->updateEnergyValues();
                if ($values === null) {
                    $values = $this->getCachedEnergyValuesForPixoo();
                }
                $this->SetBuffer('PixooInited', '0');
                $this->syncPixooDisplay($values, false, true, true);
            }
            $this->runUpdateCycle(false);
        } catch (\Throwable $e) {
            $this->SendDebug('Watchdog', 'Recovery: ' . $e->getMessage(), 0);
        }
    }

    /**
     * @return array{needs: bool, reason: string}
     */
    private function evaluatePixooDisplayRecovery(string $pixooIp, int $intervalSec): array
    {
        $staleSec = max(self::PIXOO_DISPLAY_STALE_MIN_SEC, $intervalSec * 2);
        $lastSyncRaw = $this->GetBuffer('LastPixooSyncAt');
        $lastSync = is_numeric($lastSyncRaw) ? (float) $lastSyncRaw : 0.0;
        $displayStale = $lastSync <= 0.0
            || (microtime(true) - $lastSync) > (float) $staleSec;

        $channel = $this->pixooGetChannelIndex($pixooIp);
        if ($channel !== null) {
            $this->SetBuffer('PixooChannelIndex', (string) $channel);
        }
        $wrongDrawChannel = $channel !== null && $channel !== self::PIXOO_CHANNEL_CUSTOM;

        if ($this->GetBuffer('PixooGifReady') !== '1') {
            return [
                'needs' => true,
                'reason' => 'Hintergrund-GIF fehlt — Frame mit Leistungsdaten neu aufbauen',
            ];
        }
        if ($wrongDrawChannel) {
            return [
                'needs' => true,
                'reason' => 'Pixoo-Kanal ' . $channel . ' (nicht Custom/HTTP) — Draw-Kanal erzwingen',
            ];
        }
        if ($displayStale) {
            return [
                'needs' => true,
                'reason' => 'kein Pixoo-Sync seit > ' . $staleSec . ' s',
            ];
        }

        return ['needs' => false, 'reason' => ''];
    }

    /**
     * Symcon sendet VM_UPDATE bei Änderung der Quellvariablen — zweiter Pfad neben dem Update-Timer,
     * falls der Timer-Worker durch HTTP blockiert war oder Uhren-/Timer-Effekte auftreten.
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        unset($TimeStamp);
        if ($SenderID === 0) {
            $this->handleKernelMessage($Message, $Data);

            return;
        }
        if ($Message !== self::VM_UPDATE_MESSAGE) {
            return;
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if ($this->hasBlockingConfigIssues()) {
            return;
        }
        $watched = $this->getWatchedVariableIds();
        if (!in_array($SenderID, $watched, true)) {
            return;
        }
        try {
            $this->runUpdateCycle(true);
        } catch (\Throwable $e) {
            $this->SendDebug('MessageSink', $e->getMessage(), 0);
        }
    }

    /** @return list<int> */
    private function getWatchedVariableIds(): array
    {
        $ids = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $id = $this->readConfiguredPropertyInteger($def['property']);
            if ($id > 0 && IPS_VariableExists($id)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** Nur Quellvariablen-Abos entfernen; Kernel-Meldungen (Sender 0) bleiben für IPS-Neustart. */
    private function clearVariableMessageSubscriptions(): void
    {
        $list = $this->GetMessageList();
        if (!is_array($list)) {
            return;
        }
        foreach ($list as $senderID => $messages) {
            if (!is_array($messages)) {
                continue;
            }
            $sid = (int) $senderID;
            if ($sid <= 0) {
                continue;
            }
            foreach ($messages as $message) {
                $this->UnregisterMessage($sid, (int) $message);
            }
        }
    }

    private function syncMessageSubscriptions(): void
    {
        $this->clearVariableMessageSubscriptions();
        if (!$this->ReadPropertyBoolean('Active') || $this->hasBlockingConfigIssues()) {
            return;
        }
        foreach ($this->getWatchedVariableIds() as $vid) {
            $this->RegisterMessage($vid, self::VM_UPDATE_MESSAGE);
        }
    }

    /** Viertelstunden-Day-Ahead-Preis (www.smard.de), für Pixoo-Anzeige */
    public function UpdateSmardPrice(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if (!$this->prepareModuleTimerCycle()) {
            return;
        }
        $this->bootstrapRuntimeIfNeeded();
        if (!$this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            return;
        }
        $this->fetchAndApplySmardIfEnabled(true);
    }

    /**
     * SMARD manuell laden, Pixoo aktualisieren, Kurzinfo für Formular-Popup (echo).
     * @return string mehrsilig mit Preis, Datum und Uhrzeit der gelieferten Viertelstunde
     */
    public function SmardLoadActionFeedback(): string
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return 'Modul inaktiv.';
        }
        if (!$this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            return 'SMARD-Preis auf Pixoo ist deaktiviert (Eigenschaft „SMARD-Preis auf Pixoo anzeigen“).';
        }
        if (!$this->requireCurlExtension('SMARD')) {
            return 'SMARD-Abfrage nicht möglich: PHP-Erweiterung cURL fehlt auf dem Symcon-Server.';
        }
        $row = $this->fetchSmardSpotRow();
        if ($row === null) {
            $this->SendDebug('SMARD', 'Kein gültiger Preis (API/Zeitreihe).', 0);
            $this->UpdateValues();
            return "Kein gültiger SMARD-Preis (API/Zeitreihe).\nBitte später erneut versuchen.";
        }
        $this->applySmardSpotRow($row);
        $this->Refresh();
        $sec = intdiv($row['tsMs'], 1000);
        $dateStr = date('d.m.Y', $sec);
        $timeStr = date('H:i', $sec);
        $eurKwh = $row['eurMwh'] / 1000.0;
        $priceStr = number_format($eurKwh, 3, ',', '') . ' €';
        return "SMARD-Börsenpreis für den nächsten Tag (Viertelstunde)\nPreis: {$priceStr}\nDatum: {$dateStr}\nUhrzeit: {$timeStr}\n(Ortszeit des Servers)";
    }

    /** @param array{eurMwh: float, tsMs: int} $row */
    private function applySmardSpotRow(array $row): void
    {
        $this->SetBuffer('SmardEurPerMwh', (string) $row['eurMwh']);
        $this->SetBuffer('SmardSpotTsMs', (string) $row['tsMs']);
        $this->SetBuffer('LastSmardFetchAt', (string) time());
        $this->SetValue('SmardSpotCt', $row['eurMwh'] / 1000.0);
    }

    /** Update-Timer: Werte + Pixoo in einem Worker-Lauf (Intervall = UpdateIntervalSeconds). */
    public function UpdateValues(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        if (!$this->prepareModuleTimerCycle()) {
            return;
        }
        $this->bootstrapRuntimeIfNeeded();
        try {
            $this->runUpdateCycle(false);
        } catch (\Throwable $e) {
            $this->SendDebug('UpdateValues', 'Ausnahme: ' . $e->getMessage(), 0);
        }
    }

    /** Manuell / SMARD / Watchdog: nur Pixoo (Werte unverändert). */
    public function SyncPixoo(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        try {
            $this->syncPixooDisplay($this->getCachedEnergyValuesForPixoo(), true, false);
        } catch (\Throwable $e) {
            $this->SendDebug('SyncPixoo', 'Ausnahme: ' . $e->getMessage(), 0);
        }
    }

    /**
     * Manuell / Formular: Werte + Pixoo (ohne Intervall-Sperre).
     * Update-Timer nutzt runUpdateCycle(); PixooSync-Timer ist deaktiviert (Build 18+).
     */
    public function Refresh(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        try {
            $this->runUpdateCycle(false);
        } catch (\Throwable $e) {
            $this->SendDebug('Refresh', 'Ausnahme: ' . $e->getMessage(), 0);
        }
    }

    private function getUpdateIntervalSec(): int
    {
        return max(self::UPDATE_INTERVAL_MIN_SEC, $this->ReadPropertyInteger('UpdateIntervalSeconds'));
    }

    private function getDisplayRefreshIntervalMinutes(): int
    {
        $minutes = $this->ReadPropertyInteger('PixooDisplayRefreshMinutes');
        // Der alte Standard 60 gilt als 30. Die Eigenschaft selbst bleibt unangetastet.
        if ($minutes === 60) {
            $minutes = self::DISPLAY_REFRESH_DEFAULT_MINUTES;
        }

        return max(self::DISPLAY_REFRESH_MIN_MINUTES, $minutes);
    }

    /** MessageSink: gleiches Intervall wie UpdateIntervalSeconds; Timer: immer ausführen. */
    private function runUpdateCycle(bool $respectIntervalGate): void
    {
        if ($respectIntervalGate && $this->isUpdateCycleTooSoon()) {
            return;
        }
        $this->markUpdateCycleNow();

        $values = $this->updateEnergyValues();
        if ($values === null) {
            return;
        }
        if (trim($this->ReadPropertyString('PixooIp')) === '') {
            return;
        }
        $this->syncPixooDisplay($values, true, false);
    }

    private function isUpdateCycleTooSoon(): bool
    {
        $lastRaw = $this->GetBuffer('LastUpdateCycleAt');
        $last = is_numeric($lastRaw) ? (float) $lastRaw : 0.0;
        if ($last <= 0.0) {
            return false;
        }

        return (microtime(true) - $last) < (float) $this->getUpdateIntervalSec();
    }

    private function markUpdateCycleNow(): void
    {
        $this->SetBuffer('LastUpdateCycleAt', (string) microtime(true));
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function getPixooDisplayStateHash(array $values): string
    {
        $parts = [
            (string) (int) round($values['consumption']),
            (string) (int) round($values['generation']),
            (string) (int) round($values['net']),
            $values['batteryPercent'] === null ? '' : (string) (int) round($values['batteryPercent']),
            $values['batteryPower'] === null ? '' : (string) (int) round($values['batteryPower']),
            (string) $this->getEffectivePixooBrightness(),
            $this->getPixooFrameKey($values),
        ];
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $smard = array_key_exists('smard', $values) ? $values['smard'] : $this->getSmardEurPerMwhForDisplay();
            $parts[] = is_float($smard) || is_int($smard) ? (string) round((float) $smard, 2) : '';
        }
        return sha1(implode('|', $parts));
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function shouldSkipDuplicatePixooSync(array $values): bool
    {
        if ($this->getPixooDisplayStateHash($values) !== $this->GetBuffer('LastPixooDisplayHash')) {
            return false;
        }
        $lastRaw = $this->GetBuffer('LastPixooSyncAt');
        $last = is_numeric($lastRaw) ? (float) $lastRaw : 0.0;

        return $last > 0.0 && (microtime(true) - $last) < self::PIXOO_SYNC_DEBOUNCE_SEC;
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function markPixooSyncCompleted(array $values): void
    {
        $this->SetBuffer('LastPixooDisplayHash', $this->getPixooDisplayStateHash($values));
        $this->SetBuffer('LastPixooSyncAt', (string) microtime(true));
    }

    /**
     * @return array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float}
     */
    private function getCachedEnergyValuesForPixoo(): array
    {
        $percentId = $this->readConfiguredPropertyInteger('BatterySocVar');
        $charge = $this->cachedPositiveWatt('BatteryChargeVar', 'BatteryCharge');
        $discharge = $this->cachedPositiveWatt('BatteryDischargeVar', 'BatteryDischarge');

        return [
            'consumption' => (float) $this->GetValue('Consumption'),
            'generation' => (float) $this->GetValue('Generation'),
            'net' => (float) $this->GetValue('Net'),
            'batteryPercent' => $percentId > 0 ? $this->readModuleFloat('BatteryPercent') : null,
            'batteryPower' => $this->signedBatteryPower($charge, $discharge),
        ];
    }

    /** EUR/MWh für Pixoo: Puffer, sonst Modulvariable SmardSpotCt (€/kWh). */
    private function getSmardEurPerMwhForDisplay(): ?float
    {
        $buf = trim($this->GetBuffer('SmardEurPerMwh'));
        if ($buf !== '' && is_numeric($buf)) {
            return (float) $buf;
        }
        $ct = $this->GetValue('SmardSpotCt');
        if (is_int($ct) || is_float($ct)) {
            return (float) $ct * 1000.0;
        }
        if (is_string($ct) && is_numeric(trim(str_replace(',', '.', $ct)))) {
            return (float) str_replace(',', '.', trim($ct)) * 1000.0;
        }
        return null;
    }

    /**
     * Liest Quellvariablen und schreibt Modul-Variablen. Läuft ohne Netzwerk.
     *
     * @return array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float}|null
     */
    private function updateEnergyValues(): ?array
    {
        if (!$this->ParseConfig()) {
            return null;
        }

        $buyW = $this->readWattFromVariable($this->readConfiguredPropertyInteger('HmRealPowerPlusVar'));
        $sellW = $this->readWattFromVariable($this->readConfiguredPropertyInteger('HmRealPowerMinusVar'));
        if ($buyW === null || $sellW === null) {
            $this->SendDebug('Netz', 'Real Power +/− kurz unlesbar — Netz-Leistung aus letztem Modulwert „Netz“.', 0);
            $netW = (float) $this->GetValue('Net');
        } else {
            $netW = $buyW - $sellW;
        }

        $wr1Pairs = [
            $this->readConfiguredPropertyInteger('Wr1String1Var'),
            $this->readConfiguredPropertyInteger('Wr1String2Var'),
        ];
        $wr2Pairs = [
            $this->readConfiguredPropertyInteger('Wr2String1Var'),
            $this->readConfiguredPropertyInteger('Wr2String2Var'),
        ];

        $wr1W = 0.0;
        foreach ($wr1Pairs as $vid) {
            $p = $this->readWattFromVariable($vid);
            if ($p === null) {
                $this->SendDebug('WR', 'WR1 Variable ID ' . $vid . ': kein Zahlwert — für diesen Zyklus 0 W.', 0);
                $p = 0.0;
            }
            $wr1W += max(0.0, $p);
        }
        if ($wr1W > self::GENERATION_INVALID_ABOVE_W) {
            $wr1W = 0.0;
        }

        $wr2W = 0.0;
        foreach ($wr2Pairs as $vid) {
            $p = $this->readWattFromVariable($vid);
            if ($p === null) {
                $this->SendDebug('WR', 'WR2 Variable ID ' . $vid . ': kein Zahlwert — für diesen Zyklus 0 W.', 0);
                $p = 0.0;
            }
            $wr2W += max(0.0, $p);
        }
        if ($wr2W > self::GENERATION_INVALID_ABOVE_W) {
            $wr2W = 0.0;
        }

        $generation = $wr1W + $wr2W;

        $batteryCharge = $this->readOptionalPositiveWatt('BatteryChargeVar', 'BatteryCharge');
        $batteryDischarge = $this->readOptionalPositiveWatt('BatteryDischargeVar', 'BatteryDischarge');
        $batteryPower = $this->signedBatteryPower($batteryCharge, $batteryDischarge);

        // Haus = Erzeugung + Netz (Bezug +) + Entladung - Ladung. batteryPower: Plus = Laden, Minus = Entladen.
        $consumption = max(0.0, $generation + $netW - ($batteryPower ?? 0.0));

        $this->SetValue('Consumption', $consumption);
        $this->SetValue('Generation', $generation);
        $this->SetValue('Net', $netW);
        $this->accumulateDayEnergy($consumption, $netW);

        $batteryPercent = null;
        $socId = $this->readConfiguredPropertyInteger('BatterySocVar');
        if ($socId > 0) {
            $rawSoc = $this->readWattFromVariable($socId);
            if ($rawSoc === null) {
                $batteryPercent = $this->readModuleFloat('BatteryPercent');
            } else {
                $batteryPercent = max(0.0, min(100.0, $rawSoc));
                $this->SetValue('BatteryPercent', $batteryPercent);
            }
        }
        $this->SetBuffer('LastValuesAt', (string) time());

        return [
            'consumption' => $consumption,
            'generation' => $generation,
            'net' => $netW,
            'batteryPercent' => $batteryPercent,
            'batteryPower' => $batteryPower,
        ];
    }

    /**
     * Tageszähler aus der Leistung seit dem letzten Lauf.
     * Mitternacht setzt beide auf 0. Eine Lücke über 120 Sekunden wird nicht aufgefüllt.
     */
    private function accumulateDayEnergy(float $consumptionW, float $netW): void
    {
        $now = time();
        $lastRaw = $this->GetBuffer('DayEnergyAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $this->SetBuffer('DayEnergyAt', (string) $now);
        $house = $this->readDayKwh('HouseDayKwh');
        $grid = $this->readDayKwh('GridDayKwh');
        [$house, $grid] = self::nextDayEnergy($house, $grid, $consumptionW, $netW, $last, $now);
        $this->SetValue('HouseDayKwh', $house);
        $this->SetValue('GridDayKwh', $grid);
    }

    /**
     * @return array{0: float, 1: float}
     */
    private static function nextDayEnergy(
        float $house,
        float $grid,
        float $consumptionW,
        float $netW,
        int $last,
        int $now
    ): array {
        if ($last <= 0 || $last > $now) {
            return [$house, $grid];
        }
        if (date('Y-m-d', $last) !== date('Y-m-d', $now)) {
            $house = 0.0;
            $grid = 0.0;
        }
        $dt = $now - $last;
        if ($dt > self::DAY_ENERGY_GAP_MAX_SEC) {
            return [$house, $grid];
        }
        $house += max(0.0, $consumptionW) * $dt / 3600000.0;
        if ($netW > 0.0) {
            $grid += $netW * $dt / 3600000.0;
        }

        return [$house, $grid];
    }

    private function readDayKwh(string $ident): float
    {
        $value = $this->readModuleFloat($ident);

        return $value === null ? 0.0 : max(0.0, $value);
    }

    /** Anzeigetext des Tageszählers, eine Nachkommastelle. Leer, wenn der Schalter aus ist. */
    private function dayKwhText(string $switchIdent, string $valueIdent): string
    {
        if (!$this->displayOption($switchIdent)) {
            return '';
        }

        return $this->formatFlowKwhParts($this->readDayKwh($valueIdent))[0];
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     * @param bool $lightSync Werte-Zyklus: nur Texte, solange das GIF noch gilt
     * @param bool $heavyInit Frame erzwingen (zuerst Kanal Custom, dann GIF und Texte)
     * @param bool $forceProbe manuelles/stündliches Reinit und Watchdog prüfen auch im Offline-Zustand sofort
     */
    private function syncPixooDisplay(
        array $values,
        bool $lightSync = false,
        bool $heavyInit = false,
        bool $forceProbe = false
    ): void {
        $this->withPixooLock($heavyInit ? self::PIXOO_LOCK_WAIT_MS : 0, function () use ($values, $lightSync, $heavyInit, $forceProbe): void {
            $this->syncPixooDisplayLocked($values, $lightSync, $heavyInit, $forceProbe);
        });
    }

    /**
     * Alle Pixoo-Zugriffe laufen nacheinander. Der kleine Webserver im Pixoo stürzt bei gleichzeitigen Anfragen ab.
     * Ist die Sperre belegt, entfällt der Lauf. Verschachtelte Aufrufe im selben Lauf gehen direkt durch.
     */
    private function withPixooLock(int $waitMs, callable $fn): bool
    {
        if ($this->pixooLockDepth > 0) {
            $fn();

            return true;
        }
        $name = 'SMAPX_Pixoo_' . $this->InstanceID;
        $useSemaphore = function_exists('IPS_SemaphoreEnter');
        if ($useSemaphore && !IPS_SemaphoreEnter($name, $waitMs)) {
            $this->SendDebug('Pixoo', 'Anderer Pixoo-Zugriff läuft — dieser Lauf entfällt.', 0);

            return false;
        }
        $this->pixooLockDepth++;
        try {
            $fn();
        } finally {
            $this->pixooLockDepth--;
            if ($useSemaphore) {
                IPS_SemaphoreLeave($name);
            }
        }

        return true;
    }

    /** @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values */
    private function syncPixooDisplayLocked(
        array $values,
        bool $lightSync,
        bool $heavyInit,
        bool $forceProbe
    ): void {
        $pixooIp = trim($this->ReadPropertyString('PixooIp'));
        if ($pixooIp === '') {
            return;
        }
        if (!$this->requireCurlExtension('Pixoo')) {
            return;
        }
        if (!$this->pixooOfflineGate($pixooIp, $forceProbe)) {
            return;
        }
        $values = $this->graphicShownValues($values);
        $this->logDisplayDiagnostics();
        $frameKey = $this->getPixooFrameKey($values);
        $lastKey = $this->GetBuffer('PixooFrameKey');
        $modeChanged = str_starts_with($lastKey, 'flow|') !== str_starts_with($frameKey, 'flow|');
        $needFrame = $heavyInit || $modeChanged || $this->pixooFrameNeedsPush();
        if (!$needFrame && $lightSync && $this->shouldSkipDuplicatePixooSync($values)) {
            return;
        }

        try {
            if ($needFrame) {
                $this->pushPixooFrame($pixooIp, $values);
                $this->recordPixooHttpSuccess();
                $this->markPixooSyncCompleted($values);
                $this->SendDebug('Pixoo', 'Kanal Custom, danach GIF und Leistungsdaten', 0);
                return;
            }

            $eff = $this->getEffectivePixooBrightness();
            if ($this->GetBuffer('PixooLastBrightness') !== (string) $eff) {
                $this->PixooSetBrightness($pixooIp, $eff);
                $this->SetBuffer('PixooLastBrightness', (string) $eff);
            }

            if ($this->graphicGifDue($values, $frameKey)) {
                $this->PixooSendBackground($pixooIp, $this->renderBackgroundFrame($values));
                $this->clearPixooHttpText($pixooIp);
                $this->rememberPixooFrame($values, $frameKey);
            }
            $this->recordPixooHttpSuccess();
            $this->markPixooSyncCompleted($values);
        } catch (\Throwable $e) {
            if ($needFrame) {
                $this->SetBuffer('PixooInited', '0');
                $this->SetBuffer('PixooGifReady', '0');
                $this->SetBuffer('PixooChannelIndex', '');
            }
            $this->SetBuffer('PixooLastGifAt', (string) time());
            $this->recordPixooHttpFailure();
            $this->SendDebug('Pixoo', 'syncPixooDisplay: ' . $e->getMessage(), 0);
        }
    }

    private function isPixooOffline(): bool
    {
        return $this->GetBuffer('PixooOfflineSince') !== '';
    }

    /**
     * Offline: nur eine leichte Probe in wachsenden Abständen, kein Bild.
     * Klappt die Probe, folgt ein einziger Neuaufbau.
     */
    private function pixooOfflineGate(string $ip, bool $forceProbe): bool
    {
        if (!$this->isPixooOffline()) {
            return true;
        }
        $next = (int) $this->GetBuffer('PixooNextProbeAt');
        if (!$forceProbe && time() < $next) {
            return false;
        }
        if ($this->pixooGetChannelIndex($ip) === null) {
            $delays = self::PIXOO_OFFLINE_PROBE_SEC;
            $step = min((int) $this->GetBuffer('PixooProbeStep') + 1, count($delays) - 1);
            $this->SetBuffer('PixooProbeStep', (string) $step);
            $this->SetBuffer('PixooNextProbeAt', (string) (time() + $delays[$step]));
            $this->SendDebug('Pixoo', 'Offline — nächste Probe in ' . $delays[$step] . ' s.', 0);

            return false;
        }
        $this->SetBuffer('PixooInited', '0');
        $this->SetBuffer('PixooGifReady', '0');
        $this->recordPixooHttpSuccess();

        return true;
    }

    private function recordPixooHttpSuccess(): void
    {
        $this->SetBuffer('PixooFailCount', '0');
        if (!$this->isPixooOffline()) {
            return;
        }
        $since = (int) $this->GetBuffer('PixooOfflineSince');
        $this->SetBuffer('PixooOfflineSince', '');
        $this->SetBuffer('PixooProbeStep', '');
        $this->SetBuffer('PixooNextProbeAt', '');
        $this->SendDebug('Pixoo', 'Wieder erreichbar nach ' . max(0, time() - $since) . ' s.', 0);
    }

    private function recordPixooHttpFailure(): void
    {
        $n = (int) $this->GetBuffer('PixooFailCount') + 1;
        $this->SetBuffer('PixooFailCount', (string) $n);
        if ($n < self::PIXOO_MAX_CONSECUTIVE_FAILS || $this->isPixooOffline()) {
            return;
        }
        $this->SetBuffer('PixooFailCount', '0');
        $this->SetBuffer('PixooOfflineSince', (string) time());
        $this->SetBuffer('PixooProbeStep', '0');
        $this->SetBuffer('PixooNextProbeAt', (string) (time() + self::PIXOO_OFFLINE_PROBE_SEC[0]));
        $this->SetBuffer('PixooInited', '0');
        $this->SetBuffer('PixooGifReady', '0');
        $this->SendDebug(
            'Pixoo',
            'Offline nach ' . self::PIXOO_MAX_CONSECUTIVE_FAILS . ' Fehlern — nur noch Proben, Werte laufen weiter.',
            0
        );
    }

    private function requireCurlExtension(string $context): bool
    {
        if (function_exists('curl_init')) {
            return true;
        }
        static $warned = false;
        if (!$warned) {
            $warned = true;
            $this->SendDebug(
                $context,
                'PHP-Erweiterung cURL fehlt — HTTP deaktiviert (kein file_get_contents-Fallback wegen Hänger-Risiko).',
                0
            );
        }
        return false;
    }

    /**
     * Display-Refresh-Timer: ein Bild über den bestehenden Kanal.
     * Kanal 0 und ResetHttpGifId lassen den HTTP-Dienst stehen, deshalb macht das der Timer nicht.
     */
    public function ReinitDisplay(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $this->SetBuffer('PixooFrameKey', '');
        try {
            $values = $this->updateEnergyValues();
            if ($values === null) {
                $values = $this->getCachedEnergyValuesForPixoo();
            }
            $this->syncPixooDisplay($values, true, false, true);
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'ReinitDisplay: ' . $e->getMessage(), 0);
        }
    }

    /** Manuell / Formular: schweres Init mit Hintergrund-GIF. */
    public function HeavyReinitDisplay(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $this->runHeavyReinitCore();
    }

    /** Formular-Button: Erfolg oder Fehlertext statt blindem OK. */
    /**
     * Formular-Button: sechs Quellvariablen-IDs in Datei + Puffer schreiben (überlebt IPS-Neustart).
     */
    public function PersistSourceVariableIdsFeedback(): string
    {
        $ids = $this->captureSourceVariableIdsFromAllSources();
        $stored = $this->completeSourceVariableBackup($ids);
        $parts = [];
        foreach ($stored as $key => $id) {
            $parts[] = $key . '=' . $id;
        }
        $summary = implode(', ', $parts);
        if (!$this->backupHasRequiredSourceVariables($ids)) {
            return 'Nicht alle sechs Pflichtvariablen erkannt (' . $summary
                . '). Im Formular Netz, Einspeisung und die vier Wechselrichter wählen, dann erneut klicken.';
        }
        $this->writeSourceVariableIdBackup($stored);
        if (function_exists('IPS_SetProperty')) {
            foreach ($ids as $key => $id) {
                IPS_SetProperty($this->InstanceID, $key, $id);
            }
        }
        if (function_exists('IPS_ApplyChanges') && (function_exists('IPS_HasChanges') && IPS_HasChanges($this->InstanceID))) {
            IPS_ApplyChanges($this->InstanceID);
        }
        if ($this->ReadPropertyBoolean('Active') && !$this->hasBlockingConfigIssues()) {
            $this->SetStatus(self::IS_ACTIVE);
            $this->ensureTimerDefinitions();
            $this->startActiveTimers();
            $this->syncMessageSubscriptions();
        }
        $path = $this->getSourceVariableBackupFilePath();

        return 'Gespeichert: ' . $summary . ($path !== '' ? ' — Backup: ' . $path : '');
    }

    public function HeavyReinitDisplayFeedback(): string
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return 'Modul ist inaktiv.';
        }
        if (trim($this->ReadPropertyString('PixooIp')) === '') {
            return 'Keine Pixoo-IP konfiguriert.';
        }
        if (!$this->requireCurlExtension('Pixoo')) {
            return 'PHP-Erweiterung cURL fehlt.';
        }
        if ($this->hasBlockingConfigIssues()) {
            return 'Konfiguration unvollständig (sechs Quellvariablen im Formular zuweisen).';
        }
        if ($this->runHeavyReinitCore()) {
            return 'Display initialisiert (eigener Kanal, Seite ' . self::PIXOO_CUSTOM_PAGE . ').';
        }
        return 'Display-Init fehlgeschlagen — Meldungsarchiv Kategorie „Pixoo“ prüfen.';
    }

    private function runHeavyReinitCore(bool $resetPipeline = false): bool
    {
        try {
            $values = $this->updateEnergyValues();
            if ($values === null) {
                $values = $this->getCachedEnergyValuesForPixoo();
            }
            $pixooIp = trim($this->ReadPropertyString('PixooIp'));
            $ran = $this->withPixooLock(self::PIXOO_LOCK_WAIT_MS, function () use ($values, $resetPipeline, $pixooIp): void {
                if ($resetPipeline && $this->isPixooOffline()) {
                    return;
                }
                $this->SetBuffer('PixooInited', '0');
                if ($resetPipeline && $pixooIp !== '') {
                    $this->resetPixooDrawPipeline($pixooIp);
                }
                $this->syncPixooDisplay($values, false, true, !$resetPipeline);
            });
            return $ran && $this->GetBuffer('PixooInited') === '1';
        } catch (\Throwable $e) {
            $this->SetBuffer('PixooInited', '0');
            $this->SendDebug('Pixoo', 'HeavyReinitDisplay: ' . $e->getMessage(), 0);
            return false;
        }
    }

    private function ParseConfig(): bool
    {
        return !$this->hasBlockingConfigIssues();
    }

    private function smardHttpGet(string $url): ?string
    {
        return $this->httpGetWithTimeouts(
            $url,
            self::SMARD_HTTP_CONNECT_TIMEOUT_SEC,
            self::SMARD_HTTP_TIMEOUT_SEC,
            true,
            false
        );
    }

    /**
     * Aktueller Viertelstunden-Day-Ahead-Preis DE/LU (SMARD) inkl. Beginn der Viertelstunde (Unix ms).
     * @return array{eurMwh: float, tsMs: int}|null
     */
    private function fetchSmardSpotRow(): ?array
    {
        $base = 'https://www.smard.de/app/chart_data/' . self::SMARD_FILTER_ID . '/' . self::SMARD_REGION;
        $indexRaw = $this->smardHttpGet($base . '/index_quarterhour.json');
        if ($indexRaw === null) {
            return null;
        }
        $index = json_decode($indexRaw, true);
        if (!is_array($index) || !isset($index['timestamps']) || !is_array($index['timestamps'])) {
            return null;
        }
        $timestamps = $index['timestamps'];
        if ($timestamps === []) {
            return null;
        }
        $nowMs = (int) round(microtime(true) * 1000);
        /* Wenige sequentielle HTTP-Requests — jeder blockiert den Modul-Worker (Symcon: ein Worker pro Instanz) */
        $try = array_slice($timestamps, -self::SMARD_MAX_CHUNK_REQUESTS);
        for ($ti = count($try) - 1; $ti >= 0; $ti--) {
            $chunkTs = (int) $try[$ti];
            $url = $base . '/' . self::SMARD_FILTER_ID . '_' . self::SMARD_REGION . '_quarterhour_' . $chunkTs . '.json';
            $seriesRaw = $this->smardHttpGet($url);
            if ($seriesRaw === null) {
                continue;
            }
            $data = json_decode($seriesRaw, true);
            if (!is_array($data) || !isset($data['series']) || !is_array($data['series'])) {
                continue;
            }
            $series = $data['series'];
            $best = null;
            $bestTsMs = 0;
            for ($i = count($series) - 1; $i >= 0; $i--) {
                $pair = $series[$i];
                if (!is_array($pair) || count($pair) < 2) {
                    continue;
                }
                $tMs = (int) $pair[0];
                $val = $pair[1];
                if ($tMs > $nowMs) {
                    continue;
                }
                if ($val === null || !is_numeric($val)) {
                    continue;
                }
                $best = (float) $val;
                $bestTsMs = $tMs;
                break;
            }
            if ($best !== null) {
                return ['eurMwh' => $best, 'tsMs' => $bestTsMs];
            }
        }
        return null;
    }

    private function smardPriceColorHex(float $eurPerMwh): string
    {
        if ($eurPerMwh > 0.0) {
            return $this->RgbHex(50, 220, 50);
        }
        return $this->RgbHex(255, 50, 50);
    }

    /**
     * @return list<array{property:string,label:string}>
     */
    private function getVariableSlotDefinitions(): array
    {
        return [
            ['property' => 'HmRealPowerPlusVar', 'label' => 'Wirkleistung + (Real Power +, Netzbezug)'],
            ['property' => 'HmRealPowerMinusVar', 'label' => 'Wirkleistung − (Real Power −, Netzeinspeisung)'],
            ['property' => 'Wr1String1Var', 'label' => 'Wechselrichter 1, Variable 1'],
            ['property' => 'Wr1String2Var', 'label' => 'Wechselrichter 1, Variable 2'],
            ['property' => 'Wr2String1Var', 'label' => 'Wechselrichter 2, Variable 1'],
            ['property' => 'Wr2String2Var', 'label' => 'Wechselrichter 2, Variable 2'],
        ];
    }

    /** Status 201 aufheben, sobald alle sechs Quellvariablen-IDs gesetzt sind (ObjectIDs können kurz fehlen). */
    private function recoverConfigStatusIfDeferred(): void
    {
        if ($this->getInstanceStatus() !== 201) {
            return;
        }
        if ($this->hasBlockingConfigIssues()) {
            return;
        }
        $this->logConfiguredSourceVariableIds();
        $this->SendDebug(
            'Konfiguration',
            'Fehlerstatus (201) aufgehoben — alle sechs Quellvariablen-IDs sind gesetzt.',
            0
        );
        $this->SetStatus(self::IS_ACTIVE);
        $this->ensureTimerDefinitions();
        $this->startActiveTimers();
        $this->syncMessageSubscriptions();
        if ($this->isIpsKernelReady()) {
            $this->startInstanceRuntime(true);
        }
    }

    /**
     * Symcon speichert Modul-Properties teils unter "configuration", teils flach im JSON-Root.
     *
     * @return array<string, mixed>|null
     */
    private function getPersistedConfigurationValues(): ?array
    {
        if (function_exists('IPS_GetConfiguration')) {
            $raw = IPS_GetConfiguration($this->InstanceID);
            $data = json_decode($raw, true);
            if (is_array($data)) {
                if (isset($data['configuration']) && is_array($data['configuration'])) {
                    return $data['configuration'];
                }

                return $data;
            }
        }

        return $this->loadConfigurationFromInstanceStorageFile();
    }

    /** @return array<string, mixed>|null */
    private function loadConfigurationFromInstanceStorageFile(): ?array
    {
        if (!function_exists('IPS_GetKernelDir')) {
            return null;
        }
        $base = rtrim((string) IPS_GetKernelDir(), "\\/") . DIRECTORY_SEPARATOR . 'instances';
        $candidates = [
            $base . DIRECTORY_SEPARATOR . $this->InstanceID . '.ipson',
            $base . DIRECTORY_SEPARATOR . $this->InstanceID . '.json',
        ];
        foreach ($candidates as $path) {
            if (!is_readable($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            if (isset($data['configuration']) && is_array($data['configuration'])) {
                return $data['configuration'];
            }

            return $data;
        }

        return null;
    }

    /** @param mixed $stored */
    private function coerceVariableIdFromStoredValue($stored): int
    {
        if (is_array($stored)) {
            foreach (['variableID', 'VariableID', 'value', 'Value', 'id', 'ID'] as $subKey) {
                if (isset($stored[$subKey])) {
                    return self::migrateCoerceInt($stored[$subKey]);
                }
            }

            return 0;
        }

        return self::migrateCoerceInt($stored);
    }

    /**
     * @return array<string, int> Property-Name => Variable-ID
     */
    private function takeSourceVariableConfigurationSnapshot(): array
    {
        $snapshot = [];
        $values = $this->getPersistedConfigurationValues();
        if ($values === null) {
            return $snapshot;
        }
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $id = $this->coerceVariableIdFromStoredValue($values[$key]);
            if ($id > 0) {
                $snapshot[$key] = $id;
            }
        }
        foreach ($this->optionalSourceVariableKeys() as $key) {
            if ($values === null || !array_key_exists($key, $values)) {
                continue;
            }
            $snapshot[$key] = $this->coerceVariableIdFromStoredValue($values[$key]);
        }

        return $snapshot;
    }

    /**
     * parent::ApplyChanges() setzt SelectVariable-Properties nach IPS-Neustart oft auf 0 — aus Snapshot zurückschreiben.
     *
     * @param array<string, int> $snapshot
     * @param array<string, int> $explicit Konfiguration vor ApplyChanges. Eine 0 bleibt 0.
     */
    private function restoreSourceVariableIdsFromSnapshot(array $snapshot, array $explicit = []): int
    {
        if ($snapshot === [] || !function_exists('IPS_SetProperty')) {
            return 0;
        }
        $restored = 0;
        $keys = $this->optionalSourceVariableKeys();
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $keys[] = $def['property'];
        }
        foreach ($keys as $key) {
            if (array_key_exists($key, $explicit) && $explicit[$key] <= 0) {
                continue;
            }
            if (!isset($snapshot[$key]) || $snapshot[$key] <= 0) {
                continue;
            }
            if ($this->ReadPropertyInteger($key) > 0) {
                continue;
            }
            IPS_SetProperty($this->InstanceID, $key, $snapshot[$key]);
            $restored++;
        }

        return $restored;
    }

    /**
     * parent::ApplyChanges() nach IPS-Neustart setzt SelectVariable-Properties oft auf 0 — dann überspringen.
     */
    private function shouldInvokeParentApplyChanges(): bool
    {
        $status = $this->getInstanceStatus();
        if ($status === self::IS_CREATING || $status === self::IS_NOTCREATED) {
            return true;
        }
        if (function_exists('IPS_HasChanges') && IPS_HasChanges($this->InstanceID)) {
            return true;
        }

        return !$this->hasCompleteSourceVariableIdBackup();
    }

    /** @return list<string> */
    private function optionalSourceVariableKeys(): array
    {
        return ['BatterySocVar', 'BatteryChargeVar', 'BatteryDischargeVar', 'PixooWeatherVar', 'PixooTemperatureVar'];
    }

    /** @param array<string, int> $ids */
    private function backupHasRequiredSourceVariables(array $ids): bool
    {
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            if (!isset($ids[$key]) || $ids[$key] <= 0) {
                return false;
            }
        }

        return true;
    }

    private function hasCompleteSourceVariableIdBackup(): bool
    {
        return $this->backupHasRequiredSourceVariables($this->loadSourceVariableIdBackup());
    }

    private function getSourceVariableBackupFilePath(): string
    {
        if (!function_exists('IPS_GetKernelDir')) {
            return '';
        }
        $dir = rtrim((string) IPS_GetKernelDir(), "\\/") . DIRECTORY_SEPARATOR . 'storage';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        return $dir . DIRECTORY_SEPARATOR . 'SMAPX_' . $this->InstanceID . '_sourcevars.json';
    }

    /**
     * @return array<string, int>
     */
    private function loadSourceVariableIdBackup(): array
    {
        $path = $this->getSourceVariableBackupFilePath();
        if ($path !== '' && is_readable($path)) {
            $raw = @file_get_contents($path);
            if (is_string($raw) && $raw !== '') {
                $data = json_decode($raw, true);
                if (is_array($data)) {
                    $normalized = $this->normalizeSourceVariableIdBackup($data);
                    if ($normalized !== []) {
                        return $normalized;
                    }
                }
            }
        }
        $raw = $this->GetBuffer(self::SOURCE_VAR_ID_BACKUP_BUFFER);
        if ($raw === '' || $raw === '0') {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $this->normalizeSourceVariableIdBackup($data) : [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, int>
     */
    private function normalizeSourceVariableIdBackup(array $data): array
    {
        $normalized = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            if (!array_key_exists($key, $data)) {
                return [];
            }
            $id = self::migrateCoerceInt($data[$key]);
            if ($id <= 0) {
                return [];
            }
            $normalized[$key] = $id;
        }
        foreach ($this->optionalSourceVariableKeys() as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $normalized[$key] = max(0, self::migrateCoerceInt($data[$key]));
        }

        return $normalized;
    }

    /**
     * Sechs Pflichtvariablen plus Batterie und Wetter. Fehlende optionale IDs stehen als 0,
     * damit eine abgewählte Variable nicht aus einer älteren Datei zurückkommt.
     *
     * @param array<string, int> $captured
     * @return array<string, int>
     */
    private function completeSourceVariableBackup(array $captured): array
    {
        $ids = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            $ids[$key] = $captured[$key] ?? 0;
        }
        foreach ($this->optionalSourceVariableKeys() as $key) {
            $ids[$key] = $captured[$key] ?? 0;
        }

        return $ids;
    }

    /**
     * @param array<string, int> $ids
     */
    private function writeSourceVariableIdBackup(array $ids): void
    {
        if (!$this->backupHasRequiredSourceVariables($ids)) {
            return;
        }
        $encoded = json_encode($ids, JSON_UNESCAPED_UNICODE);
        if ($encoded === false || $encoded === '') {
            return;
        }
        $this->SetBuffer(self::SOURCE_VAR_ID_BACKUP_BUFFER, $encoded);
        $path = $this->getSourceVariableBackupFilePath();
        if ($path !== '') {
            @file_put_contents($path, $encoded);
            $this->SendDebug('Konfiguration', 'Quellvariablen-Backup geschrieben: ' . $path, 0);
        }
    }

    /**
     * @return array<string, int>
     */
    private function captureSourceVariableIdsFromAllSources(): array
    {
        $result = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            $id = 0;
            if (function_exists('IPS_GetProperty')) {
                $id = self::migrateCoerceInt(IPS_GetProperty($this->InstanceID, $key));
            }
            if ($id <= 0) {
                $id = $this->ReadPropertyInteger($key);
            }
            $values = $this->getPersistedConfigurationValues();
            if ($id <= 0 && $values !== null && array_key_exists($key, $values)) {
                $id = $this->coerceVariableIdFromStoredValue($values[$key]);
            }
            if ($id > 0) {
                $result[$key] = $id;
            }
        }
        foreach ($this->optionalSourceVariableKeys() as $key) {
            $id = 0;
            if (function_exists('IPS_GetProperty')) {
                $id = self::migrateCoerceInt(IPS_GetProperty($this->InstanceID, $key));
            }
            if ($id <= 0) {
                $id = $this->ReadPropertyInteger($key);
            }
            $values = $this->getPersistedConfigurationValues();
            if ($id <= 0 && $values !== null && array_key_exists($key, $values)) {
                $id = $this->coerceVariableIdFromStoredValue($values[$key]);
            }
            if ($id > 0) {
                $result[$key] = $id;
            }
        }

        return $result;
    }

    private function restoreSourceVariableIdsFromBackup(): int
    {
        $backup = $this->loadSourceVariableIdBackup();
        if ($backup === []) {
            return 0;
        }

        return $this->restoreSourceVariableIdsFromSnapshot($backup);
    }

    /**
     * Anzeigeschalter: zuerst die gespeicherte Instanz-Konfiguration.
     * IPS_GetProperty liefert nach einem Modulupdate oft den Default false und würde den Schalter ausblenden.
     */
    private function readConfiguredPropertyBoolean(string $key): bool
    {
        $values = $this->getPersistedConfigurationValues();
        if ($values !== null && array_key_exists($key, $values)) {
            return self::migrateCoerceBool($values[$key]);
        }
        try {
            return $this->ReadPropertyBoolean($key);
        } catch (\Throwable $e) {
        }
        if (function_exists('IPS_GetProperty')) {
            $raw = @IPS_GetProperty($this->InstanceID, $key);
            if (is_bool($raw) || is_int($raw) || is_float($raw) || is_string($raw)) {
                return self::migrateCoerceBool($raw);
            }
        }

        return false;
    }

    /** Zahlenfelder der Anzeige, ohne die Quellvariablen-Sicherung. */
    private function readConfiguredSettingInteger(string $key): int
    {
        $values = $this->getPersistedConfigurationValues();
        if ($values !== null && array_key_exists($key, $values)) {
            return self::migrateCoerceInt($values[$key]);
        }
        try {
            return $this->ReadPropertyInteger($key);
        } catch (\Throwable $e) {
        }
        if (function_exists('IPS_GetProperty')) {
            $raw = @IPS_GetProperty($this->InstanceID, $key);
            if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric(trim($raw)))) {
                return self::migrateCoerceInt($raw);
            }
        }

        return 0;
    }

    /** Property: zuerst Backup-Datei (überlebt parent::ApplyChanges(0)), dann JSON/Puffer/ReadProperty. */
    private function readConfiguredPropertyInteger(string $key): int
    {
        $backup = $this->loadSourceVariableIdBackup();
        if (isset($backup[$key]) && $backup[$key] > 0) {
            return $backup[$key];
        }
        $fromProperty = $this->ReadPropertyInteger($key);
        if ($fromProperty > 0) {
            return $fromProperty;
        }
        if (function_exists('IPS_GetProperty')) {
            $fromIps = self::migrateCoerceInt(IPS_GetProperty($this->InstanceID, $key));
            if ($fromIps > 0) {
                return $fromIps;
            }
        }
        $values = $this->getPersistedConfigurationValues();
        if ($values !== null && array_key_exists($key, $values)) {
            $fromConfig = $this->coerceVariableIdFromStoredValue($values[$key]);
            if ($fromConfig > 0) {
                return $fromConfig;
            }
        }

        return 0;
    }

    private function logConfiguredSourceVariableIds(): void
    {
        $parts = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $parts[] = $def['property'] . '=' . $this->readConfiguredPropertyInteger($def['property']);
        }
        foreach ($this->optionalSourceVariableKeys() as $key) {
            $parts[] = $key . '=' . $this->readConfiguredPropertyInteger($key);
        }
        $this->SendDebug('Konfiguration', 'Quellvariablen-IDs: ' . implode(', ', $parts), 0);
    }

    private function logRawConfigurationSnapshot(): void
    {
        if (!function_exists('IPS_GetConfiguration')) {
            return;
        }
        $values = $this->getPersistedConfigurationValues();
        if ($values === null) {
            $this->SendDebug('Konfiguration', 'IPS_GetConfiguration: nicht lesbar.', 0);

            return;
        }
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $key = $def['property'];
            $val = $values[$key] ?? null;
            $encoded = json_encode($val, JSON_UNESCAPED_UNICODE);
            $this->SendDebug(
                'Konfiguration',
                'Raw config[' . $key . ']=' . ($encoded === false ? '?' : $encoded),
                0
            );
        }
    }

    private function markConfigValidationGrace(): void
    {
        $this->SetBuffer('ConfigGraceUntil', (string) (time() + self::CONFIG_VALIDATION_GRACE_SEC));
    }

    private function isInConfigValidationGrace(): bool
    {
        $untilRaw = $this->GetBuffer('ConfigGraceUntil');
        if (is_numeric($untilRaw) && time() < (int) $untilRaw) {
            return true;
        }
        $start = $this->getKernelStartTime();
        if ($start > 0) {
            return (time() - $start) <= self::CONFIG_VALIDATION_GRACE_SEC;
        }

        return $this->needsRecoveryAfterKernelRestart();
    }

    private function getKernelUptimeSec(): int
    {
        $start = $this->getKernelStartTime();
        if ($start <= 0) {
            return 0;
        }

        return max(0, time() - $start);
    }

    /**
     * @param list<string> $blockingIssues
     * @param list<string> $warnings
     */
    private function logConfigValidationDiagnostic(array $blockingIssues, array $warnings): void
    {
        $lastRaw = $this->GetBuffer('LastConfigDiagAt');
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        if ($last > 0 && (time() - $last) < 60) {
            return;
        }
        $this->SetBuffer('LastConfigDiagAt', (string) time());
        $this->logConfiguredSourceVariableIds();
        $this->SendDebug(
            'Konfiguration',
            'Diagnose: Status=' . $this->getInstanceStatus()
            . ', blockierend=' . count($blockingIssues)
            . ', Hinweise=' . count($warnings)
            . ', KernelStart=' . $this->getKernelStartTime(),
            0
        );
        foreach (array_slice(array_merge($blockingIssues, $warnings), 0, 6) as $line) {
            $this->SendDebug('Konfiguration', $line, 0);
        }
    }

    private function hasBlockingConfigIssues(): bool
    {
        return $this->collectBlockingConfigIssues() !== [];
    }

    /** @return list<string> nur fehlende Variablenauswahl (Property = 0) — löst Status 201 aus */
    private function collectBlockingConfigIssues(): array
    {
        $issues = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $prop = $def['property'];
            $label = $def['label'];
            $id = $this->readConfiguredPropertyInteger($prop);
            if ($id <= 0) {
                $issues[] = "{$label}: keine Variable gewählt (Property \"{$prop}\" = 0).";
            }
        }

        return $issues;
    }

    /**
     * Existenz/Typ der gewählten IDs — blockiert den Betrieb nicht (z. B. kurz nach IPS-Neustart).
     *
     * @return list<string>
     */
    private function collectConfigWarnings(): array
    {
        $issues = [];
        foreach ($this->getVariableSlotDefinitions() as $def) {
            $prop = $def['property'];
            $label = $def['label'];
            $id = $this->readConfiguredPropertyInteger($prop);
            if ($id <= 0) {
                continue;
            }
            try {
                if (!IPS_ObjectExists($id)) {
                    $issues[] = "{$label}: ObjectID {$id} existiert noch nicht (Objektbaum lädt?).";
                    continue;
                }
                if (!IPS_VariableExists($id)) {
                    $ot = -1;
                    $obj = @IPS_GetObject($id);
                    if (is_array($obj)) {
                        $ot = (int) ($obj['ObjectType'] ?? -1);
                    }
                    $issues[] = "{$label}: ObjectID {$id} ist keine Variable (ObjectType {$ot}).";
                    continue;
                }
                if (!$this->isAllowedWattVariable($id)) {
                    $vt = $this->getVariableTypeCode($id);
                    $issues[] = "{$label}: ObjectID {$id} hat ungültigen Typ "
                        . ($vt === null ? '?' : (string) $vt) . ' (' . $this->variableTypeLabel($vt)
                        . ') — erlaubt: Integer, Float oder String.';
                }
            } catch (\Throwable $e) {
                $issues[] = "{$label}: Prüfung von ObjectID {$id} fehlgeschlagen: " . $e->getMessage();
            }
        }

        return $issues;
    }

    /** @return list<string> */
    private function collectConfigIssues(): array
    {
        return array_merge($this->collectBlockingConfigIssues(), $this->collectConfigWarnings());
    }

    private function getVariableTypeCode(int $variableId): ?int
    {
        $v = @IPS_GetVariable($variableId);
        if (!is_array($v)) {
            return null;
        }
        return (int) ($v['VariableType'] ?? -1);
    }

    private function variableTypeLabel(?int $variableType): string
    {
        return match ($variableType) {
            0 => 'Boolean',
            1 => 'Integer',
            2 => 'Float',
            3 => 'String',
            default => 'unbekannt',
        };
    }

    private function readModuleFloat(string $ident): ?float
    {
        try {
            $value = $this->GetValue($ident);
        } catch (\Throwable) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return null;
    }

    /** Integer, Float oder String (mit Zahl im Text) */
    private function isAllowedWattVariable(int $variableId): bool
    {
        $t = $this->getVariableTypeCode($variableId);
        return $t === 1 || $t === 2 || $t === 3;
    }

    private function readWattFromVariable(int $variableId): ?float
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return null;
        }
        $raw = GetValue($variableId);
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        return $this->parseLocaleFloat((string) $raw);
    }

    private function parseLocaleFloat(string $s): ?float
    {
        $s = trim(str_replace(["\xc2\xa0", ' '], '', $s));
        $s = str_replace(',', '.', $s);
        if ($s === '' || $s === '-') {
            return 0.0;
        }
        if (!is_numeric($s)) {
            return null;
        }
        return (float) $s;
    }

    /** GIF fehlt. Den Kanal prüft nur der Watchdog, nicht jeder Werte-Lauf. */
    private function pixooFrameNeedsPush(): bool
    {
        return $this->GetBuffer('PixooGifReady') !== '1' || $this->GetBuffer('PixooInited') !== '1';
    }

    /**
     * Custom verlassen und die Bildnummer löschen, damit der Zeichner im Pixoo neu anfängt.
     * Der folgende Frame öffnet Custom wieder.
     */
    private function resetPixooDrawPipeline(string $ip): void
    {
        if (!$this->requireCurlExtension('Pixoo')) {
            return;
        }
        try {
            $this->pixooPostCommand($ip, [
                'Command' => 'Channel/SetIndex',
                'SelectIndex' => 0,
            ]);
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'Kanal 0 vor Neuaufbau: ' . $e->getMessage(), 0);
        }
        try {
            $this->pixooPostCommand($ip, ['Command' => 'Draw/ResetHttpGifId']);
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'ResetHttpGifId vor Neuaufbau: ' . $e->getMessage(), 0);
        }
        $this->SetBuffer('PixooPicId', '');
        $this->SetBuffer('PixooChannelIndex', '0');
        $this->SetBuffer('PixooGifReady', '0');
    }

    /**
     * Zuerst Custom öffnen, dort Bild und Texte schreiben.
     * Ein SetIndex nach dem GIF lädt die Testkarte und verwirft das gerade gesendete Bild.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function pushPixooFrame(string $ip, array $values): void
    {
        $this->pixooSelectDrawChannel($ip);
        $this->pixooPostCommand($ip, [
            'Command' => 'Channel/SetCustomPageIndex',
            'CustomPageIndex' => self::PIXOO_CUSTOM_PAGE,
        ]);
        $eff = $this->getEffectivePixooBrightness();
        // Helligkeit vor Bild und Einschalten setzen, sonst blitzt das Bild kurz mit der alten Helligkeit auf.
        $this->PixooSetBrightness($ip, $eff);
        $this->PixooSendBackground($ip, $this->renderBackgroundFrame($values));
        $this->clearPixooHttpText($ip);
        $this->PixooSendItemList(
            $ip,
            $values['consumption'],
            $values['generation'],
            $values['net'],
            $values['batteryPercent'],
            $values['batteryPower']
        );
        try {
            $this->pixooPostCommand($ip, [
                'Command' => 'Channel/OnOffScreen',
                'OnOff' => 1,
            ]);
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'Channel/OnOffScreen: ' . $e->getMessage(), 0);
        }
        // Ganz am Ende: Bild und Anzeige können die Helligkeit verändern.
        $this->pixooPostCommand($ip, [
            'Command' => 'Channel/SetBrightness',
            'Brightness' => max(0, min(100, $eff)),
        ]);
        $this->SetBuffer('PixooLastBrightness', (string) $eff);
        $this->SetBuffer('PixooGifReady', '1');
        $this->SetBuffer('PixooInited', '1');
        $this->SetBuffer('PixooLastHeavyGifAt', (string) time());
        $this->rememberPixooFrame($values, $this->getPixooFrameKey($values));
    }

    /**
     * Custom nur öffnen, wenn der Kanal woanders steht.
     * Ein erneutes SetIndex auf dem schon offenen Kanal lädt die Testkarte.
     */
    private function pixooSelectDrawChannel(string $ip): void
    {
        $current = $this->pixooGetChannelIndex($ip);
        if ($current === self::PIXOO_CHANNEL_CUSTOM) {
            $this->SetBuffer('PixooChannelIndex', (string) self::PIXOO_CHANNEL_CUSTOM);
            return;
        }
        $this->pixooPostCommand($ip, [
            'Command' => 'Channel/SetIndex',
            'SelectIndex' => self::PIXOO_CHANNEL_CUSTOM,
        ]);
        $ch = $this->pixooGetChannelIndex($ip);
        if ($ch !== self::PIXOO_CHANNEL_CUSTOM) {
            throw new \RuntimeException(
                'Channel/GetIndex: erwartet Custom (' . self::PIXOO_CHANNEL_CUSTOM . '), ist '
                . ($ch === null ? '?' : (string) $ch)
            );
        }
        $this->SetBuffer('PixooChannelIndex', (string) self::PIXOO_CHANNEL_CUSTOM);
    }

    private function pixooGetChannelIndex(string $ip): ?int
    {
        if (!$this->requireCurlExtension('Pixoo')) {
            return null;
        }
        try {
            $j = $this->pixooPostCommand($ip, ['Command' => 'Channel/GetIndex']);
            if (isset($j['SelectIndex'])) {
                return (int) $j['SelectIndex'];
            }
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'Channel/GetIndex: ' . $e->getMessage(), 0);
        }
        return null;
    }

    private function PixooSetBrightness(string $ip, int $brightness): void
    {
        $b = max(0, min(100, $brightness));
        $this->pixooPostCommand($ip, [
            'Command' => 'Channel/SetBrightness',
            'Brightness' => $b,
        ]);
    }

    /** Tageshelligkeit oder Nachthelligkeit je nach Uhrzeit (Symcon-Serverzeit). */
    private function getEffectivePixooBrightness(): int
    {
        $day = max(0, min(100, $this->readConfiguredSettingInteger('DefaultBrightness')));
        if (!$this->readConfiguredPropertyBoolean('PixooNightBrightnessUse')) {
            return $day;
        }
        $night = max(0, min(100, $this->readConfiguredSettingInteger('PixooNightBrightness')));
        return $this->isPixooNightTime() ? $night : $day;
    }

    /**
     * Nachtfenster: von PixooNightHourFrom (inkl.) bis PixooNightHourTo (exkl.).
     * Über Mitternacht: z. B. 22–6 bedeutet 22,23,0,…,5.
     * Gleiche Stunden = kein Nachtfenster (immer Tageshelligkeit).
     */
    private function isPixooNightTime(): bool
    {
        $from = max(0, min(23, $this->readConfiguredSettingInteger('PixooNightHourFrom')));
        $to = max(0, min(23, $this->readConfiguredSettingInteger('PixooNightHourTo')));
        if ($from === $to) {
            return false;
        }
        $h = (int) date('G');
        if ($from < $to) {
            return $h >= $from && $h < $to;
        }
        return $h >= $from || $h < $to;
    }

    private function clearPixooHttpText(string $ip): void
    {
        if ($this->GetBuffer('PixooHttpTextCleared') === '1') {
            return;
        }
        try {
            $this->pixooPostCommand($ip, ['Command' => 'Draw/ClearHttpText']);
            $this->SetBuffer('PixooHttpTextCleared', '1');
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'Draw/ClearHttpText: ' . $e->getMessage(), 0);
        }
    }

    private function logDisplayDiagnostics(): void
    {
        $weatherId = $this->readConfiguredPropertyInteger('PixooWeatherVar');
        $weatherRaw = '';
        if ($weatherId > 0 && function_exists('IPS_VariableExists') && IPS_VariableExists($weatherId) && function_exists('GetValue')) {
            $raw = GetValue($weatherId);
            if (is_string($raw) || is_numeric($raw)) {
                $weatherRaw = (string) $raw;
            }
        }
        $tempId = $this->readConfiguredPropertyInteger('PixooTemperatureVar');
        $tempRaw = '';
        if ($tempId > 0 && function_exists('IPS_VariableExists') && IPS_VariableExists($tempId) && function_exists('GetValue')) {
            $raw = GetValue($tempId);
            if (is_string($raw) || is_numeric($raw)) {
                $tempRaw = (string) $raw;
            }
        }
        $line = 'Modus=' . ($this->isGraphicMode() ? 'Grafik' : 'Text')
            . ', Wetter=' . ($this->displayOption('ShowWeather') ? 'an' : 'aus')
            . ', WetterVar=' . $weatherId
            . ', Roh=' . $weatherRaw
            . ', Code=' . $this->readPixooWeatherCode()
            . ', Temperatur=' . ($this->displayOption('ShowTemperature') ? 'an' : 'aus')
            . ', TempVar=' . $tempId
            . ', TempRoh=' . $tempRaw
            . ', Uhr=' . ($this->displayOption('ShowClock') ? 'an' : 'aus')
            . ', Datum=' . ($this->displayOption('ShowDate') ? 'an' : 'aus')
            . ', DatumText=' . $this->readPixooDateText()
            . ', Helligkeit=' . $this->getEffectivePixooBrightness();
        if ($this->GetBuffer('PixooDisplayDiag') === $line) {
            return;
        }
        $this->SetBuffer('PixooDisplayDiag', $line);
        $this->SendDebug('Anzeige', $line, 0);
    }

    private function PixooSendItemList(
        string $ip,
        float $consumption,
        float $generation,
        float $netW,
        ?float $batteryPercent,
        ?float $batteryPower
    ): void {
        // Text steht im Hintergrundbild. Die Pixoo-Schrift (Font 26) kennt weder Komma noch €.
        return;
        if ($this->isGraphicMode()) {
            return;
        }
        $this->pixooPostCommand($ip, [
            'Command' => 'Draw/SendHttpItemList',
            'ItemList' => $this->BuildItems($consumption, $generation, $netW, $batteryPercent, $batteryPower),
        ]);
    }

    /** Die Bildnummer zählt das Modul selbst; das spart vor jedem Bild die Abfrage GetHttpGifId. */
    private function PixooSendBackground(string $ip, string $frame): void
    {
        $picId = self::nextPixooPicId($this->GetBuffer('PixooPicId'));
        if ($picId === 1) {
            $this->resetPixooGifId($ip);
        }
        try {
            $this->sendBackgroundGif($ip, $picId, $frame);
        } catch (\Throwable $e) {
            $this->SendDebug('Pixoo', 'SendHttpGif erneut nach ResetHttpGifId: ' . $e->getMessage(), 0);
            $this->SetBuffer('PixooPicId', '');
            $this->resetPixooGifId($ip);
            $picId = 1;
            $this->sendBackgroundGif($ip, $picId, $frame);
        }
        $this->SetBuffer('PixooPicId', (string) $picId);
    }

    /** Leerer oder ungültiger Zähler und alles über der Grenze beginnen wieder bei 1. */
    private static function nextPixooPicId(string $lastRaw): int
    {
        $last = is_numeric($lastRaw) ? (int) $lastRaw : 0;
        $next = $last + 1;
        if ($last < 1 || $next > self::PIXOO_GIF_ID_RESET_ABOVE) {
            return 1;
        }

        return $next;
    }

    private function resetPixooGifId(string $ip): void
    {
        try {
            $this->pixooPostCommand($ip, ['Command' => 'Draw/ResetHttpGifId']);
        } catch (\Throwable $resetError) {
            $this->SendDebug('Pixoo', 'Draw/ResetHttpGifId: ' . $resetError->getMessage(), 0);
        }
    }

    /**
     * Ein Bild je Aufruf. Alle Bilder in einem PicData sind rund 100 KB und starten das Pixoo neu.
     * PicOffset ist die Bildnummer, PicNum die Länge der Folge. PicSpeed ist die Zeit je Bild in Millisekunden.
     */
    private function sendBackgroundGif(string $ip, int $picId, string $frames): void
    {
        $frameLen = self::PIXEL_SIZE * self::PIXEL_SIZE * 3;
        $count = max(1, intdiv(strlen($frames), $frameLen));
        $speed = 1000;
        for ($offset = 0; $offset < $count; $offset++) {
            $this->pixooPostCommand($ip, [
                'Command' => 'Draw/SendHttpGif',
                'PicNum' => $count,
                'PicWidth' => self::PIXEL_SIZE,
                'PicOffset' => $offset,
                'PicID' => $picId,
                'PicSpeed' => $speed,
                'PicData' => base64_encode(substr($frames, $offset * $frameLen, $frameLen)),
            ], self::PIXOO_GIF_HTTP_TIMEOUT_SEC);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function makeTextItem(
        int $textId,
        string $text,
        int $x,
        int $y,
        string $color,
        int $font,
        int $height,
        int $textWidth = self::PIXEL_SIZE,
        int $align = 1,
        int $dir = 0,
        int $speed = 100
    ): array {
        return [
            'TextId' => $textId,
            'type' => 22,
            'x' => $x,
            'y' => $y,
            'dir' => $dir,
            'font' => $font,
            'TextWidth' => $textWidth,
            'Textheight' => $height,
            'TextString' => $text,
            'speed' => $speed,
            'color' => $color,
            'update_time' => 0,
            'align' => $align,
        ];
    }

    private function safePhpDateFormat(string $format): string
    {
        $format = trim($format);
        if ($format === '') {
            return '--';
        }
        $out = @date($format);
        if ($out === false || $out === '') {
            return '--';
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function BuildItems(
        float $consumption,
        float $generation,
        float $netW,
        ?float $batteryPercent,
        ?float $batteryPower
    ): array {
        $cLabel = $this->RgbHex(140, 140, 140);
        $cWhite = $this->RgbHex(255, 255, 255);
        $cNet = $this->NetGridColorHex($netW);
        $valueH = self::VALUE_HEIGHT;
        $labelH = self::LABEL_HEIGHT;

        $yGeneration = 0;
        $yBattery = self::ROW_STEP;
        $yConsumption = self::ROW_STEP * 2;
        $yNet = self::NETZ_LABEL_Y;
        $valueDy = self::VALUE_OFFSET;

        $items = [
            $this->makeTextItem(1, 'ERZEUGUNG', self::LEFT_PAD, $yGeneration, $cLabel, self::FONT_LABEL, $labelH),
            $this->makeTextItem(2, sprintf('%.0f W', $generation), self::LEFT_PAD, $yGeneration + $valueDy, $cWhite, self::FONT_VALUE, $valueH),
            $this->makeTextItem(3, 'BATTERIE', self::LEFT_PAD, $yBattery, $cLabel, self::FONT_LABEL, $labelH),
            $this->makeTextItem(
                self::BATTERY_TEXT_ID,
                $batteryPercent === null ? '--' : sprintf('%.0f%%', $batteryPercent),
                self::LEFT_PAD,
                $yBattery + $valueDy,
                $cWhite,
                self::FONT_VALUE,
                $valueH
            ),
            $this->makeTextItem(
                self::BATTERY_POWER_TEXT_ID,
                $batteryPower === null ? '--' : sprintf('%.0f W', abs($batteryPower)),
                self::DATETIME_X,
                $yBattery + $valueDy,
                $batteryPower === null ? $cLabel : $this->BatteryPowerColorHex($batteryPower),
                self::FONT_VALUE,
                $valueH,
                self::PIXEL_SIZE,
                self::SMARD_CORNER_TEXT_ALIGN
            ),
            $this->makeTextItem(4, 'VERBRAUCH', self::LEFT_PAD, $yConsumption, $cLabel, self::FONT_LABEL, $labelH),
            $this->makeTextItem(5, sprintf('%.0f W', $consumption), self::LEFT_PAD, $yConsumption + $valueDy, $cWhite, self::FONT_VALUE, $valueH),
            $this->makeTextItem(6, 'NETZ', self::LEFT_PAD, $yNet, $cLabel, self::FONT_LABEL, $labelH),
            $this->makeTextItem(7, sprintf('%.0f W', abs($netW)), self::LEFT_PAD, $yNet + $valueDy, $cNet, self::FONT_VALUE, $valueH),
        ];

        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $tw = self::PIXEL_SIZE - self::DATETIME_X;
            $ax = self::DATETIME_X;
            $al = self::SMARD_CORNER_TEXT_ALIGN;
            $dDir = 1;
            $dSpeed = 0;

            if ($this->readConfiguredPropertyBoolean('PixooSmardShowTime')) {
                $timeStr = $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT);
                $items[] = $this->makeTextItem(
                    self::SMARD_TIME_TEXT_ID,
                    $timeStr,
                    $ax,
                    self::NETZ_LABEL_Y,
                    $cLabel,
                    self::FONT_VALUE,
                    $labelH,
                    $tw,
                    $al,
                    $dDir,
                    $dSpeed
                );
            }

            $eurMwh = $this->getSmardEurPerMwhForDisplay();
            if ($eurMwh !== null) {
                $num = number_format($eurMwh / 1000.0, 2, ',', '');
                $txt = $this->readConfiguredPropertyBoolean('PixooSmardShowUnit') ? ($num . '€') : $num;
                $col = $this->smardPriceColorHex($eurMwh);
            } else {
                $txt = '--';
                $col = $this->RgbHex(160, 160, 160);
            }
            $items[] = $this->makeTextItem(
                self::SMARD_TEXT_ID,
                $txt,
                $ax,
                self::NETZ_LABEL_Y + self::VALUE_OFFSET,
                $col,
                self::FONT_VALUE,
                $valueH,
                $tw,
                $al,
                $dDir,
                $dSpeed
            );
        }

        return $items;
    }

    /**
     * Quelle in Watt, Betrag. null = keine Variable gewählt.
     * Bei kurz unlesbarem Wert bleibt der letzte Modulwert.
     */
    private function readOptionalPositiveWatt(string $property, string $ident): ?float
    {
        $sourceId = $this->readConfiguredPropertyInteger($property);
        if ($sourceId <= 0) {
            return null;
        }
        $raw = $this->readWattFromVariable($sourceId);
        if ($raw === null) {
            $cached = $this->readModuleFloat($ident);

            return $cached === null ? 0.0 : abs($cached);
        }
        $watts = abs($raw);
        $this->SetValue($ident, $watts);

        return $watts;
    }

    /** Letzter positiver Modulwert, null wenn die Quelle nicht gewählt ist. */
    private function cachedPositiveWatt(string $property, string $ident): ?float
    {
        if ($this->readConfiguredPropertyInteger($property) <= 0) {
            return null;
        }
        $cached = $this->readModuleFloat($ident);

        return $cached === null ? 0.0 : abs($cached);
    }

    /**
     * Plus = Laden, minus = Entladen. Die größere der beiden positiven Leistungen gewinnt.
     * null, wenn weder Laden noch Entladen gewählt ist.
     */
    private function signedBatteryPower(?float $chargeW, ?float $dischargeW): ?float
    {
        if ($chargeW === null && $dischargeW === null) {
            return null;
        }
        $charge = $chargeW ?? 0.0;
        $discharge = $dischargeW ?? 0.0;
        if ($charge >= $discharge) {
            return $charge;
        }

        return -$discharge;
    }

    /** Laden (plus) → grün, Entladen (minus) → rot, nahe 0 → gelb */
    private function BatteryPowerColorHex(float $powerW): string
    {
        if (abs($powerW) < self::NET_ZERO_EPSILON_W) {
            return $this->RgbHex(255, 220, 0);
        }
        if ($powerW > 0.0) {
            return $this->RgbHex(50, 220, 50);
        }

        return $this->RgbHex(255, 50, 50);
    }

    /**
     * Richtungen im Flussbild. 1 = zum Haus hin bzw. Laden, -1 = Einspeisen bzw. Entladen.
     * battery null = keine Batteriequelle gewählt, fill = gefüllte Innenpixel der Batterie.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     * @return array{pv: bool, grid: int, battery: ?int, house: bool, fill: ?int}
     */
    private function flowState(array $values): array
    {
        $grid = 0;
        if ($values['net'] >= self::FLOW_ACTIVE_W) {
            $grid = 1;
        } elseif ($values['net'] <= -self::FLOW_ACTIVE_W) {
            $grid = -1;
        }
        $battery = null;
        if ($values['batteryPower'] !== null) {
            $battery = 0;
            if ($values['batteryPower'] >= self::FLOW_ACTIVE_W) {
                $battery = 1;
            } elseif ($values['batteryPower'] <= -self::FLOW_ACTIVE_W) {
                $battery = -1;
            }
        }
        $fill = null;
        if ($values['batteryPercent'] !== null) {
            $percent = (int) round(max(0.0, min(100.0, $values['batteryPercent'])));
            $fill = $percent <= 0 ? 0 : max(1, (int) round($percent * self::BATTERY_FILL_PIXELS / 100));
        }

        return [
            'pv' => $values['generation'] >= self::FLOW_ACTIVE_W,
            'grid' => $grid,
            'battery' => $battery,
            'house' => $values['consumption'] >= self::FLOW_ACTIVE_W,
            'fill' => $fill,
        ];
    }

    /**
     * Grafikbild: Zahlen, Richtungen und Füllung bleiben 3 Sekunden stehen.
     * Die Animation liest den Schritt weiterhin live.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $live
     * @return array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float, smard: ?float, time: string}
     */
    private function graphicShownValues(array $live): array
    {
        $now = time();
        $at = (int) $this->GetBuffer('PixooShownAt');
        $held = $this->decodeShownValues($this->GetBuffer('PixooShownValues'));
        if ($held !== null && $at > 0 && ($now - $at) < self::FLOW_VALUE_SEC) {
            return $held;
        }

        $shown = $this->captureShownPicture($live);
        $encoded = json_encode($shown);
        if ($encoded === false) {
            return $shown;
        }
        $this->SetBuffer('PixooShownValues', $encoded);
        $this->SetBuffer('PixooShownAt', (string) $now);

        return $shown;
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $live
     * @return array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float, smard: ?float, time: string}
     */
    private function captureShownPicture(array $live): array
    {
        $shown = [
            'consumption' => (float) $live['consumption'],
            'generation' => (float) $live['generation'],
            'net' => (float) $live['net'],
            'batteryPercent' => $live['batteryPercent'],
            'batteryPower' => $live['batteryPower'],
            'smard' => null,
            'time' => '',
            'weather' => $this->readPixooWeatherCode(),
            'clock' => $this->displayOption('ShowClock') ? $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT) : '',
            'temp' => $this->readPixooTemperatureText(),
            'date' => $this->readPixooDateText(),
            'houseDay' => $this->dayKwhText('ShowHouseTotal', 'HouseDayKwh'),
            'gridDay' => $this->dayKwhText('ShowGridTotal', 'GridDayKwh'),
            'holiday' => $this->readPixooHolidayTheme(),
        ];
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $shown['smard'] = $this->getSmardEurPerMwhForDisplay();
            if ($this->readConfiguredPropertyBoolean('PixooSmardShowTime')) {
                $shown['time'] = $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT);
            }
        }

        return $shown;
    }

    /**
     * @return array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float, smard: ?float, time: string}|null
     */
    private function decodeShownValues(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['consumption'], $decoded['generation'], $decoded['net'])) {
            return null;
        }
        $percent = $decoded['batteryPercent'] ?? null;
        $power = $decoded['batteryPower'] ?? null;
        $smard = $decoded['smard'] ?? null;

        return [
            'consumption' => (float) $decoded['consumption'],
            'generation' => (float) $decoded['generation'],
            'net' => (float) $decoded['net'],
            'batteryPercent' => is_float($percent) || is_int($percent) ? (float) $percent : null,
            'batteryPower' => is_float($power) || is_int($power) ? (float) $power : null,
            'smard' => is_float($smard) || is_int($smard) ? (float) $smard : null,
            'time' => isset($decoded['time']) ? (string) $decoded['time'] : '',
            'weather' => isset($decoded['weather']) ? (string) $decoded['weather'] : '',
            'clock' => isset($decoded['clock']) ? (string) $decoded['clock'] : '',
            'temp' => isset($decoded['temp']) ? (string) $decoded['temp'] : '',
            'date' => isset($decoded['date']) ? (string) $decoded['date'] : '',
            'houseDay' => isset($decoded['houseDay']) ? (string) $decoded['houseDay'] : '',
            'gridDay' => isset($decoded['gridDay']) ? (string) $decoded['gridDay'] : '',
            'holiday' => isset($decoded['holiday']) ? (string) $decoded['holiday'] : '',
        ];
    }

    /**
     * Alles, was das Hintergrundbild verändert. Ändert sich der Schlüssel, geht ein neues Bild ans Pixoo.
     * Im Grafikmodus stehen auch die Zahlen im Bild, der Schlüssel ist deshalb der Bildinhalt.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function getPixooFrameKey(array $values): string
    {
        if (!$this->isGraphicMode()) {
            return 'text|' . $this->graphicContentKey($values);
        }

        // Der Animationsschritt löst kein Bild aus. Ein Schritt alle 2 Sekunden ist ein Vollbild
        // und legt den HTTP-Dienst nach einiger Zeit lahm. Der Schritt steht im nächsten Wertebild.
        return 'flow|' . $this->graphicContentKey($values);
    }

    /**
     * Bildinhalt ohne den Animationsschritt. Daran hängt der festgehaltene Wertestand.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function graphicContentKey(array $values): string
    {
        $s = $this->flowState($values);
        $parts = [
            (string) self::pixooWattStep($values['consumption']),
            (string) self::pixooWattStep($values['generation']),
            (string) self::pixooWattStep($values['net']),
            $values['batteryPercent'] === null ? '' : (string) (int) round($values['batteryPercent']),
            $values['batteryPower'] === null ? '' : (string) self::pixooWattStep($values['batteryPower']),
            $s['pv'] ? '1' : '0',
            (string) $s['grid'],
            $s['battery'] === null ? 'n' : (string) $s['battery'],
            $s['house'] ? '1' : '0',
            $s['fill'] === null ? 'n' : (string) $s['fill'],
            (string) ($values['weather'] ?? ''),
            (string) ($values['clock'] ?? ''),
            (string) ($values['temp'] ?? ''),
            (string) ($values['date'] ?? ''),
            (string) ($values['houseDay'] ?? ''),
            (string) ($values['gridDay'] ?? ''),
            (string) ($values['holiday'] ?? ''),
        ];
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $smard = array_key_exists('smard', $values) ? $values['smard'] : $this->getSmardEurPerMwhForDisplay();
            $parts[] = is_float($smard) || is_int($smard) ? (string) round((float) $smard, 2) : '';
            if ($this->readConfiguredPropertyBoolean('PixooSmardShowTime')) {
                $parts[] = array_key_exists('time', $values)
                    ? (string) $values['time']
                    : $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT);
            }
        }

        return implode('|', $parts);
    }

    /**
     * Animationsschritt. Richtungen und Füllung stammen aus dem festgehaltenen Stand.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function getPixooFlowKey(array $values): string
    {
        if (!$this->isGraphicMode()) {
            return 'text';
        }
        $s = $this->flowState($values);

        return implode('|', [
            $this->flowPhaseKey(),
            $s['pv'] ? '1' : '0',
            (string) $s['grid'],
            $s['battery'] === null ? 'n' : (string) $s['battery'],
            $s['house'] ? '1' : '0',
            $s['fill'] === null ? 'n' : (string) $s['fill'],
        ]);
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function graphicGifDue(array $values, string $frameKey): bool
    {
        if ($frameKey === $this->GetBuffer('PixooFrameKey')) {
            return false;
        }

        return self::pixooFrameGapElapsed((int) $this->GetBuffer('PixooLastGifAt'), time(), $this->getPixooMinFrameSec());
    }

    private static function pixooFrameGapElapsed(int $lastAt, int $now, int $minSec): bool
    {
        return $lastAt <= 0 || $lastAt > $now || ($now - $lastAt) >= $minSec;
    }

    /** Erst eine Änderung um 50 W ergibt ein neues Bild. Die gezeichnete Zahl bleibt der echte Wert. */
    private static function pixooWattStep(float $watts): int
    {
        return (int) (round($watts / 50) * 50);
    }

    private function getPixooMinFrameSec(): int
    {
        return max(self::PIXOO_MIN_FRAME_SEC, $this->ReadPropertyInteger('PixooMinFrameSec'));
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function rememberPixooFrame(array $values, string $frameKey): void
    {
        $this->SetBuffer('PixooFrameKey', $frameKey);
        $this->SetBuffer('PixooFlowKey', $this->getPixooFlowKey($values));
        $this->SetBuffer('PixooLastGifAt', (string) time());
    }

    /**
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function renderBackgroundFrame(array $values): string
    {
        $frameLen = self::PIXEL_SIZE * self::PIXEL_SIZE * 3;
        if (!$this->isGraphicMode()) {
            return $this->renderTextFrame($values);
        }

        return $this->renderFlowFrame($values, $this->currentFlowPhase());
    }

    /**
     * Textmodus: dieselben vier Zeilen wie bisher, gezeichnet mit der einpixeligen Grafikschrift.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function renderTextFrame(array $values): string
    {
        $px = array_fill(0, self::PIXEL_SIZE * self::PIXEL_SIZE, 0x000000);
        $label = 0x8c8c8c;
        $white = 0xffffff;
        $rows = [
            [0, 'ERZEUGUNG', $values['generation'], $white],
            [32, 'VERBRAUCH', $values['consumption'], $white],
            [48, 'NETZ', $values['net'], $this->hexToRgb($this->NetGridColorHex($values['net']))],
        ];
        foreach ($rows as [$y, $title, $watts, $color]) {
            $this->flowText($px, $title, self::LEFT_PAD, $y, 'l', $label);
            [$num, $unit] = $this->formatFlowWattParts((float) $watts);
            $this->flowValueUnit($px, $num, $unit, self::LEFT_PAD, $y + 6, 'l', $color);
        }
        $this->flowText($px, 'BATTERIE', self::LEFT_PAD, 16, 'l', $label);
        if ($values['batteryPercent'] === null) {
            $this->flowText($px, '--', self::LEFT_PAD, 22, 'l', $label);
        } else {
            $this->flowValueUnit($px, sprintf('%.0f', $values['batteryPercent']), '%', self::LEFT_PAD, 22, 'l', $white);
        }
        $batteryPower = $values['batteryPower'];
        if ($batteryPower === null) {
            $this->flowText($px, '--', 62, 22, 'r', $label);
        } else {
            [$batNum, $batUnit] = $this->formatFlowWattParts($batteryPower);
            $this->flowValueUnit(
                $px,
                $batNum,
                $batUnit,
                62,
                22,
                'r',
                $this->hexToRgb($this->BatteryPowerColorHex($batteryPower))
            );
        }
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            if ($this->readConfiguredPropertyBoolean('PixooSmardShowTime')) {
                $time = array_key_exists('time', $values) ? (string) $values['time'] : $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT);
                $this->flowText($px, $time, 62, 48, 'r', $label);
            }
            $eurMwh = array_key_exists('smard', $values) ? $values['smard'] : $this->getSmardEurPerMwhForDisplay();
            $this->paintSmardPrice($px, 62, 54, 'r', is_float($eurMwh) || is_int($eurMwh) ? (float) $eurMwh : null);
        }

        $out = '';
        foreach ($px as $rgb) {
            $out .= chr(($rgb >> 16) & 0xff) . chr(($rgb >> 8) & 0xff) . chr($rgb & 0xff);
        }

        return $out;
    }

    /** @param list<int> $px */
    private function paintSmardPrice(array &$px, int $x, int $y, string $align, ?float $eurMwh): void
    {
        if ($eurMwh === null) {
            $this->flowText($px, '--', $x, $y, $align, 0xa0a0a0);

            return;
        }
        $num = number_format($eurMwh / 1000.0, 2, ',', '');
        $col = $this->hexToRgb($this->smardPriceColorHex($eurMwh));
        if ($this->readConfiguredPropertyBoolean('PixooSmardShowUnit')) {
            $this->flowValueUnit($px, $num, '€', $x, $y, $align, $col);
        } else {
            $this->flowText($px, $num, $x, $y, $align, $col);
        }
    }

    /** Aus: Pfeile. An: ein heller Abschnitt, der alle 2 Sekunden einen Schritt weiterwandert. */
    private function currentFlowPhase(): ?int
    {
        if (!$this->isFlowAnimation()) {
            return null;
        }

        return intdiv(time(), self::FLOW_STEP_SEC) % self::FLOW_FRAMES;
    }

    private function flowPhaseKey(): string
    {
        $phase = $this->currentFlowPhase();

        return $phase === null ? 's' : 'a' . (string) $phase;
    }

    /**
     * Energiefluss auf 64×64: PV oben, Netz links, Batterie rechts, Haus unten, Knoten in der Mitte.
     * $phase null = Standbild mit Pfeilen. Sonst wandert ein heller Abschnitt in Flussrichtung.
     *
     * @param array{consumption: float, generation: float, net: float, batteryPercent: ?float, batteryPower: ?float} $values
     */
    private function renderFlowFrame(array $values, ?int $phase): string
    {
        $s = $this->flowState($values);
        $size = self::PIXEL_SIZE;
        $px = array_fill(0, $size * $size, 0x000000);
        $dim = 0x323232;
        $pvColor = 0xffc800;
        $houseColor = 0x5a96ff;
        $green = 0x32dc32;
        $red = 0xff3232;

        $hubX = 32;
        $hubY = 27;

        $c = $s['pv'] ? $pvColor : $dim;
        $this->paintFlowLeg($px, $hubX, 16, $hubY - 1, $hubY - 1, 'd', $c, $s['pv'], $phase);

        $c = $s['grid'] === 1 ? $red : ($s['grid'] === -1 ? $green : $dim);
        $gridTip = $s['grid'] === 1 ? $hubX - 1 : 11;
        $gridDir = $s['grid'] === 1 ? 'r' : 'l';
        $this->paintFlowLeg($px, $hubY, 11, $hubX - 1, $gridTip, $gridDir, $c, $s['grid'] !== 0, $phase);

        $c = $s['battery'] === 1 ? $green : ($s['battery'] === -1 ? $red : $dim);
        $batteryTip = $s['battery'] === 1 ? 53 : $hubX + 1;
        $batteryDir = $s['battery'] === 1 ? 'r' : 'l';
        $this->paintFlowLeg($px, $hubY, $hubX + 1, 53, $batteryTip, $batteryDir, $c, $s['battery'] === 1 || $s['battery'] === -1, $phase);

        $c = $s['house'] ? $houseColor : $dim;
        $houseY = 45;
        $this->paintFlowLeg($px, $hubX, $hubY + 1, $houseY - 2, $houseY - 2, 'd', $c, $s['house'], $phase);
        $px[$hubY * $size + $hubX] = 0xc8c8c8;

        $this->flowSprite($px, 26, 0, [
            'LLLLLLLLLLLLL',
            'LBBBLBBBLBBBL',
            'LBBBLBBBLBBBL',
            'LLLLLLLLLLLLL',
            'LBBBLBBBLBBBL',
            'LBBBLBBBLBBBL',
            'LLLLLLLLLLLLL',
            '......G......',
        ], ['L' => 0x78a0dc, 'B' => 0x1e46c8, 'G' => 0x8c8c8c]);

        $this->flowSprite($px, 1, 21, [
            '....G....',
            'GGGGGGGGG',
            'G..GGG..G',
            '...G.G...',
            '..GGGGG..',
            '...G.G...',
            '..G.G.G..',
            '..GG.GG..',
            '.G.G.G.G.',
            '.GG...GG.',
            'G.......G',
        ], ['G' => 0xaaaaaa]);

        $this->flowSprite($px, 55, 20, [
            '..OOOO..',
            'OOOOOOOO',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'O......O',
            'OOOOOOOO',
        ], ['O' => 0xaaaaaa]);
        $this->paintBatteryFill($px, $s['fill']);

        $this->flowSprite($px, 26, $houseY, [
            '......R......',
            '.....RRR.....',
            '....RRRRR....',
            '...RRRRRRR...',
            '..RRRRRRRRR..',
            '.RRRRRRRRRRR.',
            '..WWWWWWWWW..',
            '..WCCWWWCCW..',
            '..WCCWWWCCW..',
            '..WWWWWDDWW..',
            '..WWWWWDDWW..',
        ], ['R' => 0xc83c28, 'W' => 0xc8c8c8, 'C' => 0x50a0e6, 'D' => 0x785028]);
        $this->paintHolidayDecoration($px, (string) ($values['holiday'] ?? ''), $phase);

        $this->paintWeatherIcon($px, (string) ($values['weather'] ?? ''));
        $tempText = (string) ($values['temp'] ?? '');
        if ($tempText !== '') {
            $this->flowText($px, $tempText, 17, 1, 'r', 0x8c8c8c);
        }

        $label = 0x8c8c8c;
        [$genNum, $genUnit] = $this->formatFlowWattParts($values['generation']);
        $this->flowValueUnit($px, $genNum, $genUnit, $hubX, 10, 'c', $s['pv'] ? $pvColor : $label);
        [$netNum, $netUnit] = $this->formatFlowWattParts($values['net']);
        $netY = 34;
        $this->flowValueUnit($px, $netNum, $netUnit, 1, $netY, 'l', $this->hexToRgb($this->NetGridColorHex($values['net'])));
        $gridDay = (string) ($values['gridDay'] ?? '');
        if ($gridDay !== '') {
            [$gridNum, $gridUnit] = $this->formatFlowKwhPartsFromText($gridDay);
            $this->flowValueUnit($px, $gridNum, $gridUnit, 1, $netY + 6, 'l', $label);
        }
        if ($this->readConfiguredPropertyBoolean('PixooShowSmardPrice')) {
            $eurMwh = array_key_exists('smard', $values) ? $values['smard'] : $this->getSmardEurPerMwhForDisplay();
            $priceY = $gridDay !== '' ? $netY + 12 : $netY + 7;
            $this->paintSmardPrice($px, 1, $priceY, 'l', is_float($eurMwh) || is_int($eurMwh) ? (float) $eurMwh : null);
        }
        $batteryPower = $values['batteryPower'];
        if ($batteryPower === null) {
            $this->flowText($px, '--', 62, 34, 'r', $label);
        } else {
            [$batNum, $batUnit] = $this->formatFlowWattParts($batteryPower);
            $this->flowValueUnit(
                $px,
                $batNum,
                $batUnit,
                62,
                34,
                'r',
                $this->hexToRgb($this->BatteryPowerColorHex($batteryPower))
            );
        }
        if ($values['batteryPercent'] !== null) {
            $this->flowValueUnit($px, sprintf('%.0f', $values['batteryPercent']), '%', 62, 41, 'r', 0xffffff);
        }
        [$useNum, $useUnit] = $this->formatFlowWattParts($values['consumption']);
        $houseDay = (string) ($values['houseDay'] ?? '');
        if ($houseDay === '') {
            $this->flowValueUnit($px, $useNum, $useUnit, $hubX, 58, 'c', 0xffffff);
        } else {
            $this->paintHouseDayLine($px, $useNum, $useUnit, $houseDay, 58, $label);
        }

        $dateText = (string) ($values['date'] ?? '');
        $timeText = (string) ($values['clock'] ?? '');
        if ($timeText === ''
            && $this->readConfiguredPropertyBoolean('PixooShowSmardPrice')
            && $this->readConfiguredPropertyBoolean('PixooSmardShowTime')) {
            $timeText = array_key_exists('time', $values)
                ? (string) $values['time']
                : $this->safePhpDateFormat(self::SMARD_TIME_PHP_FORMAT);
        }
        if ($dateText !== '') {
            $this->flowText($px, $dateText, 62, 1, 'r', $label);
        }
        if ($timeText !== '') {
            // Datum belegt die erste Zeile. Die Uhrzeit steht dann eine Zeile darunter.
            $this->flowText($px, $timeText, 62, $dateText !== '' ? 7 : 1, 'r', $label);
        }

        $out = '';
        foreach ($px as $rgb) {
            $out .= chr(($rgb >> 16) & 0xff) . chr(($rgb >> 8) & 0xff) . chr($rgb & 0xff);
        }

        return $out;
    }

    /** OpenWeatherMap-Wetterbedingung-Symbol (z. B. 01d, 10n) oder '' ohne Icon. */
    private function readPixooWeatherCode(): string
    {
        if (!$this->displayOption('ShowWeather')) {
            return '';
        }
        $id = $this->readConfiguredPropertyInteger('PixooWeatherVar');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return '';
        }
        $raw = GetValue($id);
        if (!is_string($raw) && !is_numeric($raw)) {
            return '';
        }
        if (!preg_match('/(01|02|03|04|09|10|11|13|50)([dn])?/i', (string) $raw, $m)) {
            return '';
        }

        return strtolower($m[1] . ($m[2] ?? ''));
    }

    /** Ganze Gradzahl mit Gradzeichen, oder '' wenn der Schalter aus ist oder der Wert fehlt. */
    private function readPixooTemperatureText(): string
    {
        if (!$this->displayOption('ShowTemperature')) {
            return '';
        }
        $id = $this->readConfiguredPropertyInteger('PixooTemperatureVar');
        if ($id <= 0 || !function_exists('IPS_VariableExists') || !IPS_VariableExists($id) || !function_exists('GetValue')) {
            return '';
        }
        $raw = GetValue($id);
        if (is_string($raw)) {
            $raw = str_replace(',', '.', trim($raw));
            if (!is_numeric($raw)) {
                return '';
            }
        } elseif (!is_int($raw) && !is_float($raw)) {
            return '';
        }

        return (string) (int) round((float) $raw) . '°';
    }

    /** Serverdatum rechts oben, oder '' wenn der Schalter aus ist. */
    private function readPixooDateText(): string
    {
        if (!$this->displayOption('ShowDate')) {
            return '';
        }
        $day = $this->safePhpDateFormat('d');
        $month = $this->safePhpDateFormat('m');
        if ($day === '--' || $month === '--') {
            return '';
        }
        $format = $this->displayDateFormat();
        // 0: 01.01.2025, 1: 01.01.25, 2: DO 01.01.25, 3: 01.01, 4: DO 01.01
        $withWeekday = $format === 2 || $format === 4;
        $withYear = $format === 0 || $format === 1 || $format === 2;
        $core = $day . '.' . $month;
        if ($withYear) {
            $year = $format === 0 ? $this->safePhpDateFormat('Y') : $this->safePhpDateFormat('y');
            if ($year === '--') {
                return '';
            }
            $core .= '.' . $year;
        }
        if (!$withWeekday) {
            return $core;
        }
        $weekdays = [1 => 'MO', 2 => 'DI', 3 => 'MI', 4 => 'DO', 5 => 'FR', 6 => 'SA', 7 => 'SO'];
        $weekday = $weekdays[(int) $this->safePhpDateFormat('N')] ?? '';
        if ($weekday === '') {
            return '';
        }

        return $weekday . ' ' . $core;
    }

    /** @return list<string> */
    private static function holidayPreviewOrder(): array
    {
        return [
            'christmas',
            'advent4',
            'newyeareve',
            'newyear',
            'valentine',
            'easter',
            'laborday',
            'ascension',
            'pentecost',
            'corpuschristi',
            'assumption',
            'unity',
            'halloween',
            'allsaints',
            'penitence',
        ];
    }

    /** @return array<string, string> */
    private static function holidayThemeLabels(): array
    {
        return [
            'advent1' => '1. Advent',
            'advent2' => '2. Advent',
            'advent3' => '3. Advent',
            'advent4' => '4. Advent',
            'christmas' => 'Weihnachten',
            'newyeareve' => 'Silvester',
            'newyear' => 'Neujahr',
            'valentine' => 'Valentinstag',
            'easter' => 'Ostern',
            'laborday' => '1. Mai',
            'ascension' => 'Himmelfahrt',
            'pentecost' => 'Pfingsten',
            'corpuschristi' => 'Fronleichnam',
            'assumption' => 'Mariä Himmelfahrt',
            'unity' => '3. Oktober',
            'halloween' => 'Halloween',
            'allsaints' => 'Allerheiligen',
            'penitence' => 'Buß- und Bettag',
        ];
    }

    /** Feiertags-Theme für den Grafikmodus, oder '' wenn ausgeschaltet / kein Feiertag. */
    private function readPixooHolidayTheme(): string
    {
        if (!$this->displayOption('ShowHolidays')) {
            return '';
        }
        $preview = trim($this->GetBuffer('HolidayPreviewTheme'));
        if ($preview !== '' && array_key_exists($preview, self::holidayThemeLabels())) {
            return $preview;
        }

        return self::resolveHolidayTheme();
    }

    /**
     * Ermittelt das Feiertags-Theme (bundesweit alle gesetzlichen Feiertage + Saison-Vorlauf + Bonus-Themen).
     * 31.10. ist immer Halloween; fällt Himmelfahrt auf den 01.05., gewinnt der 1. Mai.
     */
    public static function resolveHolidayTheme(?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $year = (int) date('Y', $ts);
        $month = (int) date('n', $ts);
        $day = (int) date('j', $ts);
        $ymd = sprintf('%04d%02d%02d', $year, $month, $day);

        // Feste Daten mit fester Priorität
        if ($month === 1 && $day === 1) {
            return 'newyear';
        }
        if ($month === 2 && $day === 14) {
            return 'valentine';
        }
        if ($month === 5 && $day === 1) {
            return 'laborday';
        }
        if ($month === 8 && $day === 15) {
            return 'assumption';
        }
        if ($month === 10 && $day === 3) {
            return 'unity';
        }
        if ($month === 10 && $day === 31) {
            return 'halloween';
        }
        if ($month === 11 && $day === 1) {
            return 'allsaints';
        }
        if ($month === 12 && $day >= 24 && $day <= 26) {
            return 'christmas';
        }
        if ($month === 12 && ($day === 30 || $day === 31)) {
            return 'newyeareve';
        }

        // Bewegliche Feiertage rund um Ostern (DST-sicher über Mittag)
        $easter = self::easterSundayTimestamp($year);
        $todayNoon = mktime(12, 0, 0, $month, $day, $year);
        if ($todayNoon !== false) {
            $diffDays = (int) round(($todayNoon - $easter) / 86400);
            if ($diffDays >= -3 && $diffDays <= 1) {
                return 'easter';
            }
            if ($diffDays === 39) {
                return 'ascension';
            }
            if ($diffDays === 49 || $diffDays === 50) {
                return 'pentecost';
            }
            if ($diffDays === 60) {
                return 'corpuschristi';
            }
        }

        // 1. Advent & Buß- und Bettag (11 Tage vor dem 1. Advent)
        $firstAdvent = self::firstAdventTimestamp($year);
        if ($todayNoon !== false) {
            $adventDiff = (int) round(($todayNoon - $firstAdvent) / 86400);
            if ($adventDiff === -11) {
                return 'penitence';
            }
            if ($adventDiff >= 0 && $ymd <= sprintf('%04d1223', $year)) {
                $candles = min(4, intdiv($adventDiff, 7) + 1);

                return 'advent' . $candles;
            }
        }

        return '';
    }

    /** Ostersonntag (12:00 Lokalzeit) nach Gauß/Meeus ohne PHP-calendar-Extension. */
    private static function easterSundayTimestamp(int $year): int
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return (int) mktime(12, 0, 0, $month, $day, $year);
    }

    /** 1. Advent (12:00 Lokalzeit): 4. Sonntag vor dem 25.12. */
    private static function firstAdventTimestamp(int $year): int
    {
        $xmas = (int) mktime(12, 0, 0, 12, 25, $year);
        $dow = (int) date('N', $xmas); // 1=Mo .. 7=So
        $fourthAdventOffset = $dow === 7 ? 7 : $dow;

        return $xmas - ($fourthAdventOffset + 21) * 86400;
    }

    /**
     * Zeichnet kleine Feiertags-Designelemente auf/neben das Haus (x=26..38, y=45..55)
     * bzw. in freie Himmelsbereiche, ohne Zahlen oder Icons zu überdecken.
     *
     * @param list<int> $px
     */
    private function paintHolidayDecoration(array &$px, string $theme, ?int $phase): void
    {
        if ($theme === '') {
            return;
        }
        if (str_starts_with($theme, 'advent')) {
            $candles = max(1, min(4, (int) substr($theme, 6)));
            // Adventskranz rechts neben dem Haus (x=40..48, y=48..55)
            $this->flowSprite($px, 40, 51, [
                '..GGGGG..',
                '.GGRGRGG.',
                'GGRGGGGRG',
                '.GGGGGGG.',
                '..GGGGG..',
            ], ['G' => 0x1e8c32, 'R' => 0xdc2828]);
            $candleXs = [41, 43, 45, 47];
            for ($i = 0; $i < 4; $i++) {
                $cx = $candleXs[$i];
                $lit = $i < $candles;
                $this->flowSet($px, $cx, 50, $lit ? 0xdc2828 : 0x555555);
                $this->flowSet($px, $cx, 49, $lit ? 0xffdc32 : 0x444444);
                if ($lit && ($phase === null || (($phase + $i) % 2 === 0))) {
                    $this->flowSet($px, $cx, 48, 0xffaa00);
                }
            }
            return;
        }

        switch ($theme) {
            case 'christmas':
                // Zipfelmütze auf dem Hausdach (x=28..37, y=40..46)
                $this->flowSprite($px, 28, 40, [
                    '....RRR...',
                    '...RRRRR..',
                    '..RRRR.RW.',
                    '.RRRR..WW.',
                    '.RRRRR....',
                    'WWWWWWW...',
                ], ['R' => 0xdc1e1e, 'W' => 0xf5f5f5]);
                // Kleiner Tannenbaum rechts neben dem Haus (x=41..47, y=47..55)
                $this->flowSprite($px, 41, 47, [
                    '...Y...',
                    '...G...',
                    '..GGG..',
                    '..GRG..',
                    '.GGGGG.',
                    '.GBGGG.',
                    'GGGGGGG',
                    '...T...',
                    '...T...',
                ], ['G' => 0x1e8c32, 'Y' => 0xffdc32, 'R' => 0xff3232, 'B' => 0x50a0ff, 'T' => 0x785028]);
                // Funkelnde Lichterkette am Dachrand (y=50)
                $lights = [0xff3232, 0xffdc32, 0x32dc32, 0x50a0ff];
                $offset = $phase ?? 0;
                foreach ([27, 29, 31, 33, 35, 37] as $idx => $lx) {
                    $col = $lights[($idx + $offset) % count($lights)];
                    if ($phase !== null && (($idx + $phase) % 2 === 1)) {
                        $col = 0xffffff;
                    }
                    $this->flowSet($px, $lx, 50, $col);
                }
                break;

            case 'newyeareve':
                // Zwei Feuerwerks-Bursts in den freien oberen Himmelsbereichen
                $burst = [
                    '...Y...',
                    '.R.Y.B.',
                    '..YYY..',
                    'GGYWWGG',
                    '..YYY..',
                    '.B.Y.R.',
                    '...Y...',
                ];
                $pal1 = ['Y' => 0xffdc32, 'R' => 0xff3264, 'B' => 0x50c8ff, 'G' => 0x50ff64, 'W' => 0xffffff];
                $pal2 = ['Y' => 0xff64dc, 'R' => 0xffdc32, 'B' => 0x50ff96, 'G' => 0x50a0ff, 'W' => 0xffffff];
                $this->flowSprite($px, 14, 14, $burst, $pal1);
                $this->flowSprite($px, 43, 14, $burst, $pal2);
                break;

            case 'newyear':
                // Jahreszahl ('27) in Gold rechts neben dem Haus + kleiner Stern
                $yy = "'" . date('y');
                $this->flowText($px, $yy, 41, 49, 'l', 0xffdc32);
                $this->flowSet($px, 46, 46, 0xffffff);
                $this->flowSet($px, 45, 47, 0xffdc32);
                $this->flowSet($px, 47, 47, 0xffdc32);
                break;

            case 'valentine':
                // Rotes Herz rechts neben dem Haus
                $this->flowSprite($px, 41, 48, [
                    '.RR.RR.',
                    'RRRRRRR',
                    'RRRRRRR',
                    '.RRRRR.',
                    '..RRR..',
                    '...R...',
                ], ['R' => 0xff2850]);
                break;

            case 'easter':
                // Hasenohren auf dem Hausdach
                $this->flowSprite($px, 29, 40, [
                    '.W...W.',
                    '.WP.PW.',
                    '.WP.PW.',
                    '.WP.PW.',
                    '.WW.WW.',
                ], ['W' => 0xf0f0f0, 'P' => 0xff8cb4]);
                // Zwei bunte Ostereier rechts neben dem Haus
                $this->flowSprite($px, 41, 51, [
                    '.Y...B.',
                    'YYY.BBB',
                    'YRY.BGB',
                    'YYY.BBB',
                    '.Y...B.',
                ], ['Y' => 0xffdc32, 'R' => 0xff4664, 'B' => 0x50a0ff, 'G' => 0x50dc64]);
                break;

            case 'laborday':
                // Kleiner Maibaum (blau/weißer Stamm + grüner Kranz) rechts neben dem Haus
                $this->flowSprite($px, 41, 45, [
                    '..GGG..',
                    '.GGRGG.',
                    '..GGG..',
                    '...B...',
                    '...W...',
                    '...B...',
                    '...W...',
                    '...B...',
                    '...W...',
                    '..GGG..',
                ], ['G' => 0x28a03c, 'R' => 0xff3232, 'B' => 0x3282ff, 'W' => 0xf0f0f0]);
                break;

            case 'ascension':
                // Kleine Wolke über dem Dach + Maßkrug rechts neben dem Haus
                $this->flowSprite($px, 36, 40, [
                    '..WWW..',
                    '.WWWWW.',
                    'WWWWWWW',
                ], ['W' => 0xdce6f5]);
                $this->flowSprite($px, 41, 49, [
                    '.WWWW..',
                    '.YYYYG.',
                    '.YYYY.G',
                    '.YYYYG.',
                    '.YYYY..',
                    '.GGGG..',
                ], ['W' => 0xffffff, 'Y' => 0xffb41e, 'G' => 0xc8c8c8]);
                break;

            case 'pentecost':
                // Kleine Pfingstflamme rechts neben dem Haus
                $this->flowSprite($px, 42, 47, [
                    '..R..',
                    '.ROR.',
                    '.OYO.',
                    'ROYYR',
                    '.OYO.',
                    '..O..',
                ], ['R' => 0xff321e, 'O' => 0xff8c1e, 'Y' => 0xffe650]);
                break;

            case 'corpuschristi':
                // Kleines Kirchenbanner mit Kreuz rechts neben dem Haus
                $this->flowSprite($px, 41, 47, [
                    'YYYYY',
                    'RRYRR',
                    'RYYYR',
                    'RRYRR',
                    'RRYRR',
                    '.RRR.',
                    '..R..',
                ], ['Y' => 0xffdc32, 'R' => 0xc82828]);
                break;

            case 'assumption':
                // Kleiner Blumenstrauß rechts neben dem Haus
                $this->flowSprite($px, 41, 48, [
                    '.R.Y.B.',
                    'RRYYBBB',
                    '.R.Y.B.',
                    '..GGG..',
                    '...G...',
                    '..GGG..',
                ], ['R' => 0xff4664, 'Y' => 0xffdc32, 'B' => 0x50a0ff, 'G' => 0x28a03c]);
                break;

            case 'unity':
                // Schwarz-Rot-Gold-Fähnchen auf dem Hausdach
                $this->flowSprite($px, 34, 40, [
                    'PSSSS',
                    'PRRRR',
                    'PYYYY',
                    'P....',
                    'P....',
                ], ['P' => 0xc8c8c8, 'S' => 0x282828, 'R' => 0xdc1e1e, 'Y' => 0xffcc00]);
                break;

            case 'halloween':
                // Kürbis mit Gesicht rechts neben dem Haus + kleine Fledermaus über dem Dach
                $this->flowSprite($px, 41, 49, [
                    '...G...',
                    '.OOOOO.',
                    'OYOOOYO',
                    'OOOOOOO',
                    'OOYYYOO',
                    '.OOOOO.',
                ], ['G' => 0x28a032, 'O' => 0xff7814, 'Y' => 0xffe632]);
                $this->flowSprite($px, 36, 40, [
                    'B...B',
                    'BBBBB',
                    '.B.B.',
                ], ['B' => 0x9650dc]);
                break;

            case 'allsaints':
                // Gedenkkerze rechts neben dem Haus
                $this->flowSprite($px, 42, 47, [
                    '..Y..',
                    '.YOY.',
                    '..W..',
                    '.WWW.',
                    '.WWW.',
                    '.WWW.',
                    '.WWW.',
                    '.GGG.',
                ], ['Y' => 0xffdc32, 'O' => 0xff8c1e, 'W' => 0xe6e6e6, 'G' => 0x8c8c8c]);
                break;

            case 'penitence':
                // Kleine Kirchenglocke rechts neben dem Haus
                $this->flowSprite($px, 41, 48, [
                    '...Y...',
                    '..YYY..',
                    '.YYYYY.',
                    '.YYYYY.',
                    'YYYYYYY',
                    '...O...',
                ], ['Y' => 0xffc832, 'O' => 0xc8781e]);
                break;
        }
    }

    /** @param list<int> $px */
    private function paintWeatherIcon(array &$px, string $code): void
    {
        if (!preg_match('/^(01|02|03|04|09|10|11|13|50)([dn]?)$/', $code, $m)) {
            return;
        }
        $night = $m[2] === 'n';
        $kind = match ($m[1]) {
            '01' => $night ? 'moon' : 'sun',
            '02' => $night ? 'moonCloud' : 'sunCloud',
            '03', '04' => 'cloud',
            '09', '10' => 'rain',
            '11' => 'thunder',
            '13' => 'snow',
            default => 'fog',
        };
        foreach ($this->weatherIconParts($kind) as [$x, $y, $rows, $palette]) {
            // Ursprung der Pixeldaten ist x=1, y=0. Verschoben: zwei Pixel auf der PV (x=19), eine Reihe unter dem Rand.
            $this->flowSprite($px, $x + 18, $y + 1, $rows, $palette);
        }
    }

    /**
     * Pixelbilder für 9 × 9 Pixel. paintWeatherIcon schiebt sie zwei Pixel auf die PV und eine Reihe nach unten.
     * Jeder Teil: [x, y, Zeilen, Farben], Ursprung x=1, y=0.
     *
     * @return list<array{0: int, 1: int, 2: list<string>, 3: array<string, int>}>
     */
    private function weatherIconParts(string $kind): array
    {
        $sun = [[1, 0, [
            '....Y....',
            '.Y..Y..Y.',
            '..YYYYY..',
            'YYYYYYYYY',
            '..YYYYY..',
            '.Y..Y..Y.',
            '....Y....',
        ], ['Y' => 0xffdc00]]];
        $moon = [[1, 0, [
            '..WWW....',
            '.WW......',
            '.W.......',
            '.W.......',
            '.WW......',
            '..WWW....',
        ], ['W' => 0xc8c8c8]]];
        $cloud = [[1, 3, [
            '..CCC....',
            '.CCCCC...',
            'CCCCCCCC.',
            'CCCCCCCCC',
        ], ['C' => 0xaaaaaa]]];

        return match ($kind) {
            'sun' => $sun,
            'moon' => $moon,
            'sunCloud' => array_merge($sun, $cloud),
            'moonCloud' => array_merge($moon, $cloud),
            'cloud' => [[1, 0, [
                '..CCC....',
                '.CCCCC...',
                'CCCCCCCC.',
                'CCCCCCCCC',
            ], ['C' => 0xaaaaaa]]],
            'rain' => [
                [1, 0, [
                    '..CCC....',
                    '.CCCCC...',
                    'CCCCCCCC.',
                    'CCCCCCCCC',
                ], ['C' => 0xaaaaaa]],
                [1, 5, ['.B..B..B.', 'B..B..B..'], ['B' => 0x5a96ff]],
            ],
            'thunder' => [
                [1, 0, [
                    '..CCC....',
                    '.CCCCC...',
                    'CCCCCCCC.',
                    'CCCCCCCCC',
                ], ['C' => 0xaaaaaa]],
                [4, 4, ['..YY.', '.YY..', 'YYYY.', '..Y..', '.Y...'], ['Y' => 0xffdc00]],
            ],
            'snow' => [
                [1, 0, [
                    '..CCC....',
                    '.CCCCC...',
                    'CCCCCCCC.',
                    'CCCCCCCCC',
                ], ['C' => 0xaaaaaa]],
                [1, 5, ['.W.W.W.W.', 'W.W.W.W.W'], ['W' => 0xc8c8c8]],
            ],
            default => [[1, 0, [
                '.FFFFFFF.',
                '.........',
                'FFFFFFFFF',
                '.........',
                '.FFFFFFF.',
                '.........',
                'FFFFFFFFF',
            ], ['F' => 0x8c8c8c]]],
        };
    }

    /** @param list<int> $px */
    private function paintBatteryFill(array &$px, ?int $count): void
    {
        if ($count === null || $count <= 0) {
            return;
        }
        $count = min(self::BATTERY_FILL_PIXELS, $count);
        if ($count <= self::BATTERY_FILL_RED) {
            $color = 0xff3232;
        } elseif ($count <= self::BATTERY_FILL_YELLOW) {
            $color = 0xffdc00;
        } else {
            $color = 0x32dc32;
        }
        for ($i = 0; $i < $count; $i++) {
            $y = 30 - intdiv($i, 6);
            $x = 56 + ($i % 6);
            $this->flowSet($px, $x, $y, $color);
        }
    }

    /** @param list<int> $px */
    private function flowSet(array &$px, int $x, int $y, int $rgb): void
    {
        if ($x < 0 || $y < 0 || $x >= self::PIXEL_SIZE || $y >= self::PIXEL_SIZE) {
            return;
        }
        $px[$y * self::PIXEL_SIZE + $x] = $rgb;
    }

    /**
     * Heller 2-Pixel-Abschnitt, zwei Pixel je Bild weiter in der Reihenfolge von $points.
     *
     * @param list<int> $px
     * @param list<array{0: int, 1: int}> $points
     */
    private function flowPulse(array &$px, int $phase, array $points, int $rgb): void
    {
        $count = count($points);
        if ($count === 0) {
            return;
        }
        $start = ($phase * 2) % $count;
        $ink = $this->flowBright($rgb);
        for ($step = 0; $step < 2; $step++) {
            $point = $points[($start + $step) % $count];
            $this->flowSet($px, $point[0], $point[1], $ink);
        }
    }

    private function flowBright(int $rgb): int
    {
        $r = min(255, (($rgb >> 16) & 0xff) + 140);
        $g = min(255, (($rgb >> 8) & 0xff) + 140);
        $b = min(255, ($rgb & 0xff) + 140);

        return ($r << 16) | ($g << 8) | $b;
    }

    /** @return list<array{0: int, 1: int}> */
    private function flowRangeH(int $x0, int $x1, int $y): array
    {
        $points = [];
        $step = $x0 <= $x1 ? 1 : -1;
        for ($x = $x0; $step > 0 ? $x <= $x1 : $x >= $x1; $x += $step) {
            $points[] = [$x, $y];
        }

        return $points;
    }

    /** @return list<array{0: int, 1: int}> */
    private function flowRangeV(int $x, int $y0, int $y1): array
    {
        $points = [];
        $step = $y0 <= $y1 ? 1 : -1;
        for ($y = $y0; $step > 0 ? $y <= $y1 : $y >= $y1; $y += $step) {
            $points[] = [$x, $y];
        }

        return $points;
    }

    /** @param list<int> $px */
    private function flowHLine(array &$px, int $x0, int $x1, int $y, int $rgb): void
    {
        for ($x = $x0; $x <= $x1; $x++) {
            $this->flowSet($px, $x, $y, $rgb);
        }
    }

    /** @param list<int> $px */
    private function flowVLine(array &$px, int $x, int $y0, int $y1, int $rgb): void
    {
        for ($y = $y0; $y <= $y1; $y++) {
            $this->flowSet($px, $x, $y, $rgb);
        }
    }

    /**
     * Linie und, bei Fluss, ein gefülltes Dreieck an dem Ende, zu dem der Strom fließt.
     * $fixed ist bei einer senkrechten Linie die x-Spalte, bei einer waagerechten die y-Zeile.
     *
     * @param list<int> $px
     */
    private function paintFlowLeg(
        array &$px,
        int $fixed,
        int $from,
        int $to,
        int $tip,
        string $dir,
        int $rgb,
        bool $active,
        ?int $phase
    ): void {
        $vertical = $dir === 'd' || $dir === 'u';
        $arrows = $active && $phase === null;
        $start = $from;
        $end = $to;
        if ($arrows) {
            if ($tip === $to) {
                $end = $to - self::FLOW_ARROW_DEPTH;
            } else {
                $start = $from + self::FLOW_ARROW_DEPTH;
            }
        }
        if ($vertical) {
            $this->flowVLine($px, $fixed, $start, $end, $rgb);
        } else {
            $this->flowHLine($px, $start, $end, $fixed, $rgb);
        }
        if (!$active) {
            return;
        }
        if ($arrows) {
            $this->flowArrow($px, $vertical ? $fixed : $tip, $vertical ? $tip : $fixed, $dir, $rgb);

            return;
        }
        $points = $vertical
            ? $this->flowRangeV($fixed, $tip === $to ? $from : $to, $tip === $to ? $to : $from)
            : $this->flowRangeH($tip === $to ? $from : $to, $tip === $to ? $to : $from, $fixed);
        $this->flowPulse($px, $phase, $points, $rgb);
    }

    /**
     * Gefülltes Dreieck, Spitze auf ($x, $y). Die Tiefe steht in FLOW_ARROW_DEPTH.
     *
     * @param list<int> $px
     */
    private function flowArrow(array &$px, int $x, int $y, string $dir, int $rgb): void
    {
        for ($i = 0; $i < self::FLOW_ARROW_DEPTH; $i++) {
            for ($w = -$i; $w <= $i; $w++) {
                switch ($dir) {
                    case 'd':
                        $this->flowSet($px, $x + $w, $y - $i, $rgb);
                        break;
                    case 'u':
                        $this->flowSet($px, $x + $w, $y + $i, $rgb);
                        break;
                    case 'r':
                        $this->flowSet($px, $x - $i, $y + $w, $rgb);
                        break;
                    case 'l':
                        $this->flowSet($px, $x + $i, $y + $w, $rgb);
                        break;
                }
            }
        }
    }

    /**
     * @param list<int> $px
     * @param list<string> $rows
     * @param array<string, int> $palette
     */
    private function flowSprite(array &$px, int $x0, int $y0, array $rows, array $palette): void
    {
        foreach ($rows as $dy => $row) {
            $len = strlen($row);
            for ($dx = 0; $dx < $len; $dx++) {
                $ch = $row[$dx];
                if (isset($palette[$ch])) {
                    $this->flowSet($px, $x0 + $dx, $y0 + $dy, $palette[$ch]);
                }
            }
        }
    }

    /**
     * Zahl und Einheit getrennt, damit der Abstand nicht von der Breite des Leerzeichens abhängt.
     *
     * @return array{0: string, 1: string}
     */
    private function formatFlowWattParts(float $watts): array
    {
        $abs = abs($watts);
        if ($abs >= 10000.0) {
            return [str_replace('.', ',', sprintf('%.1f', $abs / 1000.0)), 'kW'];
        }

        return [sprintf('%.0f', $abs), 'W'];
    }

    /**
     * Tageszähler, immer eine Nachkommastelle und kWh.
     *
     * @return array{0: string, 1: string}
     */
    private function formatFlowKwhParts(float $kwh): array
    {
        return [str_replace('.', ',', sprintf('%.1f', abs($kwh))), 'kWh'];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatFlowKwhPartsFromText(string $number): array
    {
        return [$number, 'kWh'];
    }

    /**
     * Von rechts: ein Pixel Rand, graue kWh, 2 Pixel, weiße Watt.
     *
     * @param list<int> $px
     */
    private function paintHouseDayLine(array &$px, string $wattNum, string $wattUnit, string $kwhNum, int $y, int $kwhRgb): void
    {
        $right = 62;
        $this->flowValueUnit($px, $kwhNum, 'kWh', $right, $y, 'r', $kwhRgb);
        $kwhWidth = $this->flowTextWidth($kwhNum) + 2 + $this->flowTextWidth('kWh');
        $this->flowValueUnit($px, $wattNum, $wattUnit, $right - $kwhWidth - 2, $y, 'r', 0xffffff);
    }

    /**
     * 5 Pixel hohe Schrift mit 1 Pixel Strichbreite, eine Zeile pro String.
     *
     * @return array<string, list<string>>
     */
    private static function flowGlyphs(): array
    {
        return [
            '0' => ['###', '#.#', '#.#', '#.#', '###'],
            '1' => ['.#.', '##.', '.#.', '.#.', '###'],
            '2' => ['###', '..#', '###', '#..', '###'],
            '3' => ['###', '..#', '.##', '..#', '###'],
            '4' => ['#.#', '#.#', '###', '..#', '..#'],
            '5' => ['###', '#..', '###', '..#', '###'],
            '6' => ['###', '#..', '###', '#.#', '###'],
            '7' => ['###', '..#', '..#', '.#.', '.#.'],
            '8' => ['###', '#.#', '###', '#.#', '###'],
            '9' => ['###', '#.#', '###', '..#', '###'],
            'W' => ['#...#', '#...#', '#.#.#', '#.#.#', '.#.#.'],
            'k' => ['#..', '#.#', '##.', '#.#', '#.#'],
            'h' => ['#..', '##.', '#.#', '#.#', '#.#'],
            '%' => ['##...', '##.#.', '..#..', '.#.##', '...##'],
            '€' => ['.###', '#...', '###.', '#...', '.###'],
            '-' => ['...', '...', '###', '...', '...'],
            ',' => ['.', '.', '.', '.', '#'],
            '.' => ['.', '.', '.', '.', '#'],
            '°' => ['.#.', '#.#', '.#.', '...', '...'],
            ':' => ['.', '#', '.', '#', '.'],
            ' ' => ['.', '.', '.', '.', '.'],
            'A' => ['.#.', '#.#', '###', '#.#', '#.#'],
            'B' => ['##.', '#.#', '##.', '#.#', '##.'],
            'C' => ['.##', '#..', '#..', '#..', '.##'],
            'D' => ['##.', '#.#', '#.#', '#.#', '##.'],
            'E' => ['###', '#..', '##.', '#..', '###'],
            'F' => ['###', '#..', '##.', '#..', '#..'],
            'G' => ['.##', '#..', '#.#', '#.#', '.##'],
            'H' => ['#.#', '#.#', '###', '#.#', '#.#'],
            'I' => ['###', '.#.', '.#.', '.#.', '###'],
            'J' => ['..#', '..#', '..#', '#.#', '.#.'],
            'K' => ['#.#', '##.', '#..', '##.', '#.#'],
            'L' => ['#..', '#..', '#..', '#..', '###'],
            'M' => ['#.#', '###', '#.#', '#.#', '#.#'],
            'N' => ['##.', '#.#', '#.#', '#.#', '#.#'],
            'O' => ['.#.', '#.#', '#.#', '#.#', '.#.'],
            'P' => ['##.', '#.#', '##.', '#..', '#..'],
            'Q' => ['.#.', '#.#', '#.#', '.##', '..#'],
            'R' => ['##.', '#.#', '##.', '#.#', '#.#'],
            'S' => ['.##', '#..', '.#.', '..#', '##.'],
            'T' => ['###', '.#.', '.#.', '.#.', '.#.'],
            'U' => ['#.#', '#.#', '#.#', '#.#', '.##'],
            'V' => ['#.#', '#.#', '#.#', '#.#', '.#.'],
            'X' => ['#.#', '#.#', '.#.', '#.#', '#.#'],
            'Y' => ['#.#', '#.#', '.#.', '.#.', '.#.'],
            'Z' => ['###', '..#', '.#.', '#..', '###'],
        ];
    }

    private function flowTextWidth(string $text): int
    {
        $glyphs = self::flowGlyphs();
        $width = 0;
        $count = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (!isset($glyphs[$ch])) {
                continue;
            }
            $width += strlen($glyphs[$ch][0]);
            $count++;
        }

        return $count > 0 ? $width + $count - 1 : 0;
    }

    /**
     * Text oben ab $y. $align 'l': $x ist linker Rand, 'r': rechter Rand, 'c': Mitte.
     *
     * @param list<int> $px
     */
    private function flowText(array &$px, string $text, int $x, int $y, string $align, int $rgb): void
    {
        $width = $this->flowTextWidth($text);
        if ($align === 'r') {
            $x = $x - $width + 1;
        } elseif ($align === 'c') {
            $x = $x - intdiv($width, 2);
        }
        $glyphs = self::flowGlyphs();
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (!isset($glyphs[$ch])) {
                continue;
            }
            $this->flowSprite($px, $x, $y, $glyphs[$ch], ['#' => $rgb]);
            $x += strlen($glyphs[$ch][0]) + 1;
        }
    }

    /**
     * Zahl und Einheit mit genau 2 leeren Pixeln dazwischen.
     * $align wie bei flowText: 'l' linker Rand, 'r' rechter Rand, 'c' Mitte.
     *
     * @param list<int> $px
     */
    private function flowValueUnit(array &$px, string $value, string $unit, int $x, int $y, string $align, int $rgb): void
    {
        $valueWidth = $this->flowTextWidth($value);
        $unitWidth = $this->flowTextWidth($unit);
        $total = $valueWidth + 2 + $unitWidth;
        if ($align === 'r') {
            $x = $x - $total + 1;
        } elseif ($align === 'c') {
            $x = $x - intdiv($total, 2);
        }
        $this->flowText($px, $value, $x, $y, 'l', $rgb);
        $this->flowText($px, $unit, $x + $valueWidth + 2, $y, 'l', $rgb);
    }

    private function hexToRgb(string $hex): int
    {
        return (int) hexdec(ltrim($hex, '#'));
    }

    /** Netzbezug → rot, Einspeisung → grün, nahe 0 → gelb */
    private function NetGridColorHex(float $netW): string
    {
        if (abs($netW) < self::NET_ZERO_EPSILON_W) {
            return $this->RgbHex(255, 220, 0);
        }
        if ($netW > 0.0) {
            return $this->RgbHex(255, 50, 50);
        }
        return $this->RgbHex(50, 220, 50);
    }

    private function RgbHex(int $r, int $g, int $b): string
    {
        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    /**
     * Divoom POST mit error_code-Prüfung (wie standalone/pixoo_text.py).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function pixooPostCommand(string $ip, array $payload, ?float $totalTimeoutSec = null): array
    {
        $cmd = isset($payload['Command']) && is_string($payload['Command']) ? $payload['Command'] : '?';
        $raw = $this->PixooPostRaw($ip, $payload, $totalTimeoutSec);
        if ($raw === null || $raw === '') {
            throw new \RuntimeException($cmd . ': keine HTTP-Antwort');
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            throw new \RuntimeException($cmd . ': ungültige JSON-Antwort');
        }
        if (array_key_exists('error_code', $j) && (int) $j['error_code'] !== 0) {
            throw new \RuntimeException($cmd . ': error_code ' . (string) (int) $j['error_code']);
        }
        return $j;
    }

    /** @param array<string,mixed> $payload */
    private function PixooPostRaw(string $ip, array $payload, ?float $totalTimeoutSec = null): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $url = 'http://' . $ip . ':80/post';
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return null;
        }
        $timeout = $totalTimeoutSec ?? self::PIXOO_HTTP_TIMEOUT_SEC;
        $abortSlow = $totalTimeoutSec === null;

        return $this->httpPostJsonWithTimeouts(
            $url,
            $json,
            self::PIXOO_HTTP_CONNECT_TIMEOUT_SEC,
            $timeout,
            true,
            $abortSlow
        );
    }

    /**
     * GET mit getrenntem Verbindungs- und Gesamt-Timeout (cURL), damit TCP nicht endlos blockiert.
     *
     * @param bool $abortSlowTransfer CURLOPT_LOW_SPEED_* (für große SMARD-JSON oft zu aggressiv → optional aus)
     */
    private function httpGetWithTimeouts(
        string $url,
        float $connectTimeoutSec,
        float $totalTimeoutSec,
        bool $verifySsl,
        bool $abortSlowTransfer = true
    ): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $connectInt = max(1, (int) ceil($connectTimeoutSec));
        $totalInt = max($connectInt, (int) ceil($totalTimeoutSec));
        $opts = [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => [
                'User-Agent: PIXOOEnergyViewer/IP-Symcon',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectInt,
            CURLOPT_TIMEOUT => $totalInt,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ];
        $opts += $this->curlNoSignalOpts();
        $opts += $this->curlTimeoutMsOpts($connectTimeoutSec, $totalTimeoutSec);
        if ($abortSlowTransfer) {
            $opts += $this->curlLowSpeedOpts();
        }
        if (\defined('CURLOPT_IPRESOLVE') && \defined('CURL_IPRESOLVE_V4')) {
            $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $raw === '') {
            if ($err !== '') {
                $this->SendDebug('HTTP', 'GET ' . $url . ' — cURL: ' . $err, 0);
            }
            return null;
        }
        if ($code >= 400) {
            $this->SendDebug('HTTP', 'GET ' . $url . ' — HTTP ' . $code, 0);
            return null;
        }
        return $raw;
    }

    /**
     * POST JSON mit getrenntem Verbindungs- und Gesamt-Timeout (cURL).
     *
     * @param bool $pixooPost frische TCP-Verbindung, kein Keep-Alive (Pixoo)
     */
    private function httpPostJsonWithTimeouts(
        string $url,
        string $json,
        float $connectTimeoutSec,
        float $totalTimeoutSec,
        bool $pixooPost = false,
        bool $abortSlowTransfer = true
    ): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $connectInt = max(1, (int) ceil($connectTimeoutSec));
        $totalInt = max($connectInt, (int) ceil($totalTimeoutSec));
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectInt,
            CURLOPT_TIMEOUT => $totalInt,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP,
        ];
        $opts += $this->curlNoSignalOpts();
        $opts += $this->curlTimeoutMsOpts($connectTimeoutSec, $totalTimeoutSec);
        if ($abortSlowTransfer) {
            $opts += $this->curlLowSpeedOpts();
        }
        if ($pixooPost) {
            if (\defined('CURLOPT_FRESH_CONNECT')) {
                $opts[CURLOPT_FRESH_CONNECT] = true;
            }
            if (\defined('CURLOPT_FORBID_REUSE')) {
                $opts[CURLOPT_FORBID_REUSE] = true;
            }
            if (\defined('CURLOPT_IPRESOLVE') && \defined('CURL_IPRESOLVE_V4')) {
                $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) {
            if ($err !== '') {
                $this->SendDebug('Pixoo', 'POST ' . $url . ' — cURL: ' . $err, 0);
            }
            return null;
        }
        if ($code >= 400) {
            $this->SendDebug('Pixoo', 'POST ' . $url . ' — HTTP ' . $code, 0);
            return null;
        }
        return $raw;
    }

    /**
     * @return array<int, mixed>
     */
    private function curlTimeoutMsOpts(float $connectTimeoutSec, float $totalTimeoutSec): array
    {
        $opts = [];
        if (\defined('CURLOPT_CONNECTTIMEOUT_MS')) {
            $opts[CURLOPT_CONNECTTIMEOUT_MS] = max(1, (int) round($connectTimeoutSec * 1000));
        }
        if (\defined('CURLOPT_TIMEOUT_MS')) {
            $opts[CURLOPT_TIMEOUT_MS] = max(1, (int) round($totalTimeoutSec * 1000));
        }
        return $opts;
    }

    /**
     * @return array<int, mixed>
     */
    private function curlNoSignalOpts(): array
    {
        $opts = [];
        if (\defined('CURLOPT_NOSIGNAL')) {
            $opts[CURLOPT_NOSIGNAL] = true;
        }
        return $opts;
    }

    /**
     * @return array<int, mixed>
     */
    private function curlLowSpeedOpts(): array
    {
        return [
            CURLOPT_LOW_SPEED_LIMIT => self::HTTP_LOW_SPEED_BYTES_PER_SEC,
            CURLOPT_LOW_SPEED_TIME => self::HTTP_LOW_SPEED_TIME_SEC,
        ];
    }
}
