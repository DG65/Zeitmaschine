<?php

declare(strict_types=1);

/*
 * Kleiner Symcon-Ersatz für test.php. Meldungen gehen wie im echten System erst NACH der
 * Änderung über eine Warteschlange ein (Sym::pump). Reihenfolge und Inhalt sind der Messung
 * vom 24.12.2026 auf Symcon 10.0 nachgebaut. Ein Test am echten System wird dadurch nicht ersetzt.
 */
const KL_WARNING = 10204;

class Sym
{
    public static array $o = [];
    public static array $conf = [];
    public static array $scripts = [];
    public static array $queue = [];
    public static array $instances = [];
    public static array $sem = [];
    public static array $x = [];        //je Objekt: Verbindung, Profil, Ereignisdaten ...
    public static array $modules = [];  //GUID => ['conf' => Vorgaben, 'vars' => [Ident => Typ], 'io' => GUID]
    public static array $opened = [];   //Instanzen, deren Formular abgefragt wurde
    public static array $profiles = ['~Switch'];
    public static bool $snapshotFails = false;
    public static bool $pending = false;
    public static $onApply = null;
    public static $onRead = null;
    public static $onRefuse = null;     //Symcon oder das Modul lehnt das Übernehmen ab
    public static int $runlevel = 10103;
    public static ?array $log = null;    //Archiv: ID => on, type, graph, first, v (Werte), sums. null = kein Archiv
    public static int $sumsFail = 0;     //so oft wird die Neuberechnung stillschweigend abgelehnt
    public static string $vanish = '';   //Objekt mit diesem Namen verschwindet beim Lesen ...
    public static string $vanishAt = ''; //... an dieser Stelle: object oder children
    public static bool $goneBeforeWatch = false; //neue Objekte sind weg, bevor sich jemand anmeldet
    public static int $next = 10000;

    public static function reset(): void
    {
        self::$o = [0 => self::object(0, -1, 'Wurzel')];
        self::$conf = self::$scripts = self::$queue = self::$instances = self::$sem = self::$x = self::$modules = self::$opened = [];
        self::$snapshotFails = self::$pending = false;
        self::$onApply = self::$onRead = self::$onRefuse = null;
        self::$vanish = self::$vanishAt = '';
        self::$goneBeforeWatch = false;
        self::$log = null;
        self::$sumsFail = 0;
    }

    public static function object(int $type, int $parent, string $name): array
    {
        return ['ObjectType' => $type, 'ParentID' => max(0, $parent), 'ObjectName' => $name, 'ObjectInfo' => '', 'ObjectPosition' => 0,
            'ObjectIsHidden' => false, 'ObjectIcon' => '', 'ObjectIsDisabled' => false, 'ObjectIdent' => '', 'link' => 0];
    }

    public static function create(int $type, int $parent, string $name, array $conf = []): int
    {
        $id = ++self::$next;
        self::$o[$id] = self::object($type, 0, '');
        if ($type === 1) {
            self::$conf[$id] = $conf;
        }
        self::$x[$id] = [];
        if ($type === 3) {
            self::$scripts[$id] = '<?php';
        }
        self::send(0, 10412, [$id]);
        IPS_SetName($id, $name);
        if ($parent !== 0) {
            IPS_SetParent($id, $parent);
        }
        return $id;
    }

    public static function delete(int $id): void
    {
        $parent = self::$o[$id]['ParentID'];
        unset(self::$o[$id], self::$conf[$id], self::$scripts[$id], self::$x[$id]);
        if (isset(self::$log[$id])) { //Daten bleiben, diese Einstellungen nicht
            self::$log[$id] = ['on' => false, 'type' => 0, 'graph' => true] + self::$log[$id];
        }
        self::send($parent, 10413, [$id]);
        self::send($id, 10402, []);
    }

    public static function send(int $sender, int $message, array $data): void
    {
        self::$queue[] = [$sender, $message, $data];
    }

    public static function pump(): void
    {
        while ($m = array_shift(self::$queue)) {
            foreach (self::$instances as $i) {
                if (in_array($m[1], $i->messages[$m[0]] ?? [], true)) {
                    $i->MessageSink(0, $m[0], $m[1], $m[2]);
                }
            }
        }
    }

    public static function set(int $id, string $key, $value, int $message): bool
    {
        if ($id === 0) {
            throw new Exception('Wurzelobjekt angefasst');
        }
        if (!isset(self::$o[$id])) {
            return false;
        }
        if (self::$o[$id][$key] !== $value) {
            self::$o[$id][$key] = $value;
            self::send($id, $message, [$value]);
        }
        return true;
    }

    public static function configure(int $id, array $values): void
    {
        self::$conf[$id] = array_merge(self::$conf[$id], $values);
        self::send($id, 10506, [false, json_encode((object) self::$conf[$id]), time()]);
        if (self::$onApply) {
            (self::$onApply)($id);
        }
    }
}

class IPSModule
{
    public array $messages = [];
    public array $buffers = [];
    public array $attributes = [];
    public array $properties = [];
    public array $timers = [];
    public int $status = 0;
    public int $peak = 0;

    public function __construct(public int $InstanceID)
    {
    }

    public function Create()
    {
    }

    public function ApplyChanges()
    {
    }

    public function Translate($t)
    {
        static $l = null;
        $l ??= json_decode(file_get_contents(__DIR__ . '/../Zeitmaschine/locale.json'), true)['translations']['de'];
        if (!isset($l[$t])) {
            throw new Exception('Übersetzung fehlt: ' . $t);
        }
        return $l[$t];
    }

    protected function RegisterPropertyBoolean($n, $v) { $this->properties[$n] ??= $v; }
    protected function RegisterPropertyInteger($n, $v) { $this->properties[$n] ??= $v; }
    protected function RegisterPropertyString($n, $v) { $this->properties[$n] ??= $v; }
    protected function ReadPropertyBoolean($n) { return $this->properties[$n]; }
    protected function ReadPropertyInteger($n) { return $this->properties[$n]; }
    protected function ReadPropertyString($n) { return $this->properties[$n]; }
    protected function RegisterAttributeString($n, $v) { $this->attributes[$n] ??= $v; }
    protected function ReadAttributeString($n) { return $this->attributes[$n]; }
    protected function WriteAttributeString($n, $v) { if (!is_string($v)) { throw new Exception('Attribut ' . $n); } $this->attributes[$n] = $v; }
    protected function RegisterAttributeBoolean($n, $v) { $this->attributes[$n] ??= $v; }
    protected function ReadAttributeBoolean($n) { return $this->attributes[$n]; }
    protected function WriteAttributeBoolean($n, $v) { if (!is_bool($v)) { throw new Exception('Attribut ' . $n); } $this->attributes[$n] = $v; }
    public int $reloads = 0;
    public array $logs = [];
    protected function LogMessage($t, $type) { $this->logs[] = $t; }
    protected function ReloadForm() { $this->reloads++; }
    protected function RegisterTimer($n, $i, $s) { $this->timers[$n] = $i; }
    protected function SetTimerInterval($n, $i) { $this->timers[$n] = $i; }
    //Grenzen aus der SetBuffer-Doku: das echte Symcon kürzt oder löscht, hier ist es ein Fehler
    protected function SetBuffer(string $n, string $v)
    {
        if ($this->tornDown) { trigger_error('InstanceInterface is not a PHP module', E_USER_WARNING); return; }
        $this->buffers[$n] = $v;
        if ($v === '') {
            unset($this->buffers[$n]);
        }
        $all = 0;
        foreach ($this->buffers as $k => $b) {
            $all += strlen((string) $k) + strlen($b);
        }
        $this->peak = max($this->peak, $all);
        if (strlen($v) > 256 * 1024 || $all > 1024 * 1024 || !mb_check_encoding($v, 'UTF-8')) {
            throw new Exception("Buffer $n: " . strlen($v) . ", alle: $all");
        }
    }
    public bool $tornDown = false;
    protected function GetBuffer(string $n) { if ($this->tornDown) { trigger_error('InstanceInterface is not a PHP module', E_USER_WARNING); return false; } return $this->buffers[$n] ?? ''; }
    protected function SetStatus($s) { $this->status = $s; }
    public array $fields = [];
    protected function UpdateFormField($n, $f, $v) { $this->fields[$n][$f] = $v; }
    protected function RegisterMessage($id, $m) { if (Sym::$goneBeforeWatch && $id !== 0 && IPS_ObjectExists($id)) { Sym::delete($id); Sym::$queue = array_values(array_filter(Sym::$queue, fn ($q) => $q[0] !== $id)); } if (!in_array($m, $this->messages[$id] ?? [], true)) { $this->messages[$id][] = $m; } }
    protected function UnregisterMessage($id, $m) { $this->messages[$id] = array_values(array_diff($this->messages[$id] ?? [], [$m])); }
    protected function GetMessageList() { return $this->messages; }
}

function IPS_GetLibrary($guid) { $l = json_decode(file_get_contents(__DIR__ . '/../library.json'), true); return $guid === $l['id'] ? ['Version' => $l['version'], 'Build' => $l['build']] : (isset(Sym::$modules[$guid]['version']) ? ['Version' => Sym::$modules[$guid]['version'], 'Build' => 1] : false); }
function IPS_GetModule($guid) { return isset(Sym::$modules[$guid]) ? ['LibraryID' => $guid] : false; }
function IPS_GetConfigurationForm($id)
{
    Sym::$opened[] = $id;
    if (count(array_filter(Sym::$sem)) > 0) { throw new Exception('Formular unter Sperre abgefragt'); }
    $form = Sym::$x[$id]['form'] ?? Sym::$modules[Sym::$x[$id]['module'] ?? '']['form'] ?? [];
    return $form === false ? false : json_encode(['elements' => $form]);
}
function IPS_GetKernelRunlevel() { return Sym::$runlevel; }
function IPS_ObjectExists($id) { return isset(Sym::$o[$id]); }
/** Wie im echten System: Warnung und false, wenn es das Objekt nicht (mehr) gibt */
function gone($id, bool $vanish = false): bool
{
    if ($vanish && Sym::$vanish && Sym::$o[$id]['ObjectName'] === Sym::$vanish) {
        unset(Sym::$o[$id]);
    }
    if (isset(Sym::$o[$id])) {
        return false;
    }
    trigger_error("Objekt #$id existiert nicht", E_USER_WARNING);
    return true;
}
function IPS_GetObject($id) { if (Sym::$onRead) { (Sym::$onRead)(); } return gone($id, Sym::$vanishAt === 'object') ? false : Sym::$o[$id]; }
function IPS_GetObjectList() { return array_values(array_diff(array_keys(Sym::$o), [0])); }
function IPS_GetName($id) { if (gone($id)) { return false; } return Sym::$o[$id]['ObjectName']; }
function IPS_GetParent($id) { if (gone($id)) { return false; } return Sym::$o[$id]['ParentID']; }
function IPS_GetChildrenIDs($id) { if (gone($id, Sym::$vanishAt === 'children')) { return false; } return array_keys(array_filter(Sym::$o, fn ($o, $k) => $k !== 0 && $o['ParentID'] === $id, ARRAY_FILTER_USE_BOTH)); }
function IPS_GetLink($id) { return ['TargetID' => Sym::$o[$id]['link']]; }
function IPS_GetInstance($id) { return ['InstanceStatus' => Sym::$x[$id]['status'] ?? 102, 'ModuleInfo' => ['ModuleID' => Sym::$x[$id]['module'] ?? '{X}', 'ModuleType' => Sym::$modules[Sym::$x[$id]['module'] ?? '']['type'] ?? 3], 'ConnectionID' => Sym::$x[$id]['connection'] ?? 0]; }
function IPS_GetVariable($id)
{
    $x = Sym::$x[$id] ?? [];
    return ['VariableType' => $x['type'] ?? 1, 'VariableCustomProfile' => $x['profile'] ?? '', 'VariableCustomAction' => $x['action'] ?? 0, 'VariableCustomPresentation' => $x['presentation'] ?? [], 'VariableUpdated' => $x['updated'] ?? 0];
}
/* Archiv, nachgebaut nach den Messungen vom 25.12.2026 */
function IPS_Sleep($ms) { return true; }
function SetValue($id, $v) { Sym::$x[$id]['value'] = $v; Sym::$x[$id]['updated'] = Clock::now(); if (Sym::$log[$id]['on'] ?? false) { Sym::$log[$id]['v'][] = $v; } return true; }
function IPS_GetInstanceListByModuleID($guid) { return Sym::$log === null ? [] : [1]; }
function AC_GetLoggingStatus($a, $id) { return Sym::$log[$id]['on'] ?? false; }
function AC_GetAggregationType($a, $id) { return Sym::$log[$id]['type'] ?? 0; }
function AC_GetGraphStatus($a, $id) { return Sym::$log[$id]['graph'] ?? true; }
function AC_GetAggregationVariables($a, $s) { return array_map(fn ($id, $l) => ['VariableID' => $id, 'FirstTime' => $l['first'] ?? 0], array_keys(Sym::$log), Sym::$log); }
function AC_SetLoggingStatus($a, $id, $on)
{
    Sym::$log[$id] = ['on' => $on] + (Sym::$log[$id] ?? ['type' => 0, 'graph' => true, 'v' => [], 'sums' => true]);
    $now = Sym::$x[$id]['value'] ?? 0;
    if ($on && (count(Sym::$log[$id]['v']) === 0 || end(Sym::$log[$id]['v']) !== $now)) {
        Sym::$log[$id]['v'][] = $now;
    }
    return true;
}
function AC_SetAggregationType($a, $id, $t)
{
    if (!(Sym::$log[$id]['on'] ?? false)) { trigger_error('Diese Variable wird nicht geloggt', E_USER_WARNING); return false; }
    Sym::$log[$id] = ['type' => $t, 'sums' => false] + Sym::$log[$id];
    return true;
}
function AC_SetGraphStatus($a, $id, $v)
{
    if (!(Sym::$log[$id]['on'] ?? false)) { trigger_error('Diese Variable wird nicht geloggt', E_USER_WARNING); return false; }
    Sym::$log[$id]['graph'] = $v;
    return true;
}
function AC_ChangeVariableID($a, $old, $new)
{
    if (Sym::$log[$new]['on'] ?? false) { trigger_error('Die gewählte neue Variable wird bereits geloggt', E_USER_WARNING); return false; }
    if (!isset(Sym::$log[$old]) || (Sym::$log[$old]['stuck'] ?? false)) { trigger_error('geht nicht', E_USER_WARNING); return false; }
    Sym::$log[$new] = Sym::$log[$old];
    unset(Sym::$log[$old]);
    return true;
}
function AC_GetLoggedValues($a, $id, $s, $e, $n) { $v = Sym::$log[$id]['v'] ?? []; return count($v) ? [['Value' => end($v)]] : []; }
function AC_GetAggregatedValues($a, $id, $l, $s, $e, $n) { return (Sym::$log[$id]['sums'] ?? false) ? [['Avg' => 1]] : []; }
function AC_ReAggregateVariable($a, $id) { if (Sym::$sumsFail > 0) { Sym::$sumsFail--; return true; } Sym::$log[$id]['sums'] = true; return true; }
function IPS_GetScript($id) { return ['ScriptType' => Sym::$x[$id]['scripttype'] ?? 0]; }
function IPS_GetEvent($id) { return ['EventID' => $id, 'LastRun' => time(), 'NextRun' => 5] + (Sym::$x[$id]['event'] ?? []); }
function IPS_ModuleExists($guid) { return isset(Sym::$modules[$guid]); }
function IPS_InstanceExists($id) { return (Sym::$o[$id]['ObjectType'] ?? -1) === 1; }
function IPS_VariableExists($id) { return (Sym::$o[$id]['ObjectType'] ?? -1) === 2; }
function IPS_VariableProfileExists($name) { return in_array($name, Sym::$profiles, true); }
function IPS_GetInstanceList() { return array_keys(array_filter(Sym::$o, fn ($o) => $o['ObjectType'] === 1)); }
function IPS_GetObjectIDByIdent($ident, $parent)
{
    foreach (Sym::$o as $id => $o) {
        if ($id !== 0 && $o['ParentID'] === $parent && $o['ObjectIdent'] === $ident) {
            return $id;
        }
    }
    trigger_error('Ident nicht gefunden', E_USER_WARNING);
    return false;
}
function IPS_SetIdent($id, $v)
{
    foreach (Sym::$o as $i => $o) {
        if ($i !== $id && $v !== '' && $o['ParentID'] === Sym::$o[$id]['ParentID'] && $o['ObjectIdent'] === $v) {
            throw new Exception('Ident doppelt: ' . $v);
        }
    }
    Sym::$o[$id]['ObjectIdent'] = $v;
    return true;
}
function IPS_CreateCategory() { return Sym::create(0, 0, ''); }
function IPS_CreateLink() { return Sym::create(6, 0, ''); }
function IPS_CreateVariable($type) { $id = Sym::create(2, 0, ''); Sym::$x[$id]['type'] = $type; return $id; }
function IPS_CreateScript($type) { $id = Sym::create(3, 0, ''); Sym::$x[$id]['scripttype'] = $type; return $id; }
function IPS_CreateEvent($type) { $id = Sym::create(4, 0, ''); Sym::$x[$id]['event'] = ['EventType' => $type, 'EventActive' => false]; return $id; }
function IPS_CreateInstance($guid)
{
    $m = Sym::$modules[$guid] ?? null;
    if ($m === null || ($m['fails'] ?? false)) {
        return false;
    }
    $id = Sym::create(1, 0, 'Neu', $m['conf'] ?? []);
    Sym::$x[$id]['module'] = $guid;
    if (isset($m['io'])) {
        Sym::$x[$id]['connection'] = IPS_CreateInstance($m['io']);
    }
    return $id;
}
function IPS_IsInstanceCompatible($id, $to) { return !in_array($to, Sym::$x[$id]['passtnicht'] ?? [], true); }
function IPS_ConnectInstance($id, $to) { if ((Sym::$x[$id]['connection'] ?? 0) > 0) { throw new Exception('noch verbunden'); } Sym::$x[$id]['connection'] = $to; return true; }
function IPS_DisconnectInstance($id) { Sym::$x[$id]['connection'] = 0; return true; }
function IPS_SetVariableCustomProfile($id, $v) { Sym::$x[$id]['profile'] = $v; return true; }
function IPS_SetVariableCustomPresentation($id, $v) { Sym::$x[$id]['presentation'] = $v; return true; }
function IPS_SetVariableCustomAction($id, $v) { Sym::$x[$id]['action'] = $v; return true; }
function ev($id, array $data): bool { Sym::$x[$id]['event'] = array_replace(Sym::$x[$id]['event'], $data); return true; }
function dmy($d, $m, $y): array { return ['Day' => $d, 'Month' => $m, 'Year' => $y]; }
function hms($h, $m, $s): array { return ['Hour' => $h, 'Minute' => $m, 'Second' => $s]; }
function IPS_SetEventTrigger($id, $t, $v) { return ev($id, ['TriggerType' => $t, 'TriggerVariableID' => $v]); }
function IPS_SetEventTriggerValue($id, $v) { return ev($id, ['TriggerValue' => $v]); }
function IPS_SetEventTriggerSubsequentExecution($id, bool $v) { return ev($id, ['TriggerSubsequentExecution' => $v]); }
function IPS_SetEventCyclic($id, $a, $b, $c, $d, $e, $f) { return ev($id, ['CyclicDateType' => $a, 'CyclicDateValue' => $b, 'CyclicDateDay' => $c, 'CyclicDateDayValue' => $d, 'CyclicTimeType' => $e, 'CyclicTimeValue' => $f]); }
function IPS_SetEventCyclicDateFrom($id, $a, $b, $c) { return ev($id, ['CyclicDateFrom' => dmy($a, $b, $c)]); }
function IPS_SetEventCyclicDateTo($id, $a, $b, $c) { return ev($id, ['CyclicDateTo' => dmy($a, $b, $c)]); }
function IPS_SetEventCyclicTimeFrom($id, $a, $b, $c) { return ev($id, ['CyclicTimeFrom' => hms($a, $b, $c)]); }
function IPS_SetEventCyclicTimeTo($id, $a, $b, $c) { return ev($id, ['CyclicTimeTo' => hms($a, $b, $c)]); }
function IPS_SetEventScheduleActionEx($id, $a, $n, $c, $g, array $p) { foreach (Sym::$x[$id]['event']['ScheduleActions'] ?? [] as $i => $k) { if ($k['ID'] === $a) { Sym::$x[$id]['event']['ScheduleActions'][$i]['ActionParameters'] = $p; return true; } } Sym::$x[$id]['event']['ScheduleActions'][] = ['ID' => $a, 'Name' => $n, 'Color' => $c, 'ActionID' => $g, 'ActionParameters' => $p]; return true; }
function IPS_SetEventScheduleGroup($id, $g, $d) { Sym::$x[$id]['event']['ScheduleGroups'][] = ['ID' => $g, 'Days' => $d, 'Points' => []]; return true; }
function IPS_SetEventScheduleGroupPoint($id, $g, $p, $h, $m, $s, $a)
{
    foreach (Sym::$x[$id]['event']['ScheduleGroups'] as &$x) {
        if ($x['ID'] === $g) {
            $x['Points'][] = ['ID' => $p, 'Start' => hms($h, $m, $s), 'ActionID' => $a];
        }
    }
    return true;
}
function IPS_SetEventCondition($id, $c, $p, $o) { Sym::$x[$id]['event']['EventConditions'][$c] = ['ID' => $c, 'ParentID' => $p, 'Operation' => $o]; return true; }
function rule($id, $c, string $kind, array $rule): bool { if (!isset(Sym::$x[$id]['event']['EventConditions'][$c])) { throw new Exception('Bedingung fehlt'); }
    if ($kind === 'VariableRules' && !IPS_VariableExists($rule['VariableID'])) { return false; }
    foreach (Sym::$x[$id]['event']['EventConditions'][$c][$kind] ?? [] as $n => $known) { if ($known['ID'] === $rule['ID']) { Sym::$x[$id]['event']['EventConditions'][$c][$kind][$n] = $rule; return true; } } //gleiche Regel-ID: ändern (Doku)
    Sym::$x[$id]['event']['EventConditions'][$c][$kind][] = $rule; return true; }
function IPS_SetEventConditionVariableStaticRule($id, $c, $r, $v, $k, $w) { return rule($id, $c, 'VariableRules', ['ID' => $r, 'VariableID' => $v, 'Comparison' => $k, 'Type' => 0, 'Value' => $w]); }
function IPS_SetEventConditionVariableDynamicRule($id, $c, $r, $v, $k, $w) { return rule($id, $c, 'VariableRules', ['ID' => $r, 'VariableID' => $v, 'Comparison' => $k, 'Type' => 1, 'Value' => $w]); }
function IPS_SetEventConditionDateRule($id, $c, $r, $k, $a, $b, $d) { return rule($id, $c, 'DateRules', ['ID' => $r, 'Comparison' => $k, 'Value' => dmy($a, $b, $d)]); }
function IPS_SetEventConditionTimeRule($id, $c, $r, $k, $a, $b, $d) { return rule($id, $c, 'TimeRules', ['ID' => $r, 'Comparison' => $k, 'Value' => hms($a, $b, $d)]); }
function IPS_SetEventConditionDayOfTheWeekRule($id, $c, $r, $k, $w) { return rule($id, $c, 'DayOfTheWeekRules', ['ID' => $r, 'Comparison' => $k, 'Value' => $w]); }
function IPS_SetEventAction($id, $g, array $p) { return ev($id, ['EventActionID' => $g, 'EventActionParameters' => $p]); }
function IPS_SetEventScript($id, $t) { return ev($id, ['EventScript' => $t]); }
function IPS_SetEventLimit($id, $n) { return ev($id, ['EventLimit' => $n]); }
function IPS_SetEventActive($id, bool $a) { return ev($id, ['EventActive' => $a]); }
function IPS_SetName($id, $v) { return Sym::set($id, 'ObjectName', $v, 10404); }
function IPS_SetInfo($id, $v) { return Sym::set($id, 'ObjectInfo', $v, 10405); }
function IPS_SetPosition($id, $v) { return Sym::set($id, 'ObjectPosition', $v, 10408); }
function IPS_SetHidden($id, $v) { return Sym::set($id, 'ObjectIsHidden', $v, 10410); }
function IPS_SetIcon($id, $v) { return Sym::set($id, 'ObjectIcon', $v, 10411); }
function IPS_SetDisabled($id, $v) { return Sym::set($id, 'ObjectIsDisabled', $v, 10415); }
function IPS_SetLinkTargetID($id, $v) { if (!IPS_ObjectExists($v)) { trigger_error('Ziel fehlt', E_USER_WARNING); return false; } return Sym::set($id, 'link', $v, 11003); }
function IPS_SetParent($id, $v)
{
    $old = Sym::$o[$id]['ParentID'];
    if ($old === $v) {
        return true;
    }
    Sym::send($old, 10413, [$id]);
    Sym::set($id, 'ParentID', $v, 10403);
    Sym::send($v, 10412, [$id]);
    return true;
}
function IPS_GetScriptContent($id) { return Sym::$scripts[$id]; }
function IPS_SetScriptContent($id, $v) { Sym::$scripts[$id] = $v; Sym::send($id, 10705, ['CRC']); return true; }
function IPS_GetConfiguration($id) { return json_encode((object) Sym::$conf[$id]); }
function IPS_HasChanges($id) { return Sym::$pending; }
function IPS_SetConfiguration($id, $json) { Sym::$conf[$id]['__neu'] = json_decode($json, true); return true; }
function IPS_ApplyChanges($id) { if (Sym::$onRefuse) { return (Sym::$onRefuse)(); } $n = Sym::$conf[$id]['__neu']; unset(Sym::$conf[$id]['__neu']); Sym::configure($id, $n);
    foreach (Sym::$modules[Sym::$x[$id]['module'] ?? '']['vars'] ?? [] as $ident => $type) {
        if (@IPS_GetObjectIDByIdent($ident, $id) === false) {
            $v = Sym::create(2, $id, 'Vorgabe ' . $ident);
            Sym::$x[$v]['type'] = $type;
            Sym::$o[$v]['ObjectIdent'] = $ident;
            if (isset(Sym::$modules[Sym::$x[$id]['module']]['live'])) { //schreibt und zeichnet sofort auf
                SetValue($v, Sym::$modules[Sym::$x[$id]['module']]['live']);
                AC_SetLoggingStatus(1, $v, true);
            }
        }
    }
    return true; }
function IPS_GetSnapshot()
{
    if (Sym::$snapshotFails) {
        throw new Error('Speicher');
    }
    $r = [];
    foreach (Sym::$o as $id => $o) {
        $r['ID' . $id] = isset(Sym::$conf[$id]) ? ['data' => ['configuration' => Sym::$conf[$id]]] : [];
    }
    return ['objects' => $r];
}
function IPS_SemaphoreEnter($n, $ms) { if (Sym::$sem[$n] ?? false) { return false; } return Sym::$sem[$n] = true; }
function IPS_SemaphoreLeave($n) { if (!(Sym::$sem[$n] ?? false)) { throw new Exception('Sperre war nicht gesetzt'); } Sym::$sem[$n] = false; return true; }
