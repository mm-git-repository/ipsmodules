<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/CatalogStore.php';
require_once __DIR__ . '/libs/Media.php';
require_once __DIR__ . '/libs/PanelActionGuard.php';
require_once __DIR__ . '/libs/EpdFrame.php';
require_once __DIR__ . '/libs/FirmwareStore.php';

class HomeDisplay extends IPSModuleStrict
{
    private const MODULE_ID = '{4E8A1C67-9D32-4B5F-A6E1-0C7B2F94D813}';
    private const LIBRARY_ID = '{078F2CCC-248B-E9F8-37A2-89E15868706B}';
    private const MODULE_VERSION = '1.0';
    private const MODULE_BUILD = 40;
    private const SERVICE_RETRY_MS = 5000;
    private const SERVICE_RETRY_MAX = 24;

    private string $lastFetchHint = '';
    private const ADMIN_MODULE = '{A91D4C52-6E70-4B3A-8F15-3D9C7B2E64A0}';
    private const HOOK = '/hook/homedisplay';
    private const CONTRACT = 1;
    private const FIRMWARE_VERSION = '0.1.0';

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('ClaimCode', '');
        $this->RegisterPropertyString('DeviceToken', '');
        $this->RegisterPropertyString('LayoutId', '');
        $this->RegisterPropertyString('DisplayProfile', 'waveshare-5b-1024x600');
        $this->RegisterPropertyString('ConfigId', 'config-standard');
        $this->RegisterPropertyInteger('IdleMode', 0);
        $this->RegisterPropertyString('IdleClockStyle', 'digital');
        $this->RegisterPropertyInteger('IdleTimeoutSec', 60);
        $this->RegisterPropertyBoolean('NightDim', true);
        $this->RegisterPropertyInteger('DayBrightness', 70);
        $this->RegisterPropertyInteger('NightBrightness', 15);
        $this->RegisterPropertyInteger('NightFrom', 22);
        $this->RegisterPropertyInteger('NightTo', 6);
        $this->RegisterPropertyInteger('StateIntervalSec', 3);
        $this->RegisterPropertyInteger('IdleStateIntervalSec', 15);
        $this->RegisterPropertyInteger('MaintenanceFrom', 3);
        $this->RegisterPropertyInteger('MaintenanceTo', 5);
        $this->RegisterPropertyBoolean('FirmwareAutoUpdate', true);
        $this->RegisterPropertyString('DeviceId', '');
        $this->RegisterPropertyBoolean('EpdServerFrame', false);
        $this->RegisterTimer('RefreshCameraCache', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'RefreshCameraCache\', \'\');');
        $this->RegisterTimer('ServiceRetry', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'ServiceRetry\', \'\');');

        $this->RegisterVariableString('PairingState', 'Kopplung', '', 1);
        $this->RegisterVariableString('AdapterUrl', 'Dienstadresse', '', 2);
        $this->RegisterVariableString('PanelStatus', 'Anzeigestatus', '', 3);
        $this->RegisterVariableString('ModuleVersion', 'Modulversion', '', 4);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if ($this->ReadPropertyString('DeviceId') === '') {
            static $assigning = false;
            if (!$assigning) {
                $assigning = true;
                IPS_SetProperty($this->InstanceID, 'DeviceId', bin2hex(random_bytes(8)));
                IPS_ApplyChanges($this->InstanceID);
                $assigning = false;
                return;
            }
        }
        $this->SetValue('ModuleVersion', $this->versionLabel());
        $catalog = HomeDisplayCatalogStore::load();
        $this->updateFormOptions($catalog);
        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetStatus(104);
            $this->SetValue('AdapterUrl', '');
            $this->stopServiceRetry();
            $this->syncService();
            $this->syncCameraTimer();
            return;
        }
        $url = $this->syncService();
        $this->SetValue('AdapterUrl', $url);
        $this->refreshPairingLabel();
        $this->SetStatus($url === '' ? 203 : 102);
        if ($url === '') {
            $this->startServiceRetry();
        } else {
            $this->stopServiceRetry();
        }
        $this->subscribeLayoutVariables();
        $this->syncCameraTimer();
    }

    public function GetConfigurationForm(): string
    {
        $raw = (string) @file_get_contents(__DIR__ . '/form.json');
        $form = json_decode($raw, true);
        if (!is_array($form) || !is_array($form['elements'] ?? null)) {
            return $raw !== '' ? $raw : '{"elements":[]}';
        }
        $catalog = HomeDisplayCatalogStore::load();
        foreach ($form['elements'] as &$element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['name'] ?? '') === 'LayoutId') {
                $element['options'] = $this->layoutOptions($catalog['layouts']);
            }
            if (($element['name'] ?? '') === 'DisplayProfile') {
                $options = [];
                foreach (HomeDisplayPanelSchema::DISPLAY_PROFILES as $id => $meta) {
                    $options[] = ['caption' => (string) ($meta['label'] ?? $id), 'value' => $id];
                }
                $element['options'] = $options;
            }
        }
        unset($element);
        $profileId = (string) IPS_GetProperty($this->InstanceID, 'DisplayProfile');
        $firebeetleEpd = str_starts_with($profileId, 'firebeetle-epd-');
        $gdOk = function_exists('imagecreatetruecolor');
        foreach ($form['elements'] as &$element) {
            if (!is_array($element)) {
                continue;
            }
            $name = (string) ($element['name'] ?? '');
            if ($name === 'EpdServerFrame') {
                $element['visible'] = $firebeetleEpd;
            }
            if ($name === 'EpdServerFrameHint') {
                $element['visible'] = $firebeetleEpd;
                if ($firebeetleEpd && !$gdOk) {
                    $element['caption'] = (string) ($element['caption'] ?? '')
                        . ' Hinweis: GD ist auf diesem IPS-Host nicht verfügbar — Server-Rendering kann nicht genutzt werden.';
                }
            }
            if ($name === 'FirmwareInfo') {
                $element['caption'] = $this->firmwareSummary();
            }
        }
        unset($element);
        $encoded = json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? $raw : $encoded;
    }

    /**
     * Setzt die Dienstadresse. Aufruf aus der Verwaltung, weil die Variable von außen nur lesbar ist.
     * Eine aktive Anzeige übernimmt dabei den Status, damit sie nach einem Modulupdate nicht auf 203 stehen bleibt.
     */
    public function SetAdapterUrl(string $Url): void
    {
        $this->SetValue('AdapterUrl', $Url);
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $this->SetStatus($Url === '' ? 203 : 102);
        if ($Url !== '') {
            $this->stopServiceRetry();
        }
    }

    /** Setzt den Anzeigestatus. Aufruf aus einer anderen Anzeige, weil die Variable von außen nur lesbar ist. */
    public function SetPanelStatus(string $Text): void
    {
        $this->SetValue('PanelStatus', $Text);
    }

    /** Setzt den Kopplungsstatus. Aufruf aus einer anderen Anzeige, weil die Variable von außen nur lesbar ist. */
    public function SetPairingState(string $Text): void
    {
        $this->SetValue('PairingState', $Text);
    }

    public function Pair(): string
    {
        $code = strtoupper(trim($this->ReadPropertyString('ClaimCode')));
        if (!preg_match('/^[A-Z0-9]{6}$/', $code)) {
            return 'Kopplungscode muss sechs Buchstaben oder Ziffern haben (exakt wie auf dem Display, ohne Leerzeichen).';
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return 'Instanz ist deaktiviert – „Aktiv“ setzen und erneut übernehmen.';
        }
        $serviceUrl = $this->adapterBaseUrl();
        if ($serviceUrl === '') {
            return 'Kein Dienst unter /hook/homedisplay – zuerst Instanz „Hausanzeige Verwaltung“ anlegen, Passwort setzen und übernehmen.';
        }
        foreach ($this->siblingIds() as $id) {
            if ($id === $this->InstanceID) {
                continue;
            }
            $other = strtoupper(trim((string) IPS_GetProperty($id, 'ClaimCode')));
            $token = (string) IPS_GetProperty($id, 'DeviceToken');
            if ($other === $code && $token !== '') {
                return 'Dieser Code ist bereits einer anderen Anzeige zugeordnet.';
            }
        }
        IPS_SetProperty($this->InstanceID, 'ClaimCode', $code);
        if ($this->ReadPropertyString('DeviceToken') === '') {
            IPS_SetProperty($this->InstanceID, 'DeviceToken', bin2hex(random_bytes(16)));
        }
        IPS_ApplyChanges($this->InstanceID);
        $this->refreshPairingLabel();
        return 'Code übernommen. Status „Wartet auf Anzeige …“ ist normal, bis das Gerät sich meldet (alle ca. 3 s, wenn WLAN und Dienstadresse am Display stimmen). Dienst: '
            . $serviceUrl
            . ' – am Display muss dieselbe Hook-URL eingetragen sein (https://…:3777/hook/homedisplay). Der Kopplungscode ist pro Anzeige-Hardware fest (MAC).';
    }

    public function Unpair(): string
    {
        IPS_SetProperty($this->InstanceID, 'DeviceToken', '');
        IPS_SetProperty($this->InstanceID, 'ClaimCode', '');
        IPS_ApplyChanges($this->InstanceID);
        $this->SetValue('PanelStatus', 'Nicht gekoppelt');
        return 'Kopplung gelöst.';
    }

    /** Manifest, Konfiguration, Ansicht und Werte dieser Anzeige, wie sie die Anzeige abruft. */
    public function Inspect(): string
    {
        $device = ['id' => $this->InstanceID, 'token' => ''];
        $active = $this->activeLayout($this->InstanceID);
        $runtime = $this->runtime();
        $preview = $runtime[(string) $this->InstanceID]['preview'] ?? null;
        $previewActive = is_array($preview) && (int) ($preview['until'] ?? 0) > time();
        return $this->encode([
            'ok' => true,
            'manifest' => $this->manifest($device),
            'config' => $this->deviceConfig($device),
            'layout' => $this->deviceLayout($device),
            'state' => $this->deviceState($device, -1),
            'probe' => [
                'previewActive' => $previewActive,
                'layoutId' => is_array($active) ? (string) ($active['id'] ?? '') : '',
                'layoutVersion' => is_array($active) ? (int) ($active['version'] ?? 0) : 0,
            ],
        ]);
    }

    /** Live-Werte für eine beliebige Ansicht (Editor-Entwurf), unabhängig vom Display-Profil der Hardware. */
    public function PreviewLayoutState(string $LayoutJson): string
    {
        $layout = json_decode($LayoutJson, true);
        if (!is_array($layout)) {
            return $this->encode(['ok' => false, 'error' => 'Ansicht konnte nicht gelesen werden.']);
        }
        $runtime = $this->runtime();
        $key = (string) $this->InstanceID;
        $runtime[$key]['editorProbe'] = ['layout' => $layout, 'until' => time() + 900];
        $this->saveRuntime($runtime);
        $state = $this->stateForLayout($layout, $this->InstanceID, -1);
        return $this->encode(['ok' => true, 'tiles' => $state['tiles'] ?? []]);
    }

    /** Führt eine freigegebene Kachelaktion dieser Anzeige aus. Der gesendete Wert ist der Zielwert. Optional $TileJson = Kachel aus Editor/Prüfung. */
    public function SimulateAction(string $TileId, string $ActionId, string $Value = '', string $TileJson = ''): string
    {
        try {
            $body = [
                'tileId' => $TileId,
                'actionId' => $ActionId,
                'requestId' => bin2hex(random_bytes(8)),
            ];
            if ($Value !== '' && is_numeric($Value)) {
                $body['value'] = str_contains($Value, '.') ? (float) $Value : (int) $Value;
            }
            $tileOverride = null;
            if ($TileJson !== '') {
                $decoded = json_decode($TileJson, true);
                if (is_array($decoded)) {
                    $tileOverride = $decoded;
                }
            }
            return $this->encode($this->performAction(['id' => $this->InstanceID, 'token' => ''], $body, $tileOverride));
        } catch (Throwable $e) {
            return $this->encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function GetService(): string
    {
        return $this->encode($this->serviceInfo());
    }

    public function ListCatalog(): string
    {
        return $this->encode($this->catalogSummary());
    }

    public function ListVariables(): string
    {
        $rows = [];
        $scheduleRows = [];
        $names = [];
        foreach (IPS_GetObjectList() as $id) {
            $object = @IPS_GetObject((int) $id);
            if (!is_array($object)) {
                continue;
            }
            if ((int) ($object['ObjectType'] ?? -1) === 4) {
                $event = @IPS_GetEvent((int) $id);
                if (is_array($event) && (int) ($event['EventType'] ?? -1) === 2) {
                    $scheduleRows[] = [
                        'objectKind' => 'schedule',
                        'id' => (int) $id,
                        'name' => (string) ($object['ObjectName'] ?? ''),
                        'path' => $this->objectPath((int) ($object['ParentID'] ?? 0), $names),
                        'category' => $this->categoryName((int) ($object['ParentID'] ?? 0)),
                        'profile' => 'Wochenplan',
                        'type' => 2,
                        'mediaRole' => '',
                        'action' => false,
                        'actionKind' => '',
                        'archived' => false,
                    ];
                }
                continue;
            }
            if ((int) ($object['ObjectType'] ?? -1) !== 2) {
                continue;
            }
            $variable = @IPS_GetVariable((int) $id);
            if (!is_array($variable)) {
                continue;
            }
            $profile = (string) ($variable['VariableCustomProfile'] ?? '');
            if ($profile === '') {
                $profile = (string) ($variable['VariableProfile'] ?? '');
            }
            $variableId = (int) $id;
            $type = (int) ($variable['VariableType'] ?? -1);
            $mediaRole = '';
            if ($type === 1 || $type === 3) {
                $mediaRole = HomeDisplayMedia::variableMediaRole($variableId);
            }
            $row = [
                'id' => $variableId,
                'name' => (string) ($object['ObjectName'] ?? ''),
                'path' => $this->objectPath((int) ($object['ParentID'] ?? 0), $names),
                'category' => $this->categoryName((int) ($object['ParentID'] ?? 0)),
                'parentId' => (int) ($object['ParentID'] ?? 0),
                'profile' => $profile,
                'type' => $type,
                'mediaRole' => $mediaRole,
                'action' => (int) ($variable['VariableAction'] ?? 0) > 0 || (int) ($variable['VariableCustomAction'] ?? 0) > 0,
                'actionKind' => $this->actionKind($variable),
                'archived' => HomeDisplayChart::variableLogged($variableId),
            ];
            if ($profile === 'RLS.Position') {
                $info = HomeDisplayPanelSchema::shutterInfo($variableId);
                if ($info !== []) {
                    $row['shutter'] = [
                        'stepLabel' => (string) ($info['stepLabel'] ?? ''),
                        'automatic' => (bool) ($info['automatic'] ?? false),
                    ];
                }
            }
            $rows[] = $row;
            if (count($rows) >= 5000) {
                break;
            }
        }
        usort($rows, static function ($left, $right) {
            $byPath = strcasecmp($left['path'], $right['path']);
            return $byPath !== 0 ? $byPath : strcasecmp($left['name'], $right['name']);
        });
        foreach ($this->listImageMediaObjects($names) as $mediaRow) {
            $rows[] = $mediaRow;
        }
        usort($rows, static function ($left, $right) {
            $leftKind = (string) ($left['objectKind'] ?? '');
            $rightKind = (string) ($right['objectKind'] ?? '');
            if ($leftKind !== $rightKind) {
                return $leftKind === 'media' ? 1 : -1;
            }
            $byPath = strcasecmp((string) ($left['path'] ?? ''), (string) ($right['path'] ?? ''));
            return $byPath !== 0 ? $byPath : strcasecmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
        });
        foreach ($scheduleRows as $scheduleRow) {
            $rows[] = $scheduleRow;
        }
        return $this->encode(['variables' => $rows]);
    }

    /** @param array<int, string> $names @return list<array<string, mixed>> */
    private function listImageMediaObjects(array &$names): array
    {
        if (!function_exists('IPS_GetMediaListByType')) {
            return [];
        }
        $rows = [];
        foreach (IPS_GetMediaListByType(1) as $mediaId) {
            $mediaId = (int) $mediaId;
            if ($mediaId <= 0 || (!HomeDisplayMedia::isImageMediaId($mediaId) && !HomeDisplayMedia::isGrabberImageMedia($mediaId))) {
                continue;
            }
            if (!IPS_ObjectExists($mediaId)) {
                continue;
            }
            $object = IPS_GetObject($mediaId);
            $parentId = (int) ($object['ParentID'] ?? 0);
            $rows[] = [
                'objectKind' => 'media',
                'mediaId' => $mediaId,
                'id' => $mediaId,
                'name' => IPS_GetName($mediaId),
                'path' => $this->objectPath($parentId, $names),
                'category' => $this->categoryName($parentId),
                'profile' => 'Medienobjekt (Bild)',
                'type' => 1,
                'mediaRole' => HomeDisplayMedia::ROLE_MEDIA_OBJECT,
                'action' => false,
                'actionKind' => '',
            ];
            if (count($rows) >= 800) {
                break;
            }
        }
        return $rows;
    }

    public function ListImages(): string
    {
        return $this->encode(['images' => HomeDisplayCatalogStore::listImages()]);
    }

    public function SaveImage(string $Name, string $Base64): string
    {
        try {
            $data = $Base64;
            if (str_contains($data, ',')) {
                $data = substr($data, strpos($data, ',') + 1);
            }
            $binary = base64_decode($data, true);
            if (!is_string($binary)) {
                throw new InvalidArgumentException('Bilddaten konnten nicht gelesen werden.');
            }
            return $this->encode(['ok' => true, 'image' => HomeDisplayCatalogStore::saveImage($Name, $binary)]);
        } catch (Throwable $e) {
            return $this->encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function RenameImage(string $Id, string $Name): string
    {
        try {
            return $this->encode(['ok' => true, 'image' => HomeDisplayCatalogStore::renameImage($Id, $Name)]);
        } catch (Throwable $e) {
            return $this->encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function DeleteImage(string $Id): string
    {
        try {
            HomeDisplayCatalogStore::deleteImage($Id);
            return '{"ok":true}';
        } catch (Throwable $e) {
            return $this->encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function GetImage(string $Id): string
    {
        if (!HomeDisplayCatalogStore::imageExists($Id)) {
            return $this->encode(['ok' => false, 'error' => 'Bild nicht gefunden.']);
        }
        $path = HomeDisplayCatalogStore::imagePath($Id);
        return $this->encode([
            'ok' => true,
            'mime' => str_ends_with($path, '.jpg') ? 'image/jpeg' : 'image/png',
            'data' => base64_encode((string) file_get_contents($path)),
        ]);
    }

    public function SaveLayout(string $Json): string
    {
        return $this->saveIncoming('layouts', $Json, false);
    }

    public function PublishLayout(string $Json): string
    {
        return $this->saveIncoming('layouts', $Json, true);
    }

    public function SaveConfig(string $Json): string
    {
        return $this->saveIncoming('configs', $Json, false);
    }

    public function PublishConfig(string $Json): string
    {
        return $this->saveIncoming('configs', $Json, true);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $json = is_string($Value) ? $Value : $this->encode(is_array($Value) ? $Value : []);
        switch ($Ident) {
            case 'GetService':
                $this->GetService();
                return;
            case 'ListCatalog':
                $this->ListCatalog();
                return;
            case 'SaveLayout':
                $this->SaveLayout($json);
                return;
            case 'PublishLayout':
                $this->PublishLayout($json);
                return;
            case 'SaveConfig':
                $this->SaveConfig($json);
                return;
            case 'PublishConfig':
                $this->PublishConfig($json);
                return;
            case 'RestartPanel':
                $this->RestartPanel();
                return;
            case 'Resynchronize':
                $this->Resynchronize();
                return;
            case 'SendPreview':
                $this->SendPreview();
                return;
            case 'ShowTestPattern':
                $this->ShowTestPattern((bool) $Value);
                return;
            case 'RefreshCameraCache':
                $this->refreshCameraCache();
                return;
            case 'ServiceRetry':
                $this->retryService();
                return;
            default:
                $this->SendDebug('Editor', 'Unbekannte Aktion ' . $Ident, 0);
        }
    }

    private function saveIncoming(string $bucket, string $json, bool $publish): string
    {
        try {
            $payload = json_decode($json, true);
            $this->storeCatalogItem($bucket, is_array($payload) ? $payload : [], $publish);
            if ($publish && $bucket === 'layouts' && is_array($payload)) {
                $publishedId = (string) ($payload['id'] ?? '');
                if ($publishedId !== '' && $publishedId === $this->ReadPropertyString('LayoutId')) {
                    $this->subscribeLayoutVariables();
                    $this->bumpStateSeq();
                }
            }
            return '{"ok":true}';
        } catch (HomeDisplayTileException $e) {
            $this->SendDebug('Editor', $e->getMessage(), 0);
            return $this->encode(['ok' => false, 'error' => $e->getMessage(), 'pageId' => $e->pageId, 'tileId' => $e->tileId]);
        } catch (Throwable $e) {
            $this->SendDebug('Editor', $e->getMessage(), 0);
            return $this->encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '{"ok":false}' : $json;
    }

    public function Destroy(): void
    {
        $admin = $this->adminInstanceId();
        if ($admin > 0 && function_exists('HDADM_MoveService')) {
            try {
                HDADM_MoveService($admin, $this->InstanceID);
            } catch (Throwable $e) {
                $this->SendDebug('Dienst', $e->getMessage(), 0);
            }
        }
        parent::Destroy();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        unset($TimeStamp, $SenderID, $Message, $Data);
        $this->bumpStateSeq();
    }

    private function bumpStateSeq(): void
    {
        $runtime = $this->runtime();
        $key = (string) $this->InstanceID;
        $runtime[$key]['seq'] = (int) ($runtime[$key]['seq'] ?? 0) + 1;
        $this->saveRuntime($runtime);
    }

    public function ProcessHookData(): void
    {
        try {
            $route = $this->hookRoute();
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'POST' && $route === '/v1/hello') {
                $this->json($this->hello(self::body()));
                return;
            }
            if ($method === 'GET' && $route === '/') {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                echo $this->serviceBrowserHint();
                return;
            }
            $device = $this->deviceFromToken();
            if ($device === null) {
                http_response_code(401);
                $this->json(['error' => 'token']);
                return;
            }
            if ($method === 'GET' && $route === '/v1/manifest') {
                $this->json($this->manifest($device));
                return;
            }
            if ($method === 'GET' && $route === '/v1/config') {
                $this->json($this->deviceConfig($device));
                return;
            }
            if ($method === 'GET' && $route === '/v1/layout') {
                $this->json($this->deviceLayout($device));
                return;
            }
            if ($method === 'GET' && $route === '/v1/state') {
                $this->json($this->deviceState($device));
                return;
            }
            if ($method === 'GET' && $route === '/v1/firmware') {
                $this->sendFirmware();
                return;
            }
            if ($method === 'GET' && str_starts_with($route, '/v1/images/')) {
                $this->sendImage(substr($route, strlen('/v1/images/')));
                return;
            }
            if ($method === 'GET' && preg_match('#^/v1/camera/([A-Za-z0-9_-]{1,40})$#', $route, $match) === 1) {
                $this->sendCameraSnapshot($device, $match[1]);
                return;
            }
            if ($method === 'GET' && preg_match('#^/v1/epd/frame/(\d+)$#', $route, $match) === 1) {
                $this->sendEpdFrame($device, (int) $match[1]);
                return;
            }
            if ($method === 'GET' && preg_match('#^/v1/chart/([A-Za-z0-9_-]{1,40})$#', $route, $match) === 1) {
                $this->sendChartSnapshot($device, $match[1]);
                return;
            }
            if ($method === 'GET' && preg_match('#^/v1/media/([A-Za-z0-9_-]{1,40})$#', $route, $match) === 1) {
                $this->sendMediaSnapshot($device, $match[1]);
                return;
            }
            if ($method === 'POST' && $route === '/v1/actions') {
                $this->json($this->performAction($device, self::body()));
                return;
            }
            if ($method === 'POST' && $route === '/v1/health') {
                $this->rememberHealth($device, self::body());
                $this->json(['ok' => true]);
                return;
            }
            http_response_code(404);
            $this->json(['error' => 'route']);
        } catch (Throwable $e) {
            http_response_code(400);
            $this->SendDebug('Hook', $e->getMessage(), 0);
            $this->json(['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $catalog */
    private function updateFormOptions(array $catalog): void
    {
        $this->UpdateFormField('LayoutId', 'options', json_encode($this->layoutOptions($catalog['layouts'])));
    }

    /** @param array<int, mixed> $layouts @return list<array{caption: string, value: string}> */
    private function layoutOptions(array $layouts): array
    {
        return array_merge(
            [['caption' => 'Keine Ansicht', 'value' => '']],
            $this->optionsFrom($layouts)
        );
    }

    /** @param array<int, mixed> $items @return list<array{caption: string, value: string}> */
    private function optionsFrom(array $items): array
    {
        $options = [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['published'])) {
                continue;
            }
            $options[] = [
                'caption' => (string) ($item['name'] ?? $item['id']) . ' (v' . (int) ($item['version'] ?? 0) . ')',
                'value' => (string) $item['id'],
            ];
        }
        return $options;
    }

    /** @param array<string, mixed> $item */
    private function storeCatalogItem(string $bucket, array $item, bool $publish): void
    {
        if ($bucket === 'layouts') {
            HomeDisplayCatalogStore::validateLayout($item, $publish);
        } elseif ($bucket === 'configs') {
            HomeDisplayPanelSchema::validateConfig($item);
        } elseif (trim((string) ($item['name'] ?? '')) === '') {
            throw new InvalidArgumentException('Konfiguration ohne Namen.');
        }
        $catalog = HomeDisplayCatalogStore::load();
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '') {
            $id = $bucket === 'layouts' ? 'layout-' : 'config-';
            $id .= bin2hex(random_bytes(4));
        }
        $existing = HomeDisplayCatalogStore::find($catalog, $bucket, $id);
        $expected = (int) ($item['baseVersion'] ?? 0);
        $current = (int) ($existing['version'] ?? 0);
        if ($existing !== null && $expected !== $current) {
            throw new RuntimeException('Der Katalogeintrag wurde inzwischen veröffentlicht.');
        }
        $item['id'] = $id;
        $item['version'] = $publish ? $current + 1 : $current;
        $item['published'] = $publish ? true : (bool) ($existing['published'] ?? false);
        unset($item['baseVersion']);
        $replaced = false;
        foreach ($catalog[$bucket] as $index => $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                $catalog[$bucket][$index] = $item;
                $replaced = true;
            }
        }
        if (!$replaced) {
            $catalog[$bucket][] = $item;
        }
        HomeDisplayCatalogStore::save($catalog);
    }

    /**
     * Bisherige Instanzwerte, damit der Editor sie in die Ansicht übernehmen kann.
     *
     * @return array<string, array<string, mixed>>
     */
    private function behaviorByLayout(): array
    {
        $carried = [];
        $ids = @IPS_GetInstanceListByModuleID(self::MODULE_ID);
        if (!is_array($ids)) {
            return $carried;
        }
        foreach ($ids as $id) {
            $layoutId = (string) IPS_GetProperty((int) $id, 'LayoutId');
            if ($layoutId === '' || isset($carried[$layoutId])) {
                continue;
            }
            $style = (string) IPS_GetProperty((int) $id, 'IdleClockStyle');
            $carried[$layoutId] = [
                'nightDim' => (bool) IPS_GetProperty((int) $id, 'NightDim'),
                'dayBrightness' => (int) IPS_GetProperty((int) $id, 'DayBrightness'),
                'nightBrightness' => (int) IPS_GetProperty((int) $id, 'NightBrightness'),
                'nightFrom' => (int) IPS_GetProperty((int) $id, 'NightFrom'),
                'nightTo' => (int) IPS_GetProperty((int) $id, 'NightTo'),
                'idleMode' => (int) IPS_GetProperty((int) $id, 'IdleMode'),
                'idleClockStyle' => in_array($style, ['digital', 'analog', 'word', 'swabian'], true) ? $style : 'digital',
                'idleTimeoutSec' => max(5, min(3600, (int) IPS_GetProperty((int) $id, 'IdleTimeoutSec') ?: 60)),
            ];
        }
        return $carried;
    }

    /** @return array<string, mixed> */
    private function catalogSummary(): array
    {
        $catalog = HomeDisplayCatalogStore::load();
        $carried = $this->behaviorByLayout();
        return [
            'layouts' => array_values(array_map(static function ($item) use ($carried) {
                if (!is_array($item)) {
                    return [];
                }
                $id = (string) ($item['id'] ?? '');
                if ($id !== '' && !array_key_exists('dayBrightness', $item) && !array_key_exists('backlightOffFrom', $item) && isset($carried[$id])) {
                    $item = array_merge($item, $carried[$id]);
                }
                return $item;
            }, $catalog['layouts'])),
            'configs' => array_values(array_map(static function ($item) {
                return is_array($item) ? $item : [];
            }, $catalog['configs'])),
            'service' => $this->serviceInfo(),
        ];
    }

    /** @return array<string, mixed> */
    private function serviceInfo(): array
    {
        $adapter = $this->adapterInstanceId();
        return [
            'instanceId' => $adapter,
            'baseUrl' => $adapter > 0 ? $this->adapterBaseUrl() : '',
            'mdns' => 'homedisplay.local',
            'contract' => self::CONTRACT,
        ];
    }

    /** Die Verwaltungsinstanz hält die globalen Einstellungen und richtet den Dienst ein. */
    private function adminInstanceId(): int
    {
        $ids = @IPS_GetInstanceListByModuleID(self::ADMIN_MODULE);
        if (!is_array($ids)) {
            return 0;
        }
        foreach ($ids as $id) {
            try {
                $active = @IPS_GetProperty((int) $id, 'Active');
            } catch (Throwable $e) {
                continue;
            }
            if ($active) {
                return (int) $id;
            }
        }
        return 0;
    }

    /** Nach einem Modulupdate ist die Verwaltung oft noch nicht geladen. Die Anzeige fragt dann alle 5 Sekunden erneut. */
    private function startServiceRetry(): void
    {
        $this->SetBuffer('ServiceRetryCount', '0');
        $this->SetTimerInterval('ServiceRetry', self::SERVICE_RETRY_MS);
        $this->SendDebug('Dienst', 'Kein Dienst gefunden, neuer Versuch in ' . (self::SERVICE_RETRY_MS / 1000) . ' s', 0);
    }

    private function stopServiceRetry(): void
    {
        $this->SetTimerInterval('ServiceRetry', 0);
        $this->SetBuffer('ServiceRetryCount', '0');
    }

    private function retryService(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            $this->stopServiceRetry();
            return;
        }
        $attempt = (int) $this->GetBuffer('ServiceRetryCount') + 1;
        $this->SetBuffer('ServiceRetryCount', (string) $attempt);
        $url = $this->syncService();
        if ($url !== '') {
            $this->SetValue('AdapterUrl', $url);
            $this->SetStatus(102);
            $this->refreshPairingLabel();
            $this->stopServiceRetry();
            $this->SendDebug('Dienst', 'Dienst nach ' . $attempt . ' Versuchen gefunden', 0);
            return;
        }
        if ($attempt >= self::SERVICE_RETRY_MAX) {
            $this->SetTimerInterval('ServiceRetry', 0);
            $this->SendDebug('Dienst', 'Aufgegeben nach ' . $attempt . ' Versuchen', 0);
        }
    }

    /** Lässt die Verwaltung den Dienst einrichten und liefert dessen Adresse, leer ohne Verwaltung. */
    private function syncService(): string
    {
        $admin = $this->adminInstanceId();
        if ($admin === 0) {
            $this->SendDebug('Dienst', 'Keine aktive Verwaltungsinstanz gefunden', 0);
            return '';
        }
        if (!function_exists('HDADM_SyncService')) {
            $this->SendDebug('Dienst', 'HDADM_SyncService fehlt, die Verwaltung ist noch nicht geladen', 0);
            return '';
        }
        try {
            if (!$this->ReadPropertyBoolean('Active')) {
                return (string) HDADM_MoveService($admin, $this->InstanceID);
            }
            $url = (string) HDADM_SyncService($admin);
            if ($url === '') {
                $this->SendDebug('Dienst', 'Die Verwaltung liefert noch keine Adresse', 0);
            }
            return $url;
        } catch (Throwable $e) {
            $this->SendDebug('Dienst', $e->getMessage(), 0);
            return '';
        }
    }

    private function adapterInstanceId(): int
    {
        $admin = $this->adminInstanceId();
        if ($admin === 0 || !function_exists('HDADM_GetServiceInstance')) {
            return 0;
        }
        return (int) HDADM_GetServiceInstance($admin);
    }

    /** @return list<int> */
    private function siblingIds(): array
    {
        $ids = @IPS_GetInstanceListByModuleID(self::MODULE_ID);
        return is_array($ids) ? array_map('intval', $ids) : [$this->InstanceID];
    }

    private function adapterBaseUrl(): string
    {
        $admin = $this->adminInstanceId();
        if ($admin === 0 || !function_exists('HDADM_GetServiceUrl')) {
            return '';
        }
        return (string) HDADM_GetServiceUrl($admin);
    }

    private function serviceBrowserHint(): string
    {
        $lines = [
            'Dies ist der API-Dienst für gekoppelte Anzeigen, nicht die Verwaltungsseite im Browser.',
            'Ohne Geräte-Schlüssel antwortet der Dienst deshalb mit {"error":"token"}.',
        ];
        $admin = $this->adminInstanceId();
        if ($admin > 0 && function_exists('HDADM_GetAdminPageUrl')) {
            $url = trim((string) HDADM_GetAdminPageUrl($admin));
            if ($url !== '') {
                $lines[] = '';
                $lines[] = 'Verwaltungsseite (Editor): ' . $url;
                $lines[] = 'Passwort: Instanz „Hausanzeige Verwaltung“ → „Passwort für die Verwaltungsseite“.';
                return implode("\n", $lines);
            }
        }
        if ($admin > 0) {
            $variableId = @IPS_GetObjectIDByIdent('AdminUrl', $admin);
            if (is_int($variableId) && $variableId > 0) {
                $url = trim((string) GetValue($variableId));
                if ($url !== '') {
                    $lines[] = '';
                    $lines[] = 'Verwaltungsseite (Editor): ' . $url;
                    $lines[] = 'Passwort: Instanz „Hausanzeige Verwaltung“ → „Passwort für die Verwaltungsseite“.';
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Legen Sie die Instanz „Hausanzeige Verwaltung“ an, setzen Sie ein Passwort und übernehmen Sie die Änderungen.';
        return implode("\n", $lines);
    }

    private function hookRoute(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: $uri);
        $pos = strpos($path, self::HOOK);
        if ($pos === false) {
            return $path;
        }
        $route = substr($path, $pos + strlen(self::HOOK));
        return $route === '' ? '/' : $route;
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        $raw = file_get_contents('php://input');
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function hello(array $body): array
    {
        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{6}$/', $code)) {
            throw new InvalidArgumentException('Kopplungscode ungültig.');
        }
        foreach ($this->siblingIds() as $id) {
            if (!IPS_GetProperty($id, 'Active')) {
                continue;
            }
            $claim = strtoupper(trim((string) IPS_GetProperty($id, 'ClaimCode')));
            $token = (string) IPS_GetProperty($id, 'DeviceToken');
            if ($claim === $code && $token !== '') {
                $this->rememberDeviceReport($id, $body);
                try {
                    $this->markPanelHello($id, $body);
                } catch (Throwable $e) {
                    $this->SendDebug('HelloStatus', $e->getMessage(), 0);
                }
                return [
                    'status' => 'paired',
                    'token' => $token,
                    'deviceId' => (string) IPS_GetProperty($id, 'DeviceId'),
                    'baseUrl' => $this->adapterBaseUrl(),
                ];
            }
        }
        return ['status' => 'pending'];
    }

    /** @return array{id: int, token: string}|null */
    private function deviceFromToken(): ?array
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/Bearer\s+([a-f0-9]{32})/i', $header, $match)) {
            return null;
        }
        $token = strtolower($match[1]);
        foreach ($this->siblingIds() as $id) {
            if (strtolower((string) IPS_GetProperty($id, 'DeviceToken')) === $token && IPS_GetProperty($id, 'Active')) {
                return ['id' => $id, 'token' => $token];
            }
        }
        return null;
    }

    /** @param array{id: int, token: string} $device @return array<string, mixed> */
    private function manifest(array $device): array
    {
        $configDocument = $this->configDocument($device['id']);
        $layout = $this->assigned($device['id'], 'layouts', 'LayoutId');
        $layoutDocument = $this->deviceLayout($device);
        $firmware = $this->firmwareDescriptor($device['id']);
        $runtime = $this->runtime();
        $command = $runtime[(string) $device['id']]['command'] ?? null;
        if (is_array($command) && (int) ($command['at'] ?? 0) < time() - 600) {
            unset($runtime[(string) $device['id']]['command']);
            $this->saveRuntime($runtime);
            $command = null;
        }
        // Ohne automatische Aktualisierung kennt die Anzeige die neue Version, bekommt aber Prüfsumme und
        // Signatur nur, solange der Befehl „update“ ansteht. Das gilt auch für Anzeigen mit älterem Programm.
        $held = $this->layoutHeld($device['id'], $layout);
        // Zurückgehaltene Ansicht mit neuerem Programm: „update“ läuft sofort, auch außerhalb des Wartungsfensters.
        // Höchstens alle zwei Minuten ein neuer Befehl, damit ein fehlgeschlagener Versuch erneut startet.
        $installedNow = (string) ($runtime[(string) $device['id']]['firmware'] ?? '0.0.0');
        $updatePending = is_array($command) && (string) ($command['name'] ?? '') === 'update'
            && (int) ($command['at'] ?? 0) > time() - 120;
        if ($held && !$updatePending && $firmware['signature'] !== '' && version_compare($firmware['version'], $installedNow, '>')) {
            $runtime[(string) $device['id']]['command'] = ['id' => bin2hex(random_bytes(6)), 'name' => 'update', 'at' => time()];
            $runtime[(string) $device['id']]['seq'] = (int) ($runtime[(string) $device['id']]['seq'] ?? 0) + 1;
            $this->saveRuntime($runtime);
            $command = $runtime[(string) $device['id']]['command'];
        }
        $updateNow = is_array($command) && (string) ($command['name'] ?? '') === 'update';
        // Zurückgehaltene Ansicht: ohne Signatur kann die Anzeige das Programm nicht laden und bleibt leer.
        if (!$this->firmwareAuto($device['id']) && !$updateNow && !$held) {
            $firmware['sha256'] = '';
            $firmware['signature'] = '';
        }
        return [
            'contract' => self::CONTRACT,
            'now' => time(),
            'command' => is_array($command) ? ['id' => (string) ($command['id'] ?? ''), 'name' => (string) ($command['name'] ?? '')] : null,
            'firmware' => [
                'version' => $firmware['version'],
                'sha256' => $firmware['sha256'],
                'signature' => $firmware['signature'],
                'url' => '/v1/firmware',
                'available' => $firmware['available'],
            ],
            'config' => [
                'version' => (int) $configDocument['version'],
                'sha256' => $this->hash($configDocument),
            ],
            'layout' => [
                'version' => (int) ($layoutDocument['version'] ?? 0),
                'sha256' => $this->hash($layoutDocument),
                'minFirmware' => $this->effectiveMinFirmware($layout),
                'held' => $this->layoutHeld($device['id'], $layout),
            ],
        ];
    }

    /** @param array{id: int, token: string} $device @return array<string, mixed> */
    private function deviceConfig(array $device): array
    {
        return $this->configDocument($device['id']);
    }

    /** Ausschaltfenster und Ruheanzeige kommen aus der Ansicht, sonst aus den bisherigen Instanzwerten. @return array<string, mixed> */
    private function configDocument(int $instanceId): array
    {
        $behavior = $this->displayBehavior($instanceId);
        $legacyNight = $this->legacyNightDocument($behavior['backlightOffFrom'], $behavior['backlightOffTo']);
        $document = [
            'contract' => self::CONTRACT,
            'id' => 'anzeige-' . $instanceId,
            'version' => 1,
            'idleMode' => $behavior['idleMode'],
            'idleClockStyle' => $behavior['idleClockStyle'],
            'idleTimeoutSec' => $behavior['idleTimeoutSec'],
            'manifestIntervalSec' => 60,
            'nightDim' => $legacyNight['nightDim'],
            'dayBrightness' => $legacyNight['dayBrightness'],
            'nightBrightness' => $legacyNight['nightBrightness'],
            'nightFrom' => $legacyNight['nightFrom'],
            'nightTo' => $legacyNight['nightTo'],
            'backlightOffFrom' => $behavior['backlightOffFrom'],
            'backlightOffTo' => $behavior['backlightOffTo'],
            'offMode' => $behavior['offMode'],
            'stateIntervalSec' => max(2, (int) IPS_GetProperty($instanceId, 'StateIntervalSec')),
            'idleStateIntervalSec' => max(5, (int) IPS_GetProperty($instanceId, 'IdleStateIntervalSec')),
            'cameraLiveFps' => $this->fastestLiveFps(),
            'cameraLive' => $this->anyCameraLive(),
            'maintenanceFrom' => (int) IPS_GetProperty($instanceId, 'MaintenanceFrom'),
            'maintenanceTo' => (int) IPS_GetProperty($instanceId, 'MaintenanceTo'),
            'firmwareCheckMinutes' => HomeDisplayFirmwareStore::checkMinutes(),
            'displayProfile' => (string) IPS_GetProperty($instanceId, 'DisplayProfile'),
        ];
        $profileId = (string) IPS_GetProperty($instanceId, 'DisplayProfile');
        try {
            $profile = HomeDisplayPanelSchema::profile($profileId !== '' ? $profileId : HomeDisplayPanelSchema::defaultProfileId());
            $document['targetWidth'] = (int) $profile['width'];
            $document['targetHeight'] = (int) $profile['height'];
        } catch (Throwable $e) {
            $document['targetWidth'] = 1024;
            $document['targetHeight'] = 600;
        }
        $assigned = $this->assigned($instanceId, 'layouts', 'LayoutId');
        if ($this->layoutHeld($instanceId, $assigned)) {
            // Gleiche Stunde heißt für die Anzeige: Fenster immer offen. So startet das Update sofort,
            // auch auf Fassungen, die eine zurückgehaltene Ansicht noch nicht selbst erkennen.
            $document['maintenanceFrom'] = 0;
            $document['maintenanceTo'] = 0;
        }
        $firebeetle = str_starts_with($profileId, 'firebeetle-epd-');
        $document['epdPartialRefresh'] = $firebeetle;
        $document['epdServerFrame'] = $firebeetle && $this->ReadPropertyBoolean('EpdServerFrame')
            && function_exists('imagecreatetruecolor');
        return $document;
    }

    /**
     * Werte der Ansicht. Fehlen sie dort noch, gelten die bisher an der Instanz gespeicherten.
     *
     * @return array{backlightOffFrom: string, backlightOffTo: string, offMode: string, idleMode: int, idleClockStyle: string, idleTimeoutSec: int}
     */
    private function displayBehavior(int $instanceId): array
    {
        $layout = $this->activeLayout($instanceId);
        if (is_array($layout)) {
            $fromLayout = HomeDisplayPanelSchema::displayBehavior($layout);
            if ($fromLayout !== null) {
                return $fromLayout;
            }
        }
        $style = (string) @IPS_GetProperty($instanceId, 'IdleClockStyle');
        $legacy = [
            'dayBrightness' => (int) @IPS_GetProperty($instanceId, 'DayBrightness'),
            'nightBrightness' => (int) @IPS_GetProperty($instanceId, 'NightBrightness'),
            'nightDim' => (bool) @IPS_GetProperty($instanceId, 'NightDim'),
            'nightFrom' => (int) @IPS_GetProperty($instanceId, 'NightFrom'),
            'nightTo' => (int) @IPS_GetProperty($instanceId, 'NightTo'),
            'idleMode' => (int) @IPS_GetProperty($instanceId, 'IdleMode'),
            'idleClockStyle' => in_array($style, ['digital', 'analog', 'word', 'swabian'], true) ? $style : 'digital',
            'idleTimeoutSec' => max(5, min(3600, (int) @IPS_GetProperty($instanceId, 'IdleTimeoutSec') ?: 60)),
        ];
        $derived = HomeDisplayPanelSchema::displayBehavior($legacy);
        if ($derived !== null) {
            return $derived;
        }

        return [
            'backlightOffFrom' => '22:00',
            'backlightOffTo' => '06:00',
            'offMode' => 'backlight',
            'idleMode' => 0,
            'idleClockStyle' => 'digital',
            'idleTimeoutSec' => 60,
        ];
    }

    /**
     * Stundenfenster für Firmware, die nur Helligkeit kennt. Gleiche Stunde schaltet nicht aus.
     *
     * @return array{nightDim: bool, dayBrightness: int, nightBrightness: int, nightFrom: int, nightTo: int}
     */
    private function legacyNightDocument(string $from, string $to): array
    {
        $keptOn = [
            'nightDim' => false,
            'dayBrightness' => 100,
            'nightBrightness' => 100,
            'nightFrom' => 0,
            'nightTo' => 0,
        ];
        if (preg_match('/^(\d{2}):(\d{2})$/', $from, $fromMatch) !== 1 || preg_match('/^(\d{2}):(\d{2})$/', $to, $toMatch) !== 1) {
            return $keptOn;
        }
        $fromMin = ((int) $fromMatch[1]) * 60 + (int) $fromMatch[2];
        $toMin = ((int) $toMatch[1]) * 60 + (int) $toMatch[2];
        $fromHour = intdiv($fromMin, 60);
        $toHour = intdiv($toMin, 60);
        if ($fromMin === $toMin || $fromHour === $toHour) {
            return $keptOn;
        }

        return [
            'nightDim' => true,
            'dayBrightness' => 100,
            'nightBrightness' => 0,
            'nightFrom' => $fromHour,
            'nightTo' => $toHour,
        ];
    }

    /** @param array{id: int, token: string} $device @return array<string, mixed> */
    private function deviceLayout(array $device): array
    {
        $layout = $this->activeLayout($device['id']);
        if ($layout === null) {
            return ['contract' => self::CONTRACT, 'id' => '', 'version' => 0, 'columns' => 2, 'pages' => []];
        }
        $public = HomeDisplayCatalogStore::publicLayout($layout);
        $public['contract'] = self::CONTRACT;
        return $public;
    }

    /**
     * Ansicht, die das Gerät gerade zeigen soll: Vorschau (zeitlich begrenzt, auch unveröffentlicht),
     * sonst die zugewiesene veröffentlichte Ansicht.
     *
     * @return array<string, mixed>|null
     */
    private function activeLayout(int $instanceId): ?array
    {
        $runtime = $this->runtime();
        $preview = $runtime[(string) $instanceId]['preview'] ?? null;
        if (is_array($preview) && (int) ($preview['until'] ?? 0) > time()) {
            $draft = HomeDisplayCatalogStore::find(HomeDisplayCatalogStore::load(), 'layouts', (string) ($preview['layoutId'] ?? ''));
            if (is_array($draft) && $this->layoutTileCount($draft) > 0) {
                return $draft;
            }
        }
        return $this->assigned($instanceId, 'layouts', 'LayoutId');
    }

    /** @param array{id: int, token: string} $device @return array<string, mixed> */
    private function deviceState(array $device, int $since = -2): array
    {
        $layout = $this->activeLayout($device['id']);
        if ($since === -2) {
            $since = isset($_GET['since']) ? (int) $_GET['since'] : -1;
        }
        if (isset($_GET['visible'])) {
            $this->notePanelVisible($device['id'], (int) $_GET['visible'] === 1);
        }

        return $this->stateForLayout(is_array($layout) ? $layout : [], $device['id'], $since, true);
    }

    /**
     * Prüfsumme des Kachelstands. Positive 31-Bit-Zahl, damit die Anzeige sie als seq vergleichen kann.
     *
     * @param list<array<string, mixed>> $tiles
     */
    private function tileStateSeq(array $tiles): int
    {
        $json = json_encode($tiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return 1;
        }
        $seq = (int) sprintf('%u', crc32($json)) & 0x7FFFFFFF;

        return $seq > 0 ? $seq : 1;
    }

    /**
     * @param array<string, mixed> $layout
     * @return array<string, mixed>
     */
    private function stateForLayout(array $layout, int $instanceId, int $since, bool $compactCharts = false): array
    {
        $runtime = $this->runtime();
        $pending = $runtime[(string) $instanceId]['pending'] ?? [];
        $pending = is_array($pending) ? $pending : [];
        $tiles = [];
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (!is_array($tile)) {
                    continue;
                }
                $kind = (string) ($tile['kind'] ?? 'value');
                $tileId = (string) ($tile['tileId']);
                if ($kind === 'camera') {
                    $camSeq = 0;
                    $quality = 'empty';
                    $pace = $this->cameraPace($tile);
                    $mediaId = HomeDisplayMedia::resolveImageMediaId($tile);
                    $url = $mediaId > 0 ? '' : HomeDisplayMedia::cameraImageUrl($tile);
                    if ($pace === 'live' && $this->cameraLiveUrlFor($tile) !== '') {
                        $quality = 'ok';
                    } elseif ($mediaId > 0 || $url !== '') {
                        $interval = $this->cameraIntervalSecFor($tile);
                        $stamp = $mediaId > 0 ? (string) $mediaId : $url;
                        $camSeq = (int) (time() / $interval) ^ (int) sprintf('%u', crc32($stamp));
                        $quality = 'ok';
                    }
                    $tiles[] = [
                        'tileId' => $tileId,
                        'cameraSeq' => $camSeq,
                        'quality' => $quality,
                    ];
                    continue;
                }
                if ($kind === 'image' && (string) ($tile['imageSource'] ?? 'catalog') === 'media') {
                    $mediaSeq = 0;
                    $quality = 'empty';
                    $mediaId = HomeDisplayMedia::resolveImageMediaId($tile);
                    if ($mediaId > 0) {
                        $interval = max(10, (int) IPS_GetProperty($instanceId, 'StateIntervalSec'));
                        $mediaSeq = (int) (time() / $interval) ^ (int) sprintf('%u', crc32((string) $mediaId));
                        $quality = 'ok';
                    }
                    $tiles[] = [
                        'tileId' => $tileId,
                        'mediaSeq' => $mediaSeq,
                        'quality' => $quality,
                    ];
                    continue;
                }
                if ($kind === 'energyflow') {
                    $tiles[] = $this->energyFlowStateTile($tile, $tileId, $pending);
                    continue;
                }
                if ($kind === 'chart') {
                    $tiles[] = $this->chartStateTile($tile, $tileId, $instanceId, $compactCharts);
                    continue;
                }
                if ($kind === 'scene') {
                    $tiles[] = $this->sceneStateTile($tile, $tileId, $pending);
                    continue;
                }
                if ($kind === 'shutter') {
                    $tiles[] = $this->shutterStateTile($tile, $tileId, $pending);
                    continue;
                }
                if ($kind === 'weather') {
                    $tiles[] = $this->weatherStateTile($tile, $tileId);
                    continue;
                }
                if ($kind === 'presence') {
                    $tiles[] = $this->presenceStateTile($tile, $tileId);
                    continue;
                }
                if ($kind === 'system') {
                    continue;
                }
                if ($kind === 'multi' || $kind === 'contacts') {
                    $tiles[] = $this->rowsStateTile($tile, $tileId, $kind);
                    continue;
                }
                if ($kind === 'gauge') {
                    $tiles[] = $this->gaugeStateTile($tile, $tileId);
                    continue;
                }
                if ($kind === 'countdown') {
                    $tiles[] = $this->countdownStateTile($tile, $tileId);
                    continue;
                }
                if ($kind === 'appointment') {
                    $tiles[] = $this->appointmentStateTile($tile, $tileId);
                    continue;
                }
                if ($kind === 'schedule') {
                    $tiles[] = $this->scheduleStateTile($tile, $tileId);
                    continue;
                }
                if ($kind !== 'value' && $kind !== 'display') {
                    continue;
                }
                $source = (string) ($tile['displaySource'] ?? 'variable');
                $variableId = (int) ($tile['variableId'] ?? 0);
                $text = '—';
                $quality = 'empty';
                $value = null;
                $color = 'neutral';
                if ($source === 'text') {
                    $text = $this->formatPrefixed(trim((string) ($tile['text'] ?? '')), $tile);
                    $quality = $text !== '' ? 'ok' : 'empty';
                } elseif ($variableId > 0 && IPS_VariableExists($variableId)) {
                    $text = $this->formatVariable($variableId, $tile);
                    $quality = 'ok';
                    $raw = GetValue($variableId);
                    if (is_bool($raw) || is_int($raw) || is_float($raw)) {
                        $value = $raw;
                    }
                    if (isset($tile['threshold'], $tile['color']) && is_numeric($raw) && (float) $raw >= (float) $tile['threshold']) {
                        $color = (string) $tile['color'];
                    }
                    if (is_bool($raw) && isset($tile['color']) && !isset($tile['threshold']) && $raw) {
                        $color = (string) $tile['color'];
                    }
                }
                if (isset($pending[$tileId])) {
                    $quality = 'pending';
                }
                $entry = [
                    'tileId' => $tileId,
                    'text' => $text,
                    'value' => $value,
                    'color' => $color,
                    'quality' => $quality,
                    'pending' => isset($pending[$tileId]),
                ];
                $age = $this->ageText($tile, $variableId);
                if ($age !== '') {
                    $entry['age'] = $age;
                }
                $tiles[] = $entry;
            }
        }
        $seq = $this->tileStateSeq($tiles);
        if ($since >= 0 && $since === $seq) {
            return [
                'contract' => self::CONTRACT,
                'seq' => $seq,
                'now' => time(),
                'unchanged' => true,
                'tiles' => [],
            ];
        }

        return [
            'contract' => self::CONTRACT,
            'seq' => $seq,
            'now' => time(),
            'tiles' => $tiles,
        ];
    }

    /** @var array<string, array{at: int, payload: array<string, mixed>}> */
    private array $chartStateCache = [];

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function chartStateTile(array $tile, string $tileId, int $instanceId, bool $compact = false): array
    {
        $period = HomeDisplayChart::normalizePeriod((string) ($tile['chartPeriod'] ?? '24h'));
        $refresh = max(0, (int) ($tile['chartRefreshSec'] ?? 0));
        $ttl = $refresh > 0 ? $refresh : ($period === '1h' ? 30 : 60);
        $cacheKey = $instanceId . ':' . $tileId . ($compact ? ':c' : '');
        $cached = $this->chartStateCache[$cacheKey] ?? null;
        if (is_array($cached) && (time() - (int) $cached['at']) < $ttl && is_array($cached['payload'])) {
            return $cached['payload'];
        }
        $defs = HomeDisplayChart::seriesDefinitions($tile);
        $primaryId = $defs !== [] ? (int) $defs[0]['variableId'] : (int) ($tile['variableId'] ?? 0);
        $text = '—';
        $quality = 'empty';
        $value = null;
        $seriesList = [];
        $primaryNote = '';
        foreach ($defs as $def) {
            $variableId = (int) $def['variableId'];
            if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
                continue;
            }
            $points = HomeDisplayChart::series($variableId, $period);
            $trace = HomeDisplayChart::lastTrace();
            $reason = (string) ($trace['note'] ?? '');
            $this->SendDebug(
                'Diagramm',
                $tileId . ' var=' . $variableId
                    . ' archiv=' . (int) ($trace['archive'] ?? 0)
                    . ' logging=' . (!empty($trace['logged']) ? 'ja' : 'nein')
                    . ' agg=' . (int) ($trace['agg'] ?? 0)
                    . ' log=' . (int) ($trace['log'] ?? 0)
                    . ' punkte=' . count($points)
                    . ' grund=' . ($reason !== '' ? $reason : 'ok'),
                0
            );
            if ($variableId === $primaryId) {
                $primaryNote = $reason;
            }
            if ($points !== []) {
                $seriesList[] = $points;
            }
        }
        $series = $seriesList !== [] ? $seriesList[0] : [];
        if ($primaryId > 0 && IPS_VariableExists($primaryId)) {
            $text = $this->formatVariable($primaryId, $tile);
            $raw = GetValue($primaryId);
            if (is_bool($raw) || is_int($raw) || is_float($raw)) {
                $value = $raw;
            } elseif (is_string($raw) && is_numeric($raw)) {
                $value = str_contains($raw, '.') ? (float) $raw : (int) $raw;
            }
            $quality = ($series !== [] && count($series) >= 2) || $value !== null ? 'ok' : 'empty';
        }
        $yesterday = [];
        if (!empty($tile['chartCompareYesterday']) && $primaryId > 0) {
            $yesterday = HomeDisplayChart::seriesYesterday($primaryId, $period);
        }
        $boundsSeries = $seriesList;
        if ($yesterday !== []) {
            $boundsSeries[] = $yesterday;
        }
        [$min, $max] = HomeDisplayChart::yBounds($tile, $boundsSeries);
        $payload = [
            'tileId' => $tileId,
            'text' => $text,
            'value' => $value,
            'quality' => $quality,
            'series' => $series,
            'seriesAll' => $seriesList,
            'seriesYesterday' => $yesterday,
            'seriesMin' => $min,
            'seriesMax' => $max,
            'chartSeq' => (int) sprintf('%u', crc32(json_encode($seriesList) . '|' . json_encode($yesterday) . '|' . $text)),
        ];
        if (count($series) < 2) {
            $payload['chartNote'] = $primaryNote !== '' ? $primaryNote : 'noData';
        }
        if ($compact) {
            unset($payload['seriesAll']);
            if ($yesterday === []) {
                unset($payload['seriesYesterday']);
            }
        }
        $this->chartStateCache[$cacheKey] = ['at' => time(), 'payload' => $payload];

        return $payload;
    }

    /**
     * Szene gilt als „Ein“, wenn alle Lampen der Szene aktuell den dort hinterlegten Zielwert haben.
     *
     * @param array<string, mixed> $tile
     * @param array<string, mixed> $pending
     * @return array<string, mixed>
     */
    private function sceneStateTile(array $tile, string $tileId, array $pending): array
    {
        $actionId = trim((string) ($tile['actionId'] ?? ''));
        $steps = is_array($tile['sceneSteps'] ?? null) ? $tile['sceneSteps'] : [];
        if ($steps === [] && (int) ($tile['variableId'] ?? 0) > 0) {
            $steps = [['variableId' => (int) $tile['variableId'], 'value' => true]];
        }
        $active = $steps !== [];
        foreach ($steps as $step) {
            if (!is_array($step)) {
                $active = false;
                continue;
            }
            $variableId = (int) ($step['variableId'] ?? 0);
            if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
                $active = false;
                continue;
            }
            $expected = $step['value'] ?? null;
            $current = GetValue($variableId);
            if (is_bool($expected) || is_bool($current)) {
                if ((bool) $current !== (bool) $expected) {
                    $active = false;
                }
            } elseif (is_numeric($expected)) {
                if (abs((float) $current - (float) $expected) > 0.01) {
                    $active = false;
                }
            } else {
                $active = false;
            }
        }
        return [
            'tileId' => $tileId,
            'value' => $active,
            'text' => $active ? 'Ein' : 'Aus',
            'quality' => $actionId !== '' ? 'ok' : 'empty',
            'pending' => isset($pending[$tileId]),
        ];
    }

    /**
     * Rollladen: value ist der Öffnungsgrad (100 offen, 0 zu), motion 0 steht, 1 fährt auf, 2 fährt ab.
     *
     * @param array<string, mixed> $tile
     * @param array<string, mixed> $pending
     * @return array<string, mixed>
     */
    private function shutterStateTile(array $tile, string $tileId, array $pending): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return ['tileId' => $tileId, 'value' => null, 'text' => '—', 'quality' => 'empty', 'pending' => false];
        }
        $position = max(0, min(100, (int) round((float) GetValue($variableId))));
        $motionId = HomeDisplayPanelSchema::shutterMotionId($variableId);
        $motion = $motionId > 0 ? (int) GetValue($motionId) : 0;
        $info = $motion !== 0 ? HomeDisplayPanelSchema::shutterInfo($variableId) : [];
        $entry = [
            'tileId' => $tileId,
            'value' => $position,
            'motion' => $motion,
            'text' => $motion === 1 ? 'fährt auf' : ($motion === 2 ? 'fährt ab' : ($position >= 100 ? 'Offen' : ($position <= 0 ? 'Zu' : $position . ' %'))),
            'quality' => isset($pending[$tileId]) ? 'pending' : 'ok',
            'pending' => isset($pending[$tileId]),
        ];
        if (isset($info['target']) && is_int($info['target'])) {
            $entry['target'] = $info['target'];
        }
        return $entry;
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function weatherStateTile(array $tile, string $tileId): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        $text = '—';
        $forecast = '';
        $quality = 'empty';
        if ($variableId > 0 && IPS_VariableExists($variableId)) {
            $text = $this->formatVariable($variableId, $tile);
            $quality = 'ok';
        }
        $forecastId = (int) ($tile['forecastVariableId'] ?? 0);
        if ($forecastId > 0 && IPS_VariableExists($forecastId)) {
            $raw = GetValue($forecastId);
            if (is_string($raw)) {
                $forecast = $raw;
            } elseif (is_scalar($raw)) {
                $forecast = (string) $raw;
            }
        }

        $entry = [
            'tileId' => $tileId,
            'text' => $text,
            'forecast' => $forecast,
            'quality' => $quality,
        ];
        $age = $this->ageText($tile, $variableId);
        if ($age !== '') {
            $entry['age'] = $age;
        }
        return $entry;
    }

    /** @param array<string, mixed> $tile */
    private function ageText(array $tile, int $variableId): string
    {
        if (empty($tile['showAge']) || $variableId <= 0 || !IPS_VariableExists($variableId)) {
            return '';
        }
        $info = IPS_GetVariable($variableId);
        $updated = (int) ($info['VariableUpdated'] ?? 0);
        if ($updated <= 0) {
            return '';
        }
        $delta = max(0, time() - $updated);
        if ($delta < 45) {
            return 'gerade eben';
        }
        if ($delta < 3600) {
            return 'vor ' . (int) max(1, round($delta / 60)) . ' min';
        }
        if ($delta < 86400) {
            return 'vor ' . (int) max(1, round($delta / 3600)) . ' h';
        }
        return 'vor ' . (int) max(1, round($delta / 86400)) . ' d';
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function rowsStateTile(array $tile, string $tileId, string $kind): array
    {
        $lines = [];
        foreach (array_slice(is_array($tile['rows'] ?? null) ? $tile['rows'] : [], 0, 6) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $variableId = (int) ($row['variableId'] ?? 0);
            $text = '—';
            $on = false;
            if ($variableId > 0 && IPS_VariableExists($variableId)) {
                if ($kind === 'contacts') {
                    $raw = GetValue($variableId);
                    $on = is_bool($raw) ? $raw : (is_numeric($raw) ? ((float) $raw) != 0.0 : trim((string) $raw) !== '');
                    $text = $on ? 'Ein' : 'Aus';
                } else {
                    $text = $this->formatVariable($variableId, [
                        'unit' => (string) ($row['unit'] ?? ''),
                        'decimals' => (int) ($row['decimals'] ?? 0),
                    ]);
                }
            }
            $lines[] = [
                'title' => (string) ($row['title'] ?? ''),
                'text' => $text,
                'on' => $on,
            ];
        }
        return [
            'tileId' => $tileId,
            'lines' => $lines,
            'quality' => $lines === [] ? 'empty' : 'ok',
        ];
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function gaugeStateTile(array $tile, string $tileId): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        $text = '—';
        $value = null;
        $quality = 'empty';
        if ($variableId > 0 && IPS_VariableExists($variableId)) {
            $text = $this->formatVariable($variableId, $tile);
            $raw = GetValue($variableId);
            if (is_bool($raw)) {
                $value = $raw ? 1 : 0;
            } elseif (is_numeric($raw)) {
                $value = (float) $raw;
            }
            $quality = 'ok';
        }
        $entry = [
            'tileId' => $tileId,
            'text' => $text,
            'value' => $value,
            'quality' => $quality,
        ];
        $age = $this->ageText($tile, $variableId);
        if ($age !== '') {
            $entry['age'] = $age;
        }
        return $entry;
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function countdownStateTile(array $tile, string $tileId): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        $text = 'kein Wert';
        $quality = 'empty';
        if ($variableId > 0 && IPS_VariableExists($variableId)) {
            $remain = $this->countdownRemain(GetValue($variableId), (string) ($tile['countdownMode'] ?? '') === 'seconds');
            if ($remain === null) {
                $text = 'kein Wert';
            } elseif ($remain <= 0) {
                $text = 'fertig';
            } else {
                $text = $this->countdownText($remain);
            }
            $quality = 'ok';
        }
        return ['tileId' => $tileId, 'text' => $text, 'quality' => $quality];
    }

    /** Restsekunden aus Zahl, Ziffernfolge, Uhrzeit oder Datum. */
    private function countdownRemain(mixed $raw, bool $secondsMode): ?int
    {
        if (is_string($raw)) {
            $text = trim($raw);
            if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $text, $match) === 1) {
                $hours = (int) $match[1];
                $minutes = (int) $match[2];
                $seconds = isset($match[3]) ? (int) $match[3] : 0;
                if ($hours > 99 || $minutes > 59 || $seconds > 59) {
                    return null;
                }
                return $hours * 3600 + $minutes * 60 + $seconds;
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $match) === 1) {
                $stamp = strtotime($match[1] . '-' . $match[2] . '-' . $match[3] . ' 00:00:00');
                return $stamp ? $stamp - time() : null;
            }
            if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $text, $match) === 1) {
                $stamp = strtotime(sprintf('%04d-%02d-%02d 00:00:00', (int) $match[3], (int) $match[2], (int) $match[1]));
                return $stamp ? $stamp - time() : null;
            }
            if (preg_match('/^\d+$/', $text) === 1) {
                $raw = (int) $text;
            } else {
                return null;
            }
        }
        if (!is_numeric($raw)) {
            return null;
        }
        $number = (int) $raw;
        return $secondsMode ? $number : $number - time();
    }

    private function countdownText(int $remain): string
    {
        $hours = intdiv($remain, 3600);
        $minutes = intdiv($remain % 3600, 60);
        $seconds = $remain % 60;
        if ($hours > 0) {
            return sprintf('%d h %02d min', $hours, $minutes);
        }
        return sprintf('%02d:%02d', $minutes, $seconds);
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function appointmentStateTile(array $tile, string $tileId): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        $text = '—';
        $sub = '';
        $quality = 'empty';
        if ($variableId > 0 && IPS_VariableExists($variableId)) {
            $raw = GetValue($variableId);
            $stamp = $this->appointmentStamp($raw);
            if (is_string($raw)) {
                $text = trim($raw) !== '' ? trim($raw) : '—';
            } elseif (is_scalar($raw)) {
                $text = trim((string) $raw);
            }
            if ($stamp !== null) {
                $days = (int) floor(($stamp - strtotime('today')) / 86400);
                if ($days === 0) {
                    $sub = 'heute';
                } elseif ($days === 1) {
                    $sub = 'in 1 Tag';
                } elseif ($days > 1) {
                    $sub = 'in ' . $days . ' Tagen';
                } else {
                    $sub = 'überfällig';
                }
                if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) || preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', trim($raw))) {
                    $text = date('d.m.Y', $stamp);
                }
            }
            $quality = 'ok';
        }
        return ['tileId' => $tileId, 'text' => $text, 'sub' => $sub, 'quality' => $quality];
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function scheduleStateTile(array $tile, string $tileId): array
    {
        $eventId = (int) ($tile['eventId'] ?? 0);
        $empty = ['tileId' => $tileId, 'text' => 'Wochenplan wählen', 'quality' => 'empty'];
        if ($eventId <= 0 || !function_exists('IPS_EventExists') || !IPS_EventExists($eventId) || !function_exists('IPS_GetEvent')) {
            return $empty;
        }
        $event = @IPS_GetEvent($eventId);
        if (!is_array($event) || (int) ($event['EventType'] ?? -1) !== 2) {
            return $empty;
        }
        $actions = [];
        foreach ($event['ScheduleActions'] ?? [] as $action) {
            if (!is_array($action)) {
                continue;
            }
            $actionId = (int) ($action['ID'] ?? 0);
            if ($actionId <= 0) {
                continue;
            }
            $name = trim((string) ($action['Name'] ?? ''));
            $color = ((int) ($action['Color'] ?? 0)) & 0xFFFFFF;
            if ($color === 0) {
                $color = $this->scheduleFallbackColor($name, $action['ActionParameters'] ?? []);
            }
            $actions[$actionId] = ['name' => $this->scheduleClip($name, 28), 'color' => $color];
        }
        $groups = [];
        $legendIds = [];
        foreach ($event['ScheduleGroups'] ?? [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            $days = (int) ($group['Days'] ?? 0);
            if ($days <= 0) {
                continue;
            }
            $segments = $this->scheduleSegments(is_array($group['Points'] ?? null) ? $group['Points'] : [], $actions, $legendIds);
            $groups[] = [
                'days' => $days,
                'label' => $this->scheduleDayLabel($days),
                'segs' => $segments,
            ];
        }
        usort($groups, static function (array $left, array $right): int {
            return $left['days'] <=> $right['days'];
        });
        $groups = array_slice($groups, 0, 7);
        $legend = [];
        foreach ($legendIds as $actionId) {
            if (!isset($actions[$actionId]) || count($legend) >= 4) {
                continue;
            }
            $legend[] = ['name' => $actions[$actionId]['name'], 'color' => $actions[$actionId]['color']];
        }
        $weekday = (int) date('N');
        $today = $weekday >= 1 && $weekday <= 7 ? (1 << ($weekday - 1)) : 0;
        $now = ((int) date('G')) * 60 + (int) date('i');
        if ($now < 0) {
            $now = 0;
        }
        if ($now > 1439) {
            $now = 1439;
        }
        $name = trim((string) IPS_GetName($eventId));

        return [
            'tileId' => $tileId,
            'text' => $name !== '' ? $name : 'Zeitplan',
            'quality' => 'ok',
            'schedule' => [
                'now' => $now,
                'today' => $today,
                'legend' => $legend,
                'groups' => $groups,
            ],
        ];
    }

    /** @param array<string, mixed> $actions @param array<int, int> $legendIds @param list<array<string, mixed>> $points @return list<array{0:int,1:int,2:int}> */
    private function scheduleSegments(array $points, array $actions, array &$legendIds): array
    {
        $marks = [];
        foreach ($points as $point) {
            if (!is_array($point)) {
                continue;
            }
            $start = $point['Start'] ?? null;
            if (!is_array($start)) {
                continue;
            }
            $minute = ((int) ($start['Hour'] ?? 0)) * 60 + (int) ($start['Minute'] ?? 0);
            if ($minute < 0 || $minute >= 1440) {
                continue;
            }
            $actionId = (int) ($point['ActionID'] ?? 0);
            $marks[$minute] = $actionId;
        }
        if ($marks === []) {
            return [[0, 1440, 0x3A4556]];
        }
        ksort($marks);
        $minutes = array_keys($marks);
        $ids = array_values($marks);
        $count = count($minutes);
        $raw = [];
        if ($minutes[0] > 0) {
            $raw[] = [0, (int) $minutes[0], (int) $ids[$count - 1]];
        }
        for ($index = 0; $index < $count; $index++) {
            $end = $index + 1 < $count ? (int) $minutes[$index + 1] : 1440;
            if ($end > (int) $minutes[$index]) {
                $raw[] = [(int) $minutes[$index], $end, (int) $ids[$index]];
            }
        }
        $merged = [];
        foreach ($raw as $segment) {
            $last = count($merged) - 1;
            if ($last >= 0 && $merged[$last][2] === $segment[2] && $merged[$last][1] === $segment[0]) {
                $merged[$last][1] = $segment[1];
                continue;
            }
            $merged[] = $segment;
        }
        $colored = [];
        foreach ($merged as $segment) {
            $actionId = $segment[2];
            if ($actionId > 0 && !in_array($actionId, $legendIds, true)) {
                $legendIds[] = $actionId;
            }
            $color = $actions[$actionId]['color'] ?? 0x3A4556;
            $colored[] = [$segment[0], $segment[1], $color];
        }

        return array_slice($colored, 0, 32);
    }

    /** @param mixed $parameters */
    private function scheduleFallbackColor(string $name, $parameters): int
    {
        if (is_array($parameters) && array_key_exists('VALUE', $parameters)) {
            $flag = filter_var($parameters['VALUE'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($flag === true) {
                return 0x2E9B4F;
            }
            if ($flag === false) {
                return 0xD32F2F;
            }
        }
        $folded = function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
        if (str_contains($folded, 'aus') || str_contains($folded, 'off')) {
            return 0xD32F2F;
        }

        return 0x2E9B4F;
    }

    private function scheduleDayLabel(int $days): string
    {
        if ($days === 31) {
            return 'Montag - Freitag';
        }
        if ($days === 96) {
            return 'Samstag - Sonntag';
        }
        if ($days === 127) {
            return 'Jeden Tag';
        }
        $full = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $short = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        $picked = [];
        for ($index = 0; $index < 7; $index++) {
            if ($days & (1 << $index)) {
                $picked[] = $index;
            }
        }
        if (count($picked) === 1) {
            return $full[$picked[0]];
        }
        if ($picked === []) {
            return 'Ohne Tag';
        }

        return implode(' ', array_map(static function (int $index) use ($short): string {
            return $short[$index];
        }, $picked));
    }

    private function scheduleClip(string $text, int $length): string
    {
        $text = trim($text);
        if ($text === '') {
            return 'Aktion';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $length);
        }

        return strlen($text) > $length ? substr($text, 0, $length) : $text;
    }

    /** @param mixed $raw */
    private function appointmentStamp($raw): ?int
    {
        if (is_int($raw) || is_float($raw)) {
            $number = (int) $raw;
            return $number > 1000000000 ? $number : null;
        }
        $text = trim((string) $raw);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $match)) {
            return strtotime($match[1] . '-' . $match[2] . '-' . $match[3] . ' 00:00:00') ?: null;
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $text, $match)) {
            return strtotime(sprintf('%04d-%02d-%02d 00:00:00', (int) $match[3], (int) $match[2], (int) $match[1])) ?: null;
        }
        return null;
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function presenceStateTile(array $tile, string $tileId): array
    {
        $variableId = (int) ($tile['variableId'] ?? 0);
        $mode = (string) ($tile['presenceMode'] ?? 'home');
        $text = '—';
        $state = 'unknown';
        $quality = 'empty';
        if ($variableId > 0 && IPS_VariableExists($variableId)) {
            $raw = GetValue($variableId);
            $text = $this->formatVariable($variableId, $tile);
            $quality = 'ok';
            if (is_bool($raw)) {
                $state = $raw ? 'active' : 'inactive';
            } elseif (is_numeric($raw)) {
                $state = ((float) $raw) > 0 ? 'active' : 'inactive';
            } else {
                $state = trim((string) $raw) !== '' ? 'active' : 'inactive';
            }
        }

        return [
            'tileId' => $tileId,
            'text' => $text,
            'presenceState' => $state,
            'presenceMode' => $mode,
            'quality' => $quality,
        ];
    }

    /** @param array{id: int, token: string} $device */
    private function sendEpdFrame(array $device, int $pageIndex): void
    {
        if (!$this->ReadPropertyBoolean('EpdServerFrame') || !function_exists('imagecreatetruecolor')) {
            http_response_code(404);
            $this->json(['error' => 'epd']);
            return;
        }
        $layout = $this->activeLayout($device['id']);
        if (!is_array($layout)) {
            http_response_code(404);
            $this->json(['error' => 'layout']);
            return;
        }
        $profileId = (string) IPS_GetProperty($device['id'], 'DisplayProfile');
        try {
            $profile = HomeDisplayPanelSchema::profile($profileId !== '' ? $profileId : HomeDisplayPanelSchema::defaultProfileId());
            $width = (int) $profile['width'];
            $height = (int) $profile['height'];
        } catch (Throwable $e) {
            $width = 400;
            $height = 300;
        }
        $state = $this->stateForLayout($layout, $device['id'], -1);
        $tiles = is_array($state['tiles'] ?? null) ? $state['tiles'] : [];
        $mono = HomeDisplayEpdFrame::monoPage($width, $height, $layout, $tiles, $pageIndex);
        if ($mono === '') {
            http_response_code(503);
            $this->json(['error' => 'render']);
            return;
        }
        $runtime = $this->runtime();
        $seq = (int) ($runtime[(string) $device['id']]['seq'] ?? 0);
        header('Content-Type: application/octet-stream');
        header('Cache-Control: no-store');
        header('X-Epd-Width: ' . $width);
        header('X-Epd-Height: ' . $height);
        header('X-Epd-Seq: ' . $seq);
        echo $mono;
    }

    /** @param array{id: int, token: string} $device */
    private function sendChartSnapshot(array $device, string $tileId): void
    {
        $layout = $this->activeLayout($device['id']);
        $tile = $this->findTileInLayout(is_array($layout) ? $layout : [], $tileId);
        if ($tile === null || (string) ($tile['kind'] ?? '') !== 'chart') {
            http_response_code(404);
            $this->json(['error' => 'chart']);
            return;
        }
        $state = $this->chartStateTile($tile, $tileId, $device['id']);
        $seriesList = is_array($state['seriesAll'] ?? null) ? $state['seriesAll'] : [];
        if ($seriesList === [] && is_array($state['series'] ?? null)) {
            $seriesList = [$state['series']];
        }
        $yesterday = is_array($state['seriesYesterday'] ?? null) ? $state['seriesYesterday'] : [];
        $w = max(80, (int) ($_GET['w'] ?? 320));
        $h = max(60, (int) ($_GET['h'] ?? 180));
        $png = HomeDisplayChartRender::png(
            $w,
            $h,
            $seriesList,
            $yesterday,
            (float) ($state['seriesMin'] ?? 0),
            (float) ($state['seriesMax'] ?? 1),
            HomeDisplayChart::normalizeStyle((string) ($tile['chartStyle'] ?? 'area'))
        );
        if ($png === '') {
            http_response_code(503);
            $this->json(['error' => 'render']);
            return;
        }
        header('Content-Type: image/png');
        header('Cache-Control: no-cache');
        echo $png;
    }

    /** @param array<string, mixed> $layout @return array<string, mixed>|null */
    private function findTileInLayout(array $layout, string $tileId): ?array
    {
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (is_array($tile) && (string) ($tile['tileId'] ?? '') === $tileId) {
                    return $tile;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $tile @param array<string, mixed> $pending @return array<string, mixed> */
    private function energyFlowStateTile(array $tile, string $tileId, array $pending): array
    {
        $unit = trim((string) ($tile['unit'] ?? 'W'));
        $decimals = max(0, min(3, (int) ($tile['decimals'] ?? 0)));
        $read = $this->energyFlowReader();
        $sourceValues = [];
        foreach (HomeDisplayEnergyFlow::sources($tile) as $row) {
            $sourceValues[] = $read($row['variableId']);
        }
        $consumerValues = [];
        foreach (HomeDisplayEnergyFlow::consumers($tile) as $row) {
            $consumerValues[] = $read($row['variableId']);
        }
        $flow = HomeDisplayEnergyFlow::compute($tile, $sourceValues, $consumerValues, $decimals, $unit);
        $quality = $flow['quality'];
        if (isset($pending[$tileId])) {
            $quality = 'pending';
        }
        return [
            'tileId' => $tileId,
            'quality' => $quality,
            'flow' => $flow['flow'],
            'pending' => isset($pending[$tileId]),
        ];
    }

    /** @return callable(int): ?float */
    private function energyFlowReader(): callable
    {
        return function (int $variableId): ?float {
            if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
                return null;
            }
            return $this->energyFlowNumber(GetValue($variableId));
        };
    }

    /** Zahl aus einer IPS-Variable, auch aus Texten wie "1.234,5 W" oder "1234 W". */
    private function energyFlowNumber(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if (is_bool($raw)) {
            return $raw ? 1.0 : 0.0;
        }
        if (!is_string($raw)) {
            return null;
        }
        $text = trim(str_replace(["\xc2\xa0", ' '], '', $raw));
        if ($text === '' || !preg_match('/[+-]?\d[\d.,]*/', $text, $match)) {
            return null;
        }
        $token = $match[0];
        $dot = strrpos($token, '.');
        $comma = strrpos($token, ',');
        if ($dot !== false && $comma !== false) {
            if ($comma > $dot) {
                $token = str_replace('.', '', $token);
                $token = str_replace(',', '.', $token);
            } else {
                $token = str_replace(',', '', $token);
            }
        } elseif ($comma !== false) {
            $token = str_replace(',', '.', $token);
        } elseif ($dot !== false && preg_match('/^[+-]?\d{1,3}(\.\d{3})+$/', $token)) {
            $token = str_replace('.', '', $token);
        }
        return is_numeric($token) ? (float) $token : null;
    }

    /** @param array<string, mixed> $tile */
    private function formatVariable(int $variableId, array $tile): string
    {
        $raw = GetValue($variableId);
        $decimals = max(0, (int) ($tile['decimals'] ?? 0));
        if (is_bool($raw)) {
            $text = $raw ? 'Ein' : 'Aus';
        } elseif (is_int($raw) || is_float($raw)) {
            $text = number_format((float) $raw, $decimals, ',', '');
        } else {
            $text = trim((string) $raw);
        }
        return $this->formatPrefixed($text, $tile);
    }

    /** @param array<string, mixed> $tile */
    private function formatPrefixed(string $text, array $tile): string
    {
        $prefix = trim((string) ($tile['prefix'] ?? ''));
        $suffix = trim((string) ($tile['suffix'] ?? ''));
        if ($suffix === '') {
            $suffix = trim((string) ($tile['unit'] ?? ''));
        }
        if ($prefix !== '') {
            $text = $prefix . (str_ends_with($prefix, ' ') ? '' : ' ') . $text;
        }
        if ($suffix !== '') {
            $text = $text . (str_starts_with($suffix, ' ') || str_starts_with($suffix, '°') ? '' : ' ') . $suffix;
        }
        return $text;
    }

    /**
     * Eigenes Hilfsskript je Lampe. Dasselbe Skript nimmt keinen zweiten Start an, solange die vorige Lampe noch schaltet.
     */
    private function sceneRunnerId(int $slot): int
    {
        $ident = 'SceneRun' . $slot;
        $legacy = $slot === 0 ? 'SceneRunner' : '';
        $scriptId = 0;
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $object = IPS_GetObject($child);
            $objectIdent = (string) ($object['ObjectIdent'] ?? '');
            if ($objectIdent === $ident || ($legacy !== '' && $objectIdent === $legacy)) {
                $scriptId = (int) $child;
                if ($objectIdent !== $ident) {
                    IPS_SetIdent($scriptId, $ident);
                }
                break;
            }
        }
        $source = <<<'PHP'
<?php
$delay = (int) ($_IPS['delayMs'] ?? 0);
if ($delay > 0) {
    usleep(min($delay, 10000) * 1000);
}
try {
    $variableId = (int) ($_IPS['variableId'] ?? 0);
    $encoded = (string) ($_IPS['valueJson'] ?? 'null');
    $value = json_decode($encoded);
    if ($variableId <= 0 || ($value === null && $encoded !== 'null')) {
        return;
    }
    $actionId = (int) ($_IPS['actionId'] ?? 0);
    $started = $actionId > 0 && IPS_ScriptExists($actionId) && IPS_RunScriptEx($actionId, [
        'VARIABLE' => $variableId,
        'VALUE' => $value,
        'SENDER' => 'RequestAction',
    ]);
    if (!$started) {
        RequestAction($variableId, $value);
    }
    $colorId = (int) ($_IPS['colorVariableId'] ?? 0);
    $colorActionId = (int) ($_IPS['colorActionId'] ?? 0);
    if ($colorId > 0) {
        $colorValue = (int) ($_IPS['colorValue'] ?? 0);
        $colorStarted = $colorActionId > 0 && IPS_ScriptExists($colorActionId) && IPS_RunScriptEx($colorActionId, [
            'VARIABLE' => $colorId,
            'VALUE' => $colorValue,
            'SENDER' => 'RequestAction',
        ]);
        if (!$colorStarted) {
            RequestAction($colorId, $colorValue);
        }
    }
    $onId = (int) ($_IPS['onVariableId'] ?? 0);
    if ($onId > 0) {
        $onValue = json_decode((string) ($_IPS['onValueJson'] ?? 'true'));
        $onActionId = (int) ($_IPS['onActionId'] ?? 0);
        $onStarted = $onActionId > 0 && IPS_ScriptExists($onActionId) && IPS_RunScriptEx($onActionId, [
            'VARIABLE' => $onId,
            'VALUE' => $onValue,
            'SENDER' => 'RequestAction',
        ]);
        if (!$onStarted) {
            RequestAction($onId, $onValue);
        }
    }
} catch (Throwable $error) {
    IPS_LogMessage('HomeDisplay', 'Szene: ' . $error->getMessage());
}
PHP;
        if ($scriptId === 0) {
            $scriptId = IPS_CreateScript(0);
            IPS_SetParent($scriptId, $this->InstanceID);
            IPS_SetIdent($scriptId, $ident);
            IPS_SetName($scriptId, 'Szenenlauf ' . ($slot + 1));
            IPS_SetHidden($scriptId, true);
        }
        $current = str_replace("\r\n", "\n", IPS_GetScriptContent($scriptId));
        if ($current !== str_replace("\r\n", "\n", $source)) {
            IPS_SetScriptContent($scriptId, $source);
        }
        return $scriptId;
    }

    /** @param array<string, mixed> $variable */
    private function sceneActionId(array $variable): int
    {
        $actionId = (int) ($variable['VariableCustomAction'] ?? 0);
        if ($actionId <= 0) {
            $actionId = (int) ($variable['VariableAction'] ?? 0);
        }
        return $actionId;
    }

    /**
     * Dimmer, der aus ist (Wert 0), bekommt zuerst 0 und danach den Zielwert.
     * So geht die Lampe von dunkel auf den Zielwert, nicht kurz auf 100 %.
     */
    private function writePanelValue(int $variableId, mixed $value, bool $brightness): void
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return;
        }
        if ($brightness && is_numeric($value) && (float) $value > 0) {
            $current = GetValue($variableId);
            if (is_numeric($current) && (float) $current == 0.0) {
                RequestAction($variableId, is_int($value) ? 0 : 0.0);
            }
        }
        RequestAction($variableId, $value);
    }

    /** @param array{id: int, token: string} $device @param array<string, mixed> $body @param array<string, mixed>|null $tileOverride Nur für SimulateAction (Editor/Prüfung). */
    private function performAction(array $device, array $body, ?array $tileOverride = null): array
    {
        $runtime = $this->runtime();
        $key = (string) $device['id'];
        $entry = is_array($runtime[$key] ?? null) ? $runtime[$key] : [];
        $seen = is_array($entry['requests'] ?? null) ? $entry['requests'] : [];
        $recent = is_array($entry['recent'] ?? null) ? $entry['recent'] : [];
        $tileId = trim((string) ($body['tileId'] ?? ''));
        if ($tileOverride !== null) {
            $tile = $tileOverride;
        } else {
            $tile = $tileId === '' ? null : $this->findTile($device['id'], $tileId);
        }
        $decision = HomeDisplayPanelActionGuard::authorize($tile, $body, $seen, $recent, time());
        if ($decision['duplicate']) {
            return ['ok' => true, 'duplicate' => true];
        }
        if (isset($decision['steps']) && is_array($decision['steps'])) {
            // Skripte zuerst anlegen, danach alle Lampen starten. Ein gemeinsames Skript würde den nächsten Start zurückhalten.
            $launches = [];
            foreach (array_values($decision['steps']) as $slot => $step) {
                $variableId = (int) $step['variableId'];
                $params = [
                    'variableId' => $variableId,
                    'valueJson' => json_encode($step['value']),
                    'delayMs' => (int) ($step['delayMs'] ?? 0),
                    'actionId' => $this->sceneActionId(IPS_GetVariable($variableId)),
                    'colorVariableId' => (int) ($step['colorVariableId'] ?? 0),
                    'colorValue' => (int) ($step['colorValue'] ?? 0),
                    'colorActionId' => 0,
                    'onVariableId' => 0,
                    'onValueJson' => 'true',
                    'onActionId' => 0,
                ];
                if ($params['colorVariableId'] > 0 && IPS_VariableExists($params['colorVariableId'])) {
                    $params['colorActionId'] = $this->sceneActionId(IPS_GetVariable($params['colorVariableId']));
                }
                // Nur wenn der Haken "Zusätzlich Ein senden" gesetzt ist: nach dem Wert noch Ein an die Schalt-Variable.
                $onId = (int) ($step['onVariableId'] ?? 0);
                if ($onId > 0 && IPS_VariableExists($onId)) {
                    $onVariable = IPS_GetVariable($onId);
                    $onType = (int) ($onVariable['VariableType'] ?? 0);
                    $params['onVariableId'] = $onId;
                    $params['onValueJson'] = json_encode($onType === 1 ? 1 : ($onType === 2 ? 1.0 : true));
                    $params['onActionId'] = $this->sceneActionId($onVariable);
                }
                $launches[] = [$this->sceneRunnerId($slot), $params, $variableId];
            }
            foreach ($launches as [$runner, $params, $variableId]) {
                if (!IPS_RunScriptEx($runner, $params)) {
                    IPS_LogMessage('HomeDisplay', 'Szene: Lampe ' . $variableId . ' wurde nicht gestartet');
                }
            }
        } else {
            $kind = is_array($tile) ? (string) ($tile['actionKind'] ?? 'switch') : 'switch';
            $this->writePanelValue((int) $decision['variableId'], $decision['value'], $kind === 'dim');
        }
        $runtime[$key] = HomeDisplayPanelActionGuard::remember($entry, trim((string) $body['requestId']), $tileId, time());
        $this->saveRuntime($runtime);
        return ['ok' => true];
    }

    /** @return array<string, mixed>|null */
    private function findTile(int $instanceId, string $tileId): ?array
    {
        $layout = $this->activeLayout($instanceId);
        if (!is_array($layout)) {
            return null;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            foreach ($page['tiles'] ?? [] as $tile) {
                if (is_array($tile) && (string) ($tile['tileId'] ?? '') === $tileId) {
                    return $tile;
                }
            }
        }
        return null;
    }

    /** @param array{id: int, token: string} $device @param array<string, mixed> $body */
    private function rememberHealth(array $device, array $body): void
    {
        $version = (string) ($body['firmware'] ?? '');
        $this->rememberDeviceReport($device['id'], $body);
        $parts = ['Programm ' . $version];
        if (isset($body['rssi']) && (int) $body['rssi'] !== 0) {
            $parts[] = 'WLAN ' . (int) $body['rssi'] . ' dBm';
        }
        if (isset($body['uptime'])) {
            $parts[] = 'Laufzeit ' . $this->durationLabel((int) $body['uptime']);
        }
        if (!empty($body['available']) && (string) $body['available'] !== $version) {
            $parts[] = 'verfügbar ' . (string) $body['available'];
        }
        if (isset($body['progress']) && (int) $body['progress'] > 0 && (int) $body['progress'] < 100) {
            $parts[] = 'Fortschritt ' . (int) $body['progress'] . '%';
        }
        if (!empty($body['updateError'])) {
            $parts[] = 'Aktualisierung: ' . (string) $body['updateError'];
        }
        if (!empty($body['rollback'])) {
            $parts[] = 'Rollback: ' . (string) $body['rollback'];
        }
        $runtime = $this->runtime();
        $runtime[(string) $device['id']]['pending'] = [];
        $runtime[(string) $device['id']]['lastCheck'] = time();
        $command = $runtime[(string) $device['id']]['command'] ?? null;
        if (is_array($command)) {
            $commandAt = (int) ($command['at'] ?? 0);
            $uptime = isset($body['uptime']) ? (int) $body['uptime'] : -1;
            $name = (string) ($command['name'] ?? '');
            // Restart nach erfolgreichem Boot wieder entfernen, sonst bleibt er im Manifest.
            $restartDone = $name === 'restart' && $uptime >= 0 && $uptime < 180 && $commandAt > 0 && $commandAt <= time() - $uptime;
            $expired = $commandAt > 0 && $commandAt < time() - 600;
            if ($restartDone || $expired) {
                unset($runtime[(string) $device['id']]['command']);
            }
        }
        $this->saveRuntime($runtime);
        $this->offerUpdateOnBoot($device, $body);
        $status = implode(', ', $parts);
        if ((int) $device['id'] === $this->InstanceID) {
            $this->SetValue('PanelStatus', $status);
        } elseif (function_exists('HDISP_SetPanelStatus')) {
            HDISP_SetPanelStatus((int) $device['id'], $status);
        }
    }

    private function durationLabel(int $seconds): string
    {
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' h';
        }
        return intdiv($seconds, 86400) . ' d ' . intdiv($seconds % 86400, 3600) . ' h';
    }

    /** Befehl für das Panel hinterlegen; das Panel holt ihn mit dem nächsten Manifest ab und führt ihn genau einmal aus. */
    private function queueCommand(string $name): string
    {
        $runtime = $this->runtime();
        $key = (string) $this->InstanceID;
        $runtime[$key]['command'] = ['id' => bin2hex(random_bytes(6)), 'name' => $name, 'at' => time()];
        $runtime[$key]['seq'] = (int) ($runtime[$key]['seq'] ?? 0) + 1;
        $this->saveRuntime($runtime);
        $lastCheck = (int) ($runtime[$key]['lastCheck'] ?? 0);
        if ($lastCheck === 0 || $lastCheck < time() - 1800) {
            return 'Befehl hinterlegt. Die Anzeige hat sich zuletzt ' . ($lastCheck === 0 ? 'noch nie' : 'vor ' . $this->durationLabel(time() - $lastCheck)) . ' gemeldet.';
        }
        return 'Befehl hinterlegt. Die Anzeige übernimmt ihn beim nächsten Abruf (spätestens in 16 Minuten).';
    }

    public function RestartPanel(): string
    {
        return $this->queueCommand('restart');
    }

    public function ShowTestPattern(bool $On): string
    {
        return $this->queueCommand($On ? 'testPattern' : 'testPatternOff');
    }

    public function Resynchronize(): string
    {
        return $this->queueCommand('resync');
    }

    /**
     * Frischer Neustart und neuere signierte Firmware: Befehl „update“, damit auch ältere Programme
     * sofort laden und nicht auf das Wartungsfenster warten. Höchstens alle zwei Minuten.
     *
     * @param array{id: int, token: string} $device
     * @param array<string, mixed> $body
     */
    private function offerUpdateOnBoot(array $device, array $body): void
    {
        $uptime = isset($body['uptime']) ? (int) $body['uptime'] : -1;
        if ($uptime < 0 || $uptime >= 180) {
            return;
        }
        $progress = isset($body['progress']) ? (int) $body['progress'] : 0;
        if ($progress > 0 && $progress < 100) {
            return;
        }
        if (!$this->firmwareAuto((int) $device['id'])) {
            return;
        }
        $firmware = $this->firmwareDescriptor((int) $device['id']);
        $installed = (string) ($body['firmware'] ?? '');
        if ($firmware['signature'] === '' || $installed === '' || version_compare($firmware['version'], $installed, '<=')) {
            return;
        }
        $runtime = $this->runtime();
        $key = (string) $device['id'];
        $command = $runtime[$key]['command'] ?? null;
        if (is_array($command)) {
            $name = (string) ($command['name'] ?? '');
            $at = (int) ($command['at'] ?? 0);
            if ($name === 'update' && $at > time() - 120) {
                return;
            }
            if ($name !== 'update' && $name !== '' && $at > time() - 600) {
                return;
            }
        }
        $runtime[$key]['command'] = ['id' => bin2hex(random_bytes(6)), 'name' => 'update', 'at' => time()];
        $runtime[$key]['seq'] = (int) ($runtime[$key]['seq'] ?? 0) + 1;
        $this->saveRuntime($runtime);
    }

    /** Die Anzeige lädt das bereitgestellte Programm sofort statt im Wartungsfenster. */
    public function UpdateFirmware(): string
    {
        $firmware = $this->firmwareDescriptor($this->InstanceID);
        if (!$firmware['available'] || $firmware['signature'] === '') {
            return 'Kein passendes Programm bereitgestellt. In der Verwaltung unter „Firmware“ ein Programm hochladen oder das Modul aktualisieren.';
        }
        $installed = (string) ($this->runtime()[(string) $this->InstanceID]['firmware'] ?? '');
        if ($installed !== '' && version_compare($installed, $firmware['version'], '>=')) {
            return 'Die Anzeige hat bereits Programm ' . $installed . ' (bereitgestellt: ' . $firmware['version'] . ').';
        }
        return $this->queueCommand('update');
    }

    private function firmwareSummary(): string
    {
        $firmware = $this->firmwareDescriptor($this->InstanceID);
        $installed = (string) ($this->runtime()[(string) $this->InstanceID]['firmware'] ?? '');
        $offered = $firmware['available'] && $firmware['signature'] !== '' ? $firmware['version'] : 'keins';
        return 'Programm installiert: ' . ($installed !== '' ? $installed : 'unbekannt') . ' · bereitgestellt: ' . $offered
            . '. Programme und Prüfintervall stehen in der Verwaltung unter „Firmware“.';
    }

    /** Stand des Programms für die Verwaltung: installierte und angebotene Version, automatische Aktualisierung. */
    public function FirmwareStatus(): string
    {
        $profile = (string) $this->ReadPropertyString('DisplayProfile');
        $ota = !str_starts_with($profile, 'firebeetle-epd-');
        $runtime = $this->runtime()[(string) $this->InstanceID] ?? [];
        $firmware = $ota ? $this->firmwareDescriptor($this->InstanceID) : ['version' => '', 'available' => false];
        $command = is_array($runtime['command'] ?? null) ? (string) ($runtime['command']['name'] ?? '') : '';
        return $this->encode([
            'ok' => true,
            'ota' => $ota,
            'installed' => (string) ($runtime['firmware'] ?? ''),
            'offered' => $firmware['available'] ? (string) $firmware['version'] : '',
            'auto' => $this->ReadPropertyBoolean('FirmwareAutoUpdate'),
            'updatePending' => $command === 'update',
            'lastCheck' => (int) ($runtime['lastCheck'] ?? 0),
        ]);
    }

    /** Zeigt dem Panel 30 Minuten lang den aktuellen Entwurf der zugewiesenen Ansicht, auch wenn er noch nicht veröffentlicht ist. */
    public function SendPreview(): string
    {
        $layoutId = $this->ReadPropertyString('LayoutId');
        $draft = HomeDisplayCatalogStore::find(HomeDisplayCatalogStore::load(), 'layouts', $layoutId);
        if (!is_array($draft)) {
            return 'Für die Vorschau zuerst eine Ansicht in der Instanz wählen.';
        }
        try {
            HomeDisplayCatalogStore::validateLayout($draft, false);
        } catch (Throwable $e) {
            return 'Der Entwurf ist nicht gültig: ' . $e->getMessage();
        }
        $runtime = $this->runtime();
        $key = (string) $this->InstanceID;
        $runtime[$key]['preview'] = ['layoutId' => $layoutId, 'until' => time() + 1800];
        $this->saveRuntime($runtime);
        $this->subscribeLayoutVariables();
        return $this->queueCommand('resync') . ' Die Vorschau gilt 30 Minuten.';
    }

    public function TestConnection(): string
    {
        $runtime = $this->runtime();
        $entry = $runtime[(string) $this->InstanceID] ?? [];
        $entry = is_array($entry) ? $entry : [];
        if ($this->ReadPropertyString('DeviceToken') === '') {
            return 'Die Anzeige ist nicht gekoppelt. Kopplungscode von der Anzeige eintragen.';
        }
        $lastCheck = (int) ($entry['lastCheck'] ?? 0);
        if ($lastCheck === 0) {
            $url = (string) $this->GetValue('AdapterUrl');
            if ($url === '') {
                return 'Die Anzeige hat sich noch nicht gemeldet. Es gibt keinen Dienst: Instanz „Hausanzeige Verwaltung“ anlegen und aktivieren.';
            }
            return 'Die Anzeige hat sich noch nicht gemeldet. Dienstadresse ' . $url . ' an der Anzeige prüfen.';
        }
        $lines = [
            'Letzte Meldung vor ' . $this->durationLabel(time() - $lastCheck) . ($lastCheck > time() - 120 ? ' (verbunden)' : ' (keine aktuelle Verbindung)'),
            'Programm ' . (string) ($entry['firmware'] ?? '?'),
        ];
        if (isset($entry['rssi'])) {
            $lines[] = 'WLAN ' . (int) $entry['rssi'] . ' dBm';
        }
        if (isset($entry['heap'])) {
            $lines[] = 'Freier Speicher ' . intdiv((int) $entry['heap'], 1024) . ' KB (Minimum ' . intdiv((int) ($entry['minHeap'] ?? 0), 1024) . ' KB)';
        }
        if (isset($entry['uptime'])) {
            $lines[] = 'Laufzeit ' . $this->durationLabel((int) $entry['uptime']) . ', Reset-Grund ' . $this->resetReasonLabel((int) ($entry['resetReason'] ?? 0));
        }
        if (isset($entry['dataAge'])) {
            $lines[] = 'Datenalter an der Anzeige ' . (int) $entry['dataAge'] . ' s, Fehlversuche ' . (int) ($entry['failures'] ?? 0);
        }
        if (!empty($entry['updateError'])) {
            $lines[] = 'Aktualisierung: ' . (string) $entry['updateError'];
        }
        if (!empty($entry['rollback'])) {
            $lines[] = 'Rollback: ' . (string) $entry['rollback'];
        }
        foreach ($this->offWindowLines($entry) as $line) {
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * Ausschaltfenster: Soll laut Ansicht und, sobald die Anzeige es meldet, ihr Ist-Zustand.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function offWindowLines(array $entry): array
    {
        $lines = [];
        $behavior = $this->displayBehavior($this->InstanceID);
        $from = (string) $behavior['backlightOffFrom'];
        $to = (string) $behavior['backlightOffTo'];
        $art = (string) $behavior['offMode'] === 'display' ? 'Display aus' : 'Hintergrundbeleuchtung aus';
        $lines[] = $from === $to
            ? 'Ausschaltfenster laut Ansicht: keines (gleiche Uhrzeit ' . $from . ')'
            : 'Ausschaltfenster laut Ansicht: ' . $from . ' bis ' . $to . ', ' . $art . ' (Uhrzeit am Server ' . date('H:i') . ')';
        if (isset($entry['light'])) {
            $report = 'An der Anzeige: Beleuchtung ' . ((int) $entry['light'] === 1 ? 'an' : 'aus')
                . ', Zeitplan ' . ((int) ($entry['sched'] ?? 0) === 1 ? 'angekommen' : 'FEHLT')
                . ', ' . (string) ($entry['offFrom'] ?? '?') . ' bis ' . (string) ($entry['offTo'] ?? '?')
                . ', Uhr ' . (string) ($entry['clock'] ?? '?') . ((int) ($entry['timeSet'] ?? 0) === 1 ? '' : ' (Zeit noch nicht gesetzt)')
                . ', im Fenster ' . ((int) ($entry['offWin'] ?? 0) === 1 ? 'ja' : 'nein');
            $lines[] = $report;
        } else {
            $lines[] = 'An der Anzeige: Zustand der Beleuchtung wird erst ab Programm 0.6.88 gemeldet.';
        }
        return $lines;
    }

    private function resetReasonLabel(int $reason): string
    {
        $labels = [1 => 'Einschalten', 3 => 'Software', 4 => 'Panic', 5 => 'Interrupt-Watchdog', 6 => 'Task-Watchdog', 7 => 'Watchdog', 8 => 'Tiefschlaf', 9 => 'Brownout'];
        return $labels[$reason] ?? ('Code ' . $reason);
    }

    public function LayoutTemplate(string $Name, string $DisplayProfile = ''): string
    {
        return $this->encode(HomeDisplayPanelSchema::dashboardLayout($Name !== '' ? $Name : 'Übersicht', $DisplayProfile));
    }

    /** Bildbytes für Live-Vorschau (Editor-Entwurf oder veröffentlichte Ansicht). */
    public function ProbeTileImage(string $TileId, string $TileJson = '', string $Mode = ''): string
    {
        $tile = null;
        if ($TileJson !== '') {
            $decoded = json_decode($TileJson, true);
            if (is_array($decoded)) {
                $tile = $decoded;
            }
        }
        if ($tile === null) {
            $tile = $this->findLayoutTile($this->InstanceID, $TileId);
        }
        if ($tile === null) {
            return $this->encode(['ok' => false, 'error' => 'tile']);
        }
        $payload = $this->probeTileImagePayload($tile);
        if (!empty($payload['ok']) && isset($payload['data'])) {
            $payload = $this->applyProbeImageMode($payload, $Mode, $this->InstanceID, $TileId);
        }
        return $this->encode($payload);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProbeImageMode(array $payload, string $mode, int $instanceId, string $tileId): array
    {
        if ($mode === 'meta' || $mode === 'metaOnly') {
            unset($payload['data']);
            return $payload;
        }
        if ($mode !== 'stream') {
            return $payload;
        }
        $binary = base64_decode((string) ($payload['data'] ?? ''), true);
        unset($payload['data']);
        if (!is_string($binary) || $binary === '') {
            return ['ok' => false, 'error' => 'camera_fetch', 'detail' => 'Bilddaten nach Abruf leer (IPS-Größenlimit?)'];
        }
        $path = HomeDisplayCatalogStore::probeCacheFile($instanceId, $tileId);
        if (file_put_contents($path, $binary, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'camera_fetch', 'detail' => 'Probe-Cache nicht schreibbar'];
        }
        return $payload;
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function probeTileImagePayload(array $tile): array
    {
        $kind = (string) ($tile['kind'] ?? '');
        if ($kind === 'camera') {
            $shot = $this->cameraBinaryForTile($tile);
            if (isset($shot['binary'])) {
                $binary = $shot['binary'];
                return ['ok' => true, 'mime' => $this->guessImageMime($binary), 'data' => base64_encode($binary)];
            }
            $payload = ['ok' => false, 'error' => (string) ($shot['error'] ?? 'camera_fetch')];
            if (!empty($shot['detail'])) {
                $payload['detail'] = (string) $shot['detail'];
            }
            return $payload;
        }
        if ($kind === 'image' && (string) ($tile['imageSource'] ?? 'catalog') === 'media') {
            $binary = HomeDisplayMedia::snapshotMediaBinary($tile);
            if ($binary === null || $binary === '') {
                return ['ok' => false, 'error' => 'media_fetch'];
            }
            return ['ok' => true, 'mime' => $this->guessImageMime($binary), 'data' => base64_encode($binary)];
        }
        return ['ok' => false, 'error' => 'tile'];
    }

    /** @param array<string, mixed> $tile @return array{binary?: string, error?: string, detail?: string} */
    /** @param array<string, mixed> $tile @return array{0: int, 1: int} */
    private function cameraBadgePixels(array $tile): array
    {
        $layout = $this->editorProbeLayout($this->InstanceID) ?? $this->activeLayout($this->InstanceID) ?? [];
        $screenW = 1024;
        $screenH = 600;
        try {
            $profileId = (string) IPS_GetProperty($this->InstanceID, 'DisplayProfile');
            $profile = HomeDisplayPanelSchema::profile($profileId !== '' ? $profileId : HomeDisplayPanelSchema::defaultProfileId());
            $screenW = (int) ($profile['width'] ?? $screenW);
            $screenH = (int) ($profile['height'] ?? $screenH);
        } catch (Throwable $e) {
            unset($e);
        }
        /* Raster der Seite, auf der die Kachel liegt. Ungleiche Anteile werden als Bruchteil der Fläche gerechnet. */
        $tileId = (string) ($tile['tileId'] ?? '');
        $grid = null;
        foreach (($layout['pages'] ?? []) as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach (($page['tiles'] ?? []) as $candidate) {
                if (is_array($candidate) && $tileId !== '' && (string) ($candidate['tileId'] ?? '') === $tileId) {
                    $grid = HomeDisplayPanelSchema::pageGrid($page, $layout);
                    break 2;
                }
            }
        }
        if ($grid === null) {
            $first = is_array($layout['pages'][0] ?? null) ? $layout['pages'][0] : [];
            $grid = HomeDisplayPanelSchema::pageGrid($first, $layout);
        }
        $col = max(0, (int) ($tile['col'] ?? 0));
        $row = max(0, (int) ($tile['row'] ?? 0));
        $colSpan = max(1, (int) ($tile['colSpan'] ?? 1));
        $rowSpan = max(1, (int) ($tile['rowSpan'] ?? 1));
        $spanW = array_sum(array_slice($grid['columnWeights'], $col, $colSpan));
        $spanH = array_sum(array_slice($grid['rowWeights'], $row, $rowSpan));
        $totalW = max(1, array_sum($grid['columnWeights']));
        $totalH = max(1, array_sum($grid['rowWeights']));
        $headerH = $screenH >= 480 ? 68 : 0;
        $fitW = max(16, (int) round($screenW * max(1, $spanW) / $totalW));
        $fitH = max(16, (int) round(($screenH - $headerH) * max(1, $spanH) / $totalH));
        if (($tile['showTitle'] ?? true) === false) {
            return [max(16, $fitW - 8), max(16, $fitH - 8)];
        }
        return [max(16, $fitW - 16), max(16, $fitH - 44)];
    }

    /** @param array<string, mixed> $tile */
    private function scaledCameraBinary(string $binary, array $tile): string
    {
        [$width, $height] = $this->cameraBadgePixels($tile);
        return HomeDisplayMedia::normalizeCameraBinary($binary, $width, $height, $this->cameraFit($tile), $this->cameraJpegQualityFor($tile));
    }

    /** @param array<string, mixed> $tile */
    private function cameraFit(array $tile): string
    {
        return (string) ($tile['cameraFit'] ?? 'cover') === 'contain' ? 'contain' : 'cover';
    }

    /** @param array<string, mixed> $tile */
    private function cameraPace(array $tile): string
    {
        $pace = (string) ($tile['cameraPace'] ?? '');
        if ($pace === 'interval') {
            return 'interval';
        }
        if ($pace === 'live' || $this->cameraLiveUrlFor($tile) !== '') {
            return 'live';
        }
        return 'interval';
    }

    /** @param array<string, mixed> $tile */
    private function cameraIntervalSecFor(array $tile): int
    {
        $value = (int) ($tile['cameraIntervalSec'] ?? 10);
        return max(5, min(300, $value > 0 ? $value : 10));
    }

    /** @param array<string, mixed> $tile */
    private function cameraJpegQualityFor(array $tile): int
    {
        $value = (int) ($tile['cameraJpegQuality'] ?? 80);
        return max(40, min(95, $value > 0 ? $value : 80));
    }

    /** @param array<string, mixed> $tile */
    private function cameraLiveFpsFor(array $tile): int
    {
        $value = (int) ($tile['cameraLiveFps'] ?? 3);
        return max(1, min(5, $value > 0 ? $value : 3));
    }

    /** @param array<string, mixed> $tile */
    private function cameraLiveUrlFor(array $tile): string
    {
        $url = trim((string) ($tile['cameraLiveUrl'] ?? ''));
        if ($url !== '') {
            return $url;
        }
        return 'https://display:Starten01!@172.18.1.120/ISAPI/Streaming/channels/102/picture';
    }

    /** @return list<array<string, mixed>> */
    private function cameraTiles(): array
    {
        $layout = $this->activeLayout($this->InstanceID);
        $tiles = [];
        foreach (is_array($layout) ? ($layout['pages'] ?? []) : [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (is_array($tile) && (string) ($tile['kind'] ?? '') === 'camera') {
                    $tiles[] = $tile;
                }
            }
        }
        return $tiles;
    }

    private function anyCameraLive(): bool
    {
        foreach ($this->cameraTiles() as $tile) {
            if ($this->cameraPace($tile) === 'live' && $this->cameraLiveUrlFor($tile) !== '') {
                return true;
            }
        }
        return false;
    }

    private function fastestLiveFps(): int
    {
        $fps = 0;
        foreach ($this->cameraTiles() as $tile) {
            if ($this->cameraPace($tile) === 'live' && $this->cameraLiveUrlFor($tile) !== '') {
                $fps = max($fps, $this->cameraLiveFpsFor($tile));
            }
        }
        return $fps > 0 ? $fps : 3;
    }

    private function syncCameraTimer(): void
    {
        $ms = 0;
        if ($this->ReadPropertyBoolean('Active')) {
            if ($this->anyCameraLive()) {
                $ms = (int) max(200, (int) round(1000 / $this->fastestLiveFps()));
            } else {
                $ms = 1000;
            }
        }
        $this->SetTimerInterval('RefreshCameraCache', $ms);
    }

    private function notePanelVisible(int $instanceId, bool $visible): void
    {
        $runtime = $this->runtime();
        $key = (string) $instanceId;
        $slot = is_array($runtime[$key] ?? null) ? $runtime[$key] : [];
        $slot['panelVisibleUntil'] = $visible ? time() + 20 : 0;
        $runtime[$key] = $slot;
        $this->saveRuntime($runtime);
    }

    private function panelVisible(): bool
    {
        $runtime = $this->runtime();
        $slot = $runtime[(string) $this->InstanceID] ?? null;
        return is_array($slot) && (int) ($slot['panelVisibleUntil'] ?? 0) >= time();
    }

    public function refreshCameraCache(): void
    {
        if (!$this->panelVisible()) {
            return;
        }
        $layout = $this->activeLayout($this->InstanceID);
        if (!is_array($layout)) {
            return;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (!is_array($tile) || (string) ($tile['kind'] ?? '') !== 'camera') {
                    continue;
                }
                $this->cameraJpegForTile($tile, true);
            }
        }
    }

    /**
     * @param array<string, mixed> $tile
     * @param string $shownCrc CRC32 (hex) des Bildes, das die Anzeige schon zeigt. Dieses Bild gilt nicht als frisch.
     */
    private function cameraJpegForTile(array $tile, bool $allowBuild, string $shownCrc = ''): ?string
    {
        $paths = HomeDisplayCatalogStore::cameraCachePaths($this->InstanceID, (string) ($tile['tileId'] ?? ''));
        $meta = $this->cameraCacheMeta($tile);
        $cached = $this->readFreshCameraCache($paths, $meta, $shownCrc);
        if ($cached !== null) {
            return $cached;
        }
        if (!$allowBuild && is_file($paths['jpeg'])) {
            $stale = file_get_contents($paths['jpeg']);
            return is_string($stale) && $stale !== '' ? $stale : null;
        }
        $lock = fopen($paths['meta'] . '.lock', 'c');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            flock($lock, LOCK_SH);
            $cached = $this->readFreshCameraCache($paths, $meta);
            if ($cached === null && is_file($paths['jpeg'])) {
                $stale = file_get_contents($paths['jpeg']);
                $cached = is_string($stale) && $stale !== '' ? $stale : null;
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            return $cached;
        }
        $cached = $this->readFreshCameraCache($paths, $meta, $shownCrc);
        if ($cached !== null) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return $cached;
        }
        $shot = $this->cameraBinaryForTile($tile);
        $binary = isset($shot['binary']) && is_string($shot['binary']) ? $shot['binary'] : '';
        if ($binary !== '' && HomeDisplayMedia::looksLikeImageBytes($binary)) {
            file_put_contents($paths['jpeg'], $binary, LOCK_EX);
            $meta['at'] = microtime(true);
            file_put_contents($paths['meta'], (string) json_encode($meta), LOCK_EX);
            flock($lock, LOCK_UN);
            fclose($lock);
            return $binary;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->SendDebug('Kamera', 'Umwandlung leer für ' . (string) ($tile['tileId'] ?? '') . ', gespeichertes Vollbild wird nicht gesendet', 0);

        return null;
    }

    /** @param array<string, mixed> $tile @return array<string, mixed> */
    private function cameraCacheMeta(array $tile): array
    {
        [$width, $height] = $this->cameraBadgePixels($tile);
        $pace = $this->cameraPace($tile);
        $src = $pace === 'live' ? $this->cameraLiveUrlFor($tile) : 'grabber';
        return [
            'w' => $width,
            'h' => $height,
            'fit' => $this->cameraFit($tile),
            'quality' => $this->cameraJpegQualityFor($tile),
            'pace' => $pace,
            'fps' => $this->cameraLiveFpsFor($tile),
            'interval' => $this->cameraIntervalSecFor($tile),
            'src' => sprintf('%u', crc32($src)),
        ];
    }

    /** @param array{jpeg: string, meta: string} $paths @param array<string, mixed> $meta */
    private function readFreshCameraCache(array $paths, array $meta, string $shownCrc = ''): ?string
    {
        if (!is_file($paths['jpeg']) || !is_file($paths['meta'])) {
            return null;
        }
        $stored = json_decode((string) file_get_contents($paths['meta']), true);
        if (!is_array($stored)) {
            return null;
        }
        foreach (['w', 'h', 'fit', 'quality', 'pace', 'fps', 'interval', 'src'] as $key) {
            if (($stored[$key] ?? null) != ($meta[$key] ?? null)) {
                return null;
            }
        }
        $age = microtime(true) - (float) ($stored['at'] ?? 0);
        $fps = max(1, (int) ($meta['fps'] ?? 3));
        $limit = ($meta['pace'] ?? '') === 'live' ? (1 / $fps) : max(5, (int) ($meta['interval'] ?? 10));
        if ($age > $limit) {
            return null;
        }
        $binary = file_get_contents($paths['jpeg']);
        if (!is_string($binary) || $binary === '') {
            return null;
        }
        if ($shownCrc !== '' && hash_equals($shownCrc, sprintf('%08x', crc32($binary)))) {
            return null;
        }
        return $binary;
    }

    private function cameraBinaryForTile(array $tile): array
    {
        if ($this->cameraPace($tile) === 'live') {
            $live = $this->cameraLiveUrlFor($tile);
            if ($live !== '') {
                $binary = $this->fetchRemoteBinary($live);
                if ($binary !== null && $binary !== '' && HomeDisplayMedia::looksLikeImageBytes($binary)) {
                    return ['binary' => $this->scaledCameraBinary($binary, $tile)];
                }
                return ['error' => 'camera_fetch', 'detail' => 'Livebild der Kamera nicht erreichbar'];
            }
        }
        $streamErr = HomeDisplayMedia::cameraStreamBindingError($tile);
        if ($streamErr !== null) {
            return ['error' => 'camera_fetch', 'detail' => $streamErr];
        }
        [$badgeW, $badgeH] = $this->cameraBadgePixels($tile);
        $binary = HomeDisplayMedia::fetchCameraBinary($tile, $badgeW, $badgeH, $this->cameraFit($tile), $this->cameraJpegQualityFor($tile));
        if ($binary !== null && $binary !== '') {
            return ['binary' => $binary];
        }
        $raw = HomeDisplayMedia::cameraImageUrl($tile);
        if ($raw === '') {
            $mediaId = HomeDisplayMedia::resolveImageMediaId($tile);
            if ($mediaId > 0) {
                return [
                    'error' => 'camera_fetch',
                    'detail' => HomeDisplayMedia::snapshotUpdateHint($tile),
                ];
            }
            return ['error' => 'camera', 'detail' => 'Variable leer oder Medien-ID ungültig (ONVIF: Medienobjekt Image unter Grabber-Instanz wählen)'];
        }
        if (HomeDisplayMedia::looksLikeVideoStreamSource($raw)) {
            return [
                'error' => 'camera_fetch',
                'detail' => 'RTSP/H.265-URL – ONVIF Image Grabber (JPEG) als Medienquelle wählen, nicht ONVIF Media Stream.',
            ];
        }
        if (preg_match('#^https?://#i', $raw)) {
            $binary = $this->fetchRemoteBinary($raw);
            if ($binary !== null && $binary !== '' && HomeDisplayMedia::looksLikeImageBytes($binary)) {
                return ['binary' => $this->scaledCameraBinary($binary, $tile)];
            }
            if ($binary !== null && $binary !== '') {
                return [
                    'error' => 'camera_fetch',
                    'detail' => 'Antwort ist kein JPEG/PNG (evtl. H.265-Stream) – Image Grabber Medienobjekt Image verwenden.',
                ];
            }
            $host = parse_url($raw, PHP_URL_HOST);
            $prefix = is_string($host) && $host !== '' ? $host . ' – ' : '';
            $detail = $prefix . ($this->lastFetchHint !== '' ? $this->lastFetchHint : 'URL von Symcon aus nicht abrufbar');
            return ['error' => 'camera_fetch', 'detail' => $detail];
        }
        $binary = HomeDisplayMedia::readBinaryFromPath($raw);
        if ($binary !== null && $binary !== '' && HomeDisplayMedia::looksLikeImageBytes($binary)) {
            return ['binary' => $this->scaledCameraBinary($binary, $tile)];
        }
        $mediaId = HomeDisplayMedia::mediaIdFromFileRef($raw);
        if ($mediaId > 0) {
            HomeDisplayMedia::refreshCameraTile($tile);
            $binary = HomeDisplayMedia::mediaBytesWithRetry($mediaId);
            if ($binary !== null && $binary !== '' && HomeDisplayMedia::looksLikeImageBytes($binary)) {
                return ['binary' => $this->scaledCameraBinary($binary, $tile)];
            }
            if (HomeDisplayMedia::isStreamMediaId($mediaId)) {
                return [
                    'error' => 'camera_fetch',
                    'detail' => 'Medienobjekt ist ein Video-Stream (H.265/RTSP), kein JPEG – ONVIF Image Grabber „Image“ wählen.',
                ];
            }
        }
        $hint = preg_match('#ONVIF_#i', $raw)
            ? ' ONVIF: Datei oft nur im RAM – Medienobjekt Image unter Image Grabber verknüpfen, Quelle „Medien“, ONVIF_UpdateImage testen.'
            : '';
        return ['error' => 'camera_fetch', 'detail' => 'Pfad/Datei nicht lesbar oder leer: ' . substr($raw, 0, 80) . '.' . $hint];
    }

    /** @return array<string, mixed> */
    private function runtime(): array
    {
        $path = dirname(HomeDisplayCatalogStore::path()) . DIRECTORY_SEPARATOR . 'runtime.json';
        // Parallel läuft gerade ein Schreibvorgang: kurz warten, sonst würde die Laufzeit leer gelesen und beim
        // nächsten Speichern (Health, Befehl) ginge der Befehl „update“ und alle Anzeigen verloren.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (!is_file($path)) {
                return [];
            }
            $raw = @file_get_contents($path);
            if ($raw !== false && $raw !== '') {
                $data = json_decode($raw, true);
                if (is_array($data)) {
                    return $data;
                }
            }
            usleep(20000);
        }
        return [];
    }

    /** @param array<string, mixed> $runtime */
    private function saveRuntime(array $runtime): void
    {
        $path = dirname(HomeDisplayCatalogStore::path()) . DIRECTORY_SEPARATOR . 'runtime.json';
        $json = json_encode($runtime, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        // Erst vollständig in eine eigene Datei schreiben, dann ersetzen: Parallele Anfragen lesen so nie eine
        // leere oder halb geschriebene Datei (vorher wurde die Datei direkt überschrieben).
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temp, $json, LOCK_EX) === false) {
            return;
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rename($temp, $path)) {
                return;
            }
            usleep(20000);
        }
        @unlink($temp);
        file_put_contents($path, $json, LOCK_EX);
    }

    /** @return array<string, mixed>|null */
    private function assigned(int $instanceId, string $bucket, string $property): ?array
    {
        $catalog = HomeDisplayCatalogStore::load();
        $id = (string) IPS_GetProperty($instanceId, $property);
        $item = HomeDisplayCatalogStore::find($catalog, $bucket, $id);
        if ($item === null || empty($item['published'])) {
            return null;
        }
        return $item;
    }

    /** @param mixed $value */
    private function hash($value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', $json === false ? '' : $json);
    }

    /** @return array{version: string, sha256: string, signature: string, available: bool, path: string, target: string} */
    private function firmwareDescriptor(int $instanceId = 0): array
    {
        $profile = $instanceId > 0 ? (string) IPS_GetProperty($instanceId, 'DisplayProfile') : '';
        $firebeetle = $profile !== '' && str_starts_with($profile, 'firebeetle-epd-');
        if ($firebeetle) {
            $versionFile = __DIR__ . '/firmware-firebeetle/VERSION';
            $path = __DIR__ . '/firmware-firebeetle/build/firmware.bin';
            $version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';
            $available = is_file($path);
            return [
                'version' => $version !== '' ? $version : '0.1.0',
                'sha256' => $available ? hash_file('sha256', $path) : '',
                'signature' => '',
                'available' => $available,
                'path' => $path,
                'target' => 'firebeetle',
            ];
        }
        $installed = $instanceId > 0 ? (string) ($this->runtime()[(string) $instanceId]['firmware'] ?? '') : '';
        $release = HomeDisplayFirmwareStore::pick($installed);
        if ($release === null) {
            return ['version' => '', 'sha256' => '', 'signature' => '', 'available' => false, 'path' => '', 'target' => 'waveshare'];
        }
        return [
            'version' => (string) $release['version'],
            'sha256' => (string) $release['sha256'],
            'signature' => (string) $release['signature'],
            'available' => true,
            'path' => (string) $release['path'],
            'target' => 'waveshare',
        ];
    }

    /** Ob diese Anzeige neue Programme von selbst übernimmt. Ohne Einstellung gilt: ja. */
    private function firmwareAuto(int $instanceId): bool
    {
        try {
            return (bool) IPS_GetProperty($instanceId, 'FirmwareAutoUpdate');
        } catch (Throwable $e) {
            return true;
        }
    }

    /** @param array{id: int, token: string} $device */
    private function sendCameraSnapshot(array $device, string $tileId): void
    {
        $tile = $this->findLayoutTile($device['id'], $tileId);
        if ($tile !== null && (string) ($tile['kind'] ?? '') === 'camera') {
            $shown = strtolower(trim((string) ($_SERVER['HTTP_X_HOMEDISPLAY_FRAME'] ?? '')));
            $shown = preg_match('/^[0-9a-f]{8}$/', $shown) === 1 ? $shown : '';
            $binary = $this->cameraJpegForTile($tile, true, $shown);
            if ($binary !== null && $binary !== '') {
                header('Content-Type: image/jpeg');
                header('Cache-Control: no-store');
                header('Content-Length: ' . strlen($binary));
                echo $binary;
                return;
            }
            http_response_code(502);
            $this->json(['error' => 'camera_fetch']);
            return;
        }
        $url = $this->cameraUrlForTile($device['id'], $tileId);
        if ($url === '') {
            http_response_code(404);
            $this->json(['error' => 'camera']);
            return;
        }
        $binary = preg_match('#^https?://#i', $url) ? $this->fetchRemoteBinary($url) : HomeDisplayMedia::readBinaryFromPath($url);
        if ($binary === null || $binary === '') {
            http_response_code(502);
            $this->json(['error' => 'camera_fetch']);
            return;
        }
        header('Content-Type: ' . $this->guessImageMime($binary));
        header('Cache-Control: no-store');
        echo $binary;
    }

    /** @param array{id: int, token: string} $device */
    private function sendMediaSnapshot(array $device, string $tileId): void
    {
        $variableId = $this->mediaVariableForTile($device['id'], $tileId);
        if ($variableId <= 0) {
            http_response_code(404);
            $this->json(['error' => 'media']);
            return;
        }
        $tile = $this->findLayoutTile($device['id'], $tileId);
        $binary = $tile !== null ? HomeDisplayMedia::snapshotMediaBinary($tile) : null;
        if (($binary === null || $binary === '') && $variableId > 0) {
            $binary = HomeDisplayMedia::variableMediaBytes($variableId);
        }
        if ($binary === null || $binary === '') {
            http_response_code(502);
            $this->json(['error' => 'media_fetch']);
            return;
        }
        header('Content-Type: ' . $this->guessImageMime($binary));
        header('Cache-Control: no-store');
        echo $binary;
    }

    private function mediaVariableForTile(int $instanceId, string $tileId): int
    {
        $layout = $this->activeLayout($instanceId);
        if ($layout === null) {
            return 0;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (!is_array($tile) || (string) ($tile['kind'] ?? '') !== 'image') {
                    continue;
                }
                if ((string) ($tile['imageSource'] ?? 'catalog') !== 'media') {
                    continue;
                }
                if ((string) ($tile['tileId'] ?? '') !== $tileId) {
                    continue;
                }
                return (int) ($tile['variableId'] ?? 0);
            }
        }
        return 0;
    }

    private function cameraUrlForTile(int $instanceId, string $tileId): string
    {
        $tile = $this->findLayoutTile($instanceId, $tileId);
        if ($tile === null || (string) ($tile['kind'] ?? '') !== 'camera') {
            return '';
        }
        return HomeDisplayMedia::cameraImageUrl($tile);
    }

    /** @return array<string, mixed>|null */
    private function findLayoutTile(int $instanceId, string $tileId): ?array
    {
        $layout = $this->editorProbeLayout($instanceId) ?? $this->activeLayout($instanceId);
        if ($layout === null) {
            return null;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (!is_array($tile) || (string) ($tile['tileId'] ?? '') !== $tileId) {
                    continue;
                }
                return $tile;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    private function editorProbeLayout(int $instanceId): ?array
    {
        $runtime = $this->runtime();
        $entry = $runtime[(string) $instanceId]['editorProbe'] ?? null;
        if (!is_array($entry) || (int) ($entry['until'] ?? 0) < time()) {
            return null;
        }
        $layout = $entry['layout'] ?? null;
        return is_array($layout) ? $layout : null;
    }

    private function fetchRemoteBinary(string $url): ?string
    {
        $this->lastFetchHint = '';
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            $this->lastFetchHint = 'Keine http(s)-Adresse';
            return null;
        }
        $sslOrder = $this->isPrivateFetchHost($url) ? [false, true] : [true, false];
        foreach ([false, true] as $lenient) {
            foreach ($sslOrder as $verifySsl) {
                $binary = $this->fetchRemoteBinaryAttempt($url, $verifySsl, $lenient);
                if ($binary !== null) {
                    return $binary;
                }
            }
        }
        if ($this->lastFetchHint === '') {
            $this->lastFetchHint = 'Antwort ist kein Bild oder HTTP-Fehler';
        }
        return null;
    }

    /** @return array{url: string, userPwd: string} */
    private function normalizeFetchUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return ['url' => $url, 'userPwd' => ''];
        }
        if (empty($parts['user'])) {
            return ['url' => $url, 'userPwd' => ''];
        }
        $userPwd = (string) $parts['user'];
        if (isset($parts['pass'])) {
            $userPwd .= ':' . (string) $parts['pass'];
        }
        $scheme = (string) ($parts['scheme'] ?? 'http');
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?' . (string) $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . (string) $parts['fragment'] : '';
        $clean = $scheme . '://' . (string) $parts['host'] . $port . $path . $query . $fragment;
        return ['url' => $clean, 'userPwd' => $userPwd];
    }

    private function isPrivateFetchHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        if (strcasecmp($host, 'localhost') === 0) {
            return true;
        }
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $long = ip2long($host);
        if ($long === false) {
            return false;
        }
        $private = (
            ($long & 0xFF000000) === 0x0A000000
            || ($long & 0xFFF00000) === 0xAC100000
            || ($long & 0xFFFF0000) === 0xC0A80000
            || ($long & 0xFF000000) === 0x7F000000
        );
        return $private;
    }

    private function fetchRemoteBinaryAttempt(string $url, bool $verifySsl, bool $lenient): ?string
    {
        $normalized = $this->normalizeFetchUrl($url);
        if (function_exists('curl_init')) {
            $ch = curl_init($normalized['url']);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 5,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_SSL_VERIFYPEER => $verifySsl,
                    CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                    CURLOPT_USERAGENT => 'HomeDisplay/1.0',
                ];
                if ($normalized['userPwd'] !== '') {
                    $opts[CURLOPT_USERPWD] = $normalized['userPwd'];
                    $opts[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
                }
                curl_setopt_array($ch, $opts);
                $binary = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                $err = curl_error($ch);
                curl_close($ch);
                if (!is_string($binary) || $binary === '') {
                    if ($err !== '') {
                        $this->lastFetchHint = $err;
                    }
                    return null;
                }
                if ($code < 200 || $code >= 300) {
                    $this->lastFetchHint = 'HTTP ' . $code;
                    return null;
                }
                if ($this->acceptImageBinary($binary, $lenient) || ($contentType !== '' && preg_match('#^image/#i', $contentType) === 1)) {
                    return $binary;
                }
                $this->lastFetchHint = 'Antwort ist kein Bild (HTTP ' . $code . ')';
                return null;
            }
        }
        $headers = "User-Agent: HomeDisplay/1.0\r\n";
        if ($normalized['userPwd'] !== '') {
            $headers .= 'Authorization: Basic ' . base64_encode($normalized['userPwd']) . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'timeout' => 15,
                'follow_location' => 1,
                'max_redirects' => 3,
                'header' => $headers,
            ],
            'ssl' => [
                'verify_peer' => $verifySsl,
                'verify_peer_name' => $verifySsl,
            ],
        ]);
        $binary = @file_get_contents($normalized['url'], false, $context);
        if (!is_string($binary) || $binary === '') {
            return null;
        }
        if ($this->acceptImageBinary($binary, $lenient)) {
            return $binary;
        }
        $this->lastFetchHint = 'Antwort ist kein Bild';
        return null;
    }

    private function acceptImageBinary(string $binary, bool $lenient): bool
    {
        if ($this->looksLikeImageBinary($binary)) {
            return true;
        }
        return $lenient && $this->looksLikeImageBinaryLenient($binary);
    }

    private function looksLikeImageBinary(string $binary): bool
    {
        if ($binary === '' || strlen($binary) < 32) {
            return false;
        }
        $head = strtolower(substr($binary, 0, 256));
        if (str_starts_with(ltrim($binary), '<') || str_contains($head, '<html') || str_contains($head, '<!doctype')) {
            return false;
        }
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return true;
        }
        if (str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            return true;
        }
        if (str_starts_with($binary, 'GIF87a') || str_starts_with($binary, 'GIF89a')) {
            return true;
        }
        return str_starts_with($binary, 'RIFF') && strlen($binary) > 12 && substr($binary, 8, 4) === 'WEBP';
    }

    private function looksLikeImageBinaryLenient(string $binary): bool
    {
        if ($binary === '' || strlen($binary) < 512) {
            return false;
        }
        $head = strtolower(substr($binary, 0, 512));
        if (str_contains($head, '<html') || str_contains($head, '<!doctype') || str_contains($head, '{"')) {
            return false;
        }
        return true;
    }

    private function guessImageMime(string $binary): string
    {
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        return 'image/jpeg';
    }

    private function sendImage(string $id): void
    {
        $id = preg_replace('/\.[a-z]+$/', '', $id) ?? $id;
        if (!HomeDisplayCatalogStore::imageExists($id)) {
            http_response_code(404);
            $this->json(['error' => 'image']);
            return;
        }
        if (HomeDisplayCatalogStore::imageHasAlpha($id)) {
            $path = HomeDisplayCatalogStore::imagePath($id);
            header('Content-Type: image/png');
            header('Content-Length: ' . (string) filesize($path));
            readfile($path);
            return;
        }
        $jpeg = HomeDisplayCatalogStore::panelImageJpeg($id);
        if ($jpeg !== '') {
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . (string) strlen($jpeg));
            echo $jpeg;
            return;
        }
        $path = HomeDisplayCatalogStore::imagePath($id);
        header('Content-Type: ' . (str_ends_with($path, '.jpg') ? 'image/jpeg' : 'image/png'));
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
    }

    private function sendFirmware(): void
    {
        $device = $this->deviceFromToken();
        $instanceId = is_array($device) ? (int) ($device['id'] ?? 0) : 0;
        $firmware = $this->firmwareDescriptor($instanceId);
        if (!$firmware['available']) {
            http_response_code(404);
            $this->json(['error' => 'Kein passendes Programm bereitgestellt.']);
            return;
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($firmware['path']));
        readfile($firmware['path']);
    }

    private function refreshPairingLabel(): void
    {
        $token = $this->ReadPropertyString('DeviceToken');
        $code = strtoupper(trim($this->ReadPropertyString('ClaimCode')));
        if ($token !== '' && $code !== '') {
            $this->SetValue('PairingState', 'Wartet auf Anzeige ' . $code);
            return;
        }
        $this->SetValue('PairingState', 'Code von der Anzeige eintragen');
    }

    /** @param array<string, mixed> $body */
    private function markPanelHello(int $instanceId, array $body): void
    {
        $runtime = $this->runtime();
        $key = (string) $instanceId;
        $runtime[$key]['lastCheck'] = time();
        $this->saveRuntime($runtime);
        $label = 'Gekoppelt';
        if (isset($body['firmware']) && (string) $body['firmware'] !== '') {
            $label .= ' · Programm ' . (string) $body['firmware'];
        }
        // Status-Anzeige darf /v1/hello nie abbrechen (Dienst läuft oft auf einer anderen Panel-Instanz).
        try {
            if ((int) $instanceId === $this->InstanceID) {
                $this->SetValue('PairingState', $label);
                $this->SetValue('PanelStatus', $label);
            } else {
                if (function_exists('HDISP_SetPairingState')) {
                    HDISP_SetPairingState($instanceId, $label);
                }
                if (function_exists('HDISP_SetPanelStatus')) {
                    HDISP_SetPanelStatus($instanceId, $label);
                }
            }
        } catch (Throwable $e) {
            $this->SendDebug('HelloStatus', $e->getMessage(), 0);
        }
    }

    private function subscribeLayoutVariables(): void
    {
        $layout = $this->activeLayout($this->InstanceID) ?? [];
        foreach (HomeDisplayPanelSchema::layoutVariableIds($layout) as $variableId) {
            if ($variableId > 0 && IPS_VariableExists($variableId)) {
                $this->RegisterMessage($variableId, 10603);
            }
        }
    }

    /** @param array<string, mixed> $variable */
    private function actionKind(array $variable): string
    {
        $hasAction = (int) ($variable['VariableAction'] ?? 0) > 0 || (int) ($variable['VariableCustomAction'] ?? 0) > 0;
        if (!$hasAction) {
            return '';
        }
        $type = (int) ($variable['VariableType'] ?? -1);
        if ($type === 0) {
            return 'switch';
        }
        $profile = strtolower((string) ($variable['VariableProfile'] ?? $variable['VariableCustomProfile'] ?? ''));
        if (str_contains($profile, 'shutter') || str_contains($profile, 'rollo') || str_contains($profile, 'position')) {
            return 'position';
        }
        return $type === 1 || $type === 2 ? 'dim' : '';
    }

    private function categoryName(int $parentId): string
    {
        if ($parentId <= 0 || !IPS_ObjectExists($parentId)) {
            return '';
        }
        return IPS_GetName($parentId);
    }

    /** @param array<int, string> $cache */
    private function objectPath(int $parentId, array &$cache): string
    {
        if ($parentId <= 0) {
            return '';
        }
        if (isset($cache[$parentId])) {
            return $cache[$parentId];
        }
        $parts = [];
        $current = $parentId;
        $guard = 0;
        while ($current > 0 && $guard < 32 && IPS_ObjectExists($current)) {
            array_unshift($parts, IPS_GetName($current));
            $current = (int) (IPS_GetObject($current)['ParentID'] ?? 0);
            $guard++;
        }
        $cache[$parentId] = implode(' / ', $parts);
        return $cache[$parentId];
    }

    /** @param array<string, mixed>|null $layout */
    private function layoutTileCount(?array $layout): int
    {
        $count = 0;
        foreach ($layout['pages'] ?? [] as $page) {
            if (is_array($page)) {
                $count += count($page['tiles'] ?? []);
            }
        }
        return $count;
    }

    /** @param array<string, mixed>|null $layout */
    private function layoutUsesPin(?array $layout): bool
    {
        if (!is_array($layout)) {
            return false;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            if (!is_array($page)) {
                continue;
            }
            foreach ($page['tiles'] ?? [] as $tile) {
                if (!is_array($tile)) {
                    continue;
                }
                $pin = (int) ($tile['pin'] ?? 0);
                if ($pin === 1 || $pin === 2) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Ältere Firmware würde eine PIN-Kachel ohne Abfrage schalten. */
    private function effectiveMinFirmware(?array $layout): string
    {
        $min = is_array($layout) ? (string) ($layout['minFirmware'] ?? '0.1.0') : '0.1.0';
        if ($min === '') {
            $min = '0.1.0';
        }
        if ($this->layoutUsesPin($layout) && version_compare($min, '0.6.76', '<')) {
            $min = '0.6.76';
        }
        if ($this->layoutUsesKind($layout, 'energyflow') && version_compare($min, '0.6.81', '<')) {
            $min = '0.6.81';
        }
        return $min;
    }

    /** @param array<string, mixed>|null $layout */
    private function layoutUsesKind(?array $layout, string $kind): bool
    {
        if (!is_array($layout)) {
            return false;
        }
        foreach ($layout['pages'] ?? [] as $page) {
            foreach (is_array($page) ? ($page['tiles'] ?? []) : [] as $tile) {
                if (is_array($tile) && (string) ($tile['kind'] ?? '') === $kind) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<string, mixed>|null $layout */
    private function layoutHeld(int $instanceId, ?array $layout): bool
    {
        if (!is_array($layout)) {
            return false;
        }
        $runtime = $this->runtime();
        $installed = (string) ($runtime[(string) $instanceId]['firmware'] ?? '0.0.0');
        return version_compare($installed, $this->effectiveMinFirmware($layout), '<');
    }

    /** @param array<string, mixed> $body */
    private function rememberDeviceReport(int $instanceId, array $body): void
    {
        if (!isset($body['firmware']) && !isset($body['code'])) {
            return;
        }
        $runtime = $this->runtime();
        $key = (string) $instanceId;
        if (isset($body['firmware'])) {
            $runtime[$key]['firmware'] = (string) $body['firmware'];
        }
        foreach (['available', 'updateError', 'rollback', 'progress', 'rssi', 'heap', 'minHeap', 'uptime', 'resetReason', 'dataAge', 'frames', 'failures', 'light', 'sched', 'offWin', 'timeSet', 'clock', 'offFrom', 'offTo', 'offDisplay'] as $field) {
            if (array_key_exists($field, $body)) {
                $runtime[$key][$field] = $body[$field];
            }
        }
        $this->saveRuntime($runtime);
    }

    private function versionLabel(): string
    {
        $version = self::MODULE_VERSION;
        $build = self::MODULE_BUILD;
        if (IPS_LibraryExists(self::LIBRARY_ID)) {
            $library = IPS_GetLibrary(self::LIBRARY_ID);
            if (isset($library['Version']) && is_string($library['Version']) && $library['Version'] !== '') {
                $version = $library['Version'];
            }
            if (isset($library['Build']) && is_numeric($library['Build'])) {
                $build = max($build, (int) $library['Build']);
            }
        }
        return $version . ' (Build ' . $build . ')';
    }
}
