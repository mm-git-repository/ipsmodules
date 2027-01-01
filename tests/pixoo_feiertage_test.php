<?php

/**
 * Feiertags- und Geburtstags-Deko des PIXOOEnergyViewer.
 *
 * Aufruf: php tests/pixoo_feiertage_test.php [Ausgabeordner für PNG-Übersichten]
 */

declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');

class IPSModuleStrict
{
    public int $InstanceID = 1;
    public array $buffers = [];
    public array $variables = ['ShowHolidays' => true];

    public function GetBuffer(string $name): string
    {
        return $this->buffers[$name] ?? '';
    }

    public function SetBuffer(string $name, string $value): void
    {
        $this->buffers[$name] = $value;
    }

    public function GetValue(string $ident): mixed
    {
        return $this->variables[$ident] ?? false;
    }

    public function ReadPropertyString(string $name): string
    {
        return (string) ($GLOBALS['configuration'][$name] ?? '');
    }

    public function SendDebug(string $a, string $b, int $c): void
    {
    }
}

$GLOBALS['configuration'] = ['PixooShowSmardPrice' => true, 'PixooSmardShowUnit' => true, 'PixooSmardShowTime' => false];

function IPS_GetConfiguration(int $id): string
{
    return (string) json_encode($GLOBALS['configuration']);
}

function IPS_SetProperty(int $id, string $name, mixed $value): bool
{
    $GLOBALS['configuration'][$name] = $value;

    return true;
}

$kernelDir = sys_get_temp_dir() . '/pixoo_test_' . getmypid();
mkdir($kernelDir);
function IPS_GetKernelDir(): string
{
    return $GLOBALS['kernelDir'];
}

require __DIR__ . '/../PIXOOEnergyViewer/module.php';

$failures = 0;
function check(string $label, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo 'FAIL ' . $label . ': erwartet ' . json_encode($expected) . ', bekommen ' . json_encode($actual) . "\n";
    }
}

function noon(string $date): int
{
    return (int) strtotime($date . ' 12:00:00');
}

function call(object $object, string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
}

// ---------------------------------------------------------------- Feiertage
$themes = [
    '2026-01-01' => 'newyear',
    '2026-02-14' => 'valentine',
    '2026-04-01' => '',
    '2026-04-02' => 'easter',
    '2026-04-05' => 'easter',
    '2026-04-06' => 'easter',
    '2026-04-07' => '',
    '2026-05-01' => 'laborday',
    '2008-05-01' => 'laborday',
    '2026-05-14' => 'ascension',
    '2026-05-24' => 'pentecost',
    '2026-05-25' => 'pentecost',
    '2026-06-04' => 'corpuschristi',
    '2026-08-15' => 'assumption',
    '2026-10-03' => 'unity',
    '2026-10-31' => 'halloween',
    '2026-11-01' => 'allsaints',
    '2026-11-18' => 'penitence',
    '2026-11-29' => 'advent1',
    '2026-12-06' => 'advent2',
    '2026-12-13' => 'advent3',
    '2026-12-20' => 'advent4',
    '2026-12-23' => 'advent4',
    '2022-11-27' => 'advent1',
    '2023-12-03' => 'advent1',
    '2026-12-24' => 'christmas',
    '2026-12-26' => 'christmas',
    '2026-12-27' => '',
    '2026-12-30' => 'newyeareve',
    '2026-12-31' => 'newyeareve',
    '2027-03-25' => 'easter',
    '2027-05-23' => '',
    '2026-07-15' => '',
];
foreach ($themes as $date => $expected) {
    check('Thema ' . $date, $expected, PixooHolidays::resolveTheme(noon($date)));
}

// ---------------------------------------------------------------- Geburtstage
$module = new PIXOOEnergyViewer();
$defaults = call($module, 'readBirthdays');
$GLOBALS['configuration']['Birthdays'] = (new ReflectionClassConstant(PIXOOEnergyViewer::class, 'BIRTHDAYS_DEFAULT'))->getValue();
$defaults = call($module, 'readBirthdays');
check('Anzahl Vorgaben', 4, count($defaults));
$anonymous = [['name' => '', 'age' => 0]];
foreach (['2027-01-22', '2027-12-05', '2027-05-23', '2027-04-03', '2026-04-03'] as $date) {
    check('Geburtstag ' . $date, $anonymous, PixooHolidays::birthdaysOn($defaults, noon($date)));
}
check('kein Geburtstag', [], PixooHolidays::birthdaysOn($defaults, noon('2027-01-23')));
check('05.12. ist auch Advent', 'advent2', PixooHolidays::resolveTheme(noon('2027-12-05')));

$list = [
    ['Day' => 29, 'Month' => 2, 'Name' => 'Jörg', 'Year' => 2000],
    ['Day' => 7, 'Month' => 7, 'Name' => 'anna-lena!', 'Year' => 1990],
    ['Day' => 7, 'Month' => 7, 'Name' => 'Max', 'Year' => 0],
    ['Day' => 31, 'Month' => 2, 'Name' => 'ungültig', 'Year' => 0],
    ['Day' => 0, 'Month' => 0],
    'kaputt',
];
check('29.02. im Schaltjahr', [['name' => 'JÖRG', 'age' => 28]], PixooHolidays::birthdaysOn($list, noon('2028-02-29')));
check('29.02. sonst am 28.', [['name' => 'JÖRG', 'age' => 27]], PixooHolidays::birthdaysOn($list, noon('2027-02-28')));
check('28.02. im Schaltjahr', [], PixooHolidays::birthdaysOn($list, noon('2028-02-28')));
check('zwei am selben Tag', [['name' => 'ANNA-LENA', 'age' => 37], ['name' => 'MAX', 'age' => 0]], PixooHolidays::birthdaysOn($list, noon('2027-07-07')));
check('Geburtsjahr in der Zukunft', 0, PixooHolidays::birthdaysOn($list, noon('1980-07-07'))[0]['age']);

foreach (['' => $defaults, 'kein json' => [], '[]' => []] as $raw => $expected) {
    $GLOBALS['configuration']['Birthdays'] = $raw;
    check('Liste "' . $raw . '"', $expected, call($module, 'readBirthdays'));
}

// ---------------------------------------------------------------- Sicherung über Modulupdates
/** Ein ApplyChanges-Lauf. $reload = Modul neu geladen, Puffer leer. Rückgabe: Liste danach. */
function applyBirthdays(object $module, string $configured, bool $reload, bool $userChange): string
{
    if ($reload) {
        $module->buffers = [];
    }
    $GLOBALS['configuration']['Birthdays'] = $configured;
    call($module, 'syncBirthdays', call($module, 'configuredBirthdays'), $userChange);

    return $GLOBALS['configuration']['Birthdays'];
}
$default = (new ReflectionClassConstant(PIXOOEnergyViewer::class, 'BIRTHDAYS_DEFAULT'))->getValue();
$named = '[{"Day":22,"Month":1,"Name":"Jörg","Year":1980}]';
check('neue Instanz bekommt die Vorgabe', $default, applyBirthdays($module, '', true, false));
check('Formular übernommen', $named, applyBirthdays($module, $named, false, true));
check('Update, Eigenschaft leer', $named, applyBirthdays($module, '', true, false));
check('Update, offene Änderung durch Vorgaben', $named, applyBirthdays($module, '', true, true));
check('Update, alter Stand', $named, applyBirthdays($module, $default, true, false));
check('Anzeige liest Sicherung', 'Jörg', (static function () use ($module): string {
    $GLOBALS['configuration']['Birthdays'] = '';

    return call($module, 'readBirthdays')[0]['Name'];
})());
check('Änderung ohne HasChanges', $default, applyBirthdays($module, $default, false, false));
check('alle gelöscht', '[]', applyBirthdays($module, '[]', false, true));
check('gelöscht bleibt gelöscht', '[]', applyBirthdays($module, '', true, false));
array_map('unlink', glob($kernelDir . '/storage/*'));
check('erste Version mit Sicherung behält die Liste', $named, applyBirthdays($module, $named, true, false));
check('danach gesichert', $named, applyBirthdays($module, '', true, false));
array_map('unlink', glob($kernelDir . '/storage/*'));
rmdir($kernelDir . '/storage');
$module->buffers = [];

// Heute in der Liste: Vorrang vor allem anderen, Schalter und Vorschau wirken.
$GLOBALS['configuration']['Birthdays'] = json_encode([['Day' => (int) date('j'), 'Month' => (int) date('n'), 'Name' => 'Eva', 'Year' => (int) date('Y') - 5]]);
check('heute', ['theme' => 'birthday', 'birthday' => '5|EVA'], call($module, 'readPixooHoliday'));
$module->buffers['HolidayPreviewTheme'] = 'easter';
check('Vorschau geht vor', ['theme' => 'easter', 'birthday' => ''], call($module, 'readPixooHoliday'));
$module->variables['ShowHolidays'] = false;
check('Schalter aus', ['theme' => '', 'birthday' => ''], call($module, 'readPixooHoliday'));
$module->variables['ShowHolidays'] = true;
$module->buffers = [];

$public = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass($module))->getMethods(ReflectionMethod::IS_PUBLIC));
$deko = array_values(preg_grep('/holiday|birthday/i', $public));
sort($deko);
check('öffentlich sind nur die Formular-Methoden', ['CycleHolidayPreviewFromForm', 'SetHolidayBrightnessFromForm'], $deko);

// ---------------------------------------------------------------- Bild
$typical = [
    'consumption' => 640.0, 'generation' => 2350.0, 'net' => -1480.0, 'batteryPercent' => 78.0, 'batteryPower' => 230.0,
    'smard' => 94.0, 'time' => '', 'weather' => '02d', 'clock' => '14:30', 'temp' => '21°', 'date' => 'DO 01.01',
    'houseDay' => '8,4', 'gridDay' => '3,1',
];
$long = [
    'consumption' => 12500.0, 'generation' => 12500.0, 'net' => 12500.0, 'batteryPercent' => 100.0, 'batteryPower' => -12500.0,
    'smard' => -99.0, 'time' => '', 'weather' => '11d', 'clock' => '23:59', 'temp' => '-12°', 'date' => 'DO 31.12.26',
    'houseDay' => '123,4', 'gridDay' => '123,4',
];
$bare = [
    'consumption' => 300.0, 'generation' => 0.0, 'net' => 300.0, 'batteryPercent' => null, 'batteryPower' => null,
    'smard' => 94.0, 'time' => '', 'weather' => '', 'clock' => '', 'temp' => '', 'date' => '', 'houseDay' => '', 'gridDay' => '',
];

function render(object $module, array $values, string $theme, string $birthday, ?int $phase): array
{
    $raw = call($module, 'renderFlowFrame', $values + ['holiday' => $theme, 'birthday' => $birthday], $phase);

    return array_map(static fn (string $p): int => (ord($p[0]) << 16) | (ord($p[1]) << 8) | ord($p[2]), str_split($raw, 3));
}

$cases = [['birthday', '30|ANNA'], ['birthday', '0|'], ['birthday', '104|MAXIMILIAN']];
foreach (array_keys(PixooHolidays::LABELS) as $theme) {
    if ($theme !== 'birthday') {
        $cases[] = [$theme, ''];
    }
}
foreach (['typisch' => $typical, 'lang' => $long, 'leer' => $bare] as $set => $values) {
    foreach ([null, 0, 1, 2, 3] as $phase) {
        $plain = render($module, $values, '', '', $phase);
        foreach ($cases as [$theme, $birthday]) {
            $frame = render($module, $values, $theme, $birthday, $phase);
            $label = $set . ' ' . $theme . ' ' . $birthday . ' Phase ' . ($phase ?? '-');
            check($label . ': Bildgröße', 4096, count($frame));
            $changed = [];
            foreach ($plain as $i => $rgb) {
                $x = $i % 64;
                $y = intdiv($i, 64);
                // Auf dem Haus darf die Deko Haus und Zuleitung überdecken, graue Texte aber nicht.
                $roof = $x >= 24 && $x <= 40 && $y >= 34 && $y <= 52;
                if ($rgb !== 0 && $frame[$i] !== $rgb && (!$roof || $rgb === 0x8c8c8c)) {
                    $changed[] = $x . ',' . $y;
                }
            }
            check($label . ': Messwerte unverändert', [], array_slice($changed, 0, 8));
            check($label . ': Deko sichtbar', true, count(array_diff_assoc($frame, $plain)) >= 30);
        }
    }
}
check('ohne Thema keine Deko', render($module, $typical, '', '', null), render($module, $typical, '', '12|X', null));

// ---------------------------------------------------------------- Helligkeit
foreach ($cases as [$theme, $birthday]) {
    $plain = render($module, $typical, '', '', 1);
    $full = render($module, $typical, $theme, $birthday, 1);
    check($theme . ': 100 % ist Standard', $full, render($module, $typical + ['dim' => 100], $theme, $birthday, 1));
    $half = render($module, $typical + ['dim' => 50], $theme, $birthday, 1);
    $wrong = 0;
    $dimmed = 0;
    foreach ($full as $i => $rgb) {
        $expected = (intdiv(($rgb >> 16) + 1, 2) << 16) | (intdiv((($rgb >> 8) & 0xff) + 1, 2) << 8) | intdiv(($rgb & 0xff) + 1, 2);
        if ($half[$i] === $rgb) {
            continue;
        }
        // Gedimmt werden darf nur, was die Deko verändert hat.
        if ($half[$i] === $expected && $rgb !== $plain[$i]) {
            $dimmed++;
        } else {
            $wrong++;
        }
    }
    check($theme . ': nur Deko gedimmt', 0, $wrong);
    check($theme . ': Deko gedimmt', true, $dimmed >= 30);
}
check('Startwert', 60, call($module, 'holidayBrightness'));
$module->variables['HolidayBrightness'] = 3;
check('Untergrenze', 10, call($module, 'holidayBrightness'));
$module->variables['HolidayBrightness'] = 85;
check('Zwischenwert', 85, call($module, 'holidayBrightness'));

// ---------------------------------------------------------------- Übersichten
function writePng(string $path, array $frames, int $columns, int $scale): void
{
    $rows = (int) ceil(count($frames) / $columns);
    $cell = 64 * $scale + 8;
    $width = $columns * $cell;
    $height = $rows * $cell;
    $image = array_fill(0, $height, str_repeat("\x50\x50\x50", $width));
    foreach (array_values($frames) as $n => $frame) {
        $left = ($n % $columns) * $cell + 4;
        $top = intdiv($n, $columns) * $cell + 4;
        for ($y = 0; $y < 64; $y++) {
            $line = '';
            for ($x = 0; $x < 64; $x++) {
                $rgb = $frame[$y * 64 + $x];
                $line .= str_repeat(chr($rgb >> 16) . chr(($rgb >> 8) & 0xff) . chr($rgb & 0xff), $scale - 1) . "\x00\x00\x00";
            }
            for ($s = 0; $s < $scale; $s++) {
                $image[$top + $y * $scale + $s] = substr_replace($image[$top + $y * $scale + $s], $line, $left * 3, strlen($line));
            }
        }
    }
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $raw = '';
    foreach ($image as $line) {
        $raw .= "\x00" . $line;
    }
    file_put_contents($path, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', ''));
}

if (isset($argv[1])) {
    $sheet = [['birthday', '30|ANNA'], ['birthday', '0|']];
    foreach (PixooHolidays::PREVIEW_ORDER as $theme) {
        if ($theme !== 'birthday') {
            $sheet[] = [$theme, ''];
        }
    }
    foreach (['typisch' => $typical, 'lang' => $long, 'leer' => $bare] as $set => $values) {
        $frames = array_map(static fn (array $c): array => render($module, $values, $c[0], $c[1], null), $sheet);
        foreach (array_chunk($frames, 6) as $page => $part) {
            writePng($argv[1] . '/' . $set . '-' . ($page + 1) . '.png', $part, 3, 6);
        }
    }
}

echo $failures === 0 ? "Alle Prüfungen bestanden\n" : $failures . " Fehler\n";
exit($failures === 0 ? 0 : 1);
