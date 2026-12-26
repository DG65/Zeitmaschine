<?php

declare(strict_types=1);

/**
 * Geheimnis-Filter (eigene Kopie aus AnlagenDoku, damit das Modul allein lauffähig bleibt).
 * Entscheidet, was im Verlauf angezeigt und dauerhaft gespeichert werden darf.
 */
class ZEIT_SecretFilter
{
    public const MASK = '*** gefiltert ***';
    public const EMPTY = '(leer)';

    private const SECRET_KEY = '/pass|pwd|kennwort|secret|token|credential|auth|bearer|cookie|session|psk|private|cert|signature|salt|hash|(api|access|shared|license|lizenz|app|client)[_\-]?key|key$|(installer|service|access|zugangs|unlock|security|sicherheits|grid[_\-]?guard)[_\-]?code|(^|[_\-])pin($|[_\-])|pin(code)?$|schl(ü|Ü|ue)ssel|(alarm|t(ü|ue)r|door|key)[_\-]?code|^code$|(^|[_\-])pw($|[_\-])|pw$/i';
    private const IDENTITY_KEY = '/user|login|benutzer|account|e?mail|client[_\-]?id/i';
    /** Schlüssel, unter denen in Name/Wert-Paaren der Name steht, z. B. {"Name":"Password","Value":"..."} */
    private const PAIR_NAME = '/^(name|key|header|field|feld|parameter|param|ident|variable|property|caption|label|bezeichnung|schl(ü|ue)ssel)$/i';
    /** ... und der zugehörige Wert */
    private const PAIR_VALUE = '/^(value|val|wert|data|daten|content|inhalt|text|string|default)$/i';
    /** „name=wert“ und „Name: Wert“ in freiem Text, auch als JSON-Bruchstück mit (maskierten) Anführungszeichen */
    private const TEXT_SECRET = '/(?<![\w\-\/])([\w\-]*(?:passwor[dt]|passwd|passphrase|passcode|pass|pwd|pw|kennwort|secret|token|credentials?|authorization|authentication|auth|bearer|cookie|session|psk|signature|key|schl(?:ü|Ü|ue)ssel|pin(?:code)?|(?:installer|service|access|zugangs|unlock|security|sicherheits|alarm|t(?:ü|ue)r|door|key)[_\-]?code|(?<![\w\-])code)[\d_\-]*[\\\\"\']*\s*)(=|:(?!\/\/))(\s*)(\\\\*"[^"]*"|\\\\*\'[^\']*\'|[^\r\n]+)/iu';
    private const TEXT_OPTION = '/(?<!\S)(--?[\w\-]*(?:passwor[dt]|passwd|pass|pwd|pw|secret|token|key|pin)\s+)("[^"]*"|\'[^\']*\'|[^\s\-]\S*)/i';
    private const SECRET_QUERY = '/^(pass(word)?|pwd|token|access_token|key|apikey|api_key|secret|auth|sig|signature|session|sid)$/i';

    private bool $showUsernames;
    /** @var string[] */
    private array $extra = [];
    /** @var array<string,int> */
    private array $log = [];

    /**
     * @param bool     $showUsernames Benutzernamen/Logins nicht maskieren
     * @param string[] $extraKeywords zusätzliche Schlüsselwörter (Teilstring, ohne Groß/Klein)
     */
    public function __construct(bool $showUsernames = false, array $extraKeywords = [])
    {
        $this->showUsernames = $showUsernames;
        foreach ($extraKeywords as $k) {
            $k = strtolower(trim((string) $k));
            if ($k !== '') {
                $this->extra[] = $k;
            }
        }
    }

    /** Namen aller PasswordTextBox-Felder eines Konfigurationsformulars (rekursiv, inkl. Listenspalten). */
    public static function passwordFieldsFromForm($form): array
    {
        $names = [];
        $walk = function ($node) use (&$walk, &$names) {
            if (!is_array($node)) {
                return;
            }
            $type = $node['type'] ?? null;
            if ($type === 'PasswordTextBox' && isset($node['name']) && is_string($node['name'])) {
                $names[$node['name']] = true;
            }
            // Listenspalte: {"name": "...", "edit": {"type": "PasswordTextBox"}}
            if (isset($node['edit']['type'], $node['name']) && $node['edit']['type'] === 'PasswordTextBox') {
                $names[(string) $node['name']] = true;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($form);
        return array_keys($names);
    }

    /**
     * Filtert eine Konfiguration (Schlüssel => Wert).
     *
     * @param string[] $passwordFields Feldnamen aus dem Formular
     * @return array{0: array, 1: string[]} gefilterte Konfiguration, Liste maskierter Schlüssel
     */
    public function filterConfig(array $config, array $passwordFields = []): array
    {
        $masked = [];
        $pw = array_fill_keys(array_map('strval', $passwordFields), true);
        $out = $this->filterArray($config, $pw, '', $masked);
        return [$out, array_values(array_unique($masked))];
    }

    /**
     * Filtert einen einzelnen Wert so, als stünde er unter einem Feld namens $label
     * (z. B. Auslösewert eines Ereignisses unter dem Namen der Auslöser-Variable).
     *
     * @param mixed $value
     * @return mixed
     */
    public function filterLabeled(string $label, $value)
    {
        if (is_float($value)) {
            return $value; // Messwert, kein Geheimnis
        }
        [$out] = $this->filterConfig([$label === '' ? 'Wert' : $label => $value]);
        $out = reset($out);
        return is_array($out) ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $out;
    }

    /** Wertregeln auf freien Text (Objekt-Info, Aktionsparameter). JSON wird wie eine Konfiguration behandelt. */
    public function filterText(string $text): string
    {
        $trim = ltrim($text);
        if ($trim !== '' && ($trim[0] === '[' || $trim[0] === '{')) {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                [$out] = $this->filterConfig($decoded);
                return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        $res = $this->filterValue($text);
        return is_string($res) ? $res : self::MASK;
    }

    /** @return array<string,int> Anzahl Treffer je Regel */
    public function getLog(): array
    {
        ksort($this->log);
        return $this->log;
    }

    private function hit(string $rule): void
    {
        $this->log[$rule] = ($this->log[$rule] ?? 0) + 1;
    }

    private function filterArray(array $arr, array $pw, string $path, array &$masked): array
    {
        $out = [];
        $pair = $this->secretPair($arr, $pw);
        foreach ($arr as $key => $value) {
            $k = (string) $key;
            $p = $path === '' ? $k : $path . '.' . $k;
            $rule = is_int($key) ? null : $this->keyRule($k, $pw);
            if ($pair !== null) {
                if ($k === $pair['nameKey'] && !isset($pw[$k])) {
                    $out[$key] = $value; // der Name selbst ist kein Geheimnis
                    continue;
                }
                if (in_array($k, $pair['valueKeys'], true)) {
                    $rule = $rule ?? $pair['rule'];
                }
            }

            if (is_bool($value) || $value === null) {
                $out[$key] = $value;
                continue;
            }
            if (is_array($value)) {
                if ($rule !== null) {
                    $out[$key] = self::MASK;
                    $masked[] = $p;
                    $this->hit($rule);
                } else {
                    $out[$key] = $this->filterArray($value, $pw, $p, $masked);
                }
                continue;
            }
            if ($rule !== null) {
                if ($value === '' || $value === 0 || $value === 0.0) {
                    $out[$key] = is_string($value) ? self::EMPTY : $value;
                } else {
                    $out[$key] = self::MASK;
                    $masked[] = $p;
                    $this->hit($rule);
                }
                continue;
            }
            if (is_string($value)) {
                // Verschachteltes JSON (Listen-Eigenschaften)
                $trim = ltrim($value);
                if ($trim !== '' && ($trim[0] === '[' || $trim[0] === '{')) {
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        $out[$key] = $this->filterArray($decoded, $pw, $p, $masked);
                        continue;
                    }
                }
                $filtered = $this->filterValue($value);
                if ($filtered !== $value) {
                    $masked[] = $p;
                }
                $out[$key] = $filtered;
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * Name/Wert-Paar, dessen Name auf ein Geheimnis deutet.
     *
     * @return array{nameKey:string, valueKeys:string[], rule:string}|null
     */
    private function secretPair(array $arr, array $pw): ?array
    {
        $valueKeys = [];
        foreach (array_keys($arr) as $k) {
            if (is_string($k) && preg_match(self::PAIR_VALUE, $k)) {
                $valueKeys[] = $k;
            }
        }
        if (!$valueKeys) {
            return null;
        }
        foreach ($arr as $k => $v) {
            if (!is_string($k) || !is_string($v) || !preg_match(self::PAIR_NAME, $k)) {
                continue;
            }
            $rule = $this->keyRule(trim($v), $pw);
            if ($rule !== null) {
                return ['nameKey' => $k, 'valueKeys' => $valueKeys, 'rule' => $rule];
            }
        }
        return null;
    }

    private function keyRule(string $key, array $pw): ?string
    {
        if (isset($pw[$key])) {
            return 'Formular (PasswordTextBox)';
        }
        if (preg_match(self::SECRET_KEY, $key)) {
            return 'Feldname (Geheimnis)';
        }
        if (!$this->showUsernames && preg_match(self::IDENTITY_KEY, $key)) {
            return 'Feldname (Benutzer/Login)';
        }
        $lk = strtolower($key);
        foreach ($this->extra as $e) {
            if (strpos($lk, $e) !== false) {
                return 'Eigenes Muster';
            }
        }
        return null;
    }

    private function filterValue(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        if (strpos($value, '-----BEGIN') !== false) {
            $this->hit('Wert (PEM-Block)');
            return self::MASK;
        }
        if (preg_match('/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]*/', $value)) {
            $this->hit('Wert (JWT)');
            return self::MASK;
        }
        $out = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9+\/=._\-]{6,}/i', '$1 ' . self::MASK, $value, -1, $n);
        if ($n > 0) {
            $this->hit('Wert (Authorization)');
        }
        // Zugangsdaten in URLs, Passwort darf / und @ enthalten: scheme://user:pa/ss@host
        $out = preg_replace('#([a-z][a-z0-9+.\-]*://)[^\s/@:]*:[^\s]*@#i', '$1***@', $out, -1, $n);
        if ($n > 0) {
            $this->hit('Wert (Zugangsdaten in URL)');
        }
        // Nur Benutzer in der URL: scheme://user@host
        $out = preg_replace('#([a-z][a-z0-9+.\-]*://)(?!\*\*\*@)[^/\s@]+@#i', '$1***@', $out, -1, $n);
        if ($n > 0) {
            $this->hit('Wert (Zugangsdaten in URL)');
        }
        // Geheime Query-Parameter
        $out = preg_replace_callback('/([?&])([^=&\s#]+)=([^&\s#]*)/', function ($m) {
            if ($m[3] !== '' && (preg_match(self::SECRET_QUERY, $m[2]) || preg_match(self::SECRET_KEY, $m[2]))) {
                $this->hit('Wert (URL-Parameter)');
                return $m[1] . $m[2] . '=***';
            }
            return $m[0];
        }, $out);
        // „X-API-Key: abc“, „password=abc“, „--password abc“ in freiem Text
        $out = $this->filterAssignments($out);
        // Lange Zufallszeichenketten
        $out = preg_replace_callback('/[A-Za-z0-9+\/=_\-]{32,}/', function ($m) {
            $s = $m[0];
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s)) {
                return $s; // GUID
            }
            if (preg_match('/[0-9]/', $s) && preg_match('/[A-Za-z]/', $s)) {
                $this->hit('Wert (lange Zufallszeichenkette)');
                return self::MASK;
            }
            return $s;
        }, $out);
        return $out;
    }

    private function filterAssignments(string $text): string
    {
        $mask = function (string $value): string {
            $plain = trim($value, " \t\\\"',;");
            // Schalterwerte und bereits Gefiltertes stehen lassen
            if ($plain === '' || preg_match('/^(true|false|null|ja|nein)$/i', $plain) || strncmp($plain, '***', 3) === 0) {
                return $value;
            }
            $this->hit('Wert (Zuweisung im Text)');
            return self::MASK;
        };
        $out = preg_replace_callback(self::TEXT_SECRET, function ($m) use ($mask) {
            $value = $m[4];
            $rest = '';
            // Ohne Anführungszeichen endet „name=wert“ am Leerzeichen/Trenner, „Name: Wert“ am Zeilenende
            if ($m[2] === '=' && !preg_match('/^\\\\*["\']/', $value) && preg_match('/^([^\s&;]+)(.*)$/su', $value, $v)) {
                $value = $v[1];
                $rest = $this->filterAssignments($v[2]);
            }
            return $m[1] . $m[2] . $m[3] . $mask($value) . $rest;
        }, $text);
        if ($out === null) {
            // Kein gültiges UTF-8 oder Musterfehler: lieber alles entfernen
            $this->hit('Wert (nicht prüfbar)');
            return self::MASK;
        }
        return (string) preg_replace_callback(self::TEXT_OPTION, fn ($m) => $m[1] . $mask($m[2]), $out);
    }
}
