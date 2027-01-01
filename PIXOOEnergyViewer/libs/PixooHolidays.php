<?php

declare(strict_types=1);

/**
 * Kalender und Motive der Feiertags- und Geburtstags-Deko für das 64×64-Bild des Pixoo.
 *
 * Gezeichnet wird in zwei Ebenen (Index = y * 64 + x, nur belegte Pixel):
 * - background: Himmel und Boden. Bleibt mit 1 Pixel Abstand zu allem, was das Bild sonst zeigt.
 * - roof: Motive auf dem Haus. Überdecken Haus und Zuleitung, halten aber Abstand zu Texten.
 */
final class PixooHolidays
{
    private const SIZE = 64;

    /** Reihenfolge der Deko-Vorschau im Formular. */
    public const PREVIEW_ORDER = [
        'birthday',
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

    public const LABELS = [
        'birthday' => 'Geburtstag',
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

    private const PALETTE = [
        'R' => 0xe62828,
        'r' => 0x8c1414,
        'W' => 0xf5f5f5,
        'G' => 0x1eb43c,
        'g' => 0x146e28,
        'Y' => 0xffdc32,
        'y' => 0xb4870f,
        'O' => 0xff821e,
        'B' => 0x3c8cff,
        'b' => 0x1e3ca0,
        'P' => 0xff64b4,
        'V' => 0xa050e6,
        'N' => 0x96602d,
        'K' => 0x6e6e6e,
        'S' => 0xbebebe,
        'C' => 0x50dcdc,
        'D' => 0x3c3c3c,
    ];

    private const CONFETTI_COLORS = ['R', 'Y', 'B', 'G', 'P', 'V', 'C'];

    private const SCATTER = [
        [2, 10], [7, 14], [13, 8], [16, 13], [4, 18], [1, 15], [48, 14], [57, 13], [62, 17], [45, 18],
        [11, 20], [29, 18], [34, 19], [53, 22], [13, 31], [21, 30], [40, 31], [50, 30], [59, 31], [2, 48],
        [9, 49], [17, 48], [23, 49], [41, 48], [61, 48], [38, 55], [25, 55], [46, 13],
    ];

    private const BALLOON = ['.XXX.', 'XWXXX', 'XXXXX', 'XXXXX', '.XXX.', '..X..', '..S..', '.S...', '..S..'];

    private const STAR = ['...Y...', '...Y...', '.YYYYY.', 'YYYWYYY', '.YYYYY.', '...Y...', '...Y...'];

    private const BURST = [
        '....X....',
        '.X..X..X.',
        '..X...X..',
        '...XXX...',
        'XX.XWX.XX',
        '...XXX...',
        '..X...X..',
        '.X..X..X.',
        '....X....',
    ];

    private const SPARK = ['X.X.X', '.XXX.', 'XXWXX', '.XXX.', 'X.X.X'];

    private const PARTY_HAT = [
        '..WWW..',
        '...W...',
        '...R...',
        '..RRR..',
        '..YYY..',
        '.BBBBB.',
        '.BBBBB.',
        'RRRRRRR',
        'YYYYYYY',
    ];

    private const DOVE = [
        '.......WW..',
        '......WWW..',
        'W....WWW...',
        'WW..WWW.WW.',
        '.WWWWWWWWKY',
        '..WWWWWWW..',
        '...SWWWS...',
        '....SS.....',
    ];

    private const FLAME = ['..R..', '..RR.', '.ROR.', 'ROOOR', 'ROYOR', '.OYO.'];

    private const FLOWER = ['.XXX.', 'XXYXX', '.XXX.', '..G..', '.GGG.'];

    private const CLOVER = ['GG.GG', 'GGgGG', '..g..', 'GGgGG', 'GG.GG'];

    private const HORSESHOE = ['S...S', 'S...S', 'S...S', 'SS.SS', '.SSS.'];

    private const HEART_SMALL = ['.X.X.', 'XXXXX', '.XXX.', '..X..'];

    private const BUTTERFLY = ['XX.K.XX', 'XXXKXXX', '.XXKXX.', 'XXXKXXX', 'XX...XX'];

    private const BAT = ['V.....V', 'VV.V.VV', 'VVVVVVV', '.V.V.V.'];

    private const BAT_UP = ['...V...', '.VVVVV.', 'VVVVVVV', 'V.V.V.V'];

    private const SMALL_FIR = ['..G..', '.GGG.', '..G..', '.GGG.', 'GGGGG'];

    private const GRAVE_CANDLE = ['..F..', '..F..', '.SSS.', '.rRr.', '.RYR.', '.RYR.', '.rRr.', '.SSS.'];

    private const TALL_CANDLE = ['..F..', '.FfF.', '..f..', '..K..', '.WWW.', '.WWW.', '.WWW.', '.WWW.', '.SSS.'];

    /**
     * Bundesweit alle gesetzlichen Feiertage, dazu Advent, Silvester, Valentinstag und Halloween.
     * 31.10. ist immer Halloween; fällt Himmelfahrt auf den 01.05., gewinnt der 1. Mai.
     */
    public static function resolveTheme(int $timestamp): string
    {
        $year = (int) date('Y', $timestamp);
        $month = (int) date('n', $timestamp);
        $day = (int) date('j', $timestamp);

        $fixed = [
            '1.1' => 'newyear',
            '2.14' => 'valentine',
            '5.1' => 'laborday',
            '8.15' => 'assumption',
            '10.3' => 'unity',
            '10.31' => 'halloween',
            '11.1' => 'allsaints',
            '12.24' => 'christmas',
            '12.25' => 'christmas',
            '12.26' => 'christmas',
            '12.30' => 'newyeareve',
            '12.31' => 'newyeareve',
        ];
        if (isset($fixed[$month . '.' . $day])) {
            return $fixed[$month . '.' . $day];
        }

        // Alle Vergleiche auf 12:00 Uhr, damit die Zeitumstellung keinen Tag verschiebt.
        $noon = (int) mktime(12, 0, 0, $month, $day, $year);
        $fromEaster = (int) round(($noon - self::easterSunday($year)) / 86400);
        if ($fromEaster >= -3 && $fromEaster <= 1) {
            return 'easter';
        }
        if ($fromEaster === 39) {
            return 'ascension';
        }
        if ($fromEaster === 49 || $fromEaster === 50) {
            return 'pentecost';
        }
        if ($fromEaster === 60) {
            return 'corpuschristi';
        }

        $fromAdvent = (int) round(($noon - self::firstAdvent($year)) / 86400);
        if ($fromAdvent === -11) {
            return 'penitence';
        }
        if ($fromAdvent >= 0 && $month <= 12 && ($month < 12 || $day <= 23)) {
            return 'advent' . min(4, intdiv($fromAdvent, 7) + 1);
        }

        return '';
    }

    /**
     * Einträge der Geburtstagsliste, die auf den Tag fallen. Der 29.02. zählt sonst am 28.02.
     *
     * @param array<int, mixed> $entries Zeilen mit Day, Month, Name, Year
     * @return list<array{name: string, age: int}> age 0 = kein Alter anzeigen
     */
    public static function birthdaysOn(array $entries, int $timestamp): array
    {
        $year = (int) date('Y', $timestamp);
        $month = (int) date('n', $timestamp);
        $day = (int) date('j', $timestamp);
        $leapYear = date('L', $timestamp) === '1';

        $found = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $d = (int) ($entry['Day'] ?? 0);
            $m = (int) ($entry['Month'] ?? 0);
            if ($m < 1 || $m > 12 || $d < 1 || !checkdate($m, $d, 2000)) {
                continue;
            }
            if ($m === 2 && $d === 29 && !$leapYear) {
                $d = 28;
            }
            if ($m !== $month || $d !== $day) {
                continue;
            }
            $born = (int) ($entry['Year'] ?? 0);
            $found[] = [
                'name' => self::normalizeName((string) ($entry['Name'] ?? '')),
                'age' => $born >= 1900 && $born < $year ? $year - $born : 0,
            ];
        }

        return $found;
    }

    /** Großbuchstaben, nur Zeichen, die die Pixelschrift kennt. */
    public static function normalizeName(string $name): string
    {
        $name = strtr(trim($name), [
            'ä' => 'Ä', 'ö' => 'Ö', 'ü' => 'Ü', 'ß' => 'SS',
            'á' => 'A', 'à' => 'A', 'â' => 'A', 'é' => 'E', 'è' => 'E', 'ê' => 'E', 'É' => 'E',
            'í' => 'I', 'ì' => 'I', 'ó' => 'O', 'ò' => 'O', 'ô' => 'O', 'ú' => 'U', 'ù' => 'U',
            'ç' => 'C', 'ñ' => 'N',
        ]);
        $name = strtr($name, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        return trim(preg_replace('/[^A-ZÄÖÜ0-9 \-]/u', '', $name) ?? '');
    }

    /**
     * Legt die Deko um das fertige Bild: Hintergrund nur in freie Flächen, Dachmotive mit Abstand zu Texten,
     * Texte und Symbole liegen immer oben. Nur die Deko wird mit $brightness (Prozent) gedimmt.
     *
     * @param list<int> $base Linien, PV, Mast, Batterie, Haus
     * @param list<int> $text Zahlen, Wetter, Datum, Name
     * @return list<int>
     */
    public static function compose(
        array $base,
        array $text,
        string $theme,
        ?int $phase,
        bool $hasName,
        bool $hasAge,
        int $brightness = 100
    ): array
    {
        $background = [];
        $roof = [];
        if ($theme !== '') {
            self::decorate($background, $roof, $theme, $phase, $hasName, $hasAge);
        }

        $out = $base;
        foreach ($background as $index => $rgb) {
            if (!self::touches($base, $index) && !self::touches($text, $index)) {
                $out[$index] = self::dim($rgb, $brightness);
            }
        }
        $visible = array_filter($roof, static fn (int $index): bool => !self::touches($text, $index), ARRAY_FILTER_USE_KEY);
        // Ragt ein langer Messwert weit ins Dach, blieben nur Bruchstücke: dann lieber ohne Dachmotiv.
        if (count($visible) * 3 >= count($roof) * 2) {
            foreach ($visible as $index => $rgb) {
                $out[$index] = self::dim($rgb, $brightness);
            }
        }
        foreach ($text as $index => $rgb) {
            if ($rgb !== 0) {
                $out[$index] = $rgb;
            }
        }

        return $out;
    }

    private static function dim(int $rgb, int $percent): int
    {
        if ($percent >= 100) {
            return $rgb;
        }
        $channel = static fn (int $value): int => intdiv($value * max(0, $percent) + 50, 100);

        return ($channel($rgb >> 16) << 16) | ($channel(($rgb >> 8) & 0xff) << 8) | $channel($rgb & 0xff);
    }

    /** Liegt auf dem Pixel oder direkt daneben schon etwas? */
    private static function touches(array $layer, int $index): bool
    {
        $x = $index % self::SIZE;
        $y = intdiv($index, self::SIZE);
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                $nx = $x + $dx;
                $ny = $y + $dy;
                if ($nx >= 0 && $ny >= 0 && $nx < self::SIZE && $ny < self::SIZE && $layer[$ny * self::SIZE + $nx] !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function decorate(array &$bg, array &$roof, string $theme, ?int $phase, bool $hasName, bool $hasAge): void
    {
        $step = $phase ?? 0;
        if (str_starts_with($theme, 'advent')) {
            self::advent($bg, max(1, min(4, (int) substr($theme, 6))), $step);

            return;
        }
        match ($theme) {
            'birthday' => self::birthday($bg, $roof, $step, $hasName, $hasAge),
            'christmas' => self::christmas($bg, $roof, $step),
            'newyeareve' => self::newYearsEve($bg, $roof, $step),
            'newyear' => self::newYear($bg, $roof, $step),
            'valentine' => self::valentine($bg, $roof, $step),
            'easter' => self::easter($bg, $roof),
            'laborday' => self::laborDay($bg, $roof),
            'ascension' => self::ascension($bg, $roof),
            'pentecost' => self::pentecost($bg, $roof, $step),
            'corpuschristi' => self::corpusChristi($bg, $roof, $step),
            'assumption' => self::assumption($bg, $roof),
            'unity' => self::unity($bg, $roof, $step),
            'halloween' => self::halloween($bg, $roof, $step),
            'allsaints' => self::allSaints($bg, $step),
            'penitence' => self::penitence($bg, $roof, $step),
            default => null,
        };
    }

    private static function birthday(array &$bg, array &$roof, int $step, bool $hasName, bool $hasAge): void
    {
        self::confetti($bg, $step);
        foreach ([[12, 'R'], [18, 'Y'], [24, 'B']] as [$x, $color]) {
            self::sprite($bg, $x, 16, self::BALLOON, ['X' => self::PALETTE[$color]]);
        }
        // Mit Geburtsjahr steht rechts das Alter, das zeichnet das Modul.
        if (!$hasAge) {
            foreach ([[36, 'G'], [42, 'P'], [48, 'V']] as [$x, $color]) {
                self::sprite($bg, $x, 16, self::BALLOON, ['X' => self::PALETTE[$color]]);
            }
        }
        self::bunting($bg, ['R', 'Y', 'B', 'G', 'P'], $step);
        self::sprite($roof, 29, 37, self::PARTY_HAT);
        if (!$hasName) {
            foreach ([[2, 'R', 'Y'], [10, 'B', 'W'], [18, 'G', 'P']] as [$x, $box, $ribbon]) {
                self::sprite($bg, $x, 52, ['.o.o.', '..o..', 'xxoxx', 'ooooo', 'xxoxx'], [
                    'x' => self::PALETTE[$box],
                    'o' => self::PALETTE[$ribbon],
                ]);
            }
        }
        self::sprite($bg, 43, 47, [
            '..F...f...F...f...',
            '..W...B...P...Y...',
            '..W...B...P...Y...',
            '.WWRWWWRWWWRWWWRW.',
            '.WPWWPPWWPPWWPPWW.',
            '.PPPPPPPPPPPPPPPP.',
            '.NNNNNNNNNNNNNNNN.',
            '.PPPPPPPPPPPPPPPP.',
            '.NNNNNNNNNNNNNNNN.',
            'SSSSSSSSSSSSSSSSSS',
        ], self::flames($step));
    }

    private static function christmas(array &$bg, array &$roof, int $step): void
    {
        self::snow($bg, $step);
        self::sprite($bg, 14, 16, [
            '...KKK...',
            '...KKK...',
            '..KKKKK..',
            '..WDWDW..',
            '..WWOOW..',
            '..RRRRR..',
            '.WWWKWWW.',
            'WWWWWWWWW',
            '.WWWKWWW.',
        ]);
        self::sprite($bg, 25, 17, ['W.W.W', '.WWW.', 'WWCWW', '.WWW.', 'W.W.W']);
        foreach ([[36, 16, 'R'], [42, 18, 'Y'], [48, 16, 'B']] as [$x, $y, $color]) {
            self::sprite($bg, $x, $y, ['..S..', '..S..', '..y..', '.XXX.', 'XWXXX', 'XXXXX', '.XXX.'], [
                'X' => self::PALETTE[$color],
            ]);
        }
        self::lights($bg, $step);
        self::sprite($roof, 29, 37, [
            '....RRRR..',
            '...RRRRRR.',
            '..RRRRR.RR',
            '..RRRR..RR',
            '.RRRRR..WW',
            '.RRRRRR.WW',
            'RRRRRRR...',
            'WWWWWWWW..',
            'WWWWWWWW..',
        ]);
        foreach ([27, 29, 31, 33, 35, 37] as $i => $x) {
            self::put($roof, $x, 50, self::PALETTE[['R', 'Y', 'G', 'B'][($i + $step) % 4]]);
        }
        foreach ([2, 9, 16] as $x) {
            self::sprite($bg, $x, 52, self::SMALL_FIR);
        }
        self::sprite($bg, 41, 47, [
            '......Y......',
            '.....YYY.....',
            '......G......',
            '.....GRG.....',
            '....GGGGG....',
            '...GGBGGYG...',
            '....GGGGG....',
            '..GYGGGRGGG..',
            '.GGGGBGGGGYG.',
            '.....NNN.....',
        ]);
        self::sprite($bg, 55, 50, ['..Y.Y..', '..BYB..', '..YYY..', '..BYB..', '.RRWRR.', '.WWWWW.', '.RRWRR.']);
    }

    private static function advent(array &$bg, int $candles, int $step): void
    {
        $glow = $step % 2 === 0 ? 'Y' : 'y';
        foreach ([[13, 16], [22, 18], [37, 17], [46, 16]] as $i => [$x, $y]) {
            self::sprite($bg, $x, $y, self::STAR, ['Y' => self::PALETTE[$i % 2 === 0 ? 'Y' : $glow]]);
        }
        foreach ([[12, 30], [34, 53]] as [$from, $to]) {
            for ($x = $from; $x <= $to; $x++) {
                self::put($bg, $x, 30, self::PALETTE[$x % 2 === 0 ? 'G' : 'g']);
                self::put($bg, $x, 31, self::PALETTE[$x % 5 === 0 ? 'R' : ($x % 2 === 0 ? 'g' : 'G')]);
            }
        }
        foreach ([2, 9, 16] as $x) {
            self::sprite($bg, $x, 52, self::SMALL_FIR);
        }
        foreach ([44, 48, 53, 57] as $i => $x) {
            $lit = $i < $candles;
            if ($lit) {
                $flicker = ($i + $step) % 2 === 0;
                self::put($bg, $x, 47, self::PALETTE[$flicker ? 'Y' : 'O']);
                self::put($bg, $x + 1, 48, self::PALETTE[$flicker ? 'O' : 'Y']);
                self::put($bg, $x, 48, self::PALETTE['Y']);
            } else {
                self::put($bg, $x, 48, self::PALETTE['K']);
            }
            self::sprite($bg, $x, 49, ['XX', 'XX', 'XX', 'XX'], ['X' => self::PALETTE[$lit ? 'R' : 'r']]);
        }
        self::sprite($bg, 42, 53, [
            '..gGGGGGGGGGGGGGGg..',
            '.GGRGGGYGGGGRGGGYGG.',
            'GGGGGGGRGGGGGYGGGGGG',
            '..gGGGGGGGGGGGGGGg..',
        ]);
    }

    private static function newYearsEve(array &$bg, array &$roof, int $step): void
    {
        self::confetti($bg, $step);
        self::fireworks($bg, $step);
        self::streamers($bg, $step);
        self::sprite($roof, 29, 37, self::PARTY_HAT, ['R' => self::PALETTE['V'], 'B' => self::PALETTE['C']]);
        self::luckyCharms($bg);
        self::sprite($bg, 43, 47, [
            '..Y..',
            '..Y..',
            '..g..',
            '..g..',
            '.ggg.',
            'ggggg',
            'gWWWg',
            'gWYWg',
            'gWWWg',
            'ggggg',
        ]);
        foreach ([50, 57] as $x) {
            self::sprite($bg, $x, 49, ['YYYYY', 'YWYYY', '.YYY.', '..S..', '..S..', '..S..', '..S..', '.SSS.']);
        }
        self::put($bg, 52 + ($step % 2), 47, self::PALETTE['W']);
        self::put($bg, 59 - ($step % 2), 47, self::PALETTE['W']);
    }

    private static function newYear(array &$bg, array &$roof, int $step): void
    {
        self::confetti($bg, $step);
        self::fireworks($bg, $step + 1);
        self::streamers($bg, $step);
        self::sprite($roof, 29, 37, self::PARTY_HAT);
        self::luckyCharms($bg);
        // Die große Jahreszahl zeichnet das Modul, hier nur der Rahmen aus Funken.
        self::sprite($bg, 40, 49, self::SPARK, ['X' => self::PALETTE['C']]);
        self::sprite($bg, 40, 54, ['.P.', 'PWP', '.P.']);
        self::sprite($bg, 61, 51, ['.Y', 'YW', '.Y']);
    }

    private static function valentine(array &$bg, array &$roof, int $step): void
    {
        self::sprite($bg, 14, 16, [
            '.RRR...RRR.',
            'RRWRR.RRRRR',
            'RWRRRRRRRRR',
            'RRRRRRRRRRR',
            '.RRRRRRRRR.',
            '..RRRRRRR..',
            '...RRRRR...',
            '....RRR....',
            '.....R.....',
        ]);
        $small = ['.XX.XX.', 'XWXXXXX', 'XXXXXXX', '.XXXXX.', '..XXX..', '...X...'];
        self::sprite($bg, 36, 16 + ($step % 2), $small, ['X' => self::PALETTE['P']]);
        self::sprite($bg, 46, 19 - ($step % 2), $small, ['X' => self::PALETTE['R']]);
        foreach ([13, 19, 25, 36, 42, 48] as $i => $x) {
            self::sprite($bg, $x, 30, ['X.X', 'XXX', '.X.'], ['X' => self::PALETTE[$i % 2 === 0 ? 'P' : 'R']]);
        }
        self::sprite($roof, 29, 38, [
            '.RR.RR.',
            'RWRRRRR',
            'RRRRRRR',
            'RRRRRRR',
            '.RRRRR.',
            '..RRR..',
            '...R...',
        ]);
        foreach ([[2, 'R'], [10, 'P'], [18, 'R']] as [$x, $color]) {
            self::sprite($bg, $x, 53, self::HEART_SMALL, ['X' => self::PALETTE[$color]]);
        }
        self::sprite($bg, 45, 47, [
            '..RR.RR.RR..',
            '.RRrRRrRRrR.',
            '..RR.RR.RR..',
            '...G..G..G..',
            '....G.G.G...',
            '....GGGGG...',
            '..PPPPPPPPP.',
            '...PPPPPPP..',
            '....PPPPP...',
            '.....PPP....',
        ]);
    }

    private static function easter(array &$bg, array &$roof): void
    {
        self::sprite($bg, 12, 16, self::BUTTERFLY, ['X' => self::PALETTE['O']]);
        self::sprite($bg, 21, 19, self::BUTTERFLY, ['X' => self::PALETTE['V']]);
        self::sprite($bg, 37, 17, [
            '..YYY..',
            '.YKYY..',
            'OYYYY..',
            '.YYYYY.',
            'YYYYYYY',
            '.YYYYY.',
            '..O.O..',
        ]);
        self::sprite($bg, 47, 19, self::FLOWER, ['X' => self::PALETTE['P']]);
        self::sprite($roof, 28, 36, [
            '.WW...WW.',
            '.WPW.WPW.',
            '.WPW.WPW.',
            '.WPW.WPW.',
            '..WWWWW..',
            '.WKWWWKW.',
            '.WWWPWWW.',
            '.WWWWWWW.',
            '..WWWWW..',
        ]);
        self::meadow($bg, 0, 24);
        self::meadow($bg, 40, 63);
        foreach ([[3, 'B', 'Y'], [10, 'P', 'W'], [17, 'Y', 'R']] as [$x, $a, $b]) {
            self::sprite($bg, $x, 52, ['.x.', 'xxx', 'ooo', '.x.'], ['x' => self::PALETTE[$a], 'o' => self::PALETTE[$b]]);
        }
        foreach ([[42, 'B', 'Y'], [49, 'P', 'W'], [56, 'V', 'C']] as [$x, $a, $b]) {
            self::sprite($bg, $x, 49, ['..x..', '.xxx.', 'xxxxx', 'ooooo', 'xxxxx', 'xoxox', '.xxx.'], [
                'x' => self::PALETTE[$a],
                'o' => self::PALETTE[$b],
            ]);
        }
    }

    private static function laborDay(array &$bg, array &$roof): void
    {
        self::sprite($bg, 15, 16, [
            '....Y....',
            '.Y..Y..Y.',
            '..YYYYY..',
            '..YYYYY..',
            'YYYYYYYYY',
            '..YYYYY..',
            '..YYYYY..',
            '.Y..Y..Y.',
            '....Y....',
        ]);
        self::sprite($bg, 36, 16, self::BUTTERFLY, ['X' => self::PALETTE['P']]);
        self::sprite($bg, 46, 19, self::BUTTERFLY, ['X' => self::PALETTE['C']]);
        foreach ([[12, 30], [34, 53]] as [$from, $to]) {
            for ($x = $from; $x <= $to; $x++) {
                self::put($bg, $x, 30 + (intdiv($x, 2) % 2), self::PALETTE[intdiv($x, 4) % 2 === 0 ? 'B' : 'W']);
            }
        }
        self::sprite($roof, 29, 40, ['.GGGGG.', 'GRGYGPG', '.GGGGG.', '..B.R..', '..B.R..']);
        self::meadow($bg, 0, 24);
        foreach ([[2, 'R'], [10, 'W'], [18, 'P']] as [$x, $color]) {
            self::sprite($bg, $x, 51, self::FLOWER, ['X' => self::PALETTE[$color]]);
        }
        self::sprite($bg, 46, 47, [
            '.....R.....',
            '...GGGGG...',
            '..G..W..G..',
            'B.GGGBGGG.R',
            'B....W....R',
            '.B...B...R.',
            '.....W.....',
            '.....B.....',
            '.....W.....',
            '....GGG....',
        ]);
        self::sprite($bg, 40, 52, self::FLOWER, ['X' => self::PALETTE['Y']]);
        self::sprite($bg, 58, 52, self::FLOWER, ['X' => self::PALETTE['V']]);
    }

    private static function ascension(array &$bg, array &$roof): void
    {
        $cloud = ['....WWW......', '..WWWWWWW....', '.WWWWWWWWWW..', 'WWWWWWWWWWWWW', '.SSSSSSSSSSS.'];
        self::sprite($bg, 13, 16, $cloud);
        self::sprite($bg, 38, 19, $cloud);
        self::sprite($bg, 16, 22, ['Y...Y...Y', '.Y..Y..Y.']);
        self::sprite($bg, 36, 16, ['.YY.', 'YYYY', 'YYYY', '.YY.']);
        self::sprite($roof, 29, 39, ['...GGG..W', '..GGGGGW.', '..NNNNNW.', '..GGGGGG.', 'GGGGGGGGG']);
        self::sprite($bg, 5, 52, [
            '..........N.',
            '.YYYYYYY.N..',
            'NNNNNNNNNN..',
            'NNNNNNNNN...',
            '.KK...KK....',
        ]);
        $mug = ['.WWWWWW..', 'WWWWWWWW.', '.YYYYYYSS', '.YyYyYY.S', '.YyYyYY.S', '.YyYyYYSS', '.YyYyYY..', '.SSSSSS..'];
        self::sprite($bg, 53, 49, $mug);
        self::sprite($bg, 42, 49, array_map('strrev', $mug));
    }

    private static function pentecost(array &$bg, array &$roof, int $step): void
    {
        self::sprite($bg, 14, 16, self::DOVE);
        foreach ([36, 42, 48] as $i => $x) {
            self::sprite($bg, $x, 17 + (($i + $step) % 2), self::FLAME);
        }
        foreach ([[12, 30], [34, 53]] as [$from, $to]) {
            for ($x = $from; $x <= $to; $x += 2) {
                self::put($bg, $x, 30 + (intdiv($x, 2) % 2), self::PALETTE['G']);
                self::put($bg, $x + 1, 31 - (intdiv($x, 2) % 2), self::PALETTE['g']);
            }
        }
        self::sprite($roof, 30, 39, self::FLAME);
        self::meadow($bg, 0, 24);
        foreach ([[2, 'W'], [10, 'Y'], [18, 'W']] as [$x, $color]) {
            self::sprite($bg, $x, 51, self::FLOWER, ['X' => self::PALETTE[$color]]);
        }
        self::sprite($bg, 46, 47, [
            '.....R.....',
            '....RR.....',
            '....RRR.R..',
            '...RROR.RR.',
            '..RROOORRR.',
            '.RROOYOOOR.',
            '.ROOYYYOOR.',
            '.ROYYWYYOR.',
            '..OYWWWYO..',
            '...YWWWY...',
        ]);
        self::sprite($bg, 40, 52, self::FLOWER, ['X' => self::PALETTE['W']]);
        self::sprite($bg, 58, 52, self::FLOWER, ['X' => self::PALETTE['Y']]);
    }

    private static function corpusChristi(array &$bg, array &$roof, int $step): void
    {
        $banner = ['SSSSSSS', 'XXXYXXX', 'XXXYXXX', 'XYYYYYX', 'XXXYXXX', 'XXXYXXX', 'XXXYXXX', 'XX.X.XX', 'X..X..X'];
        foreach ([[13, 'R'], [22, 'W'], [37, 'W'], [46, 'R']] as [$x, $color]) {
            self::sprite($bg, $x, 16, $banner, ['X' => self::PALETTE[$color]]);
        }
        self::sprite($roof, 30, 39, ['..Y..', 'YYYYY', '..Y..', '..Y..', '..Y..', '..Y..']);
        // Blumenteppich
        for ($x = 1; $x <= 24; $x++) {
            for ($y = 52; $y <= 56; $y++) {
                $ring = intdiv(abs((($x - 1) % 8) - 4) + abs($y - 54), 2);
                self::put($bg, $x, $y, self::PALETTE[['Y', 'R', 'W', 'G'][min(3, $ring)]]);
            }
        }
        self::sprite($bg, 47, 47, [
            '....Y....',
            '..Y.Y.Y..',
            '...YYY...',
            '.YYWWWYY.',
            '...YYY...',
            '..Y.Y.Y..',
            '....Y....',
            '....Y....',
            '...YYY...',
            '..yyyyy..',
        ]);
        foreach ([42, 58] as $x) {
            self::sprite($bg, $x, 49, ['.F.', '.F.', 'WWW', 'WWW', 'WWW', 'WWW', 'yyy', 'yyy'], self::flames($step));
        }
    }

    private static function assumption(array &$bg, array &$roof): void
    {
        self::sprite($bg, 15, 16, [
            '...YYY...',
            '.YYYYYYY.',
            '.YYNNNYY.',
            'YYNNyNNYY',
            '.YYNNNYY.',
            '.YYYYYYY.',
            '...YgY...',
            '..GGg....',
            '....gGG..',
        ]);
        self::sprite($bg, 36, 17, self::FLOWER, ['X' => self::PALETTE['V']]);
        self::sprite($bg, 42, 20, self::FLOWER, ['X' => self::PALETTE['R']]);
        self::sprite($bg, 48, 17, self::FLOWER, ['X' => self::PALETTE['B']]);
        self::sprite($roof, 29, 41, ['.P.Y.B.', 'PPPYBBB', 'GPGYGBG', '.GGGGG.']);
        self::meadow($bg, 0, 24);
        foreach ([[2, 'B'], [10, 'R'], [18, 'Y']] as [$x, $color]) {
            self::sprite($bg, $x, 51, self::FLOWER, ['X' => self::PALETTE[$color]]);
        }
        self::sprite($bg, 44, 47, [
            '.R..YY..B..V..',
            'RRR.YYYBBBVVV.',
            '.R.PPYYGBWWV..',
            '..PPPPGGWWWW..',
            '...PGGGGGWG...',
            '....GGgGGG....',
            '.....rRr......',
            '.....RRR......',
            '....GgGgG.....',
            '...G..g..G....',
        ]);
    }

    private static function unity(array &$bg, array &$roof, int $step): void
    {
        foreach ([[12, 17], [35, 17]] as $n => [$pole, $width]) {
            self::sprite($bg, $pole, 16, ['S', 'S', 'S', 'S', 'S', 'S', 'S', 'S', 'S', 'S']);
            for ($i = 0; $i < $width; $i++) {
                $wave = intdiv($i + $step + $n * 2, 4) % 2;
                foreach (['D', 'D', 'D', 'R', 'R', 'R', 'Y', 'Y', 'Y'] as $row => $color) {
                    self::put($bg, $pole + 1 + $i, 16 + $wave + $row, self::PALETTE[$color]);
                }
            }
        }
        self::bunting($bg, ['D', 'R', 'Y'], $step);
        self::sprite($roof, 32, 39, ['SDDDDD', 'SRRRRR', 'SYYYYY', 'S.....', 'S.....', 'S.....']);
        foreach ([2, 10, 18] as $x) {
            self::sprite($bg, $x, 52, ['SDDDD', 'SRRRR', 'SYYYY', 'S....', 'S....']);
        }
        self::sprite($bg, 40, 47, self::SPARK, ['X' => self::PALETTE[$step % 2 === 0 ? 'R' : 'Y']]);
        self::sprite($bg, 47, 47, [
            'SDDDDDDDD',
            'SDDDDDDDD',
            'SRRRRRRRR',
            'SRRRRRRRR',
            'SYYYYYYYY',
            'SYYYYYYYY',
            'S........',
            'S........',
            'S........',
            'S........',
        ]);
        self::sprite($bg, 58, 50, self::SPARK, ['X' => self::PALETTE[$step % 2 === 0 ? 'Y' : 'R']]);
    }

    private static function halloween(array &$bg, array &$roof, int $step): void
    {
        self::sprite($bg, 12, 16, [
            '...YYY...',
            '.YYYY....',
            '.YYY.....',
            'YYY......',
            'YYY......',
            'YYYY.....',
            '.YYYY..Y.',
            '.YYYYYYY.',
            '...YYYY..',
        ]);
        self::sprite($bg, 21, 17, $step % 2 === 0 ? self::BAT : self::BAT_UP);
        self::sprite($bg, 36, 16, $step % 2 === 0 ? self::BAT_UP : self::BAT);
        self::sprite($bg, 46, 20, $step % 2 === 0 ? self::BAT : self::BAT_UP);
        foreach ([[14, 31], [26, 30], [38, 31], [50, 30]] as $i => [$x, $y]) {
            if (($i + $step) % 4 !== 3) {
                self::sprite($bg, $x, $y, ['O.O']);
            }
        }
        self::sprite($roof, 29, 38, [
            '.....V....',
            '....VV....',
            '...VVV....',
            '...VVVV...',
            '..VVVVV...',
            '..OOOOO...',
            '..VVVVVV..',
            'VVVVVVVVVV',
        ]);
        foreach ([2, 19] as $x) {
            self::sprite($bg, $x, 52, ['.KKK.', 'KKKKK', 'KDKDK', 'KKKKK', 'gGgGg']);
        }
        $smallPumpkin = ['...g...', '.OOOOO.', 'OYOOOYO', 'OOOOOOO', 'OYYYYYO', '.OOOOO.'];
        self::sprite($bg, 9, 51, $smallPumpkin);
        self::sprite($bg, 41, 47, [
            '......g......',
            '......g......',
            '...OOOOOOO...',
            '.OOOOOOOOOOO.',
            'OOYYOOOOOYYOO',
            'OOYOOOOOOOYOO',
            'OOOOOOYOOOOOO',
            'OOYYYYYYYYYOO',
            '.OOOYOOOYOOO.',
            '...OOOOOOO...',
        ]);
        self::sprite($bg, 56, 51, $smallPumpkin);
    }

    private static function allSaints(array &$bg, int $step): void
    {
        foreach ([[13, 17], [27, 20], [36, 22], [52, 18], [3, 12], [59, 14]] as $i => [$x, $y]) {
            self::put($bg, $x, $y, self::PALETTE[($i + $step) % 2 === 0 ? 'S' : 'K']);
        }
        self::sprite($bg, 18, 16, self::TALL_CANDLE, self::flames($step));
        self::sprite($bg, 42, 16, self::TALL_CANDLE, self::flames($step + 1));
        self::meadow($bg, 0, 24);
        self::meadow($bg, 40, 63);
        self::sprite($bg, 9, 51, ['..F..', '..W..', '..W..', '..W..', 'gGWGg'], self::flames($step));
        foreach ([43, 50, 57] as $i => $x) {
            self::sprite($bg, $x, 48, self::GRAVE_CANDLE, self::flames($step + $i));
        }
    }

    private static function penitence(array &$bg, array &$roof, int $step): void
    {
        self::sprite($bg, 14, 16, [
            '.....y.....',
            '....YYY....',
            '...YYYYY...',
            '...YWYYY...',
            '...YWYYY...',
            '..YYYYYYY..',
            '.YYYYYYYYY.',
            'yyyyyyyyyyy',
            $step % 2 === 0 ? '....NN.....' : '.....NN....',
        ]);
        self::sprite($bg, 38, 16, self::DOVE);
        self::sprite($roof, 30, 40, ['..S..', 'SSSSS', '..S..', '..S..', '..S..']);
        self::sprite($bg, 9, 51, ['..F..', '..W..', '..W..', '..W..', 'gGWGg'], self::flames($step));
        self::sprite($bg, 45, 47, [
            '.......Y.......',
            '......YYY......',
            '.......Y.......',
            '......rrr......',
            '.....rrrrr.....',
            '.....SSSSS.....',
            '.rrrrSSNSSrrrr.',
            'rrrrrSNNNSrrrrr',
            'SSYSSSSSSSSSYSS',
            'SSSSSSNNNSSSSSS',
        ]);
    }

    private static function confetti(array &$bg, int $step): void
    {
        $count = count(self::CONFETTI_COLORS);
        foreach (self::SCATTER as $i => [$x, $y]) {
            self::put($bg, $x, $y + (($i + $step) % 2), self::PALETTE[self::CONFETTI_COLORS[($i + $step) % $count]]);
        }
    }

    private static function snow(array &$bg, int $step): void
    {
        foreach (self::SCATTER as $i => [$x, $y]) {
            self::put($bg, $x, $y + (($i + $step) % 3), self::PALETTE[$i % 3 === 0 ? 'S' : 'W']);
        }
    }

    /** Wimpelkette zwischen den Zuleitungen und den Messwerten. */
    private static function bunting(array &$bg, array $colors, int $step): void
    {
        $i = $step;
        foreach ([12, 17, 22, 27, 35, 40, 45, 50] as $x) {
            $color = self::PALETTE[$colors[$i % count($colors)]];
            self::sprite($bg, $x, 30, ['XXX', '.X.'], ['X' => $color]);
            $i++;
        }
    }

    private static function streamers(array &$bg, int $step): void
    {
        foreach ([[12, 30], [34, 53]] as [$from, $to]) {
            for ($x = $from; $x <= $to; $x++) {
                $color = self::CONFETTI_COLORS[(intdiv($x, 4) + $step) % count(self::CONFETTI_COLORS)];
                self::put($bg, $x, 30 + (intdiv($x, 2) % 2), self::PALETTE[$color]);
            }
        }
    }

    private static function lights(array &$bg, int $step): void
    {
        foreach ([[12, 30], [34, 53]] as [$from, $to]) {
            for ($x = $from; $x <= $to; $x++) {
                self::put($bg, $x, 30, self::PALETTE['g']);
                if ($x % 3 === 0) {
                    self::put($bg, $x, 31, self::PALETTE[['R', 'Y', 'G', 'B'][(intdiv($x, 3) + $step) % 4]]);
                }
            }
        }
    }

    private static function fireworks(array &$bg, int $step): void
    {
        $colors = ['Y', 'P', 'C', 'G'];
        foreach ([[11, 16], [21, 16], [35, 16], [45, 16]] as $i => [$x, $y]) {
            $color = self::PALETTE[$colors[($i + $step) % 4]];
            if (($i + $step) % 2 === 0) {
                self::sprite($bg, $x, $y, self::BURST, ['X' => $color]);
            } else {
                self::sprite($bg, $x + 2, $y + 2, self::SPARK, ['X' => $color]);
            }
        }
        self::sprite($bg, 1, 11, self::SPARK, ['X' => self::PALETTE[$colors[($step + 1) % 4]]]);
        self::sprite($bg, 56, 13, self::SPARK, ['X' => self::PALETTE[$colors[($step + 2) % 4]]]);
    }

    private static function luckyCharms(array &$bg): void
    {
        self::sprite($bg, 2, 52, self::CLOVER);
        self::sprite($bg, 10, 52, self::HORSESHOE);
        self::sprite($bg, 18, 52, self::CLOVER);
    }

    private static function meadow(array &$bg, int $from, int $to): void
    {
        for ($x = $from; $x <= $to; $x++) {
            self::put($bg, $x, 56, self::PALETTE[$x % 2 === 0 ? 'G' : 'g']);
            if ($x % 4 === 1) {
                self::put($bg, $x, 55, self::PALETTE['G']);
            }
        }
    }

    /** @return array<string, int> Flammenfarben F und f, je Schritt getauscht */
    private static function flames(int $step): array
    {
        return $step % 2 === 0
            ? ['F' => self::PALETTE['Y'], 'f' => self::PALETTE['O']]
            : ['F' => self::PALETTE['O'], 'f' => self::PALETTE['Y']];
    }

    /**
     * @param list<string> $rows
     * @param array<string, int> $override eigene Farben je Zeichen
     */
    private static function sprite(array &$layer, int $x0, int $y0, array $rows, array $override = []): void
    {
        foreach ($rows as $dy => $row) {
            $length = strlen($row);
            for ($dx = 0; $dx < $length; $dx++) {
                $rgb = $override[$row[$dx]] ?? self::PALETTE[$row[$dx]] ?? null;
                if ($rgb !== null) {
                    self::put($layer, $x0 + $dx, $y0 + $dy, $rgb);
                }
            }
        }
    }

    private static function put(array &$layer, int $x, int $y, int $rgb): void
    {
        if ($x >= 0 && $y >= 0 && $x < self::SIZE && $y < self::SIZE) {
            $layer[$y * self::SIZE + $x] = $rgb;
        }
    }

    /** Ostersonntag (12:00 Uhr) nach Meeus, ohne die PHP-Erweiterung calendar. */
    private static function easterSunday(int $year): int
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - ($c % 4)) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return (int) mktime(12, 0, 0, intdiv($n, 31), ($n % 31) + 1, $year);
    }

    /** 1. Advent (12:00 Uhr): vierter Sonntag vor dem 25.12. */
    private static function firstAdvent(int $year): int
    {
        $christmas = (int) mktime(12, 0, 0, 12, 25, $year);
        $weekday = (int) date('N', $christmas);

        return (int) mktime(12, 0, 0, 12, 25 - $weekday - 21, $year);
    }
}
