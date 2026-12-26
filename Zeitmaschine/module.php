<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SecretFilter.php';
require_once __DIR__ . '/../libs/ArchiveData.php';
require_once __DIR__ . '/../libs/RecycleBin.php';
require_once __DIR__ . '/../libs/Rewire.php';
require_once __DIR__ . '/../libs/PasswordFields.php';

/**
 * Zeitmaschine: zeigt, was an Objektbaum, Instanz-Einstellungen und Skripten geändert wurde,
 * und macht die letzten Schritte rückgängig.
 *
 * Aufbau:
 * - Merkstand (nur im Arbeitsspeicher): letzter bekannter Zustand jedes Objekts. Symcon meldet
 *   Änderungen erst hinterher, der alte Wert kommt deshalb immer aus dem Merkstand.
 * - Schritte: Verzeichnis (Buffer „H“, nur anzeigbare Texte) und Nutzdaten (Buffer „P<Nr>“).
 * - Beim Rückgängigmachen wird der Merkstand VOR dem Schreiben angepasst. Die Meldungen, die das
 *   Schreiben auslöst, unterscheiden sich dann nicht vom Merkstand und ergeben keinen neuen Schritt.
 */
class Zeitmaschine extends IPSModule
{
    use ZEIT_ArchiveData;
    use ZEIT_RecycleBin;
    use ZEIT_Rewire;
    use ZEIT_PasswordFields;

    private const VERSION = '0.5.6';
    private const LIBRARY = '{F9308186-4D6C-4F2F-BDC5-B0AFEA3CE19D}';
    private const LICENSE_URL = 'https://github.com/DG65/Zeitmaschine/blob/main/LICENSE';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';
    private const FORUM_URL = 'https://community.symcon.de/t/beta-modul-dg65-toolkit-zeitmaschine-aenderungen-rueckgaengig-machen-geloeschtes-zurueckholen/145342';
    //Version => Zeilen, nur ab der ersten Veröffentlichung (0.5.5). Alles davor steht im CHANGELOG
    private const NEWS_VERSIONS = [
        '0.5.6' => [
            '💬 New: this form now has a link to the forum thread for feedback, bugs and wishes.'
        ]
    ];

    //Symcon-Meldungen (Nummern statt Konstanten, damit die Prüfungen ohne Symcon laufen)
    private const MSG_KERNEL_STARTED = 10001;
    private const MSG_DELETED = 10402;
    private const MSG_CHILD_ADDED = 10412;
    private const MSG_SETTINGS = 10506;
    private const MSG_SCRIPT = 10705;
    private const MSG_LINK = 11003;
    private const MSG_FIELDS = [
        10403 => 'parent',
        10404 => 'name',
        10405 => 'info',
        10408 => 'position',
        10410 => 'hidden',
        10411 => 'icon',
        10415 => 'disabled'
    ];

    private const MODULE_ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    private const TYPE_CATEGORY = 0;
    private const TYPE_INSTANCE = 1;
    private const TYPE_VARIABLE = 2;
    private const TYPE_SCRIPT = 3;
    private const TYPE_EVENT = 4;
    private const TYPE_MEDIA = 5;
    private const TYPE_LINK = 6;

    private const STATE_DONE = 'done';       //kann rückgängig gemacht werden
    private const STATE_UNDONE = 'undone';   //ist rückgängig gemacht, kann wiederholt werden
    private const STATE_BLOCKED = 'blocked'; //Objekt inzwischen anders oder weg
    private const STATE_LOST = 'lost';       //Nutzdaten lagen nur im Arbeitsspeicher
    private const STATE_INFO = 'info';       //nur Anzeige (angelegt, gelöscht, zu alt)

    private const STATE_BIN = 'bin';         //gelöscht, kann wiederhergestellt werden
    private const STATE_RESTORED = 'restored';

    //Merkstand in Töpfen: S Objekte, T Skripttexte, C Einstellungen, E Weiteres fürs Neuanlegen.
    //Ist die Anlage zu groß, entfallen sie von hinten her
    //Steht im Merkstand nur, wenn es anders ist. Spart rund ein Zehntel Speicher
    private const DEFAULTS = ['info' => '', 'position' => 0, 'hidden' => false, 'icon' => '', 'disabled' => false, 'ident' => ''];
    private const KINDS = ['S', 'T', 'C', 'E'];
    private const REFRESH_SECONDS = 60;      //so oft werden einige Töpfe „E“ aufgefrischt
    private const FORMS_AT_ONCE = 10;        //so viele Formulare je Durchgang nach Passwortfeldern durchsehen
    private const FORM_SECONDS = 2;          //... und nicht länger
    private const FORM_TRIES = 5;
    private const MAX_MOVED = 1000;
    private const SUM_TRIES = 50;            //so oft 0,1 s auf die Summen eines Zählers warten
    private const BUCKETS = 32;
    private const WATCH_BUCKETS = 2;         //so viele Töpfe je Durchgang anmelden
    private const GROUP_SECONDS = 2;         //so lange gehören Änderungen zu einem Schritt
    private const YOUNG_SECONDS = 10;        //so lange gilt ein Objekt als „wird gerade angelegt“
    private const SHORT_LIVED_SECONDS = 600; //angelegt und so schnell wieder gelöscht: kein Eintrag
    private const START_DELAY = 30;
    private const MAX_HISTORY = 500;
    private const MAX_DETAILS = 10;
    private const MAX_PERSIST_STEP = 100000;
    //Symcon löscht ALLE Buffer einer Instanz, sobald sie zusammen über 1024 kB liegen, und kürzt
    //einzelne über 512 kB (SetBuffer-Doku). Darum liegt alles Große gepackt und mit Abstand darunter
    private const LIMIT_ALL = 780000;        //Merkstand und Verlauf zusammen
    private const LIMIT_SHADOW = 650000;     //davon höchstens der Merkstand
    private const LIMIT_PAYLOAD = 100000;    //ein einzelner Schritt
    private const LIMIT_ENTRY = 100000;      //ein einzelner Skripttext oder Einstellungssatz
    private const LIMIT_BUCKET = 200000;
    private const DAY = 86400;
    private const AUTO_EXPIRE = 7 * self::DAY;

    //Ab so vielen Änderungen am selben Objekt innerhalb eines Tages gilt eine Änderung als automatisch
    private const AUTO_LIMIT = [
        'hidden'   => 3,
        'disabled' => 3,
        'icon'     => 3,
        'info'     => 3,
        'position' => 5,
        'name'     => 5,
        'config'   => 30
    ];
    //... oder ab so vielen, wenn sie in gleichmäßigem Abstand kommen
    private const AUTO_REGULAR = 6;

    private const TEXT_STARTING = 'The module is still reading the current state. Please try again shortly. Right after Symcon has started, this can take a few minutes.';

    /** Kennung des Ladevorgangs, zu dem die Buffer beim Sperren gehörten */
    private $generation = '';
    /** Fehlertext der letzten Ausnahme beim Schreiben, siehe logReason() */
    private $reason = '';

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyInteger('Steps', 100);
        $this->RegisterPropertyString('Ignore', '[]');
        $this->RegisterPropertyBoolean('LearnPasswords', true);

        $this->RegisterAttributeString('History', '');
        $this->RegisterAttributeString('Auto', '{}');
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        $this->RegisterAttributeBoolean('ForumHintGone', false);

        $this->RegisterAttributeString('Moved', '{}');
        $this->RegisterAttributeString('Sums', '[]');
        $this->RegisterAttributeString('Forms', '{}');
        $this->RegisterTimer('Refresh', 0, 'ZEIT_RefreshExtras($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Sync', 0, 'ZEIT_Sync($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        $this->RegisterMessage(0, self::MSG_KERNEL_STARTED);
        $this->put('Ready', '');

        //Den gespeicherten Verlauf gleich zeigen: Bis zum Einlesen vergehen nach einem Start oft Minuten
        if ($this->lock()) {
            try {
                $this->loadHistory();
            } finally {
                $this->unlock();
            }
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetTimerInterval('Sync', 0);
            $this->SetTimerInterval('Refresh', 0);
            $this->stopWatching();
            $this->SetStatus(104);
            return;
        }
        $this->SetStatus(102);
        if (IPS_GetKernelRunlevel() !== 10103) {
            return; //weiter mit MSG_KERNEL_STARTED
        }
        $this->SetTimerInterval('Sync', 1000);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === self::MSG_KERNEL_STARTED) {
            if ($this->ReadPropertyBoolean('Active')) {
                //Beim Start richten sich viele Module selbst ein, das soll nicht im Verlauf stehen
                $this->SetTimerInterval('Sync', self::START_DELAY * 1000);
            }
            return;
        }
        if ($this->buffer('Ready') !== '1') {
            return;
        }
        if (!$this->lock()) {
            $this->rebuildSoon();
            return;
        }
        try {
            $this->handleMessage((int) $SenderID, (int) $Message, (array) $Data);
        } finally {
            $this->unlock();
        }
    }

    /**
     * Baut den Merkstand neu auf und meldet das Modul für alle Objekte an (Timer).
     */
    public function Sync()
    {
        if (!$this->ReadPropertyBoolean('Active') || !$this->lock()) {
            return false;
        }
        try {
            if ($this->buffer('Ready') === '1' && $this->buffer('Next') !== '') {
                $this->watchNext();
                return true;
            }
            //Bleibt stehen, falls der Aufbau abbricht. Der nächste Versuch nimmt dann den sparsamen Weg
            $this->SetTimerInterval('Sync', 60000);
            $this->put('Ready', '');
            $this->loadHistory();
            $count = $this->buildShadow();
            if ($count === 0) {
                $this->put('Count', '0');
                $this->SetTimerInterval('Sync', 0);
                $this->SetTimerInterval('Refresh', 0);
                $this->stopWatching();
                $this->SetStatus(201);
                return false;
            }
            $this->put('Count', (string) $count);
            $this->put('Since', (string) time());
            $this->put('Next', '0');
            $this->put('Ready', '1');
            $this->SetTimerInterval('Sync', 100);
            $this->SetTimerInterval('Refresh', self::REFRESH_SECONDS * 1000);
        } finally {
            $this->unlock();
        }
        return true;
    }

    /**
     * Frischt reihum auf, was Symcon nicht über die angemeldeten Meldungen verrät: Ereignisse,
     * Verbindungen, eigene Profile, Darstellungen und Archiv-Einstellungen. Einmal herum dauert rund eine Viertelstunde (Timer).
     */
    public function RefreshExtras()
    {
        $this->continueSums();
        if ($this->buffer('Ready') === '1' && $this->ReadPropertyBoolean('LearnPasswords')) {
            $this->learnPasswordFields();
        }
        if ($this->buffer('Ready') !== '1' || strpos($this->buffer('Skip'), 'E') !== false || !$this->lock()) {
            return false;
        }
        try {
            $this->dropVanished();
            $next = (int) $this->buffer('NextExtra');
            for ($b = $next; $b < $next + self::WATCH_BUCKETS; $b++) {
                $bucket = [];
                $before = $this->unzip($this->buffer('E' . $b));
                foreach ($this->unzip($this->buffer('S' . $b)) as $id => $object) {
                    $extra = IPS_ObjectExists($id) ? $this->readExtra($id, $object['t']) : [];
                    //Ist die übergeordnete Instanz gelöscht, die alte Verbindung fürs Umhängen merken
                    $known = $before[$id]['connection'] ?? 0;
                    if ($known > 0 && !isset($extra['connection']) && $object['t'] === self::TYPE_INSTANCE && !IPS_ObjectExists($known)) {
                        $extra['connection'] = $known;
                    }
                    if (count($extra) > 0) {
                        $bucket[$id] = $extra;
                    }
                }
                $data = $this->zip($bucket);
                if (strlen($data) <= self::LIMIT_BUCKET && $data !== $this->buffer('E' . $b)) {
                    $this->put('E' . $b, $data);
                }
            }
            $this->put('NextExtra', (string) ($b >= self::BUCKETS ? 0 : $b));
            if ($this->shadowSize() > self::LIMIT_SHADOW) {
                $this->rebuildSoon();
            }
        } finally {
            $this->unlock();
        }
        return true;
    }

    // ---------------------------------------------------------------- Rückgängig / Wiederholen

    /** Macht den letzten Schritt rückgängig. Liefert einen Text für den Nutzer. */
    public function Undo()
    {
        $best = $this->nextStep(true);
        return $best > 0 ? $this->UndoStep($best) : 'ℹ️ ' . $this->Translate('There is nothing to undo.');
    }

    /** Stellt den zuletzt rückgängig gemachten Schritt wieder her. */
    public function Redo()
    {
        $best = $this->nextStep(false);
        return $best > 0 ? $this->travel($best, false) : 'ℹ️ ' . $this->Translate('There is nothing to redo.');
    }

    /** Macht genau einen Schritt aus dem Verlauf rückgängig, unabhängig von den neueren. */
    public function UndoStep(int $StepID)
    {
        return $this->travel($StepID, true);
    }

    /** Wiederholt genau einen rückgängig gemachten Schritt. */
    public function RedoStep(int $StepID)
    {
        return $this->travel($StepID, false);
    }

    /** Öffnet im Formular die Rückfrage zum letzten Schritt. Liefert wie alle „Ask“ nur im Fehlerfall einen Text. */
    public function AskUndo()
    {
        $best = $this->nextStep(true);
        return $best > 0 ? $this->askTravel($best, true) : 'ℹ️ ' . $this->Translate('There is nothing to undo.');
    }

    public function AskUndoStep(int $StepID)
    {
        return $this->askTravel($StepID, true);
    }

    public function AskRedo()
    {
        $best = $this->nextStep(false);
        return $best > 0 ? $this->askTravel($best, false) : 'ℹ️ ' . $this->Translate('There is nothing to redo.');
    }

    /** Verlauf als JSON, neueste zuerst. Geheimnisse sind nicht enthalten. */
    public function GetHistory()
    {
        return json_encode($this->historyRows(), JSON_UNESCAPED_UNICODE);
    }

    public function ClearHistory()
    {
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        if (!$this->lock()) {
            return '⚠️ ' . $this->Translate('The module is busy. Please try again.');
        }
        try {
            foreach ($this->steps() as $step) {
                $this->put('P' . $step['i'], '');
            }
            $this->saveSteps([]);
        } finally {
            $this->unlock();
        }
        $this->refreshForm();
        return '✅ ' . $this->Translate('The history is empty.');
    }

    /** Vergisst alle als automatisch erkannten Änderungen. */
    public function ResetFilter()
    {
        if (!$this->lock()) {
            return '⚠️ ' . $this->Translate('The module is busy. Please try again.');
        }
        try {
            $this->put('Auto', '{}');
            $this->put('Rate', '{}');
            $this->WriteAttributeString('Auto', '{}');
        } finally {
            $this->unlock();
        }
        $this->refreshForm();
        return '✅ ' . $this->Translate('The filter starts learning again.');
    }

    // ---------------------------------------------------------------- Hinweise im Formular

    public function AckPurposeIntro()
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
    }

    public function AckForumHint()
    {
        $this->WriteAttributeBoolean('ForumHintGone', true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
    }

    /** Merkt die installierte Version, damit später genau die Neuerungen seitdem erscheinen. */
    public function AckNews()
    {
        $library = @IPS_GetLibrary(self::LIBRARY);
        $version = is_array($library) ? (string) ($library['Version'] ?? '') : '';
        $this->WriteAttributeString('SeenNews', preg_replace('/-.*$/', '', $version !== '' ? $version : self::VERSION));
        $this->UpdateFormField('NewsPanel', 'visible', false);
    }

    /** Zeigt die Neuerungen der letzten drei Versionen noch einmal. */
    public function ShowNews()
    {
        $versions = array_map('strval', array_keys($this->newsVersions()));
        usort($versions, 'version_compare');
        $this->WriteAttributeString('SeenNews', $versions[count($versions) - 4] ?? '0');
        $this->ReloadForm();
    }

    protected function newsVersions(): array
    {
        return self::NEWS_VERSIONS;
    }

    protected function forumUrl(): string
    {
        return self::FORUM_URL;
    }

    private function purposePanel(): ?array
    {
        if ((bool) $this->ReadAttributeBoolean('PurposeIntroGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true, 'caption' => '👋  What is this module for?',
            'items' => [
                ['type' => 'Label', 'caption' => 'This module shows in plain words what has been changed in Symcon and undoes single steps. Deleted objects go to a recycle bin and can be created again, variables including their archive.'],
                ['type' => 'Label', 'caption' => 'So a wrong click, an accidentally moved branch or a deleted variable is no reason to go back to a complete backup. It does not replace regular backups.'],
                ['type' => 'Button', 'caption' => 'Got it – do not show again', 'onClick' => 'ZEIT_AckPurposeIntro($id);']
            ]
        ];
    }

    private function newsPanel(): ?array
    {
        $seen = (string) $this->ReadAttributeString('SeenNews');
        $new = array_filter($this->newsVersions(), fn ($v) => version_compare((string) $v, $seen !== '' ? $seen : '0', '>'), ARRAY_FILTER_USE_KEY);
        if (count($new) === 0) {
            return null;
        }
        uksort($new, fn ($a, $b) => version_compare((string) $b, (string) $a));
        $items = [];
        foreach ($new as $version => $lines) {
            $items[] = ['type' => 'Label', 'bold' => true, 'caption' => 'Version ' . $version];
            foreach ($lines as $line) {
                $items[] = ['type' => 'Label', 'caption' => $line];
            }
        }
        $items[] = ['type' => 'Button', 'caption' => 'Got it – do not show again', 'onClick' => 'ZEIT_AckNews($id);'];
        return [
            'type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'expanded' => true,
            'caption' => sprintf($this->Translate('🆕  New up to version %s'), array_key_first($new)), 'items' => $items
        ];
    }

    private function forumPanel(): ?array
    {
        if ($this->forumUrl() === '' || (bool) $this->ReadAttributeBoolean('ForumHintGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'ForumHintPanel', 'expanded' => true, 'caption' => '💬  Feedback in the Symcon forum',
            'items' => [
                ['type' => 'Label', 'caption' => 'Zeitmaschine is in beta — feedback, bugs and wishes are explicitly welcome in the forum thread.'],
                ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . $this->forumUrl() . "';", 'link' => true],
                ['type' => 'Button', 'caption' => "Got it – don't show again", 'onClick' => 'ZEIT_AckForumHint($id);']
            ]
        ];
    }

    private function licensePanel(): array
    {
        return [
            'type' => 'ExpansionPanel', 'expanded' => false, 'caption' => '🧡  About this module',
            'items' => [
                ['type' => 'Label', 'caption' => 'Born out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use; commercial use requires a separate license from the rights holder.'],
                ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::LICENSE_URL . "';", 'link' => true],
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and would like to leave something anyway? I am happy about a small donation — completely voluntary, nothing required in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo '" . self::PAYPAL_URL . "';", 'link' => true]
            ]
        ];
    }

    // ---------------------------------------------------------------- Formular

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'Help') {
                array_unshift($element['items'], ['type' => 'Label', 'bold' => true, 'caption' => 'Version ' . self::VERSION]);
                if (count($this->newsVersions()) > 0) {
                    $element['items'][] = ['type' => 'Button', 'caption' => '🆕 Show news again', 'onClick' => 'ZEIT_ShowNews($id);'];
                }
            }
        }
        unset($element);
        //Reihenfolge laut Formularregel: Wozu, Neu, Hilfe, Einstellungen, Feedback, Über dieses Modul
        $form['elements'] = array_values(array_filter(array_merge(
            [$this->purposePanel(), $this->newsPanel()], $form['elements'], [$this->forumPanel(), $this->licensePanel()]
        )));
        foreach ($form['actions'] as &$element) {
            if (($element['name'] ?? '') === 'State') {
                $element['caption'] = $this->stateText();
            }
            if (($element['name'] ?? '') === 'History') {
                $element['values'] = $this->historyRows();
            }
            if (in_array($element['name'] ?? '', ['AutoPanel', 'BinPanel'], true)) {
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'Bin') {
                        $item['values'] = $this->historyRows(true);
                    }
                    if (($item['name'] ?? '') === 'Auto') {
                        $item['values'] = $this->autoRows();
                    }
                }
                unset($item);
            }
        }
        unset($element);
        return json_encode($form);
    }

    private function refreshForm(): void
    {
        $this->UpdateFormField('History', 'values', json_encode($this->historyRows()));
        $this->UpdateFormField('Bin', 'values', json_encode($this->historyRows(true)));
        $this->UpdateFormField('Auto', 'values', json_encode($this->autoRows()));
        $this->UpdateFormField('State', 'caption', $this->stateText());
    }

    /** Aktualisiert Verlauf und Status im offenen Formular. */
    public function RefreshView()
    {
        $this->refreshForm();
        $this->UpdateFormField('State', 'caption', $this->stateText() . ' ' . sprintf($this->Translate('View updated at %s.'), date('H:i:s')));
    }

    private function stateText(): string
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return $this->Translate('Recording is switched off.');
        }
        if ($this->starting()) {
            return $this->Translate('The saved history is already shown. The current state is still being read, after that recording, undoing and restoring work. Right after Symcon has started, this can take a few minutes.');
        }
        if ($this->buffer('Ready') !== '1' || $this->buffer('Next') !== '') {
            return $this->Translate('The current state is being read. Changes are recorded shortly.');
        }
        $text = sprintf(
            $this->Translate('Watching %d objects since %s.'),
            (int) $this->buffer('Count'),
            date('d.m.Y H:i', (int) $this->buffer('Since'))
        );
        $skip = $this->buffer('Skip');
        if ($skip !== '') {
            $text .= ' ' . $this->Translate([
                'E'   => 'This installation is too large: deleted objects can only be restored in part.',
                'EC'  => 'This installation is too large to record settings as well.',
                'ECT' => 'This installation is too large to record settings and script texts as well.'
            ][$skip]);
        }
        $full = count(array_filter($this->steps(), fn ($step) => $step['full'] ?? false));
        if ($full > 0) {
            $text .= ' ' . sprintf($this->Translate('Older steps that no longer fitted into memory: %d. They are only displayed.'), $full);
        }
        return $text;
    }

    private function historyRows(bool $binOnly = false): array
    {
        $states = [
            self::STATE_DONE    => ['can be undone', ''],
            self::STATE_UNDONE  => ['undone', '#DFDFDF'],
            self::STATE_BLOCKED => ['changed again since', '#FFFFC0'],
            self::STATE_LOST    => ['no longer available', ''],
            self::STATE_INFO    => ['display only', ''],
            self::STATE_BIN     => ['in the recycle bin', ''],
            self::STATE_RESTORED => ['restored', '#DFDFDF']
        ];
        $rows = [];
        foreach (array_reverse($this->steps()) as $step) {
            if ($binOnly && $step['s'] !== self::STATE_BIN) {
                continue;
            }
            $row = [
                'Count'  => $step['n'],
                'StepID' => $step['i'],
                'Time'   => date('d.m.Y H:i:s', $step['t']),
                'Step'   => $this->title($step),
                'State'  => $this->Translate(($step['full'] ?? false) ? 'display only (memory full)' : $states[$step['s']][0])
            ];
            if ($states[$step['s']][1] !== '') {
                $row['rowColor'] = $states[$step['s']][1];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function autoRows(): array
    {
        $rows = [];
        foreach ($this->auto() as $key => $entry) {
            [$id, $field] = explode(':', $key);
            $rows[] = [
                'Object' => $this->label(['o' => (int) $id, 'm' => $entry['m']]),
                'Change' => $this->fieldName($field),
                'Count'  => $entry['n'],
                'Last'   => date('d.m.Y H:i:s', $entry['l'])
            ];
        }
        return $rows;
    }

    private function label(array $d): string
    {
        //Der heutige Name hilft mehr als der damalige, vor allem bei gerade angelegten Objekten
        $name = $d['o'] > 0 && IPS_ObjectExists($d['o']) ? (string) @IPS_GetName($d['o']) : $d['m'];
        return $name . ' (#' . $d['o'] . ')';
    }

    private function fieldName(string $field): string
    {
        $names = [
            'name'     => 'Name',
            'info'     => 'Description',
            'position' => 'Position',
            'hidden'   => 'Visibility',
            'icon'     => 'Icon',
            'disabled' => 'Usability',
            'config'   => 'Settings'
        ];
        return $this->Translate($names[$field] ?? $field);
    }

    /** Name des Schritts: Objekt und was daran geändert wurde, z. B. „Licht Flur (#1): umbenannt von … nach …“ */
    private function title(array $step): string
    {
        $parts = [];
        foreach ($step['d'] as $d) {
            $parts[$d['o']][] = $this->describe($d);
        }
        $texts = [];
        foreach ($step['d'] as $d) {
            if (isset($parts[$d['o']])) {
                $texts[] = $this->label($d) . ': ' . implode(', ', $parts[$d['o']]);
                unset($parts[$d['o']]);
            }
        }
        if ($step['n'] > count($step['d'])) {
            $texts[] = sprintf($this->Translate('and %d more'), $step['n'] - count($step['d']));
        }
        return implode('; ', $texts);
    }

    private function describe(array $d): string
    {
        $fromTo = [
            'name'     => 'renamed from %s to %s',
            'parent'   => 'moved from %s to %s',
            'info'     => 'description changed from %s to %s',
            'position' => 'position changed from %s to %s',
            'icon'     => 'icon changed from %s to %s',
            'link'     => 'link target changed from %s to %s',
            'action'     => 'action script changed from %s to %s',
            'connection' => 'connection changed from %s to %s'
        ];
        switch ($d['f']) {
            case 'new':
                return $this->Translate('created');
            case 'del':
                return $this->Translate('deleted');
            case 'event':
                return $this->Translate('trigger and conditions switched to the new ID');
            case 'eventaction':
                return $this->Translate('action of the event switched to the new ID');
            case 'presentation':
                return $this->Translate('presentation switched to the new ID');
            case 'hidden':
                return $this->Translate($d['a'] ? 'hidden' : 'made visible');
            case 'disabled':
                return $this->Translate($d['a'] ? 'disabled' : 'enabled');
            case 'script':
                return sprintf($this->Translate('script text changed (%d → %d characters)'), $d['b'], $d['a']);
            case 'config':
                $parts = [];
                foreach ($d['c'] as [$key, $before, $after]) {
                    $parts[] = $before === null ? $key : sprintf($this->Translate('%s from %s to %s'), $key, $this->shown($before), $this->shown($after));
                }
                return $this->Translate('settings changed') . ' (' . implode(', ', $parts) . ')';
        }
        return sprintf($this->Translate($fromTo[$d['f']]), $this->shown($d['b']), $this->shown($d['a']));
    }

    private function shown($value): string
    {
        if (is_bool($value)) {
            return $this->Translate($value ? 'yes' : 'no');
        }
        if (is_string($value)) {
            return $value === '' ? $this->Translate('(empty)') : sprintf($this->Translate('“%s”'), $value);
        }
        return (string) $value;
    }

    // ---------------------------------------------------------------- Meldungen verarbeiten

    private function handleMessage(int $sender, int $message, array $data): void
    {
        if ($message === self::MSG_CHILD_ADDED) {
            $this->objectAdded((int) ($data[0] ?? 0));
            return;
        }
        if ($sender === $this->InstanceID) {
            return;
        }
        if ($message === self::MSG_DELETED) {
            $this->objectDeleted($sender);
            return;
        }
        $old = $this->shadow($sender);
        if ($old === null || !IPS_ObjectExists($sender)) {
            return;
        }

        if ($message === self::MSG_SETTINGS) {
            $this->settingsChanged($sender, $old, (string) ($data[1] ?? ''));
            return;
        }
        if ($message === self::MSG_SCRIPT) {
            $before = $this->content('T', $sender);
            $after = (string) @IPS_GetScriptContent($sender);
            if ($before !== null && $before !== $after) {
                $this->storeContent('T', $sender, $after);
                $this->record($sender, $old, 'script', $before, $after);
            }
            return;
        }

        $field = $message === self::MSG_LINK ? 'link' : (self::MSG_FIELDS[$message] ?? '');
        if ($field === '') {
            return;
        }
        //Verglichen wird der jetzige Zustand, nicht der gemeldete: Meldungen können sich überholen
        $now = $this->readObject($sender, $old['c'] ?? 0);
        if ($now === null || $now[$field] === $old[$field]) {
            return;
        }
        $new = $old;
        $new[$field] = $now[$field];
        $this->storeShadow($sender, $new);
        $this->record($sender, $old, $field, $old[$field], $now[$field]);
    }

    private function settingsChanged(int $id, array $old, string $json): void
    {
        $after = json_decode($json, true);
        if (!is_array($after)) {
            return;
        }
        $before = json_decode($this->content('C', $id) ?? '', true);
        $this->storeContent('C', $id, $json);
        if (!is_array($before)) {
            return;
        }
        $b = [];
        $a = [];
        foreach ($after as $key => $value) {
            //Neue Eigenschaften nach einem Modul-Update sind keine Änderung des Nutzers
            if (array_key_exists($key, $before) && !self::same($before[$key], $value)) {
                $b[$key] = $before[$key];
                $a[$key] = $value;
            }
        }
        if (count($a) > 0) {
            $this->record($id, $old, 'config', $b, $a);
        }
    }

    private function objectAdded(int $id): void
    {
        //Bekannte Objekte wurden nur verschoben, das meldet sich über „parent“
        if ($id <= 0 || $this->shadow($id) !== null || !IPS_ObjectExists($id)) {
            return;
        }
        $object = $this->readObject($id, time());
        if ($object === null) {
            return;
        }
        $this->storeShadow($id, $object);
        $this->storeExtra($id, $this->readExtra($id, $object['t']));
        if ($object['t'] === self::TYPE_INSTANCE) {
            $this->storeContent('C', $id, (string) @IPS_GetConfiguration($id));
        } elseif ($object['t'] === self::TYPE_SCRIPT) {
            $this->storeContent('T', $id, (string) @IPS_GetScriptContent($id));
        }
        $this->watch($id, $object['t']);
        if (!IPS_ObjectExists($id)) {
            $this->objectDeleted($id); //schon vor der Anmeldung gelöscht, dann kommt keine Meldung mehr
            return;
        }
        if (!$this->ignored($id)) {
            $this->record($id, $object, 'new', null, null);
        }
        //Kinder, die vor der Anmeldung entstanden sind
        foreach (@IPS_GetChildrenIDs($id) ?: [] as $child) {
            $this->objectAdded($child);
        }
    }

    /** Hilfsobjekte, deren Löschmeldung nicht angekommen ist, aus dem Verlauf nehmen */
    private function dropVanished(): void
    {
        $gone = [];
        foreach ($this->steps() as $step) {
            if ($step['k'] === 'new' && time() - $step['t'] < self::SHORT_LIVED_SECONDS) {
                foreach ($this->payload($step['i']) as $change) {
                    if (!IPS_ObjectExists($change['o'])) {
                        $gone[] = $change['o'];
                    }
                }
            }
        }
        foreach ($gone as $id) {
            if ($this->shadow($id) !== null) {
                $this->objectDeleted($id);
            } else {
                $this->dropChanges($id, 'new');
            }
        }
    }

    private function objectDeleted(int $id): void
    {
        $old = $this->shadow($id);
        if ($old === null) {
            return;
        }
        if (time() - ($old['c'] ?? 0) < self::SHORT_LIVED_SECONDS) {
            $this->dropChanges($id, null);
        } elseif (!$this->ignored($id, $old)) {
            //Alles Bekannte für den Papierkorb aufheben
            $keep = $old;
            $keep['config'] = json_decode($this->content('C', $id) ?? '', true);
            $keep['script'] = $this->content('T', $id);
            $keep['extra'] = $this->unzip($this->buffer('E' . $id % self::BUCKETS))[$id] ?? [];
            $this->record($id, $old, 'del', $keep, null);
        }
        $this->forgetAutomatic($id);
        $this->storeShadow($id, null);
        $this->storeExtra($id, []);
        $this->storeContent('C', $id, null);
        $this->storeContent('T', $id, null);
        foreach ($this->messagesFor($old['t']) as $message) {
            $this->UnregisterMessage($id, $message);
        }
    }

    // ---------------------------------------------------------------- Schritte aufzeichnen

    /**
     * @param array $object Merkstand des Objekts vor der Änderung
     */
    private function record(int $id, array $object, string $field, $before, $after): void
    {
        $now = time();
        $isNew = $field === 'new';
        $isDel = $field === 'del';
        if (!$isNew && !$isDel) {
            if ($now - ($object['c'] ?? 0) < self::YOUNG_SECONDS || $this->ignored($id, $object)) {
                return;
            }
        }
        $steps = $this->steps();

        //Zusammengehörige Änderungen kommen in denselben Schritt
        if ($isNew || $isDel) {
            $group = $field;
        } else {
            $group = $field === 'config' ? (string) $id : (string) $object['parent'];
        }
        $index = null;
        for ($i = count($steps) - 1; $i >= 0; $i--) {
            if ($now - $steps[$i]['u'] > self::GROUP_SECONDS) {
                break;
            }
            $open = $steps[$i]['s'] === ($isNew ? self::STATE_INFO : ($isDel ? self::STATE_BIN : self::STATE_DONE));
            if ($open && $steps[$i]['k'] === $group) {
                $index = $i;
                break;
            }
        }

        if ($isDel && $index !== null && strlen($this->buffer('P' . $steps[$index]['i'])) > self::LIMIT_PAYLOAD / 2) {
            $index = null; //viel auf einmal gelöscht: auf mehrere Schritte verteilen
        }
        if (!$isNew && !$isDel) {
            //Was ein Modul beim Übernehmen selbst nachzieht, zählt nicht als eigene Automatik
            $byModule = $index !== null && $field !== 'config' && ($steps[$index]['c'] ?? false);
            if (!$byModule && $this->isAutomatic($id, $object, $field, $now)) {
                return;
            }
        }

        if ($index === null) {
            $number = (int) $this->buffer('Seq') + 1;
            $this->put('Seq', (string) $number);
            $steps[] = [
                'i' => $number, 't' => $now, 'u' => $now, 'k' => $group, 'n' => 0, 'x' => 0,
                'd' => [], 's' => $isNew ? self::STATE_INFO : ($isDel ? self::STATE_BIN : self::STATE_DONE)
            ];
            $index = count($steps) - 1;
        }
        $steps[$index]['u'] = $now;
        if ($field === 'config') {
            $steps[$index]['c'] = true;
        }

        $changes = $this->mergeChange($this->payload($steps[$index]['i']), [
            'o' => $id, 'm' => $object['name'], 'f' => $field, 'b' => $before, 'a' => $after
        ]);
        if (count($changes) === 0) {
            //Innerhalb des Schritts hin und zurück: nichts geändert
            $this->put('P' . $steps[$index]['i'], '');
            array_splice($steps, $index, 1);
        } else {
            $steps[$index] = $this->storePayload($steps[$index], $changes);
        }
        $this->saveSteps($steps);
    }

    /** Legt den Schritt als „rückgängig gemacht“ an. Das Wiederholen führt ihn dann aus. */
    private function addMoveStep(array $changes): int
    {
        $number = (int) $this->buffer('Seq') + 1;
        $this->put('Seq', (string) $number);
        $steps = $this->steps();
        $steps[] = $this->storePayload([
            'i' => $number, 't' => time(), 'u' => time(), 'k' => 'moved', 'n' => 0, 'x' => 0, 'd' => [], 's' => self::STATE_UNDONE
        ], $changes);
        $this->saveSteps($steps);
        return $number;
    }

    private function mergeChange(array $changes, array $change): array
    {
        foreach ($changes as $i => $known) {
            if ($known['o'] !== $change['o'] || $known['f'] !== $change['f'] || in_array($change['f'], ['new', 'del'], true)) {
                continue;
            }
            if ($change['f'] === 'config') {
                $known['b'] += $change['b'];
                $known['a'] = array_merge($known['a'], $change['a']);
                foreach ($known['a'] as $key => $value) {
                    if (self::same($known['b'][$key], $value)) {
                        unset($known['a'][$key], $known['b'][$key]);
                    }
                }
                $unchanged = count($known['a']) === 0;
            } else {
                $known['a'] = $change['a'];
                $unchanged = $known['a'] === $known['b'];
            }
            if ($unchanged) {
                array_splice($changes, $i, 1);
            } else {
                $changes[$i] = $known;
            }
            return $changes;
        }
        $changes[] = $change;
        return $changes;
    }

    /** Legt die Nutzdaten ab und leitet daraus die anzeigbaren Texte ab. */
    private function storePayload(array $step, array $changes): array
    {
        $data = $this->zip(array_map(fn ($c) => $this->pack($c, 'encodeText'), $changes));
        $tooLarge = strlen($data) > self::LIMIT_PAYLOAD;
        $this->put('P' . $step['i'], $tooLarge ? '' : $data);
        if ($tooLarge && $step['s'] !== self::STATE_INFO) {
            $step['s'] = self::STATE_LOST;
        }

        $filter = new ZEIT_SecretFilter();
        $secret = false;
        $details = [];
        foreach ($changes as $change) {
            $secret = $secret || $this->hasSecret($filter, $change);
            if (count($details) >= self::MAX_DETAILS) {
                continue;
            }
            $d = ['o' => $change['o'], 'm' => $change['m'], 'f' => $change['f']];
            switch ($change['f']) {
                case 'new':
                case 'del':
                    break;
                case 'config':
                    $d['c'] = [];
                    $fields = $this->passwordFields($change['o']);
                    foreach (array_slice($change['a'], 0, self::MAX_DETAILS, true) as $key => $value) {
                        $d['c'][] = array_merge([(string) $key], $this->visibleValues($filter, (string) $key, $change['b'][$key], $value, $fields));
                    }
                    break;
                case 'script':
                    $d['b'] = mb_strlen($change['b']);
                    $d['a'] = mb_strlen($change['a']);
                    break;
                case 'event':
                case 'eventaction':
                case 'presentation':
                    break; //nur dass, nicht was: Aktionen können Zugangsdaten enthalten
                case 'action':
                case 'connection':
                    $d['b'] = $change['b'] > 0 ? $this->path($change['b']) : '';
                    $d['a'] = $change['a'] > 0 ? $this->path($change['a']) : '';
                    break;
                case 'parent':
                case 'link':
                    $d['b'] = $this->path($change['b']);
                    $d['a'] = $this->path($change['a']);
                    break;
                case 'info':
                    $d['b'] = mb_substr($filter->filterText($change['b']), 0, 80);
                    $d['a'] = mb_substr($filter->filterText($change['a']), 0, 80);
                    break;
                default:
                    $d['b'] = is_string($change['b']) ? mb_substr($change['b'], 0, 80) : $change['b'];
                    $d['a'] = is_string($change['a']) ? mb_substr($change['a'], 0, 80) : $change['a'];
            }
            $details[] = $d;
        }
        $step['d'] = $details;
        $step['n'] = count($changes);
        //Geheimnisse und große Schritte bleiben im Arbeitsspeicher
        $step['r'] = $secret || strlen($data) > self::MAX_PERSIST_STEP;
        return $step;
    }

    /**
     * Einstellungen werden nur mit Wert gezeigt, wenn der Wert sicher harmlos ist: Schalter, Zahlen,
     * IP-Adressen. Bei Texten kann niemand ausschließen, dass sie ein Kennwort enthalten.
     */
    private function visibleValues(ZEIT_SecretFilter $filter, string $key, $before, $after, array $fields): array
    {
        foreach ([$before, $after] as $value) {
            $harmless = is_bool($value) || is_int($value) || is_float($value) || $value === ''
                || (is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false);
            if (!$harmless || (!is_bool($value) && $filter->filterConfig([$key => 1], $fields)[0][$key] !== 1)) {
                return [null, null];
            }
        }
        return [$before, $after];
    }

    private function hasSecret(ZEIT_SecretFilter $filter, array $change): bool
    {
        switch ($change['f']) {
            case 'config':
                $fields = $this->passwordFields($change['o']);
                return $this->secretIn($filter, $change['b'], $fields) || $this->secretIn($filter, $change['a'], $fields);
            case 'script':
            case 'info':
                return $this->secretIn($filter, $change['b']) || $this->secretIn($filter, $change['a']);
            case 'eventaction':
            case 'presentation':
                return $this->secretIn($filter, $change['b']) || $this->secretIn($filter, $change['a']);
            case 'del':
                return $this->secretIn($filter, $change['b']['config'], isset($change['b']['config']) ? $this->passwordFields($change['o'], $change['b']['module'] ?? '') : [])
                    || $this->secretIn($filter, $change['b']['extra'] ?? [])
                    || $this->secretIn($filter, $change['b']['script'])
                    || $this->secretIn($filter, $change['b']['info']);
        }
        return false;
    }

    /**
     * Zählt nur echte Treffer. Der gefilterte Text taugt nicht zum Vergleich: Bei JSON ändert sich
     * schon durch das Neuschreiben die Schreibweise, etwa bei den Auswahllisten von Darstellungen.
     */
    private function secretIn(ZEIT_SecretFilter $filter, $value, array $fields = []): bool
    {
        if (is_string($value)) {
            $data = in_array(ltrim($value)[0] ?? '', ['[', '{'], true) ? json_decode($value, true) : null;
            if (!is_array($data)) {
                return $filter->filterText($value) !== $value;
            }
            $value = $data;
        }
        return is_array($value) && count($filter->filterConfig($value, $fields)[1]) > 0;
    }

    /** Entfernt Änderungen eines Objekts aus den Schritten ($field null = alle Arten). */
    private function dropChanges(int $id, ?string $field): void
    {
        $steps = $this->steps();
        $result = [];
        foreach ($steps as $step) {
            $hit = false;
            foreach ($step['d'] as $d) {
                $hit = $hit || $d['o'] === $id;
            }
            if (($hit || $step['n'] > count($step['d'])) && $step['s'] !== self::STATE_UNDONE) {
                $changes = $this->payload($step['i']);
                $left = array_values(array_filter($changes, fn ($c) => $c['o'] !== $id || ($field !== null && $c['f'] !== $field)));
                if (count($left) === 0 && count($changes) > 0) {
                    $this->put('P' . $step['i'], '');
                    continue;
                }
                if (count($left) < count($changes)) {
                    $step = $this->storePayload($step, $left);
                }
            }
            $result[] = $step;
        }
        $this->saveSteps($result);
    }

    // ---------------------------------------------------------------- Automatische Änderungen erkennen

    /**
     * Symcon nennt keinen Verursacher. Automatische Änderungen verraten sich aber dadurch, dass
     * dasselbe Objekt immer wieder auf dieselbe Art geändert wird.
     */
    private function isAutomatic(int $id, array $object, string $field, int $now): bool
    {
        if (!isset(self::AUTO_LIMIT[$field])) {
            return false; //Verschieben, Skripte und Verknüpfungen zählen immer
        }
        $key = $id . ':' . $field;
        $auto = $this->auto();
        if (isset($auto[$key])) {
            $auto[$key]['n']++;
            $auto[$key]['l'] = $now;
            $this->put('Auto', json_encode($auto));
            return true;
        }

        $rate = json_decode($this->buffer('Rate'), true) ?: [];
        foreach ($rate as $k => $times) {
            if ($now - end($times) > self::DAY) {
                unset($rate[$k]);
            }
        }
        $times = array_values(array_filter($rate[$key] ?? [], fn ($t) => $now - $t <= self::DAY));
        $times[] = $now;
        $rate[$key] = $times;
        if (count($times) < self::AUTO_LIMIT[$field] && !$this->isRegular($times)) {
            $this->put('Rate', json_encode($rate));
            return false;
        }

        unset($rate[$key]);
        $this->put('Rate', json_encode($rate));
        $auto[$key] = ['n' => count($times), 'l' => $now, 'm' => $object['name']];
        $this->put('Auto', json_encode($auto));
        $this->WriteAttributeString('Auto', json_encode($auto));
        $this->dropChanges($id, $field);
        return true;
    }

    /** Symcon kann die ID eines gelöschten Objekts neu vergeben, dann darf der Filter nicht mehr greifen */
    private function forgetAutomatic(int $id): void
    {
        $other = fn ($key) => strpos((string) $key, $id . ':') !== 0;
        $rate = json_decode($this->buffer('Rate'), true) ?: [];
        $left = array_filter($rate, $other, ARRAY_FILTER_USE_KEY);
        if (count($left) < count($rate)) {
            $this->put('Rate', json_encode($left));
        }
        $auto = $this->auto();
        $left = array_filter($auto, $other, ARRAY_FILTER_USE_KEY);
        if (count($left) < count($auto) && !$this->reloaded()) {
            $this->put('Auto', json_encode($left));
            $this->WriteAttributeString('Auto', json_encode($left));
        }
    }

    private function isRegular(array $times): bool
    {
        if (count($times) < self::AUTO_REGULAR) {
            return false;
        }
        $times = array_slice($times, -self::AUTO_REGULAR);
        $gaps = [];
        for ($i = 1; $i < count($times); $i++) {
            $gaps[] = $times[$i] - $times[$i - 1];
        }
        $mean = array_sum($gaps) / count($gaps);
        return $mean >= 10 && max($gaps) - min($gaps) <= max(2, $mean * 0.1);
    }

    private function auto(): array
    {
        $json = $this->buffer('Auto');
        $auto = json_decode($json !== '' ? $json : (string) $this->ReadAttributeString('Auto'), true) ?: [];
        return array_filter($auto, fn ($e) => time() - $e['l'] <= self::AUTO_EXPIRE);
    }

    // ---------------------------------------------------------------- Zurück und wieder vor

    /** Der Schritt, der als Nächstes rückgängig gemacht oder wiederholt wird, sonst 0 */
    private function nextStep(bool $undo): int
    {
        $best = 0;
        $order = 0;
        foreach ($this->steps() as $step) {
            if ($step['s'] !== ($undo ? self::STATE_DONE : self::STATE_UNDONE)) {
                continue;
            }
            $rank = $undo ? $step['i'] : $step['x'];
            if ($rank > $order) {
                $order = $rank;
                $best = $step['i'];
            }
        }
        return $best;
    }

    private function askTravel(int $number, bool $undo): string
    {
        if ($number <= 0) {
            return '⚠️ ' . $this->Translate('Please select a step in the list first.');
        }
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        foreach ($this->steps() as $step) {
            $changes = $step['i'] === $number ? $this->payload($number) : [];
            if (count($changes) === 0 || $step['s'] !== ($undo ? self::STATE_DONE : self::STATE_UNDONE)) {
                continue;
            }
            $text = sprintf($this->Translate($undo ? 'Step %d of %s will be undone:' : 'Step %d of %s will be redone:'), $number, date('d.m.Y H:i:s', $step['t']))
                . "\n" . $this->title($step);
            if (count(array_intersect(array_column($changes, 'f'), ['config', 'connection'])) > 0) {
                $text .= "\n\n" . $this->Translate('Changed instances work with the changed settings right away. Depending on the module, they reconnect and send values to the device.');
            }
            //Die Nummer steht fest im Knopf: Ein neuer Schritt im Verlauf ändert daran nichts
            $this->ask($text, $undo ? 'Undo now' : 'Redo now', ($undo ? 'ZEIT_UndoStep' : 'ZEIT_RedoStep') . '($id, ' . $number . ')');
            return '';
        }
        $this->refreshForm();
        return '⚠️ ' . $this->Translate('This step cannot be changed any more.');
    }

    private function ask(string $text, string $button, string $call): void
    {
        $this->UpdateFormField('AskText', 'caption', $text);
        $this->UpdateFormField('AskButton', 'caption', $this->Translate($button));
        $this->UpdateFormField('AskButton', 'onClick', 'echo ' . $call . ';');
        $this->UpdateFormField('Ask', 'visible', false);
        $this->UpdateFormField('Ask', 'visible', true);
    }

    private function travel(int $number, bool $undo): string
    {
        $result = $this->travelSteps($number, $undo);
        if (isset($result['error'])) {
            return $result['error'];
        }
        $this->UpdateFormField('Ask', 'visible', false);
        $this->refreshForm();
        $problems = $result['problems'];
        if ($result['ok'] === 0) {
            return '⛔ ' . $this->Translate('Nothing was changed.') . "\n" . implode("\n", $problems);
        }
        $text = (count($problems) > 0 ? '⚠️ ' : '✅ ') . $this->Translate($undo ? 'Undone:' : 'Restored:') . ' ' . $this->title($result['step']);
        if (count($problems) > 0) {
            $text .= "\n\n" . sprintf($this->Translate('Left as it is (%d of %d changes):'), count($problems), $result['all']) . "\n" . implode("\n", $problems);
        }
        return $text;
    }

    /** @return array error (Text) oder ok (Zahl der Änderungen, die jetzt stimmen), problems, all, step */
    private function travelSteps(int $number, bool $undo): array
    {
        if ($number <= 0) {
            return ['error' => '⚠️ ' . $this->Translate('Please select a step in the list first.')];
        }
        if ($this->starting()) {
            return ['error' => '⚠️ ' . $this->Translate(self::TEXT_STARTING)];
        }
        if (!$this->lock()) {
            return ['error' => '⚠️ ' . $this->Translate('The module is busy. Please try again.')];
        }
        $target = $undo ? 'b' : 'a';
        $source = $undo ? 'a' : 'b';
        try {
            $step = null;
            foreach ($this->steps() as $s) {
                if ($s['i'] === $number) {
                    $step = $s;
                }
            }
            if ($step === null || $step['s'] !== ($undo ? self::STATE_DONE : self::STATE_UNDONE)) {
                return ['error' => '⚠️ ' . $this->Translate('This step cannot be changed any more.')];
            }
            $changes = $this->payload($number);
            if (count($changes) === 0) {
                return ['error' => '⚠️ ' . $this->Translate('This step cannot be changed any more.')];
            }
            $todo = [];
            $problems = [];
            $already = 0;
            foreach ($undo ? array_reverse($changes) : $changes as $change) {
                $check = $this->check($change, $source, $target);
                if ($check === true) {
                    $todo[] = $change;
                } elseif ($check === false) {
                    $already++;
                } else {
                    $problems[] = $this->label($change) . ': ' . $check;
                }
            }
            foreach ($todo as $change) {
                $this->expect($change, $change[$target]);
            }
        } finally {
            $this->unlock();
        }

        //Ohne Sperre schreiben: Das Übernehmen einer anderen Instanz kann dauern
        $written = 0;
        foreach ($todo as $change) {
            $this->reason = '';
            error_clear_last();
            if ($this->write($change, $change[$target])) {
                $written++;
            } else {
                $logged = $this->logReason($this->label($change), [$change['b'], $change['a']]);
                $problems[] = $this->label($change) . ': ' . $this->Translate($logged ? 'Symcon did not accept the change. The reason is in the log.' : 'Symcon did not accept the change.');
            }
        }

        $ok = $written + $already;
        if (!$this->lock(true)) {
            $this->SetTimerInterval('Sync', 1000);
            return ['error' => '⚠️ ' . $this->Translate('The module is busy. Please try again.')];
        }
        try {
            foreach ($todo as $change) {
                $this->refreshShadow($change['o'], $change['f']);
            }
            $steps = $this->steps();
            foreach ($steps as &$s) {
                if ($s['i'] === $number) {
                    if ($ok > 0) {
                        $s['s'] = $undo ? self::STATE_UNDONE : self::STATE_DONE;
                        $s['x'] = (int) $this->buffer('Order') + 1;
                        $this->put('Order', (string) $s['x']);
                    } elseif (count($todo) === 0) {
                        $s['s'] = self::STATE_BLOCKED;
                    }
                }
            }
            unset($s);
            $this->saveSteps($steps);
        } finally {
            $this->unlock();
        }
        return ['ok' => $ok, 'problems' => $problems, 'all' => count($changes), 'step' => $step];
    }

    /**
     * @return bool|string true = schreiben, false = steht schon richtig, Text = Grund, warum es nicht geht
     */
    private function check(array $change, string $source, string $target)
    {
        $id = $change['o'];
        if (!IPS_ObjectExists($id)) {
            return $this->Translate('The object no longer exists.');
        }
        if ($this->isExtraField($change['f'])) {
            return $this->checkExtra($change, $source, $target);
        }
        $other = $this->Translate('It has been changed again since.');
        if ($change['f'] === 'config') {
            if (IPS_HasChanges($id)) {
                return $this->Translate('The instance has changes that are not applied yet.');
            }
            $live = json_decode(IPS_GetConfiguration($id), true) ?: [];
            $done = true;
            foreach ($change[$target] as $key => $value) {
                if (!array_key_exists($key, $live)) {
                    return sprintf($this->Translate('The setting %s no longer exists.'), $key);
                }
                if (self::same($live[$key], $value)) {
                    continue;
                }
                $done = false;
                if (!self::same($live[$key], $change[$source][$key])) {
                    return $other;
                }
            }
            return !$done;
        }
        if ($change['f'] === 'script') {
            $live = (string) @IPS_GetScriptContent($id);
        } else {
            $live = $this->readObject($id, 0)[$change['f']] ?? null;
        }
        if ($live === $change[$target]) {
            return false;
        }
        if ($live !== $change[$source]) {
            return $other;
        }
        if ($change['f'] === 'link' && !$this->targetsExist('link', $change[$target])) {
            return $this->Translate('The object used before no longer exists.');
        }
        if ($change['f'] === 'parent' && $change[$target] !== 0 && !IPS_ObjectExists($change[$target])) {
            return $this->Translate('The former location no longer exists.');
        }
        if ($change['f'] === 'parent' && $this->isInside($change[$target], $id)) {
            return $this->Translate('The former location is now inside this object.');
        }
        return true;
    }

    private function write(array $change, $value): bool
    {
        $id = $change['o'];
        try {
            switch ($change['f']) {
                case 'name':
                    @IPS_SetName($id, $value);
                    break;
                case 'parent':
                    @IPS_SetParent($id, $value);
                    break;
                case 'info':
                    @IPS_SetInfo($id, $value);
                    break;
                case 'position':
                    @IPS_SetPosition($id, $value);
                    break;
                case 'hidden':
                    @IPS_SetHidden($id, $value);
                    break;
                case 'disabled':
                    @IPS_SetDisabled($id, $value);
                    break;
                case 'icon':
                    @IPS_SetIcon($id, $value);
                    break;
                case 'link':
                    @IPS_SetLinkTargetID($id, $value);
                    break;
                case 'script':
                    @IPS_SetScriptContent($id, $value);
                    return (string) @IPS_GetScriptContent($id) === $value;
                case 'config':
                    @IPS_SetConfiguration($id, $this->mergedConfig($id, $value));
                    @IPS_ApplyChanges($id);
                    $live = json_decode(IPS_GetConfiguration($id), true) ?: [];
                    foreach ($value as $key => $v) {
                        if (!self::same($live[$key] ?? null, $v)) {
                            return false;
                        }
                    }
                    return true;
                default:
                    return $this->isExtraField($change['f']) && $this->writeExtra($id, $change['f'], $value);
            }
            return ($this->readObject($id, 0)[$change['f']] ?? null) === $value;
        } catch (\Throwable $e) {
            $this->reason = $e->getMessage();
            return false;
        }
    }

    /**
     * Schreibt ins Protokoll, warum Symcon etwas abgelehnt hat. Die Meldung kann aus einem fremden Modul
     * stammen und dessen Einstellungen enthalten, darum fallen alle beteiligten Texte heraus.
     *
     * @param array $values beteiligte Werte
     * @return bool false, wenn kein Grund bekannt ist
     */
    private function logReason(string $label, array $values): bool
    {
        $reason = $this->reason !== '' ? $this->reason : (error_get_last()['message'] ?? '');
        $this->reason = '';
        error_clear_last();
        $texts = [];
        $collect = function ($value) use (&$collect, &$texts) {
            if (is_string($value) && in_array(ltrim($value)[0] ?? '', ['[', '{'], true)) {
                $value = json_decode($value, true) ?? $value;
            }
            if (is_array($value)) {
                array_walk($value, $collect);
            } elseif (is_scalar($value) && !is_bool($value) && strlen((string) $value) > 2) {
                $texts[] = (string) $value;
            }
        };
        $collect($values);
        usort($texts, fn ($a, $b) => strlen($b) <=> strlen($a));
        $reason = trim((string) preg_replace('/\s+/', ' ', str_replace($texts, '***', $reason)));
        if ($reason === '') {
            return false;
        }
        $this->LogMessage($label . ': ' . mb_substr((new ZEIT_SecretFilter())->filterText($reason), 0, 300), KL_WARNING);
        return true;
    }

    /** Nur die geänderten Eigenschaften zurücksetzen, alles andere bleibt auf dem heutigen Stand. */
    private function mergedConfig(int $id, array $values): string
    {
        $live = json_decode(IPS_GetConfiguration($id), true) ?: [];
        return json_encode((object) array_merge($live, $values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function expect(array $change, $value): void
    {
        $id = $change['o'];
        if ($this->isExtraField($change['f'])) {
            return; //Änderungen daran meldet Symcon hier nicht
        }
        if ($change['f'] === 'config') {
            $this->storeContent('C', $id, $this->mergedConfig($id, $value));
        } elseif ($change['f'] === 'script') {
            $this->storeContent('T', $id, $value);
        } else {
            $object = $this->shadow($id);
            if ($object !== null) {
                $object[$change['f']] = $value;
                $this->storeShadow($id, $object);
            }
        }
    }

    /** Nach dem Schreiben gilt, was wirklich dasteht. */
    private function refreshShadow(int $id, string $field): void
    {
        $object = $this->shadow($id);
        if ($object === null || !IPS_ObjectExists($id)) {
            return;
        }
        if ($this->isExtraField($field)) {
            $this->storeExtra($id, $this->readExtra($id, $object['t']));
        } elseif ($field === 'config') {
            $this->storeContent('C', $id, IPS_GetConfiguration($id));
        } elseif ($field === 'script') {
            $this->storeContent('T', $id, (string) @IPS_GetScriptContent($id));
        } else {
            $object[$field] = $this->readObject($id, 0)[$field] ?? $object[$field];
            $this->storeShadow($id, $object);
        }
    }

    // ---------------------------------------------------------------- Merkstand

    /** Liest alles ein. Liefert die Zahl der Objekte oder 0, wenn die Anlage nicht in den Speicher passt. */
    private function buildShadow(): int
    {
        $ids = array_values(array_diff(IPS_GetObjectList(), [0]));
        $configs = $this->readConfigurations(count($ids));
        $byBucket = [];
        foreach ($ids as $id) {
            $byBucket[$id % self::BUCKETS][] = $id;
        }
        $packed = array_fill_keys(self::KINDS, []);
        $size = array_fill_keys(self::KINDS, 0);
        foreach ($byBucket as $b => $members) {
            $buckets = array_fill_keys(self::KINDS, []);
            foreach ($members as $id) {
                if (!IPS_ObjectExists($id)) {
                    continue;
                }
                $object = $this->readObject($id, 0);
                if ($object === null) {
                    continue;
                }
                $buckets['S'][$id] = $this->slim($object);
                $extra = $id === $this->InstanceID ? [] : $this->readExtra($id, $object['t']);
                if (count($extra) > 0) {
                    $buckets['E'][$id] = $extra;
                }
                if ($object['t'] === self::TYPE_INSTANCE && $id !== $this->InstanceID) {
                    $buckets['C'][$id] = $this->encodeText($configs[$id] ?? (string) @IPS_GetConfiguration($id));
                } elseif ($object['t'] === self::TYPE_SCRIPT) {
                    $buckets['T'][$id] = $this->encodeText((string) @IPS_GetScriptContent($id));
                }
            }
            foreach ($buckets as $kind => $bucket) {
                $packed[$kind][$b] = $this->zip($bucket);
                while ($kind !== 'S' && strlen($packed[$kind][$b]) > self::LIMIT_ENTRY) {
                    //Riesige Texte nicht mitführen, ihre Änderungen fehlen dann im Verlauf
                    $lengths = array_map(fn ($entry) => strlen(is_string($entry) ? $entry : (string) json_encode($entry)), $bucket);
                    unset($bucket[array_search(max($lengths), $lengths, true)]);
                    $packed[$kind][$b] = $this->zip($bucket);
                }
                $size[$kind] += strlen($packed[$kind][$b]);
            }
        }
        unset($configs);

        //Passt nicht alles, entfallen zuerst die Zusatzdaten, dann die Einstellungen, dann die Skripttexte
        $skip = '';
        foreach (['E', 'C', 'T'] as $kind) {
            if (array_sum($size) > self::LIMIT_SHADOW) {
                $skip .= $kind;
                $size[$kind] = 0;
            }
        }
        $this->clearShadow();
        $this->put('Skip', $skip);
        if ($size['S'] > self::LIMIT_SHADOW) {
            return 0;
        }
        $this->saveSteps($this->steps(), array_sum($size)); //macht Platz, bevor der Merkstand dazukommt
        foreach ($packed as $kind => $buckets) {
            foreach ($buckets as $b => $data) {
                if (strpos($skip, $kind) === false) {
                    $this->put($kind . $b, $data);
                }
            }
        }
        $this->RegisterMessage(0, self::MSG_CHILD_ADDED);
        return count($ids);
    }

    /** Lieber den Merkstand neu aufbauen als mit einem falschen weiterarbeiten. */
    private function rebuildSoon(): void
    {
        $this->put('Ready', '');
        $this->SetTimerInterval('Sync', 1000);
    }

    /**
     * Meldet das Modul für die nächsten Objekte an. In einem Zug wären es bei 7.600 Objekten über
     * 60.000 Anmeldungen, und das dauerte an einer beschäftigten Anlage bis zu zehn Sekunden.
     */
    private function watchNext(): void
    {
        $next = (int) $this->buffer('Next');
        $known = [];
        foreach ($this->GetMessageList() as $id => $messages) {
            $known[(int) $id] = count($messages);
        }
        for ($b = $next; $b < min(self::BUCKETS, $next + self::WATCH_BUCKETS); $b++) {
            $bucket = $this->unzip($this->buffer('S' . $b));
            foreach ($bucket as $id => $object) {
                if (($known[$id] ?? 0) >= count($this->messagesFor($object['t']))) {
                    continue;
                }
                if (!IPS_ObjectExists($id)) {
                    unset($bucket[$id]);
                    continue;
                }
                $this->watch($id, $object['t']);
                //Was sich vor der Anmeldung noch geändert hat, gilt als bekannter Stand
                $now = $this->readObject($id, $object['c'] ?? 0);
                $bucket[$id] = $now === null ? $object : $this->slim($now);
            }
            $this->put('S' . $b, $this->zip($bucket));
        }
        $done = $b >= self::BUCKETS;
        $this->put('Next', $done ? '' : (string) $b);
        $this->SetTimerInterval('Sync', $done ? 0 : 100);
    }

    /**
     * Seit dem Laden des Moduls wurde der Stand noch nie eingelesen. Solange Symcon hochfährt, soll
     * niemand Objekte ändern oder anlegen, und es würde auch nicht aufgezeichnet.
     */
    private function starting(): bool
    {
        return $this->ReadPropertyBoolean('Active') && $this->buffer('Count') === '';
    }

    /** Wird das Modul gerade neu geladen, liefert GetBuffer false statt Text. */
    private function buffer(string $name): string
    {
        return (string) @$this->GetBuffer($name);
    }

    /** Eine alte Verarbeitung darf nach dem Neuladen nicht mehr in die Buffer schreiben. */
    private function put(string $name, string $data): void
    {
        if ($this->generation !== '' && $this->reloaded()) {
            return;
        }
        $this->SetBuffer($name, $data);
    }

    private function clearShadow(): void
    {
        for ($b = 0; $b < self::BUCKETS; $b++) {
            foreach (self::KINDS as $kind) {
                $this->put($kind . $b, '');
            }
        }
    }

    private function shadowSize(): int
    {
        $size = 0;
        for ($b = 0; $b < self::BUCKETS; $b++) {
            foreach (self::KINDS as $kind) {
                $size += strlen($this->buffer($kind . $b));
            }
        }
        return $size;
    }

    private function zip(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        return base64_encode(gzdeflate($json, 6));
    }

    private function unzip(string $data): array
    {
        return $data === '' ? [] : (json_decode((string) gzinflate(base64_decode($data)), true) ?: []);
    }

    /** Texte bytegenau aufheben, auch wenn sie nicht in UTF-8 geschrieben sind. */
    private function encodeText(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? 'u' . $text : 'b' . base64_encode($text);
    }

    private function decodeText(string $text): string
    {
        return $text[0] === 'u' ? substr($text, 1) : base64_decode(substr($text, 1));
    }

    /**
     * Alle Konfigurationen auf einmal aus dem Gesamtabzug. Das ist schnell und wartet auf keine
     * andere Instanz, braucht aber Speicher. Ist beim letzten Versuch etwas abgebrochen, wird je
     * Instanz einzeln gelesen.
     */
    private function readConfigurations(int $objects): array
    {
        $limit = $this->memoryLimit();
        if ($this->buffer('Snapshot') === 'try' || ($limit > 0 && $objects * 5000 > $limit * 0.7)) {
            return [];
        }
        $this->put('Snapshot', 'try');
        $result = [];
        $snapshot = IPS_GetSnapshot();
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }
        foreach ($snapshot['objects'] ?? [] as $key => $object) {
            if (isset($object['data']['configuration'])) {
                $config = $object['data']['configuration'];
                $result[(int) ltrim((string) $key, 'ID')] = is_string($config) ? $config : json_encode((object) $config, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            }
        }
        $this->put('Snapshot', 'ok');
        return $result;
    }

    private function memoryLimit(): int
    {
        $value = (string) ini_get('memory_limit');
        $factor = ['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($value, -1))] ?? 1;
        return (int) $value * $factor;
    }

    /** Liefert null, wenn das Objekt gerade verschwunden ist (Hilfsobjekte leben oft nur Millisekunden). */
    private function readObject(int $id, int $created): ?array
    {
        $o = @IPS_GetObject($id);
        if (!is_array($o)) {
            return null;
        }
        $result = [
            't'        => $o['ObjectType'],
            'parent'   => $o['ParentID'],
            'name'     => $o['ObjectName'],
            'info'     => $o['ObjectInfo'],
            'position' => $o['ObjectPosition'],
            'hidden'   => $o['ObjectIsHidden'],
            'icon'     => $o['ObjectIcon'],
            'disabled' => $o['ObjectIsDisabled'],
            'ident'    => $o['ObjectIdent']
        ];
        if ($created > 0) {
            $result['c'] = $created;
        }
        switch ($o['ObjectType']) {
            case self::TYPE_LINK:
                $result['link'] = (@IPS_GetLink($id) ?: [])['TargetID'] ?? 0;
                break;
            case self::TYPE_INSTANCE:
                $result['module'] = (@IPS_GetInstance($id) ?: [])['ModuleInfo']['ModuleID'] ?? '';
                break;
            case self::TYPE_VARIABLE:
                $result['vartype'] = (@IPS_GetVariable($id) ?: [])['VariableType'] ?? 0;
                break;
        }
        return $result;
    }

    /** Zuletzt bekannte Einstellungen (C) oder Skripttext (T), null wenn unbekannt */
    private function content(string $kind, int $id): ?string
    {
        $text = $this->unzip($this->buffer($kind . $id % self::BUCKETS))[$id] ?? null;
        return $text === null ? null : $this->decodeText($text);
    }

    private function storeContent(string $kind, int $id, ?string $text): void
    {
        if ($id === $this->InstanceID || strpos($this->buffer('Skip'), $kind) !== false) {
            return;
        }
        $this->storeEntry($kind, $id, $text === null ? null : $this->encodeText($text));
    }

    private function slim(array $object): array
    {
        return array_filter($object, fn ($value, $key) => !isset(self::DEFAULTS[$key]) || $value !== self::DEFAULTS[$key], ARRAY_FILTER_USE_BOTH);
    }

    private function storeExtra(int $id, array $extra): void
    {
        if (strpos($this->buffer('Skip'), 'E') === false) {
            $this->storeEntry('E', $id, count($extra) > 0 ? $extra : null);
        }
    }

    private function shadow(int $id): ?array
    {
        $object = $this->unzip($this->buffer('S' . $id % self::BUCKETS))[$id] ?? null;
        return $object === null ? null : $object + self::DEFAULTS;
    }

    private function storeShadow(int $id, ?array $object): void
    {
        $this->storeEntry('S', $id, $object === null ? null : $this->slim($object));
    }

    private function storeEntry(string $kind, int $id, $entry): void
    {
        $name = $kind . $id % self::BUCKETS;
        $bucket = $this->unzip($this->buffer($name));
        if ($entry === null && !isset($bucket[$id])) {
            return;
        }
        $bucket[$id] = $entry;
        if ($entry === null) {
            unset($bucket[$id]);
        }
        $data = $this->zip($bucket);
        if ($kind !== 'S' && $entry !== null
            && (strlen($data) > self::LIMIT_BUCKET || strlen($data) - strlen($this->buffer($name)) > self::LIMIT_ENTRY)) {
            unset($bucket[$id]); //zu groß zum Mitführen, weitere Änderungen daran fehlen im Verlauf
            $data = $this->zip($bucket);
        }
        $this->put($name, $data);
    }

    private function messagesFor(int $type): array
    {
        $messages = array_keys(self::MSG_FIELDS);
        $messages[] = self::MSG_DELETED;
        $messages[] = self::MSG_CHILD_ADDED;
        if ($type === self::TYPE_INSTANCE) {
            $messages[] = self::MSG_SETTINGS;
        } elseif ($type === self::TYPE_SCRIPT) {
            $messages[] = self::MSG_SCRIPT;
        } elseif ($type === self::TYPE_LINK) {
            $messages[] = self::MSG_LINK;
        }
        return $messages;
    }

    private function watch(int $id, int $type): void
    {
        foreach ($this->messagesFor($type) as $message) {
            $this->RegisterMessage($id, $message);
        }
    }

    private function stopWatching(): void
    {
        foreach ($this->GetMessageList() as $id => $messages) {
            foreach ($messages as $message) {
                if ($message !== self::MSG_KERNEL_STARTED) {
                    $this->UnregisterMessage($id, $message);
                }
            }
        }
        $this->clearShadow();
    }

    /** Steht das Objekt selbst oder eines darüber in der Ausnahmeliste? */
    private function ignored(int $id, ?array $object = null): bool
    {
        if ($id === $this->InstanceID) {
            return true;
        }
        $list = [];
        foreach (json_decode((string) $this->ReadPropertyString('Ignore'), true) ?: [] as $row) {
            if ((int) ($row['ObjectID'] ?? 0) > 0) {
                $list[(int) $row['ObjectID']] = true;
            }
        }
        if (count($list) === 0) {
            return false;
        }
        for ($depth = 0; $id > 0 && $depth < 100; $depth++) {
            if (isset($list[$id])) {
                return true;
            }
            if ($object !== null) {
                $id = $object['parent']; //gelöscht oder verschoben: der Merkstand kennt den alten Platz
                $object = null;
            } else {
                $id = (int) @IPS_GetParent($id);
            }
        }
        return false;
    }

    private function isInside(int $id, int $container): bool
    {
        for ($depth = 0; $id > 0 && $depth < 100; $depth++) {
            if ($id === $container) {
                return true;
            }
            $id = (int) @IPS_GetParent($id);
        }
        return false;
    }

    private function path(int $id): string
    {
        if ($id !== 0 && !IPS_ObjectExists($id)) {
            return '#' . $id;
        }
        $name = (string) @IPS_GetName($id);
        $parent = $id === 0 ? 0 : (int) @IPS_GetParent($id);
        return $parent > 0 ? @IPS_GetName($parent) . '\\' . $name : $name;
    }

    // ---------------------------------------------------------------- Schritte speichern

    private function steps(): array
    {
        return $this->unzip($this->buffer('H'));
    }

    private function payload(int $number): array
    {
        return array_map(fn ($c) => $this->pack($c, 'decodeText'), $this->unzip($this->buffer('P' . $number)));
    }

    private function pack(array $change, string $convert): array
    {
        if ($change['f'] === 'script') {
            $change['b'] = $this->$convert($change['b']);
            $change['a'] = $this->$convert($change['a']);
        } elseif ($change['f'] === 'del' && is_string($change['b']['script'])) {
            $change['b']['script'] = $this->$convert($change['b']['script']);
        }
        return $change;
    }

    /**
     * @param int|null $shadow Größe, die der Merkstand gleich haben wird (sonst die jetzige)
     */
    private function saveSteps(array $steps, ?int $shadow = null): void
    {
        if ($this->reloaded()) {
            return;
        }
        $steps = array_values($steps);
        $shadow ??= $this->shadowSize();
        if ($shadow > self::LIMIT_SHADOW) {
            $this->rebuildSoon(); //gewachsen: neu aufbauen und dabei sparen
        }
        $keep = max(1, min(300, (int) $this->ReadPropertyInteger('Steps')));
        $left = ['step' => $keep, 'del' => $keep];
        for ($i = count($steps) - 1; $i >= 0; $i--) {
            $active = in_array($steps[$i]['s'], [self::STATE_DONE, self::STATE_UNDONE], true);
            $kind = $active ? 'step' : 'del';
            if ($active || $steps[$i]['k'] === 'del') {
                if (--$left[$kind] >= 0) {
                    continue;
                }
            } elseif ($steps[$i]['k'] === 'new') {
                //Nutzdaten nur so lange, bis „angelegt und gleich wieder gelöscht“ entschieden ist
                if (time() - $steps[$i]['u'] < self::SHORT_LIVED_SECONDS) {
                    continue;
                }
            }
            $this->put('P' . $steps[$i]['i'], '');
            if ($active || $steps[$i]['s'] === self::STATE_BIN) {
                $steps[$i]['s'] = self::STATE_INFO;
            }
        }
        while (count($steps) > self::MAX_HISTORY) {
            $this->put('P' . $steps[0]['i'], '');
            array_shift($steps);
        }

        //Reicht der Speicher nicht für alle, sind die ältesten Schritte nur noch zur Anzeige
        $free = self::LIMIT_ALL - $shadow - strlen($this->zip($steps));
        $payloads = [];
        for ($i = count($steps) - 1; $i >= 0; $i--) {
            $data = $this->buffer('P' . $steps[$i]['i']);
            $free -= strlen($data);
            if ($data !== '' && $free < 0) {
                $this->put('P' . $steps[$i]['i'], '');
                if (in_array($steps[$i]['s'], [self::STATE_DONE, self::STATE_UNDONE, self::STATE_BIN], true)) {
                    $steps[$i]['full'] = true;
                }
                if ($steps[$i]['s'] !== self::STATE_LOST) {
                    $steps[$i]['s'] = self::STATE_INFO;
                }
            } elseif ($data !== '' && !$steps[$i]['r']) {
                $payloads[$steps[$i]['i']] = $data;
            }
        }
        if ($this->reloaded()) {
            return;
        }
        $this->put('H', $this->zip($steps));
        $this->WriteAttributeString('History', json_encode([
            'seq'      => (int) $this->buffer('Seq'),
            'order'    => (int) $this->buffer('Order'),
            'steps'    => $steps,
            'payloads' => (object) $payloads
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Wurde das Modul mitten in der Verarbeitung neu geladen, sind die Buffer leer. Der gespeicherte
     * Verlauf darf dann nicht mit diesen leeren Daten überschrieben werden.
     */
    private function reloaded(): bool
    {
        return $this->generation === '' || $this->buffer('Generation') !== $this->generation;
    }

    /** Nach einem Neustart sind die Buffer leer, dann gilt der gespeicherte Verlauf. */
    private function loadHistory(): void
    {
        if ($this->buffer('H') !== '') {
            return;
        }
        $saved = json_decode((string) $this->ReadAttributeString('History'), true) ?: [];
        $steps = $saved['steps'] ?? [];
        $this->put('Seq', (string) max(array_merge([(int) ($saved['seq'] ?? 0)], array_column($steps, 'i'))));
        $this->put('Order', (string) max(array_merge([(int) ($saved['order'] ?? 0)], array_column($steps, 'x'))));
        foreach ($steps as &$step) {
            $data = $saved['payloads'][$step['i']] ?? '';
            $this->put('P' . $step['i'], $data);
            if ($data !== '' && $step['k'] === 'del' && $step['s'] === self::STATE_INFO) {
                $step['s'] = self::STATE_BIN; //Verlauf aus Version 0.1
            }
            if ($data === '' && in_array($step['s'], [self::STATE_DONE, self::STATE_UNDONE, self::STATE_BIN], true)) {
                $step['s'] = self::STATE_LOST;
            }
        }
        unset($step);
        $this->put('H', $this->zip($steps));
        $this->generation = bin2hex(random_bytes(6));
        $this->SetBuffer('Generation', $this->generation);
    }

    // ---------------------------------------------------------------- Kleinkram

    private static function same($a, $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }
        return $a === $b;
    }

    private function lock(bool $long = false): bool
    {
        if (!IPS_SemaphoreEnter('ZEIT_' . $this->InstanceID, $long ? 30000 : 5000)) {
            return false;
        }
        $this->generation = $this->buffer('Generation');
        return true;
    }

    private function unlock(): void
    {
        IPS_SemaphoreLeave('ZEIT_' . $this->InstanceID);
    }
}
