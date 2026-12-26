<?php

/* Aufruf: php .tools/test.php   –   Rückgabe 0 = alles bestanden */

declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(function ($n, $m, $f, $l) {
    if ((error_reporting() & $n) === 0) {
        return false; //mit @ abgefangen, bleibt aber über error_get_last() lesbar
    }
    throw new ErrorException($m, 0, $n, $f, $l);
});
date_default_timezone_set('Europe/Berlin');
require __DIR__ . '/symcon.php';
//Uhr der Prüfungen: das Modul wird mit time() -> Clock::now() geladen
class Clock
{
    public static int $t = 1800000000;
    public static function now(): int { return self::$t; }
}
$code = file_get_contents(__DIR__ . '/../Zeitmaschine/module.php');
$code = preg_replace('/(?<![\w>:])time\(\)/', '\Clock::now()', $code);
$code = str_replace("__DIR__ . '/", "'" . realpath(__DIR__ . '/../Zeitmaschine') . "/", $code);
eval(substr($code, 5));

$pass = 0;
$fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    Sym::reset();
    Clock::$t = 1800000000;
    try {
        $fn();
        $pass++;
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $fail++;
        echo "  FEHLER $name: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function same($expected, $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new Exception($what . ' erwartet ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ', ist ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}
function has(string $needle, string $hay, bool $yes = true): void
{
    if (str_contains($hay, $needle) !== $yes) {
        throw new Exception(($yes ? 'fehlt: ' : 'darf nicht vorkommen: ') . $needle . ' in ' . mb_substr($hay, 0, 400));
    }
}
/** Den Timer laufen lassen, bis Einlesen und Anmelden fertig sind */
function settle(Zeitmaschine $z): void
{
    for ($n = 0; $n < 40; $n++) {
        $z->Sync();
        if ($z->timers['Sync'] === 0) {
            return;
        }
    }
    throw new Exception('Einlesen wird nicht fertig');
}
function machine(array $props = []): Zeitmaschine
{
    Sym::pump();
    $id = ++Sym::$next;
    Sym::$o[$id] = Sym::object(1, 0, 'Zeitmaschine');
    Sym::$conf[$id] = [];
    $z = new Zeitmaschine($id);
    $z->Create();
    $z->properties = array_merge($z->properties, $props);
    Sym::$instances = [$z];
    $z->ApplyChanges();
    settle($z);
    return $z;
}
/** Änderung ausführen, Meldungen zustellen, Zeit vergehen lassen */
function act(callable $fn, int $seconds = 60): void
{
    $fn();
    Sym::pump();
    Clock::$t += $seconds;
}
/** Dauerhaft gespeicherter Verlauf im Klartext */
function stored(Zeitmaschine $z): string
{
    $h = json_decode($z->attributes['History'], true);
    foreach ($h['payloads'] as $p) {
        $h['klartext'][] = json_decode(gzinflate(base64_decode($p)), true);
    }
    return json_encode($h, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function rows(Zeitmaschine $z): array
{
    return json_decode($z->GetHistory(), true);
}

test('Alle Arten zurück und wieder vor', function () {
    $a = Sym::create(0, 0, 'Erdgeschoss');
    $b = Sym::create(0, 0, 'Obergeschoss');
    $v = Sym::create(2, $a, 'Licht Flur');
    $l = Sym::create(6, $a, 'Verweis');
    $s = Sym::create(3, $a, 'Skript');
    $i = Sym::create(1, $a, 'Gerät', ['Host' => '192.168.1.1', 'Port' => 502, 'Ein' => true]);
    $z = machine();
    $before = [Sym::$o, Sym::$conf, Sym::$scripts];
    act(fn () => IPS_SetName($v, 'Lampe'));
    act(fn () => IPS_SetParent($v, $b));
    act(fn () => IPS_SetPosition($v, 7));
    act(fn () => IPS_SetHidden($v, true));
    act(fn () => IPS_SetDisabled($v, true));
    act(fn () => IPS_SetIcon($v, 'Bulb'));
    act(fn () => IPS_SetInfo($v, 'Hallo'));
    act(fn () => IPS_SetLinkTargetID($l, $v));
    act(fn () => IPS_SetScriptContent($s, "<?php\necho 'ü';"));
    act(fn () => Sym::configure($i, ['Host' => '192.168.1.2', 'Port' => 503]));
    $after = [Sym::$o, Sym::$conf, Sym::$scripts];
    same(10, count(rows($z)));
    for ($n = 0; $n < 10; $n++) {
        act(fn () => has('Rückgängig gemacht:', $z->Undo()));
    }
    same($before, [Sym::$o, Sym::$conf, Sym::$scripts], 'zurück');
    same(10, count(rows($z)), 'Zurücksetzen darf keine neuen Schritte erzeugen');
    same('ℹ️ Es gibt nichts rückgängig zu machen.', $z->Undo());
    for ($n = 0; $n < 10; $n++) {
        act(fn () => has('Wiederholt:', $z->Redo()));
    }
    same($after, [Sym::$o, Sym::$conf, Sym::$scripts], 'wieder vor');
    same(10, count(rows($z)));
});

test('Schritte tragen einen Klartext-Namen', function () {
    $a = Sym::create(0, 0, 'Erdgeschoss');
    $b = Sym::create(0, 0, 'Obergeschoss');
    $v = Sym::create(2, $a, 'Licht Flur');
    $i = Sym::create(1, 0, 'Gerät', ['Port' => 1]);
    $z = machine();
    act(fn () => IPS_SetParent($v, $b));
    act(fn () => IPS_SetHidden($v, true));
    act(fn () => Sym::configure($i, ['Port' => 2]));
    $r = array_column(rows($z), 'Step');
    same("Gerät (#$i): Einstellungen geändert (Port von 1 nach 2)", $r[0]);
    same("Licht Flur (#$v): versteckt", $r[1]);
    same("Licht Flur (#$v): verschoben von „Erdgeschoss“ nach „Obergeschoss“", $r[2]);
});

test('Standard sind 100 Schritte, ältere nur zur Anzeige', function () {
    $ids = [];
    for ($n = 0; $n < 105; $n++) {
        $ids[] = Sym::create(0, 0, "K$n");
    }
    $z = machine();
    foreach ($ids as $id) {
        act(fn () => IPS_SetName($id, 'neu'));
    }
    $states = array_count_values(array_column(rows($z), 'State'));
    same(['kann zurück' => 100, 'nur Anzeige' => 5], $states);
    $n = 0;
    while (!str_contains($z->Undo(), 'nichts rückgängig')) {
        Sym::pump();
        $n++;
    }
    same(100, $n);
    same('neu', IPS_GetName($ids[4]));
    same('K5', IPS_GetName($ids[5]));
});

test('Einzelner Schritt aus der Mitte', function () {
    $v = Sym::create(2, 0, 'A');
    $w = Sym::create(2, 0, 'B');
    $z = machine();
    act(fn () => IPS_SetName($v, 'A2'));
    act(fn () => IPS_SetName($w, 'B2'));
    $z->UndoStep(1);
    same(['A', 'B2'], [IPS_GetName($v), IPS_GetName($w)]);
    has('markieren', $z->UndoStep(0));
});

test('Inzwischen anders geändert: nichts überschreiben', function () {
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    act(fn () => IPS_SetName($v, 'B'));
    act(fn () => IPS_SetName($v, 'C'));
    has('inzwischen anders', $z->UndoStep(1));
    same('C', IPS_GetName($v));
    same('inzwischen anders geändert', rows($z)[1]['State']);
    act(fn () => $z->Undo());
    same('B', IPS_GetName($v));
});

test('Einstellungen: spätere andere Änderungen bleiben erhalten', function () {
    $i = Sym::create(1, 0, 'I', ['A' => 1, 'B' => 1.0, 'T' => 'x']);
    $z = machine();
    act(fn () => Sym::configure($i, ['A' => 2]));
    act(fn () => Sym::configure($i, ['B' => 2.5]));
    act(fn () => $z->UndoStep(1));
    same([1, 2.5, 'x'], array_values(Sym::$conf[$i]));
    Sym::$pending = true;
    has('noch nicht übernommen', $z->Undo());
    same(2.5, Sym::$conf[$i]['B']);
});

test('Zugangsdaten: nie sichtbar, nie dauerhaft gespeichert', function () {
    $i = Sym::create(1, 0, 'I', ['Password' => 'geheimALT', 'Egal' => 'unscheinbarALT', 'Pin' => 1111]);
    $s = Sym::create(3, 0, 'S');
    Sym::$scripts[$s] = "<?php \$password = 'skriptALT';";
    $z = machine();
    act(fn () => Sym::configure($i, ['Password' => 'geheimNEU', 'Pin' => 2222]));
    act(fn () => Sym::configure($i, ['Egal' => 'unscheinbarNEU']));
    act(fn () => IPS_SetScriptContent($s, "<?php \$password = 'skriptNEU';"));
    act(fn () => IPS_SetInfo($i, 'password: infoNEU'));
    foreach (['geheim', '1111', '2222', 'unscheinbar', 'skriptALT', 'skriptNEU', 'infoNEU'] as $x) {
        has($x, $z->GetHistory(), false);
        has($x, $z->GetConfigurationForm(), false);
    }
    foreach (['geheim', '1111', '2222', 'infoNEU'] as $x) {
        has($x, stored($z), false);
    }
    has('skriptALT', stored($z), false);
    has('"o":' . $i, stored($z)); //Gegenprobe: das Entpacken der Prüfung funktioniert
    for ($n = 0; $n < 4; $n++) {
        act(fn () => has('Rückgängig gemacht', $z->Undo()));
    }
    same(['geheimALT', 'unscheinbarALT', 1111], array_values(Sym::$conf[$i]));
});

test('Neustart: Verlauf bleibt, Schritte mit Geheimnis nicht', function () {
    $v = Sym::create(2, 0, 'A');
    $i = Sym::create(1, 0, 'I', ['Password' => 'x']);
    $z = machine();
    act(fn () => IPS_SetName($v, 'B'));
    act(fn () => Sym::configure($i, ['Password' => 'y']));
    $z->buffers = [];
    $z->messages = [];
    $z->ApplyChanges();
    settle($z);
    same(['nicht mehr verfügbar', 'kann zurück'], array_column(rows($z), 'State'));
    act(fn () => $z->Undo());
    same('A', IPS_GetName($v));
    act(fn () => IPS_SetName($v, 'C'));
    same(3, rows($z)[0]['StepID'], 'Nummern laufen weiter');
});

test('Start von Symcon: Verlauf sofort da, Änderungen erst nach dem Einlesen', function () {
    $v = Sym::create(2, 0, 'A');
    $w = Sym::create(2, 0, 'Weg');
    $z = machine();
    act(fn () => IPS_SetName($v, 'B'));
    act(fn () => Sym::delete($w));
    [$before, $saved] = [rows($z), $z->attributes['History']];
    $z->buffers = $z->messages = $z->fields = [];
    $z->timers = array_map(fn () => 0, $z->timers);
    Sym::$runlevel = 10102;
    try {
        $z->ApplyChanges();
    } finally {
        Sym::$runlevel = 10103;
    }
    same($before, rows($z), 'gleich nach dem Start');
    same(0, $z->timers['Sync'], 'wartet auf Symcon');
    $form = json_encode(json_decode($z->GetConfigurationForm()), JSON_UNESCAPED_UNICODE);
    has('schon zu sehen', $form);
    has('im Papierkorb', $form);
    $bin = $before[0]['StepID'];
    foreach ([$z->Undo(), $z->UndoStep($before[1]['StepID']), $z->Restore($bin), $z->AskRestore($bin), $z->AskUndoStep($before[1]['StepID']), $z->AskUndo(), $z->ClearHistory()] as $text) {
        has('liest den jetzigen Stand noch ein', $text);
    }
    same([], $z->fields, 'kein Rückfragefenster');
    act(fn () => IPS_SetPosition($v, 9)); //richtet sich beim Start ein Modul selbst ein
    same(['B', $saved], [IPS_GetName($v), $z->attributes['History']], 'nichts verändert');
    $z->MessageSink(0, 0, 10001, []);
    same(30000, $z->timers['Sync']);
    settle($z);
    same($before, rows($z), 'nach dem Einlesen');
    has('beobachtet', $z->GetConfigurationForm());
    act(fn () => has('Rückgängig gemacht', $z->Undo()));
    same('A', IPS_GetName($v));
    has('1 von 1', $z->Restore($bin));
    byName('Weg');
});

test('Modul wird mitten in der Verarbeitung neu geladen: Verlauf bleibt', function () {
    $v = Sym::create(2, 0, 'A');
    $w = Sym::create(2, 0, 'W');
    foreach (['leer', 'schon wieder geladen', 'abgebaut'] as $case) {
        $z = machine();
        act(fn () => IPS_SetName($v, 'B' . $case));
        $saved = $z->attributes['History'];
        Sym::$onRead = function () use ($z, $case) {
            Sym::$onRead = null;
            $z->buffers = [];
            $z->tornDown = $case === 'abgebaut';
            if ($case === 'schon wieder geladen') { //der neue Ladevorgang war schneller
                $new = clone $z;
                (new ReflectionMethod($new, 'loadHistory'))->invoke($new);
                $z->buffers = $new->buffers;
            }
        };
        act(fn () => IPS_SetName($w, 'W' . $case));
        same($saved, $z->attributes['History'], $case);
        $z->tornDown = false;
        $z->buffers = [];
        $z->messages = [];
        $z->ApplyChanges();
        settle($z);
        $before = rows($z)[0]['StepID'];
        act(fn () => has('Rückgängig gemacht', $z->Undo()));
        act(fn () => IPS_SetName($w, 'neu' . $case));
        same($before + 1, rows($z)[0]['StepID']);
    }
});

test('Automatische Änderungen fallen heraus', function () {
    $v = Sym::create(2, 0, 'Automat');
    $w = Sym::create(2, 0, 'Hand');
    $z = machine();
    act(fn () => IPS_SetName($w, 'Hand 2'));
    for ($n = 0; $n < 50; $n++) {
        act(fn () => IPS_SetHidden($v, $n % 2 === 0));
    }
    same(1, count(rows($z)));
    has('Hand 2', rows($z)[0]['Step']);
    $auto = json_decode($z->buffers['Auto'], true);
    same(50, $auto["$v:hidden"]['n']);
    has('Automat (#', $z->GetConfigurationForm());
    //Dasselbe Objekt, andere Art: zählt weiter
    act(fn () => IPS_SetParent($v, $w));
    same(2, count(rows($z)));
    $z->ResetFilter();
    act(fn () => IPS_SetHidden($v, true));
    same(3, count(rows($z)));
});

test('Gelöschtes Objekt: der Filter vergisst es, die ID kann neu vergeben werden', function () {
    $v = Sym::create(2, 0, 'Alt');
    $w = Sym::create(2, 0, 'Bleibt');
    $z = machine();
    foreach ([$v, $w] as $id) {
        for ($n = 0; $n < 3; $n++) {
            act(fn () => IPS_SetHidden($id, $n % 2 === 0));
        }
    }
    has((string) $v, $z->attributes['Auto']);
    act(fn () => Sym::delete($v), 3600);
    has((string) $v, $z->attributes['Auto'], false);
    has((string) $w, $z->attributes['Auto']);
    Sym::$next = $v - 1; //dieselbe ID noch einmal
    $neu = 0;
    act(function () use (&$neu) { $neu = Sym::create(2, 0, 'Neu'); });
    same($v, $neu);
    act(fn () => IPS_SetHidden($neu, true));
    has("Neu (#$neu): versteckt", rows($z)[0]['Step']);
});

test('Gleichmäßiger Takt wird erkannt, Ausprobieren von Hand nicht', function () {
    $i = Sym::create(1, 0, 'Takt', ['N' => 0]);
    $j = Sym::create(1, 0, 'Hand', ['N' => 0]);
    $z = machine();
    for ($n = 1; $n <= 12; $n++) {
        act(fn () => Sym::configure($i, ['N' => $n]), 60);
    }
    same(0, count(rows($z)));
    foreach ([20, 95, 40, 200, 33, 71, 300, 25, 48, 130] as $n => $wait) {
        act(fn () => Sym::configure($j, ['N' => $n + 1]), $wait);
    }
    same(10, count(rows($z)));
});

test('Was ein Modul beim Übernehmen nachzieht, gehört zum selben Schritt', function () {
    $i = Sym::create(1, 0, 'I', ['Modus' => 0]);
    $c = Sym::create(2, $i, 'Kind');
    $z = machine();
    Sym::$onApply = fn () => IPS_SetHidden($c, Sym::$conf[$i]['Modus'] === 1);
    foreach ([1, 0, 1, 0, 1] as $m) {
        act(fn () => Sym::configure($i, ['Modus' => $m]), 37 + $m * 90);
    }
    same(5, count(rows($z)));
    has('versteckt', rows($z)[0]['Step']);
    act(fn () => $z->Undo());
    same([0, false], [Sym::$conf[$i]['Modus'], Sym::$o[$c]['ObjectIsHidden']]);
    same(5, count(rows($z)));
});

test('Mehrere Objekte auf einmal verschoben: ein Schritt', function () {
    $a = Sym::create(0, 0, 'A');
    $b = Sym::create(0, 0, 'B');
    $ids = [];
    for ($n = 0; $n < 15; $n++) {
        $ids[] = Sym::create(2, $a, "V$n");
    }
    $z = machine();
    act(function () use ($ids, $b) {
        foreach ($ids as $id) {
            IPS_SetParent($id, $b);
        }
    });
    same(1, count(rows($z)));
    has('und 5 weitere', rows($z)[0]['Step']);
    act(fn () => $z->Undo());
    same(15, count(IPS_GetChildrenIDs($a)));
});

test('Anlegen und Löschen im Verlauf', function () {
    $alt = Sym::create(2, 0, 'Alt');
    $z = machine();
    $neu = 0;
    act(function () use (&$neu) { $neu = Sym::create(1, 0, 'Neu', ['P' => 1]); });
    same(["Neu (#$neu): angelegt"], array_column(rows($z), 'Step'));
    act(fn () => IPS_SetName($neu, 'Später'));
    act(fn () => Sym::configure($neu, ['P' => 2]));
    same(3, count(rows($z)), 'neues Objekt wird beobachtet');
    act(fn () => Sym::delete($alt));
    has("Alt (#$alt): gelöscht", rows($z)[0]['Step']);
    same('im Papierkorb', rows($z)[0]['State']);
    has('nicht (mehr)', $z->UndoStep(rows($z)[0]['StepID']));
    //kurzlebige Hilfsobjekte hinterlassen nichts
    $vorher = count(rows($z));
    act(function () { $t = Sym::create(3, 0, 'Hilfsskript'); Sym::pump(); Sym::delete($t); });
    same($vorher, count(rows($z)));
});

test('Hilfsobjekt verschwindet mitten im Lesen', function () {
    foreach (['object', 'children'] as $where) {
        Sym::reset();
        $z = machine();
        Sym::$vanish = 'Kurz';
        Sym::$vanishAt = $where;
        act(function () { $t = Sym::create(3, 0, 'Kurz'); Sym::pump(); Sym::send($t, 10402, []); });
        same([], rows($z), $where);
    }
});

test('Hilfsobjekt ist weg, bevor das Modul angemeldet ist', function () {
    $z = machine();
    Sym::$goneBeforeWatch = true;
    act(fn () => Sym::create(3, 0, 'Kurz'));
    Sym::$goneBeforeWatch = false;
    same([], rows($z));
    $echt = 0;
    act(function () use (&$echt) { $echt = Sym::create(2, 0, 'Echt'); });
    same(["Echt (#$echt): angelegt"], array_column(rows($z), 'Step'));
});

test('Löschmeldung verpasst: Hilfsobjekte verschwinden trotzdem aus dem Verlauf', function () {
    $z = machine();
    $kurz = $echt = 0;
    act(function () use (&$kurz, &$echt) { $kurz = Sym::create(3, 0, 'Kurz'); $echt = Sym::create(2, 0, 'Echt'); }, 5);
    same(1, count(rows($z)));
    has('Kurz', rows($z)[0]['Step']);
    Sym::delete($kurz);
    Sym::$queue = []; //Meldung geht verloren
    $z->RefreshExtras();
    same(["Echt (#$echt): angelegt"], array_column(rows($z), 'Step'));
    //danach arbeitet alles normal weiter
    act(fn () => IPS_SetName($echt, 'Umbenannt'), 60);
    act(fn () => IPS_SetName($echt, 'Umbenannt 2'));
    has('Umbenannt 2', rows($z)[0]['Step']);
});

test('Schritt an gelöschtem Objekt', function () {
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    act(fn () => IPS_SetName($v, 'B'));
    act(fn () => Sym::delete($v));
    has('gibt es nicht mehr', $z->Undo());
});

test('Früherer Ort weg oder innerhalb des Objekts', function () {
    $a = Sym::create(0, 0, 'A');
    $b = Sym::create(0, 0, 'B');
    $c = Sym::create(0, $a, 'C');
    $z = machine();
    act(fn () => IPS_SetParent($c, $b));
    act(fn () => IPS_SetParent($a, $c));
    has('innerhalb', $z->UndoStep(1));
    act(fn () => IPS_SetParent($a, 0));
    act(fn () => IPS_SetParent($c, 0));
    act(fn () => Sym::delete($b));
    has('früheren Ort gibt es nicht', $z->Undo());
});

test('Hin und zurück in einem Zug ergibt keinen Schritt', function () {
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    act(function () use ($v) { IPS_SetName($v, 'B'); Sym::pump(); IPS_SetName($v, 'A'); });
    same(0, count(rows($z)));
});

test('Ausnahmeliste gilt auch für alles darunter', function () {
    $a = Sym::create(0, 0, 'A');
    $v = Sym::create(2, $a, 'V');
    $z = machine(['Ignore' => json_encode([['ObjectID' => $a]])]);
    act(fn () => IPS_SetName($v, 'X'));
    act(fn () => Sym::create(2, $a, 'Y'));
    same(0, count(rows($z)));
});

test('Skript in fremder Kodierung kommt bytegenau zurück', function () {
    $s = Sym::create(3, 0, 'S');
    Sym::$scripts[$s] = "<?php // \xFC\xE4";
    $z = machine();
    act(fn () => IPS_SetScriptContent($s, '<?php // neu'));
    act(fn () => $z->Undo());
    same("<?php // \xFC\xE4" === Sym::$scripts[$s], true);
});

test('Gesamtabzug bricht ab: nächster Versuch liest einzeln', function () {
    $i = Sym::create(1, 0, 'I', ['P' => 1]);
    Sym::$snapshotFails = true;
    try {
        machine();
        throw new Exception('hätte abbrechen müssen');
    } catch (Error $e) {
    }
    $z = Sym::$instances[0];
    same(60000, $z->timers['Sync']);
    settle($z);
    act(fn () => Sym::configure($i, ['P' => 2]));
    act(fn () => $z->Undo());
    same(1, Sym::$conf[$i]['P']);
});

test('Änderungen während des Anmeldens', function () {
    $ids = [];
    for ($n = 0; $n < 200; $n++) {
        $ids[] = Sym::create(2, 0, "V$n");
    }
    $z = machine(['Active' => false]);
    $z->properties['Active'] = true;
    $z->ApplyChanges();
    $z->Sync();
    $z->Sync();
    has('wird eingelesen', json_encode(json_decode($z->GetConfigurationForm()), JSON_UNESCAPED_UNICODE));
    foreach ($ids as $id) {
        IPS_SetName($id, 'früh');
    }
    Sym::pump();
    Clock::$t += 60;
    $n = count(rows($z));
    settle($z);
    act(fn () => IPS_SetName($ids[199], 'A'));
    act(fn () => IPS_SetName($ids[0], 'A'));
    same($n + 2, count(rows($z)));
    has('von „früh“ nach „A“', rows($z)[1]['Step']);
    foreach ($ids as $id) {
        same(true, count($z->messages[$id]) >= 9);
    }
});

test('Aus- und wieder einschalten', function () {
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    $z->properties['Active'] = false;
    $z->ApplyChanges();
    same(104, $z->status);
    act(fn () => IPS_SetName($v, 'B'));
    same(0, count(rows($z)));
    $z->properties['Active'] = true;
    $z->ApplyChanges();
    settle($z);
    act(fn () => IPS_SetName($v, 'C'));
    act(fn () => $z->Undo());
    same('B', IPS_GetName($v));
});

test('Verlauf leeren', function () {
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    act(fn () => IPS_SetName($v, 'B'));
    $z->ClearHistory();
    same([], rows($z));
    same('ℹ️ Es gibt nichts rückgängig zu machen.', $z->Undo());
});

// ---------------------------------------------------------------- Papierkorb

function byName(string $name): int
{
    $found = array_keys(array_filter(Sym::$o, fn ($o) => $o['ObjectName'] === $name));
    same(1, count($found), 'Anzahl „' . $name . '“');
    return $found[0];
}
/** Löscht wie die Konsole von unten nach oben */
function removeTree(int $id): void
{
    foreach (IPS_GetChildrenIDs($id) as $child) {
        removeTree($child);
    }
    Sym::delete($id);
}
function bin(Zeitmaschine $z): array
{
    return array_values(array_filter(rows($z), fn ($r) => $r['State'] === 'im Papierkorb'));
}
function restored(Zeitmaschine $z): string
{
    $text = '';
    act(function () use ($z, &$text) { $text = $z->Restore(bin($z)[0]['StepID']); });
    return $text;
}

test('Papierkorb: ganzer Zweig kommt mit allen Einstellungen und neuen IDs zurück', function () {
    Sym::$modules = [
        '{IO}'  => ['conf' => ['Host' => '', 'Port' => 0]],
        '{GER}' => ['conf' => ['Quelle' => 0, 'Liste' => '[]', 'Port' => 0, 'Neu' => 5], 'vars' => ['Power' => 2, 'Mode' => 1], 'io' => '{IO}']
    ];
    $draussen = Sym::create(2, 0, 'Draußen');
    $k = Sym::create(0, 0, 'Keller');
    Sym::$o[$k]['ObjectInfo'] = 'Beschreibung';
    Sym::$o[$k]['ObjectPosition'] = 4;
    Sym::$o[$k]['ObjectIcon'] = 'House';
    $io = Sym::create(1, $k, 'Schnittstelle', ['Host' => '10.0.0.1', 'Port' => 502]);
    Sym::$x[$io]['module'] = '{IO}';
    $soll = Sym::create(2, $k, 'Sollwert');
    Sym::$x[$soll] = ['type' => 2, 'profile' => '~Switch', 'presentation' => ['MIN' => 0]];
    $g = Sym::create(1, $k, 'Gerät', []);
    Sym::$x[$g] = ['module' => '{GER}', 'connection' => $io];
    Sym::$conf[$g] = ['Quelle' => $soll, 'Liste' => json_encode([['Var' => $soll, 'Fremd' => $draussen]]), 'Port' => $soll, 'Alt' => 1];
    $p = Sym::create(2, $g, 'Leistung Keller');
    Sym::$x[$p] = ['type' => 2, 'action' => 0];
    Sym::$o[$p]['ObjectIdent'] = 'Power';
    Sym::$o[$p]['ObjectIsHidden'] = true;
    $eigen = Sym::create(2, $g, 'Eigene darunter');
    Sym::$x[$eigen] = ['type' => 3];
    $s = Sym::create(3, $k, 'Skript');
    Sym::$scripts[$s] = "<?php SetValue($soll, GetValue($draussen)); // 1$soll $soll.5";
    Sym::$x[$soll]['action'] = $s;
    $l = Sym::create(6, $k, 'Verweis');
    Sym::$o[$l]['link'] = $p;
    $e = Sym::create(4, $s, 'Auslöser');
    $event = ['EventType' => 0, 'EventActive' => true, 'EventLimit' => 0, 'TriggerType' => 4, 'TriggerVariableID' => $p, 'TriggerValue' => 1.5, 'TriggerSubsequentExecution' => true,
        'EventConditions' => [1 => ['ID' => 1, 'ParentID' => 0, 'Operation' => 1, 'TimeRules' => [['ID' => 1, 'Comparison' => 3, 'Value' => hms(9, 0, 0)]]],
            0 => ['ID' => 0, 'ParentID' => 0, 'Operation' => 0, 'VariableRules' => [['ID' => 1, 'VariableID' => $soll, 'Comparison' => 2, 'Type' => 1, 'Value' => $p]]]],
        'EventActionID' => '{A}', 'EventActionParameters' => ['VAR' => $soll]];
    Sym::$x[$e]['event'] = $event;
    //Außerhalb: benutzt den Sollwert weiter
    $fremd = Sym::create(3, 0, 'Fremdes Skript');
    Sym::$scripts[$fremd] = "<?php echo GetValue($soll);";

    $z = machine();
    act(fn () => removeTree($k));
    same(1, count(bin($z)), 'ein Eintrag');
    same(9, bin($z)[0]['Count']);
    $alles = array_keys(Sym::$o);
    $text = restored($z);
    has('Wiederhergestellt: 9 von 9', $text);
    has('Fremdes Skript (#' . $fremd . ')', $text);
    has('ausgeschaltet', $text);
    same("<?php echo GetValue($soll);", Sym::$scripts[$fremd], 'Fremdes bleibt unverändert');

    [$K, $IO, $SOLL, $G, $P, $S, $L, $E] = array_map('byName', ['Keller', 'Schnittstelle', 'Sollwert', 'Gerät', 'Leistung Keller', 'Skript', 'Verweis', 'Auslöser']);
    same([], array_intersect([$K, $IO, $SOLL, $G, $P, $S, $L, $E], $alles), 'neue IDs');
    same(['Beschreibung', 4, 'House', 0], [Sym::$o[$K]['ObjectInfo'], Sym::$o[$K]['ObjectPosition'], Sym::$o[$K]['ObjectIcon'], Sym::$o[$K]['ParentID']]);
    same([$K, $K, $K, $G, $G, $S], array_map('IPS_GetParent', [$IO, $G, $SOLL, $P, byName('Eigene darunter'), $E]));
    same($IO, Sym::$x[$G]['connection']);
    same(['Host' => '10.0.0.1', 'Port' => 502], Sym::$conf[$IO]);
    same(['Quelle' => $SOLL, 'Liste' => json_encode([['Var' => $SOLL, 'Fremd' => $draussen]]), 'Port' => $soll, 'Neu' => 5], Sym::$conf[$G]);
    same(['Power', true, 2], [Sym::$o[$P]['ObjectIdent'], Sym::$o[$P]['ObjectIsHidden'], Sym::$x[$P]['type']], 'Statusvariable übernommen');
    same(['type' => 2, 'profile' => '~Switch', 'presentation' => ['MIN' => 0], 'action' => $S], Sym::$x[$SOLL]);
    same("<?php SetValue($SOLL, GetValue($draussen)); // 1$soll $soll.5", Sym::$scripts[$S]);
    same($P, Sym::$o[$L]['link']);
    $x = Sym::$x[$E]['event'];
    same([false, $P, 1.5, true, $SOLL], [$x['EventActive'], $x['TriggerVariableID'], $x['TriggerValue'], $x['TriggerSubsequentExecution'], $x['EventActionParameters']['VAR']]);
    same([[$SOLL, $P], hms(9, 0, 0)], [[$x['EventConditions'][0]['VariableRules'][0]['VariableID'], $x['EventConditions'][0]['VariableRules'][0]['Value']], $x['EventConditions'][1]['TimeRules'][0]['Value']]);
    //Vom Modul nebenbei angelegte Schnittstelle wird genannt, nicht gelöscht
    has('von keiner anderen Instanz benutzt', $text);

    same([], bin($z));
    has('nicht (mehr)', $z->Restore(array_values(array_filter(rows($z), fn ($r) => $r['State'] === 'wiederhergestellt'))[0]['StepID']));
    same(1, count(array_filter(Sym::$o, fn ($o) => $o['ObjectName'] === 'Keller')), 'kein doppeltes Anlegen');
});

test('Papierkorb: Wochenplan und zyklisches Ereignis', function () {
    $s = Sym::create(3, 0, 'S');
    $w = Sym::create(4, $s, 'Wochenplan');
    $c = Sym::create(4, $s, 'Zyklisch');
    $plan = ['EventType' => 2, 'EventActive' => false, 'ScheduleActions' => [['ID' => 1, 'Name' => 'Warm', 'Color' => 255, 'ActionID' => '{A}', 'ActionParameters' => ['VALUE' => 2]]],
        'ScheduleGroups' => [['ID' => 0, 'Days' => 127, 'Points' => [['ID' => 3, 'Start' => hms(8, 30, 0), 'ActionID' => 1]]]]];
    $cyc = ['EventType' => 1, 'EventActive' => false, 'CyclicDateType' => 2, 'CyclicDateValue' => 1, 'CyclicDateDay' => 0, 'CyclicDateDayValue' => 0, 'CyclicTimeType' => 1, 'CyclicTimeValue' => 5,
        'CyclicDateFrom' => dmy(1, 2, 2026), 'CyclicDateTo' => dmy(0, 0, 0), 'CyclicTimeFrom' => hms(6, 0, 0), 'CyclicTimeTo' => hms(22, 0, 0)];
    Sym::$x[$w]['event'] = $plan;
    Sym::$x[$c]['event'] = $cyc;
    $z = machine();
    act(fn () => removeTree($s));
    has('3 von 3', restored($z));
    $sorted = function (array $a) { ksort($a); return $a; };
    same($sorted($plan), $sorted(Sym::$x[byName('Wochenplan')]['event']));
    same($sorted($cyc), $sorted(Sym::$x[byName('Zyklisch')]['event']));
});

test('Papierkorb: Änderungen an Ereignissen und Verbindungen werden nachgeführt', function () {
    $v = Sym::create(2, 0, 'V');
    $z = machine();
    same(60000, $z->timers['Refresh']);
    Sym::$x[$v] = ['type' => 1, 'profile' => '~Switch'];
    for ($n = 0; $n < 16; $n++) {
        same(true, $z->RefreshExtras());
    }
    same('0', $z->buffers['NextExtra']);
    act(fn () => Sym::delete($v));
    restored($z);
    same('~Switch', Sym::$x[byName('V')]['profile']);
});

/** Variable mit Archiv, wie sie nach längerem Betrieb aussieht */
function logged(string $name, int $parent, array $values, int $type = 0, bool $graph = true, int $vartype = 2): int
{
    Sym::$log ??= [];
    $id = Sym::create(2, $parent, $name);
    Sym::$x[$id] = ['type' => $vartype, 'value' => end($values), 'updated' => 5];
    Sym::$log[$id] = ['on' => true, 'type' => $type, 'graph' => $graph, 'v' => $values, 'first' => 1700000000, 'sums' => true, 'zeros' => true];
    return $id;
}

test('Archiv: Werte, Zählertyp, Graph und Summen kommen zurück, keine falsche 0', function () {
    $k = Sym::create(0, 0, 'K');
    $zaehler = logged('Zähler', $k, [10.0, 12.5], 1, false);
    $messwert = logged('Messwert', $k, [20.5, 21.0]);
    $schalter = logged('Schalter', $k, [false, true], 0, true, 0);
    $ohne = Sym::create(2, $k, 'Ohne Archiv');
    $z = machine();
    $soll = Sym::$log;
    act(fn () => removeTree($k));
    same([false, 0, true], [Sym::$log[$zaehler]['on'], Sym::$log[$zaehler]['type'], Sym::$log[$zaehler]['graph']], 'Symcon vergisst es');
    $text = restored($z);
    has('5 von 5', $text);
    has('Bitte beachten', $text, false);
    foreach (['Zähler' => $zaehler, 'Messwert' => $messwert, 'Schalter' => $schalter] as $name => $old) {
        $ist = Sym::$log[byName($name)];
        ksort($ist);
        ksort($soll[$old]);
        same($soll[$old], $ist, $name);
        same(end($soll[$old]['v']), Sym::$x[byName($name)]['value'], $name . ' steht auf dem letzten Wert');
        same(false, isset(Sym::$log[$old]), 'nichts bleibt unter der alten ID');
    }
    same([false, false], [isset(Sym::$log[byName('Ohne Archiv')]), isset(Sym::$x[byName('Ohne Archiv')]['value'])]);
    same('[]', $z->attributes['Sums']);
});

test('Archiv: Statusvariable, die das Modul selbst schon aufzeichnet oder beschreibt', function () {
    Sym::$modules = ['{M}' => ['conf' => ['P' => 0], 'vars' => ['E' => 2], 'live' => 9.0]];
    $i = Sym::create(1, 0, 'I', ['P' => 7]);
    Sym::$x[$i]['module'] = '{M}';
    $v = logged('Energie', $i, [5.0, 6.0], 1);
    Sym::$o[$v]['ObjectIdent'] = 'E';
    $z = machine();
    act(fn () => removeTree($i));
    has('2 von 2', restored($z));
    $n = byName('Energie');
    same([[5.0, 6.0, 9.0], true, 1, 9.0], [Sym::$log[$n]['v'], Sym::$log[$n]['on'], Sym::$log[$n]['type'], Sym::$x[$n]['value']], 'echter neuer Wert bleibt');
});

test('Archiv: Variable gibt es schon wieder', function () {
    foreach (['ohne Archiv', 'mit Archiv'] as $case) {
        Sym::reset();
        $k = Sym::create(0, 0, 'K');
        $v = logged('V', $k, [1.0, 2.0], 1);
        Sym::$o[$v]['ObjectIdent'] = 'E';
        $z = machine();
        act(fn () => Sym::delete($v));
        $neu = $case === 'mit Archiv' ? logged('V', $k, [7.0]) : Sym::create(2, $k, 'V');
        Sym::$x[$neu] = ['type' => 2, 'value' => 7.0, 'updated' => 5];
        Sym::$o[$neu]['ObjectIdent'] = 'E';
        Sym::pump();
        $text = restored($z);
        if ($case === 'mit Archiv') {
            has('schon ein eigenes Archiv', $text);
            has('#' . $v, $text);
            same([[7.0], [1.0, 2.0]], [Sym::$log[$neu]['v'], Sym::$log[$v]['v']], 'beide unverändert');
        } else {
            has('der schon wieder vorhandenen Variable zugeordnet', $text);
            has('Nur das Archiv wurde', $text);
            same([[1.0, 2.0, 7.0], true, 1, 7.0], [Sym::$log[$neu]['v'], Sym::$log[$neu]['on'], Sym::$log[$neu]['type'], Sym::$x[$neu]['value']]);
        }
    }
});

test('Archiv: Daten weg, Einstellung unbekannt, Umzug abgelehnt, ID neu vergeben', function () {
    $ids = [];
    foreach (['weg', 'unbekannt', 'klemmt', 'vergeben'] as $n) {
        $ids[$n] = logged($n, 0, [3.0], 1);
    }
    Sym::$log[$ids['unbekannt']]['on'] = false;
    $z = machine();
    foreach ($ids as $id) {
        act(fn () => Sym::delete($id));
    }
    unset(Sym::$log[$ids['weg']]);
    Sym::$log[$ids['klemmt']]['stuck'] = true;
    Sym::$o[$ids['vergeben']] = Sym::object(0, 0, 'Fremd');
    $texts = [];
    foreach (array_reverse(bin($z)) as $i => $row) {
        $texts[] = $z->Restore($row['StepID']);
        Sym::pump();
    }
    has('keine Archivdaten mehr', $texts[0]);
    same([true, 1], [Sym::$log[byName('weg')]['on'], Sym::$log[byName('weg')]['type']]);
    has('Aufzeichnung ist ausgeschaltet', $texts[1]);
    same([false, [3.0]], [Sym::$log[byName('unbekannt')]['on'], Sym::$log[byName('unbekannt')]['v']]);
    has('nicht zuordnen', $texts[2]);
    has('#' . $ids['klemmt'], $texts[2]);
    same([3.0], Sym::$log[$ids['klemmt']]['v'], 'Daten bleiben liegen');
    same(true, isset(Sym::$log[$ids['vergeben']]), 'fremde Daten bleiben');
    same(false, isset(Sym::$log[byName('vergeben')]));
});

test('Archiv: Summen werden nachgeholt, wenn Symcon die Neuberechnung ablehnt', function () {
    $a = logged('A', 0, [1.0], 1);
    $b = logged('B', 0, [2.0], 1);
    $z = machine();
    act(function () use ($a, $b) { Sym::delete($a); Sym::delete($b); });
    Sym::$sumsFail = 3;
    has('noch berechnet', restored($z));
    $ids = [byName('A'), byName('B')];
    same($ids, json_decode($z->attributes['Sums'], true));
    same(60000, $z->timers['Refresh']);
    for ($n = 0; $n < 4; $n++) {
        $z->RefreshExtras();
    }
    same([[], true, true], [json_decode($z->attributes['Sums'], true), Sym::$log[$ids[0]]['sums'], Sym::$log[$ids[1]]['sums']]);
});

test('Archiv: Einstellung wird aufgefrischt', function () {
    $v = logged('V', 0, [1.0]);
    Sym::$log[$v]['on'] = false;
    $z = machine();
    Sym::$log[$v]['on'] = true;
    Sym::$log[$v]['type'] = 1;
    for ($n = 0; $n < 16; $n++) {
        $z->RefreshExtras();
    }
    act(fn () => Sym::delete($v));
    restored($z);
    same([true, 1], [Sym::$log[byName('V')]['on'], Sym::$log[byName('V')]['type']]);
});

test('Zugangsdaten: Auswahllisten und JSON sind keine, versteckte Kennwörter schon', function () {
    $liste = fn ($x) => ['PRESENTATION' => '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}', 'MAX' => 1.0, 'OPTIONS' => json_encode([['Value' => 1.0, 'Caption' => 'Küche/Bad'] + $x])];
    $harmlos = Sym::create(2, 0, 'Auswahl');
    Sym::$x[$harmlos] = ['type' => 1, 'presentation' => $liste([])];
    $info = Sym::create(0, 0, 'Notiz');
    Sym::$o[$info]['info'] = '{ "a": 1.0 }';
    $geheim = Sym::create(2, 0, 'Geheim');
    Sym::$x[$geheim] = ['type' => 1, 'presentation' => $liste(['Password' => 'geheimXY'])];
    $aktion = Sym::create(4, 0, 'Aktion');
    Sym::$x[$aktion]['event'] = eventData(['EventType' => 1, 'EventActionID' => '{A}', 'EventActionParameters' => ['SCRIPT' => '$password = "geheimXY";']]);
    $z = machine();
    foreach ([$harmlos, $info, $geheim, $aktion] as $id) {
        act(fn () => removeTree($id));
    }
    has('geheimXY', stored($z), false);
    $z->buffers = $z->messages = [];
    $z->ApplyChanges();
    settle($z);
    $zustand = [];
    foreach (rows($z) as $r) {
        $zustand[explode(' (#', $r['Step'])[0]] = $r['State'];
    }
    same(['Aktion' => 'nicht mehr verfügbar', 'Geheim' => 'nicht mehr verfügbar', 'Notiz' => 'im Papierkorb', 'Auswahl' => 'im Papierkorb'], $zustand);
    restored($z);
    restored($z);
    same($liste([]), Sym::$x[byName('Auswahl')]['presentation']);
});

test('Zugangsdaten: Passwortfelder mit unauffälligem Namen kennt das Modul aus dem Formular', function () {
    $feld = ['type' => 'PasswordTextBox', 'name' => 'InstallCode'];
    $liste = ['type' => 'List', 'name' => 'Geraete', 'columns' => [['name' => 'Zugang', 'edit' => ['type' => 'PasswordTextBox']]]];
    Sym::$modules = [
        '{M}' => ['version' => '1.0', 'form' => [['type' => 'ExpansionPanel', 'items' => [$feld]], $liste]],
        '{N}' => ['version' => '1.0', 'form' => [['type' => 'ValidationTextBox', 'name' => 'InstallCode']]]
    ];
    $neu = function (string $name, string $modul, array $conf) {
        $id = Sym::create(1, 0, $name, $conf);
        Sym::$x[$id]['module'] = $modul;
        return $id;
    };
    $a = $neu('A', '{M}', ['InstallCode' => 'blau', 'Geraete' => '[]', 'P' => 1]);
    $b = $neu('B', '{M}', ['InstallCode' => 'geheimXY', 'Geraete' => '[]']);
    $c = $neu('C', '{M}', ['InstallCode' => '', 'Geraete' => '[{"Zugang":"geheimXY"}]']);
    $d = $neu('D', '{N}', ['InstallCode' => 'harmlos']);
    $e = $neu('E', '{M}', ['InstallCode' => 4711, 'Geraete' => '[]']);
    $z = machine();
    //Vor dem ersten Durchgang ist nichts bekannt: wird nachträglich entfernt
    act(fn () => Sym::configure($a, ['InstallCode' => 'geheimXY']));
    act(fn () => Sym::configure($e, ['InstallCode' => 4712]));
    act(fn () => Sym::delete($b));
    act(fn () => Sym::delete($c));
    act(fn () => Sym::delete($d));
    has('geheimXY', stored($z));
    has('4712', $z->GetHistory());
    $z->RefreshExtras();
    has('geheimXY', stored($z), false);
    has('4712', stored($z) . $z->GetHistory() . $z->GetConfigurationForm(), false);
    has('harmlos', stored($z));
    has('geheimXY', $z->attributes['Forms'], false);
    //Danach sofort
    act(fn () => Sym::configure($a, ['InstallCode' => 'geheimZZ']));
    has('geheimZZ', stored($z), false);
    act(fn () => Sym::configure($a, ['P' => 2]));
    //Ohne Neustart lässt sich alles zurückholen, danach nur Harmloses
    has('1 von 1', $z->Restore(array_values(array_filter(rows($z), fn ($r) => str_starts_with($r['Step'], 'B (#')))[0]['StepID']));
    $z->buffers = $z->messages = [];
    $z->ApplyChanges();
    settle($z);
    $zustand = [];
    foreach (rows($z) as $r) {
        $zustand[explode(' ', $r['Step'])[0]] ??= $r['State'];
    }
    same(['im Papierkorb', 'nicht mehr verfügbar'], [$zustand['D'], $zustand['C']]);
});

test('Zugangsdaten: Formulare nur einmal, gebremst, nie von Gerätesuchen', function () {
    Sym::$modules = ['{K}' => ['type' => 4, 'version' => '1'], '{S}' => ['type' => 5, 'version' => '1'], '{F}' => ['version' => '1', 'form' => false], '{V}' => ['version' => '1']];
    $ids = [];
    foreach (['{K}', '{S}', '{F}', '{V}', '{V}'] as $modul) {
        $ids[] = $id = Sym::create(1, 0, 'I', ['P' => 1]);
        Sym::$x[$id]['module'] = $modul;
    }
    for ($n = 0; $n < 12; $n++) {
        Sym::$modules["{W$n}"] = ['version' => '1'];
        Sym::$x[Sym::create(1, 0, 'W', [])]['module'] = "{W$n}";
    }
    $z = machine();
    $z->RefreshExtras();
    same(10, count(Sym::$opened), 'je Durchgang');
    for ($n = 0; $n < 9; $n++) {
        $z->RefreshExtras();
    }
    $mal = array_count_values(Sym::$opened);
    same([null, null, 5, 1, null], array_map(fn ($id) => $mal[$id] ?? null, $ids));
    same(false, isset($mal[$z->InstanceID]));
    //Geänderte Instanz: ihr Formular kann andere Felder zeigen
    Sym::$x[$ids[4]]['form'] = [['type' => 'PasswordTextBox', 'name' => 'Losung']];
    act(fn () => Sym::configure($ids[4], ['P' => 2]));
    $z->RefreshExtras();
    $z->RefreshExtras();
    same(1, array_count_values(Sym::$opened)[$ids[4]]);
    same(['Losung'], json_decode($z->attributes['Forms'], true)['{V}']['f']);
    //Nach einem Modul-Update neu, Bekanntes bleibt
    Sym::$modules['{V}']['version'] = '2';
    $z->RefreshExtras();
    same(2, array_count_values(Sym::$opened)[$ids[3]]);
    same(['Losung'], json_decode($z->attributes['Forms'], true)['{V}']['f']);
});

test('Papierkorb: Rückfrage nennt, was nicht zurückkommt', function () {
    Sym::$modules = ['{M}' => ['conf' => ['P' => 0]]];
    $k = Sym::create(0, 0, 'K');
    $i = Sym::create(1, 0, 'I', ['P' => 7]);
    Sym::$x[$i]['module'] = '{M}';
    $v = Sym::create(2, 0, 'V');
    $l = logged('L', 0, [1.0]);
    $m = Sym::create(5, 0, 'Bild');
    $z = machine();
    $worte = ['intern gespeichert', 'letzten Sekunden', 'ohne Archiv', 'Medienobjekte'];
    foreach ([[$k, null], [$i, 0], [$l, 1], [$v, 2], [$m, 3]] as [$id, $nr]) {
        act(fn () => Sym::delete($id));
        same('', $z->AskRestore(bin($z)[0]['StepID']));
        $text = $z->fields['BinAskText']['caption'];
        has('nicht zurück', $text, $nr !== null);
        foreach ($worte as $n => $wort) {
            has($wort, $text, $n === $nr);
        }
    }
    has('IPSView', $z->Restore(array_values(array_filter(bin($z), fn ($r) => str_starts_with($r['Step'], 'I (#')))[0]['StepID']));
    has('IPSView', $z->Restore(array_values(array_filter(bin($z), fn ($r) => str_starts_with($r['Step'], 'V (#')))[0]['StepID']), false);
});

test('Papierkorb: übersteht Neustart, Zugangsdaten nicht', function () {
    Sym::$modules = ['{M}' => ['conf' => ['Password' => '', 'P' => 0]]];
    $v = Sym::create(2, 0, 'V');
    $i = Sym::create(1, 0, 'I', ['Password' => 'geheimXY', 'P' => 7]);
    Sym::$x[$i]['module'] = '{M}';
    $z = machine();
    act(fn () => Sym::delete($v));
    act(fn () => Sym::delete($i));
    has('geheimXY', stored($z), false);
    has('geheimXY', $z->GetConfigurationForm() . $z->GetHistory(), false);
    $kopie = clone $z;
    $kopie->buffers = $kopie->messages = [];
    Sym::$instances = [$kopie];
    $kopie->ApplyChanges();
    settle($kopie);
    same(['nicht mehr verfügbar', 'im Papierkorb'], array_column(rows($kopie), 'State'));
    has('1 von 1', restored($kopie));
    byName('V');
    //Ohne Neustart geht es
    has('1 von 1', $z->Restore(rows($z)[0]['StepID']));
    same(['Password' => 'geheimXY', 'P' => 7], Sym::$conf[byName('I')]);
});

test('Papierkorb: Modul fehlt oder Symcon legt nichts an: nichts geht verloren', function () {
    foreach (['fehlt' => 'nicht mehr installiert', 'geht nicht' => 'konnte das Objekt nicht anlegen'] as $case => $message) {
        Sym::reset();
        $k = Sym::create(0, 0, 'K');
        $i = Sym::create(1, $k, 'I', ['P' => 7]);
        Sym::$x[$i]['module'] = '{M}';
        $v = Sym::create(2, $i, 'Unter I');
        $m = Sym::create(5, $k, 'Bild');
        $z = machine();
        act(fn () => removeTree($k));
        Sym::$modules = $case === 'fehlt' ? [] : ['{M}' => ['fails' => true]];
        $text = restored($z);
        has('1 von 4', $text);
        has($message, $text);
        has('Medienobjekte', $text);
        same(3, bin($z)[0]['Count'], 'Rest bleibt im Papierkorb');
        Sym::$modules = ['{M}' => ['conf' => ['P' => 0]]];
        has('2 von 3', restored($z));
        same(byName('K'), IPS_GetParent(byName('I')), 'findet den inzwischen neuen Ort');
        same([7, byName('I')], [Sym::$conf[byName('I')]['P'], IPS_GetParent(byName('Unter I'))]);
        has('Es wurde nichts wiederhergestellt', restored($z));
        same('Wurzel', IPS_GetName(0));
    }
});

test('Papierkorb: Ort weg, Ziel weg, Objekt schon wieder da', function () {
    $k = Sym::create(0, 0, 'K');
    $ziel = Sym::create(2, 0, 'Ziel');
    $l = Sym::create(6, $k, 'L');
    Sym::$o[$l]['link'] = $ziel;
    $i = Sym::create(1, 0, 'I', []);
    $sv = Sym::create(2, $i, 'Status');
    Sym::$o[$sv]['ObjectIdent'] = 'X';
    $z = machine();
    act(fn () => Sym::delete($l));
    act(fn () => Sym::delete($k));
    act(fn () => Sym::delete($ziel));
    act(fn () => Sym::delete($sv));
    $wieder = Sym::create(2, $i, 'Neu vom Modul');
    Sym::$o[$wieder]['ObjectIdent'] = 'X';
    has("Gibt es schon wieder (#$wieder)", restored($z));
    same('Neu vom Modul', IPS_GetName($wieder));
    $text = $z->Restore(rows($z)[count(rows($z)) - 1]['StepID']);
    has('obersten Ebene', $text);
    has('Ziel der Verknüpfung', $text);
    same(0, IPS_GetParent(byName('L')));
});

test('Papierkorb: viel auf einmal gelöscht, nichts geht verloren', function () {
    $k = Sym::create(0, 0, 'K');
    for ($n = 0; $n < 60; $n++) {
        $s = Sym::create(3, $k, "S$n");
        Sym::$scripts[$s] = '<?php //' . base64_encode(random_bytes(3000));
    }
    $vorher = array_values(Sym::$scripts);
    $z = machine();
    act(fn () => removeTree($k));
    same(true, count(bin($z)) > 1, 'verteilt');
    while (count(bin($z)) > 0) {
        restored($z);
    }
    $nachher = array_values(Sym::$scripts);
    sort($vorher);
    sort($nachher);
    same(true, $vorher === $nachher);
    same(60, count(array_filter(Sym::$o, fn ($o) => $o['ObjectType'] === 3 && $o['ParentID'] === byName('K'))));
});

/** Drückt den Knopf im Rückfragefenster, so wie er im Formular steht */
function confirmAsk(Zeitmaschine $z): string
{
    same(true, $z->fields['Ask']['visible'], 'Fenster offen');
    same(1, preg_match('/^echo ZEIT_(UndoStep|RedoStep|Rewire)\(\$id, (?:(\d+)|\'([^\']*)\')\);$/', $z->fields['AskButton']['onClick'], $m), $z->fields['AskButton']['onClick']);
    $text = '';
    act(function () use ($z, $m, &$text) { $text = $z->{$m[1]}($m[1] === 'Rewire' ? $m[3] : (int) $m[2]); });
    return $text;
}

test('Rückfrage bei Rückgängig und Wiederholen: nennt den Schritt und hält ihn fest', function () {
    $a = Sym::create(0, 0, 'Eins');
    $i = Sym::create(1, 0, 'Gerät', ['Host' => 'x', 'Password' => 'geheimXY']);
    $z = machine();
    has('ℹ️', $z->AskUndo());
    has('ℹ️', $z->AskRedo());
    has('zuerst einen Schritt', $z->AskUndoStep(0));
    has('nicht (mehr)', $z->AskUndoStep(99));
    same(false, isset($z->fields['Ask']), 'ohne Schritt kein Fenster');
    act(fn () => IPS_SetName($a, 'Zwei'));
    act(fn () => 0, 10);
    same('', $z->AskUndo());
    has('wird rückgängig gemacht', $z->fields['AskText']['caption']);
    has('von „Eins“ nach „Zwei“', $z->fields['AskText']['caption']);
    has('Instanzen', $z->fields['AskText']['caption'], false);
    same('Jetzt rückgängig machen', $z->fields['AskButton']['caption']);
    same('Zwei', IPS_GetName($a), 'Fragen ändert nichts');
    //Während das Fenster offen ist, kommt ein neuer Schritt dazu
    act(fn () => Sym::configure($i, ['Host' => 'y', 'Password' => 'geheimXY']));
    has('✅ Rückgängig gemacht', confirmAsk($z));
    same(['Eins', 'y'], [IPS_GetName($a), Sym::$conf[$i]['Host']], 'der gezeigte Schritt, nicht der neueste');
    same(false, $z->fields['Ask']['visible'], 'Fenster zu');
    same('', $z->AskRedo());
    has('wird wiederholt', $z->fields['AskText']['caption']);
    same('Jetzt wiederholen', $z->fields['AskButton']['caption']);
    has('✅ Wiederholt', confirmAsk($z));
    same('Zwei', IPS_GetName($a));
    same('', $z->AskUndoStep(rows($z)[0]['StepID']));
    has('arbeiten sofort', $z->fields['AskText']['caption']);
    has('geheimXY', json_encode($z->fields), false);
    confirmAsk($z);
    same('x', Sym::$conf[$i]['Host']);
});

test('Papierkorb: Rückfrage nennt den Inhalt und hält den Eintrag fest', function () {
    $a = Sym::create(0, 0, 'Alt');
    $b = Sym::create(0, 0, 'Neu');
    $z = machine();
    act(fn () => Sym::delete($a));
    act(fn () => Sym::delete($b));
    $rows = bin($z);
    same(2, count($rows));
    $vorher = count(Sym::$o);
    same('', $z->AskRestore($rows[0]['StepID']));
    same($vorher, count(Sym::$o), 'Fragen legt nichts an');
    same(true, $z->fields['BinAsk']['visible']);
    has("Neu (#$b)", $z->fields['BinAskText']['caption']);
    has('Alt (#', $z->fields['BinAskText']['caption'], false);
    same('echo ZEIT_Restore($id, ' . $rows[0]['StepID'] . ');', $z->fields['BinAskButton']['onClick']);
    has('1 von 1', $z->Restore($rows[0]['StepID']));
    same(false, $z->fields['BinAsk']['visible'], 'Fenster zu');
    byName('Neu');
    has('nicht (mehr)', $z->AskRestore($rows[0]['StepID']));
    same(false, $z->fields['BinAsk']['visible']);
    has('zuerst einen Eintrag', $z->AskRestore(0));
    same(1, count(bin($z)), 'der andere bleibt');
});

// ---------------------------------------------------------------- Umhängen auf die neue ID

function places(Zeitmaschine $z): array
{
    return json_decode($z->fields['Places']['values'] ?? '[]', true);
}
/** Hakt an, was die Prüfung vorgibt, sonst die Vorauswahl, und drückt den Knopf */
function rewire(Zeitmaschine $z, ?callable $pick = null): string
{
    $keys = array_column(array_filter(places($z), $pick ?? fn ($r) => $r['Use']), 'Key');
    $text = '';
    act(function () use ($z, $keys, &$text) { $text = $z->Rewire(json_encode(array_values($keys))); });
    return $text;
}
function eventData(array $data): array
{
    return $data + ['EventActive' => true, 'EventLimit' => 0, 'EventConditions' => []];
}
/** Messwert wird gelöscht und wiederhergestellt, draußen verwenden ihn viele */
function world(): array
{
    Sym::$modules = ['{IO}' => ['conf' => ['Host' => '']], '{GER}' => ['conf' => []]];
    $k = Sym::create(0, 0, 'Weg');
    $o = ['v' => Sym::create(2, $k, 'Messwert'), 's' => Sym::create(3, $k, 'Schalter'), 'io' => Sym::create(1, $k, 'Schnittstelle', ['Host' => 'x'])];
    Sym::$x[$o['io']]['module'] = '{IO}';
    $o['andere'] = Sym::create(2, 0, 'Andere');
    $o['link'] = Sym::create(6, 0, 'Verweis');
    Sym::$o[$o['link']]['link'] = $o['v'];
    $o['akt'] = Sym::create(2, 0, 'Bedienung');
    Sym::$x[$o['akt']] = ['type' => 1, 'action' => $o['s'], 'presentation' => ['OBJ' => $o['v'], 'MAX' => 3.0, 'COLOR' => $o['v'], 'OPTIONS' => json_encode([['Value' => $o['v'], 'Color' => $o['v']]])]];
    $o['ger'] = Sym::create(1, 0, 'Gerät', ['Quelle' => $o['v'], 'Liste' => json_encode([['Var' => $o['v'], 'Fremd' => $o['andere']]]), 'Name' => 'bleibt']);
    Sym::$x[$o['ger']] = ['module' => '{GER}', 'connection' => $o['io']];
    $o['skript'] = Sym::create(3, 0, 'Rechner');
    Sym::$scripts[$o['skript']] = "<?php echo GetValue({$o['v']}) + 1{$o['v']};";
    $o['port'] = Sym::create(1, 0, 'Dienst', ['Port' => $o['v']]);
    $o['aus'] = Sym::create(4, 0, 'Auslöser');
    Sym::$x[$o['aus']]['event'] = eventData(['EventType' => 0, 'TriggerType' => 4, 'TriggerVariableID' => $o['v'], 'TriggerValue' => $o['v'], 'TriggerSubsequentExecution' => true,
        'EventConditions' => [0 => ['ID' => 0, 'ParentID' => 0, 'Operation' => 0, 'VariableRules' => [
            ['ID' => 1, 'VariableID' => $o['v'], 'Comparison' => 2, 'Type' => 0, 'Value' => $o['v']], ['ID' => 2, 'VariableID' => $o['andere'], 'Comparison' => 1, 'Type' => 1, 'Value' => $o['v']]]]],
        'EventActionID' => '{A}', 'EventActionParameters' => ['VARIABLE' => $o['v'], 'SCRIPT' => "SetValue({$o['v']}, 1);"]]);
    $o['plan'] = Sym::create(4, 0, 'Plan');
    Sym::$x[$o['plan']]['event'] = eventData(['EventType' => 2, 'ScheduleGroups' => [], 'ScheduleActions' => [['ID' => 1, 'Name' => 'Warm', 'Color' => 255, 'ActionID' => '{A}', 'ActionParameters' => ['VARIABLE' => $o['v']]]]]);
    $o['k'] = $k;
    return $o;
}

test('Umhängen: Vorauswahl ändert nur eindeutige Stellen, Haken den Rest', function () {
    $o = world();
    $z = machine();
    act(fn () => removeTree($o['k']));
    $vorher = [Sym::$o, Sym::$conf, Sym::$scripts, Sym::$x];
    $text = restored($z);
    has('noch eine alte ID verwenden: 9.', $text);
    has('Verweis (#' . $o['link'] . ')', $text);
    foreach (['link', 'akt', 'ger', 'skript', 'aus', 'plan', 'port'] as $n) {
        same([$vorher[0][$o[$n]], $vorher[1][$o[$n]] ?? 0, $vorher[2][$o[$n]] ?? 0, $vorher[3][$o[$n]]], [Sym::$o[$o[$n]], Sym::$conf[$o[$n]] ?? 0, Sym::$scripts[$o[$n]] ?? 0, Sym::$x[$o[$n]]], 'Wiederherstellen ändert draußen nichts: ' . $n);
    }
    [$V, $S, $IO] = array_map('byName', ['Messwert', 'Schalter', 'Schnittstelle']);
    $rows = places($z);
    same([4, 9], [count(array_filter($rows, fn ($r) => $r['Use'])), count($rows)]);
    same([true, true, true], [$z->fields['Places']['visible'], $z->fields['PlacesButton']['visible'], $z->fields['PlacesHint']['visible']]);
    has("Messwert: #{$o['v']} → #$V", json_encode($rows, JSON_UNESCAPED_UNICODE));
    has("Schnittstelle: #{$o['io']} → #$IO", json_encode($rows, JSON_UNESCAPED_UNICODE));
    has('Einstellungen (Quelle, Liste)', json_encode($rows, JSON_UNESCAPED_UNICODE));
    has('Dienst (#' . $o['port'] . ')', $z->FindOldIDs()); //Port: nur Hinweis

    $n = count(rows($z));
    $text = rewire($z);
    has('✅ Auf die neue ID umgehängt: 4 von 4 Stellen.', $text);
    same($V, Sym::$o[$o['link']]['link']);
    same($S, Sym::$x[$o['akt']]['action']);
    same($IO, Sym::$x[$o['ger']]['connection']);
    $e = Sym::$x[$o['aus']]['event'];
    same([$V, $o['v'], true, true], [$e['TriggerVariableID'], $e['TriggerValue'], $e['TriggerSubsequentExecution'], $e['EventActive']], 'Vergleichswert und Zustand bleiben');
    same([[1, $V, $o['v']], [2, $o['andere'], $V]], array_map(fn ($r) => [$r['ID'], $r['VariableID'], $r['Value']], $e['EventConditions'][0]['VariableRules']));
    same($o['v'], $e['EventActionParameters']['VARIABLE'], 'nicht angehakt');
    same($vorher[1][$o['ger']], Sym::$conf[$o['ger']], 'nicht angehakt');
    same($n + 1, count(rows($z)), 'genau ein Schritt, keine doppelte Aufzeichnung');
    same('kann zurück', rows($z)[0]['State']);

    same(5, count(places($z)));
    has('5 von 5', rewire($z, fn () => true));
    same(['Quelle' => $V, 'Liste' => json_encode([['Var' => $V, 'Fremd' => $o['andere']]]), 'Name' => 'bleibt'], Sym::$conf[$o['ger']]);
    same("<?php echo GetValue($V) + 1{$o['v']};", Sym::$scripts[$o['skript']]);
    same(['OBJ' => $V, 'MAX' => 3.0, 'COLOR' => $o['v'], 'OPTIONS' => json_encode([['Value' => $V, 'Color' => $o['v']]])], Sym::$x[$o['akt']]['presentation'], 'Farben bleiben');
    same(['VARIABLE' => $V, 'SCRIPT' => "SetValue($V, 1);"], Sym::$x[$o['aus']]['event']['EventActionParameters']);
    same([['ID' => 1, 'Name' => 'Warm', 'Color' => 255, 'ActionID' => '{A}', 'ActionParameters' => ['VARIABLE' => $V]]], Sym::$x[$o['plan']]['event']['ScheduleActions']);
    same($o['v'], Sym::$conf[$o['port']]['Port'], 'Port bleibt');
    same([], places($z));
    same(false, $z->fields['Places']['visible']);
    $z->RefreshExtras();
    same($n + 2, count(rows($z)));
});

test('Umhängen: Farben sind keine IDs', function () {
    $v = Sym::create(2, 0, 'Messwert');
    $farbe = Sym::create(2, 0, 'Nur Farbe');
    Sym::$x[$farbe] = ['type' => 1, 'presentation' => ['COLOR' => $v, 'INTERVALS' => json_encode([['ColorValue' => $v]])]];
    $plan = Sym::create(4, 0, 'Plan');
    Sym::$x[$plan]['event'] = eventData(['EventType' => 2, 'ScheduleGroups' => [], 'ScheduleActions' => [['ID' => 1, 'Name' => 'Warm', 'Color' => $v, 'ScriptText' => '']]]);
    $kachel = Sym::create(1, 0, 'Kachel', ['BackgroundColor' => $v]);
    $lampe = Sym::create(1, 0, 'Lampe', ['Color' => $v, 'ColorGrid' => $v, 'ColorVariableID' => $v, 'Farbvariable' => $v, 'Liste' => json_encode([['Var' => $v, 'Farbe' => $v]])]);
    $z = machine();
    act(fn () => removeTree($v));
    restored($z);
    $V = byName('Messwert');
    same([$lampe], array_map(fn ($r) => (int) $r['Key'], places($z)));
    $text = $z->FindOldIDs();
    has('Kachel (#' . $kachel . ')', $text); //in Einstellungen nur ein Hinweis
    same([false, false], [str_contains($text, 'Nur Farbe'), str_contains($text, 'Plan (#')]);
    has('1 von 1', rewire($z, fn () => true));
    same(['Color' => $v, 'ColorGrid' => $v, 'ColorVariableID' => $V, 'Farbvariable' => $V, 'Liste' => json_encode([['Var' => $V, 'Farbe' => $v]])], Sym::$conf[$lampe]);
    same($v, Sym::$x[$farbe]['presentation']['COLOR']);
});

test('Umhängen: Rückfrage listet die Stellen und ändert erst nach Bestätigung', function () {
    $o = world();
    $z = machine();
    act(fn () => removeTree($o['k']));
    restored($z);
    has('⚠️ Bitte zuerst mindestens einen', $z->AskRewire('[]'));
    has('⚠️ Bitte zuerst mindestens einen', $z->AskRewire(json_encode(["1:link:x'); IPS_Shutdown(); ('"]))); //nichts Fremdes im Knopf
    same(false, isset($z->fields['Ask']));
    $keys = array_column(array_filter(places($z), fn ($r) => $r['Use'] || str_contains($r['Place'], 'Einstellungen')), 'Key');
    same('', $z->AskRewire(json_encode($keys)));
    $text = $z->fields['AskText']['caption'];
    has('umgehängt werden: 5', $text);
    has('Verweis (#' . $o['link'] . '): Ziel der Verknüpfung', $text);
    has('nicht zurückstellen', $text);
    same('Jetzt umhängen', $z->fields['AskButton']['caption']);
    same($o['v'], Sym::$o[$o['link']]['link'], 'Fragen ändert nichts');
    //Eine Stelle ändert sich, während das Fenster offen ist
    act(fn () => IPS_SetLinkTargetID($o['link'], $o['andere']));
    has('⚠️ Auf die neue ID umgehängt: 4 von 5', confirmAsk($z));
    same([$o['andere'], byName('Messwert')], [Sym::$o[$o['link']]['link'], Sym::$conf[$o['ger']]['Quelle']]);
    same(false, $z->fields['Ask']['visible'], 'Fenster zu');
    has('⛔', $z->AskRewire(json_encode([$keys[0]])));
    //Nur Rücknehmbares: kein Hinweis
    $keys = array_column(array_filter(places($z), fn ($r) => str_contains($r['Place'], 'Skripttext')), 'Key');
    same('', $z->AskRewire(json_encode($keys)));
    has('nicht zurückstellen', $z->fields['AskText']['caption'], false);
});

test('Umhängen: zurück geht, was Symcon zulässt, der Rest bleibt richtig stehen', function () {
    $o = world();
    $z = machine();
    act(fn () => removeTree($o['k']));
    restored($z);
    rewire($z, fn () => true);
    $V = byName('Messwert');
    $text = '';
    act(function () use ($z, &$text) { $text = $z->Undo(); });
    has('⚠️ Rückgängig gemacht:', $text);
    has('(4 von 9 Änderungen)', $text);
    has('Das vorher verwendete Objekt gibt es nicht mehr.', $text);
    same([$o['v'], $V, $V], [Sym::$conf[$o['ger']]['Quelle'], Sym::$o[$o['link']]['link'], Sym::$x[$o['aus']]['event']['TriggerVariableID']]);
    same($o['v'], Sym::$x[$o['aus']]['event']['EventActionParameters']['VARIABLE']);
    act(function () use ($z, &$text) { $text = $z->Redo(); });
    has('✅ Wiederholt:', $text);
    same([$V, $V], [Sym::$conf[$o['ger']]['Quelle'], Sym::$x[$o['aus']]['event']['EventActionParameters']['VARIABLE']]);
});

test('Umhängen: seit der Anzeige geändert, abgelehnt oder nichts angehakt', function () {
    $o = world();
    $z = machine();
    has('ℹ️ Bisher hat kein', $z->FindOldIDs());
    act(fn () => removeTree($o['k']));
    restored($z);
    has('⚠️ Bitte zuerst mindestens einen', $z->Rewire('[]'));
    has('⚠️ Bitte zuerst mindestens einen', $z->Rewire('kaputt'));
    $n = count(rows($z));
    //Von Hand anders gesetzt, nachdem die Liste erschienen ist
    act(fn () => IPS_SetLinkTargetID($o['link'], $o['andere']));
    $text = rewire($z, fn ($r) => str_contains($r['Object'], 'Verweis'));
    has('⛔ Es wurde nichts geändert.', $text);
    has('hat sich seit der Anzeige geändert', $text);
    same($o['andere'], Sym::$o[$o['link']]['link']);
    same($n + 1, count(rows($z)), 'kein leerer Schritt');
    //Instanz mit offenen Änderungen
    Sym::$pending = true;
    has('noch nicht übernommen', rewire($z, fn ($r) => str_contains($r['Place'], 'Einstellungen')));
    same($o['v'], Sym::$conf[$o['ger']]['Quelle']);
    Sym::$pending = false;
    same($n + 1, count(rows($z)));
    //Fremde Schlüssel ändern nichts
    has('⛔', $z->Rewire(json_encode([$o['andere'] . ':name:0123456789ab', '0:link:0123456789ab'])));
});

test('Umhängen: Verbindung wird gefunden, auch wenn Symcon sie beim Löschen trennt', function () {
    $o = world();
    $z = machine();
    act(function () use ($o) { Sym::$x[$o['ger']]['connection'] = 0; removeTree($o['k']); });
    for ($i = 0; $i < 20; $i++) {
        $z->RefreshExtras();
    }
    restored($z);
    has('✅', rewire($z, fn ($r) => str_contains($r['Place'], 'Verbindung')));
    same(byName('Schnittstelle'), Sym::$x[$o['ger']]['connection']);

    //Inzwischen woanders angeschlossen: nicht anbieten
    Sym::reset();
    $o = world();
    $z = machine();
    act(fn () => removeTree($o['k']));
    $neu = Sym::create(1, 0, 'Andere Schnittstelle', []);
    act(fn () => Sym::$x[$o['ger']]['connection'] = $neu);
    restored($z);
    same([], array_filter(places($z), fn ($r) => str_contains($r['Place'], 'Verbindung')));
});

test('Umhängen: übersteht Neustart, Kette aus zwei Wiederherstellungen, nichts Geheimes sichtbar', function () {
    $o = world();
    Sym::$scripts[$o['skript']] = "<?php \$password = 'geheimXY'; echo GetValue({$o['v']});";
    Sym::$conf[$o['ger']]['Password'] = 'geheimXY';
    Sym::$x[$o['aus']]['event']['EventActionParameters'] = ['VARIABLE' => $o['v'], 'Password' => 'geheimXY'];
    $z = machine();
    act(fn () => removeTree($o['k']));
    restored($z);
    //Wiederhergestelltes wird noch einmal gelöscht und wiederhergestellt: alte IDs zeigen trotzdem aufs Neueste
    act(fn () => 0, 700);
    $V1 = byName('Messwert');
    act(fn () => Sym::delete($V1));
    restored($z);
    $V2 = byName('Messwert');
    $z->buffers = [];
    $z->ApplyChanges();
    settle($z);
    $z->FindOldIDs();
    same(9, count(places($z)));
    rewire($z, fn () => true);
    same([$V2, $V2, $V2], [Sym::$o[$o['link']]['link'], Sym::$conf[$o['ger']]['Quelle'], Sym::$x[$o['aus']]['event']['TriggerVariableID']]);
    has('geheimXY', stored($z) . $z->GetHistory() . json_encode($z->fields) . $z->GetConfigurationForm(), false);
});

test('Umhängen: zu groß für den Verlauf wird nicht angefasst, viel auf einmal verteilt sich', function () {
    $k = Sym::create(0, 0, 'Weg');
    $v = Sym::create(2, $k, 'Messwert');
    mt_srand(5);
    $rand = fn (int $n) => implode('', array_map(fn () => md5((string) mt_rand()) . ' ', range(1, $n)));
    $s = [];
    for ($i = 0; $i < 6; $i++) {
        $s[$i] = Sym::create(3, 0, 'Skript ' . $i);
        Sym::$scripts[$s[$i]] = "<?php echo GetValue($v); //" . $rand(600);
    }
    $gross = Sym::create(3, 0, 'Riese');
    Sym::$scripts[$gross] = "<?php echo GetValue($v); //" . $rand(2400);
    $z = machine();
    act(fn () => Sym::delete($v));
    restored($z);
    $V = byName('Messwert');
    $text = rewire($z, fn () => true);
    has('⚠️ Auf die neue ID umgehängt: 6 von 7 Stellen.', $text);
    has('Riese (#' . $gross . '): Zu groß für den Verlauf', $text);
    has("GetValue($v)", Sym::$scripts[$gross]);
    foreach ($s as $id) {
        has("GetValue($V)", Sym::$scripts[$id]);
    }
    same(true, count(array_filter(rows($z), fn ($r) => $r['State'] === 'kann zurück')) > 1);
});

test('Übersetzung vollständig, Meldungsnummern und Knöpfe passen', function () {
    $de = json_decode(file_get_contents(__DIR__ . '/../Zeitmaschine/locale.json'), true)['translations']['de'];
    $src = file_get_contents(__DIR__ . '/../Zeitmaschine/module.php') . file_get_contents(__DIR__ . '/../libs/RecycleBin.php') . file_get_contents(__DIR__ . '/../libs/Rewire.php');
    preg_match_all('/\'caption\' => (?:\'([^\']+)\'|"([^"]+)")/', $src, $c); //im Code gebaute Panels
    foreach (array_filter(array_merge($c[1], $c[2])) as $t) {
        same(true, isset($de[$t]) || $t === 'Version ', $t);
    }
    $form = json_decode(file_get_contents(__DIR__ . '/../Zeitmaschine/form.json'), true);
    array_walk_recursive($form, function ($v, $k) use ($de, $src) {
        if (in_array($k, ['caption', 'confirm'], true) && $v !== '' && !isset($de[$v])) {
            throw new Exception('Übersetzung fehlt: ' . $v);
        }
        if ($k === 'onClick') {
            preg_match('/ZEIT_(\w+)/', $v, $m);
            has('public function ' . $m[1] . '(', $src);
        }
    });
    preg_match_all('/Translate\(\'((?:[^\'\\\\]|\\\\.)+)\'/', $src, $m);
    preg_match_all('/note\(\$object, \'([^\']+)\'/', $src, $n);
    same(true, count($n[1]) > 10);
    foreach (array_merge($m[1], $n[1]) as $t) {
        same(true, isset($de[$t]), $t);
    }
    foreach ($de as $en => $d) {
        same(preg_match_all('/%[sd]/', $en), preg_match_all('/%[sd]/', $d), $en);
    }
});

/** Zeitmaschine nach der Veröffentlichung: mit Neuigkeiten und Forum-Thread */
class Published extends Zeitmaschine
{
    public array $news = ['0.9.0' => ['A'], '0.10.0' => ['B'], '1.0.0' => ['C'], '1.1.0' => ['D'], '1.2.0' => ['E']];
    protected function newsVersions(): array { return $this->news; }
    protected function forumUrl(): string { return 'https://community.symcon.de/t/1'; }
}
function panels($z, string $part = 'elements'): array
{
    $form = json_decode($z->GetConfigurationForm(), true);
    return array_values(array_filter(array_map(fn ($e) => $e['name'] ?? ($e['type'] === 'ExpansionPanel' ? 'Panel' : ''), $form[$part])));
}

test('Formular nach Verbundregel: Reihenfolge, Hinweise, Feedback erst mit Thread', function () {
    $z = machine();
    same(['PurposeIntroPanel', 'NewsPanel', 'Help', 'Active', 'Steps', 'StepsHint', 'Ignore', 'IgnoreHint', 'LearnPasswords', 'LearnPasswordsHint', 'ForumHintPanel', 'Panel'], panels($z));
    has('"onClick":"echo \'https://community.symcon.de/t/beta-modul-dg65-toolkit-zeitmaschine-', json_encode(json_decode($z->GetConfigurationForm()), JSON_UNESCAPED_SLASHES));
    $z->AckNews();
    $z->AckForumHint();
    same([], array_values(array_intersect(['NewsPanel', 'ForumHintPanel'], panels($z))), 'nach dem Bestätigen weg');
    $ohne = new class(79) extends Zeitmaschine {
        protected function newsVersions(): array { return []; }
        protected function forumUrl(): string { return ''; }
    };
    $ohne->Create();
    same([], array_values(array_intersect(['NewsPanel', 'ForumHintPanel'], panels($ohne))), 'ohne Thread und Neuigkeiten');
    has('Show news again', $z->GetConfigurationForm());
    has('Neuigkeiten', $ohne->GetConfigurationForm(), false);
    has('Show news again', $ohne->GetConfigurationForm(), false);
    $z->AckPurposeIntro();
    same(false, $z->fields['PurposeIntroPanel']['visible']);
    same('Help', panels($z)[0]);
    $about = json_encode(array_slice(json_decode($z->GetConfigurationForm(), true)['elements'], -1), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach (['About this module', 'PolyForm Noncommercial', 'dietmar@gureth.eu', "echo 'https://paypal.me/DietmarGureth';", '"link":true'] as $t) {
        has($t, $about);
    }

    $p = new Published(77);
    $p->Create();
    same(['PurposeIntroPanel', 'NewsPanel', 'Help', 'Active', 'Steps', 'StepsHint', 'Ignore', 'IgnoreHint', 'LearnPasswords', 'LearnPasswordsHint', 'ForumHintPanel', 'Panel'], panels($p));
    has('Neu bis Version 1.2.0', json_encode(json_decode($p->GetConfigurationForm()), JSON_UNESCAPED_UNICODE));
    has('Show news again', $p->GetConfigurationForm());
    $p->AckForumHint();
    same(false, in_array('ForumHintPanel', panels($p), true));
    $p->ShowNews(); //die letzten drei Versionen
    same('0.10.0', $p->attributes['SeenNews']);
    same(1, $p->reloads);
    $p->AckNews();
    same(json_decode(file_get_contents(__DIR__ . '/../library.json'), true)['version'], $p->attributes['SeenNews'], 'installierte Version');
    $p->news = ['0.0.1' => ['alt']];
    same(false, in_array('NewsPanel', panels($p), true));
    $p->news['99.0.0'] = ['neu'];
    $text = $p->GetConfigurationForm();
    has('99.0.0', $text);
    has('0.0.1', $text, false);
});

test('Beschriftungen kurz, Erklärung beim Feld, jeder Knopf meldet sich', function () {
    $de = json_decode(file_get_contents(__DIR__ . '/../Zeitmaschine/locale.json'), true)['translations']['de'];
    $p = new Published(78);
    $p->Create();
    $form = json_decode($p->GetConfigurationForm(), true);
    $n = 0;
    $walk = function (array $items) use (&$walk, &$n, $de) {
        foreach ($items as $i => $e) {
            $c = $e['caption'] ?? '';
            if (in_array($e['type'], ['CheckBox', 'NumberSpinner', 'Button', 'List'], true)) {
                $n++;
                foreach ([$c, $de[$c] ?? $c] as $t) {
                    same(true, mb_strlen($t) <= 40, $t);
                }
            }
            if (strlen($c) > 1 && ($e['name'] ?? '') !== 'State' && !preg_match('/^(Version |🆕  Neu bis)/u', $c)) {
                same(true, isset($de[$c]), $c);
            }
            if (str_ends_with($e['name'] ?? '', 'Hint')) {
                same(substr($e['name'], 0, -4), $items[$i - 1]['name'] ?? '');
            }
            if ($e['type'] === 'Button') {
                //Ergebnis als Meldung, oder die Funktion ändert sichtbar das Formular
                same(1, preg_match('/(^| )echo ZEIT_|^echo |Ack|ShowNews|RefreshView/', $e['onClick']), $e['onClick']);
            }
            $walk($e['items'] ?? $e['popup']['items'] ?? []);
        }
    };
    $walk($form['elements']);
    $walk($form['actions']);
    same(true, $n > 15);
    $v = Sym::create(2, 0, 'A');
    $z = machine();
    foreach ([$z->Undo(), $z->Redo()] as $t) {
        has('ℹ️ ', $t);
    }
    foreach ([$z->UndoStep(0), $z->UndoStep(99), $z->AskRestore(0), $z->Restore(99)] as $t) {
        has('⚠️ ', $t);
    }
    act(fn () => IPS_SetName($v, 'B'));
    has('✅ Rückgängig gemacht:', $z->Undo());
    act(fn () => IPS_SetName($v, 'C'));
    act(fn () => IPS_SetPosition($v, 4));
    act(fn () => IPS_SetPosition($v, 5));
    $rows = rows($z);
    has('⛔ Es wurde nichts geändert.', $z->UndoStep($rows[1]['StepID']));
    //ein Schritt, der nur zum Teil zurückgeht
    $w = Sym::create(2, 0, 'W');
    act(fn () => 0, 60);
    act(function () use ($v, $w) { IPS_SetInfo($v, 'x'); IPS_SetInfo($w, 'x'); });
    $id = rows($z)[0]['StepID'];
    act(fn () => IPS_SetInfo($w, 'y'));
    $t = $z->UndoStep($id);
    has('⚠️ Rückgängig gemacht:', $t);
    has('Unverändert geblieben (1 von 2 Änderungen):', $t);
    $z->RefreshView();
    has('Ansicht aktualisiert um', $z->fields['State']['caption']);
    has('✅ ', $z->ResetFilter());
    has('✅ ', $z->ClearHistory());
});

/** Schlecht packbare Anlage: zufällige Namen, Kennungen und Einstellungen */
function plant(int $objects, int $configBytes): array
{
    mt_srand(1);
    $ids = [];
    for ($n = 0; $n < $objects; $n++) {
        $ids[] = $id = ++Sym::$next;
        Sym::$o[$id] = Sym::object($n % 12 === 0 ? 1 : 2, 0, 'Objekt ' . base_convert((string) mt_rand(), 10, 36));
        Sym::$o[$id]['ObjectIdent'] = base_convert((string) mt_rand(), 10, 36);
        if ($n % 12 === 0) {
            Sym::$conf[$id] = ['Text' => substr(str_repeat(md5((string) mt_rand()) . md5((string) mt_rand()), 200), 0, 64) . str_repeat('x', $configBytes), 'P' => 1];
        }
    }
    return $ids;
}

test('Große Anlage (7.600 Objekte): schnell und unter dem Speicherlimit', function () {
    $ids = plant(7600, 700);
    $t = microtime(true);
    $z = machine();
    $sync = microtime(true) - $t;
    for ($n = 0; $n < 520; $n++) {
        act(fn () => IPS_SetName($ids[$n], 'neu'));
    }
    $t = microtime(true);
    for ($n = 520; $n < 540; $n++) {
        act(fn () => IPS_SetName($ids[$n], 'neu'));
    }
    $each = (microtime(true) - $t) / 20;
    printf("        Einlesen %.0f ms, je Änderung %.1f ms, Buffer höchstens %d kB, gespeichert %d kB\n", $sync * 1000, $each * 1000, $z->peak / 1024, strlen($z->attributes['History']) / 1024);
    same(500, count(rows($z)));
    same('', $z->buffers['Skip'] ?? '');
    same(true, $sync < 5 && $each < 0.1, 'zu langsam');
});

test('Speicher knapp: älteste Schritte nur noch Anzeige, neueste gehen', function () {
    $s = Sym::create(3, 0, 'S');
    $z = machine();
    for ($n = 0; $n < 40; $n++) {
        act(fn () => IPS_SetScriptContent($s, '<?php //' . $n . base64_encode(random_bytes(20000))));
    }
    $states = array_count_values(array_column(rows($z), 'State'));
    same(true, $states['nur Anzeige (Speicher voll)'] > 0 && $states['kann zurück'] > 5, json_encode($states));
    has('nicht mehr in den Speicher passten: ' . $states['nur Anzeige (Speicher voll)'], json_decode($z->GetConfigurationForm(), true)['actions'][0]['caption']);
    $z->buffers = $z->messages = [];
    $z->ApplyChanges();
    settle($z);
    same($states['nur Anzeige (Speicher voll)'], array_count_values(array_column(rows($z), 'State'))['nur Anzeige (Speicher voll)'], 'auch nach Neustart');
    $before = Sym::$scripts[$s];
    act(fn () => $z->Undo());
    act(fn () => $z->Redo());
    same($before, Sym::$scripts[$s]);
    act(fn () => IPS_SetScriptContent($s, '<?php //' . base64_encode(random_bytes(200000))));
    same('nicht mehr verfügbar', rows($z)[0]['State'], 'einzelner Riesenschritt');
});

test('Sehr große Anlage: erst ohne Einstellungen, dann Hinweis statt Absturz', function () {
    $ids = plant(3000, 0);
    foreach ($ids as $id) {
        if (isset(Sym::$conf[$id])) {
            Sym::$conf[$id]['Text'] = base64_encode(random_bytes(3000));
        }
    }
    $z = machine();
    same('EC', $z->buffers['Skip']);
    has('zu groß', json_encode(json_decode($z->GetConfigurationForm()), JSON_UNESCAPED_UNICODE));
    act(fn () => Sym::configure($ids[0], ['P' => 2]));
    act(fn () => IPS_SetName($ids[1], 'neu'));
    same(1, count(rows($z)));
    act(fn () => $z->Undo());
    Sym::reset();
    plant(40000, 0);
    Sym::$conf = array_map(fn () => ['P' => 1], Sym::$conf);
    $z = machine();
    same([201, 0], [$z->status, $z->timers['Sync']]);
    has('nichts rückgängig', $z->Undo());
    has('lässt sich nicht', $z->UndoStep(1)); //kein Warten auf ein Einlesen, das nie kommt
    same([0], array_keys(array_filter($z->messages)));
});

test('Sehr viele Objekte (20.000): alles da, solange die Einstellungen klein sind, sonst mit Hinweis weniger', function () {
    foreach ([[60, '', 'im Papierkorb'], [400, 'EC', 'im Papierkorb']] as [$bytes, $skip, $bin]) {
        Sym::reset();
        $ids = plant(20000, 0);
        foreach ($ids as $id) {
            if (isset(Sym::$conf[$id])) {
                Sym::$conf[$id]['Text'] = 'x-' . implode('-', str_split(bin2hex(random_bytes(intdiv($bytes, 2))), 8));
            }
        }
        $t = microtime(true);
        $z = machine();
        $sync = microtime(true) - $t;
        same([102, $skip], [$z->status, $z->buffers['Skip'] ?? '']);
        has('zu groß', json_decode($z->GetConfigurationForm(), true)['actions'][0]['caption'], $skip !== '');
        $t = microtime(true);
        for ($n = 1; $n < 21; $n++) {
            act(fn () => IPS_SetName($ids[$n], 'neu'));
        }
        $each = (microtime(true) - $t) / 20;
        same(true, $sync < 5 && $each < 0.1, 'zu langsam');
        same(true, $z->peak < 1000 * 1024, 'Speicher');
        $before = Sym::$o[$ids[21]]['ObjectName'];
        act(fn () => IPS_SetName($ids[21], 'neu'));
        act(fn () => $z->Undo());
        same($before, IPS_GetName($ids[21]));
        act(fn () => Sym::delete($ids[22]));
        same($bin, rows($z)[0]['State']);
        printf("        20.000 Objekte%s: einlesen %.0f ms, je Änderung %.1f ms, Buffer höchstens %d kB\n", $skip === '' ? '' : ', viele Einstellungen', $sync * 1000, $each * 1000, $z->peak / 1024);
    }
});

test('Formulare lesen lässt sich abschalten, Gelerntes gilt weiter', function () {
    Sym::$modules = ['{M}' => ['version' => '1', 'form' => [['type' => 'PasswordTextBox', 'name' => 'InstallCode']]]];
    $i = Sym::create(1, 0, 'I', ['InstallCode' => 'alt']);
    Sym::$x[$i]['module'] = '{M}';
    $z = machine(['LearnPasswords' => false]);
    $z->RefreshExtras();
    same([], Sym::$opened);
    $z->properties['LearnPasswords'] = true;
    $z->RefreshExtras();
    same([$i], Sym::$opened);
    $z->properties['LearnPasswords'] = false;
    act(fn () => Sym::configure($i, ['InstallCode' => 'geheimXY']));
    $z->RefreshExtras();
    has('geheimXY', stored($z), false);
    same([$i], Sym::$opened);
});

test('Abgelehnte Änderung: Grund steht im Protokoll, ohne Einstellungen und Kennwörter', function () {
    $i = Sym::create(1, 0, 'I', ['Host' => 'alt.example', 'Liste' => '[{"Losung":"blaues Haus"}]', 'P' => 1]);
    $v = Sym::create(2, 0, 'V');
    $z = machine();
    act(fn () => Sym::configure($i, ['Host' => 'neu.example', 'Liste' => '[]']));
    Sym::$onRefuse = fn () => throw new Exception("Fehler bei alt.example\nmit blaues Haus, password=abc123");
    $t = $z->Undo();
    has('Der Grund steht im Protokoll', $t);
    same(1, count($z->logs));
    has("I (#$i): Fehler bei *** mit ***", $z->logs[0]);
    foreach (['alt.example', 'blaues Haus', 'abc123', "\n"] as $wort) {
        has($wort, $z->logs[0] . str_replace("\n", '', $t), false);
    }
    //Nur eine Warnung statt einer Ausnahme
    Sym::$onRefuse = function () { @trigger_error('Warnung aus dem Modul', E_USER_WARNING); return false; };
    $z->Undo();
    has('Warnung aus dem Modul', $z->logs[1]);
    //Kein Grund bekannt: dann auch kein Verweis aufs Protokoll
    Sym::$onRefuse = fn () => false;
    $t = $z->Undo();
    has('nicht angenommen', $t);
    has('Protokoll', $t, false);
    Sym::$onRefuse = null;
    has('✅', $z->Undo());
    same(2, count($z->logs));
});

test('Rückfragen: Geräte können Werte bekommen', function () {
    Sym::$modules = ['{M}' => ['conf' => ['P' => 0]]];
    $i = Sym::create(1, 0, 'I', ['P' => 1]);
    Sym::$x[$i]['module'] = '{M}';
    $z = machine();
    act(fn () => Sym::configure($i, ['P' => 2]));
    $z->AskUndo();
    has('senden Werte an das Gerät', $z->fields['AskText']['caption']);
    act(fn () => IPS_SetName($i, 'J'));
    $z->AskUndo();
    has('senden Werte', $z->fields['AskText']['caption'], false);
    act(fn () => Sym::delete($i));
    $z->AskRestore(bin($z)[0]['StepID']);
    has('senden Werte an das Gerät', $z->fields['BinAskText']['caption']);
});

test('Merkstand wächst über die Grenze: neu aufbauen und sparen', function () {
    $ids = [];
    for ($n = 0; $n < 60; $n++) {
        $ids[] = Sym::create(1, 0, "I$n", ['T' => 'x']);
    }
    $z = machine();
    foreach ($ids as $id) {
        act(fn () => Sym::configure($id, ['T' => base64_encode(random_bytes(12000))]));
        if ($z->timers['Sync'] > 0) {
            settle($z);
        }
    }
    same('EC', $z->buffers['Skip']);
    act(fn () => IPS_SetName($ids[0], 'neu'));
    act(fn () => $z->Undo());
    same('I0', IPS_GetName($ids[0]));
});

echo "\n$pass bestanden, $fail fehlgeschlagen\n";
exit($fail > 0 ? 1 : 0);
