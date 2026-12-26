<?php

declare(strict_types=1);

/**
 * Umhängen: Wiederhergestellte Objekte haben neue IDs. Hier werden die Stellen gesucht, die noch auf
 * die alten zeigen, und auf Wunsch umgestellt. Jede Stelle ist eine gewöhnliche Änderung (wie im
 * Verlauf) von „jetzt“ (b) nach „mit neuer ID“ (a). Geändert wird nur, was der Nutzer angehakt hat.
 *
 * Zusätzliche Felder gegenüber dem Verlauf:
 *   action       Aktionsskript einer Variable
 *   connection   übergeordnete Instanz
 *   presentation eigene Darstellung einer Variable
 *   event        Auslöser und Bedingungen eines Ereignisses, je Verweis ein Eintrag:
 *                „T“ Auslöser, „V:<Bedingung>:<Regel>“ Variable, „W:<Bedingung>:<Regel>“ Vergleichsvariable
 *   eventaction  Aktion eines Ereignisses: „P“ Parameter, „S“ Skripttext, „A:<ID>“ und „X:<ID>“ im Wochenplan
 */
trait ZEIT_Rewire
{
    /** Hier kann mit der Zahl nur die ID gemeint sein. Bei allen anderen entscheidet der Nutzer. */
    private static array $certain = ['link', 'connection', 'action', 'event'];

    /** Sucht alle Stellen, die noch eine alte ID verwenden, und zeigt sie im Formular. */
    public function FindOldIDs()
    {
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        if (count($this->movedIds()) === 0) {
            $this->showPlaces([]);
            return 'ℹ️ ' . $this->Translate('No restored object has a new ID so far.');
        }
        [$places, $manual] = $this->places($this->movedIds());
        $this->showPlaces($places);
        return $this->placesText($places, $manual);
    }

    /**
     * Öffnet im Formular die Rückfrage zu den angehakten Fundstellen. Liefert nur im Fehlerfall einen Text.
     *
     * @param string $Places JSON-Liste der Schlüssel aus der Spalte „Key“
     */
    public function AskRewire(string $Places)
    {
        $keys = $this->placeKeys($Places);
        if (count($keys) === 0) {
            return '⚠️ ' . $this->Translate('Please tick at least one entry first.');
        }
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        [$changes, $gone] = $this->matchPlaces($keys);
        if (count($changes) === 0) {
            return '⛔ ' . $this->Translate('Nothing was changed.') . "\n" . $this->shorten($gone);
        }
        $lines = array_map(fn ($c) => $this->label($c) . ': ' . $this->placeName($c), $changes);
        $text = sprintf($this->Translate('Places that will be switched to the new ID: %d'), count($changes)) . "\n" . $this->shorten($lines);
        if (count($gone) > 0) {
            $text .= "\n\n" . $this->Translate('Not changed:') . "\n" . $this->shorten($gone);
        }
        $text .= "\n\n" . $this->Translate('Changed instances and active events work with the new object right away. Depending on the module, instances reconnect and send values to the device.');
        if (count(array_intersect(array_column($changes, 'f'), ['link', 'action', 'event'])) > 0) {
            $text .= "\n" . $this->Translate('Links, action scripts, triggers and conditions cannot be switched back, because Symcon does not accept deleted objects there.');
        }
        //Die Schlüssel sind auf Ziffern, Buchstaben und Doppelpunkte geprüft und dürfen deshalb in den Knopf
        $this->ask($text, 'Switch now', 'ZEIT_Rewire($id, \'' . json_encode($keys) . '\')');
        return '';
    }

    /**
     * Stellt die übergebenen Fundstellen auf die neuen IDs um.
     *
     * @param string $Places JSON-Liste der Schlüssel aus der Spalte „Key“
     */
    public function Rewire(string $Places)
    {
        $keys = $this->placeKeys($Places);
        if (count($keys) === 0) {
            return '⚠️ ' . $this->Translate('Please tick at least one entry first.');
        }
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        [$changes, $problems] = $this->matchPlaces($keys);
        $steps = [];
        if (!$this->lock()) {
            return '⚠️ ' . $this->Translate('The module is busy. Please try again.');
        }
        try {
            foreach ($this->batches($changes, $problems) as $batch) {
                $steps[] = $this->addMoveStep($batch);
            }
        } finally {
            $this->unlock();
        }

        //Ab hier wie „Wiederholen“: prüfen, schreiben, nachlesen
        $done = 0;
        foreach ($steps as $number) {
            $result = $this->travelSteps($number, false);
            $done += $result['ok'] ?? 0;
            $problems = array_merge($problems, $result['problems'] ?? [$result['error']]);
            if (($result['ok'] ?? 0) === 0) {
                $this->dropStep($number);
            }
        }
        $rest = $this->FindOldIDs();
        $this->UpdateFormField('Ask', 'visible', false);
        $this->refreshForm();

        $total = $done + count($problems);
        if ($done === 0) {
            return '⛔ ' . $this->Translate('Nothing was changed.') . "\n" . $this->shorten($problems);
        }
        $text = (count($problems) > 0 ? '⚠️ ' : '✅ ') . sprintf($this->Translate('Switched to the new ID: %d of %d places.'), $done, $total);
        if (count($problems) > 0) {
            $text .= "\n\n" . $this->Translate('Not changed:') . "\n" . $this->shorten($problems);
        }
        return $text . "\n\n" . $rest;
    }

    /** @return string[] die gültigen Schlüssel */
    private function placeKeys(string $places): array
    {
        $keys = array_filter((array) (json_decode($places, true) ?: []), fn ($k) => is_string($k) && preg_match('/^\d+:[a-z]+:[0-9a-f]{12}$/D', $k) === 1);
        return array_values(array_unique($keys));
    }

    /**
     * Neu aus dem heutigen Stand berechnet. Stimmt ein Schlüssel nicht mehr, hat sich die Stelle seit der Anzeige geändert.
     *
     * @return array [Änderungen, Texte zu den Stellen, die nicht mehr passen]
     */
    private function matchPlaces(array $keys): array
    {
        $wanted = array_flip($keys);
        $moved = $this->movedIds();
        $changes = [];
        foreach (array_unique(array_map('intval', $keys)) as $id) {
            foreach ($this->placesOf($id, $moved) as $change) {
                $key = $this->placeKey($change);
                if (isset($wanted[$key])) {
                    $changes[] = $change;
                    unset($wanted[$key]);
                }
            }
        }
        $gone = [];
        foreach (array_keys($wanted) as $key) {
            $gone[] = $this->label(['o' => (int) $key, 'm' => '']) . ': ' . $this->Translate('This place has changed since it was listed.');
        }
        return [$changes, $gone];
    }

    // ---------------------------------------------------------------- Suchen

    /**
     * @param array $ids alte ID => neue ID
     * @return array [Änderungen, IDs der Objekte, bei denen der Nutzer selbst nachsehen muss]
     */
    private function places(array $ids): array
    {
        $places = [];
        $manual = [];
        $new = array_flip($ids);
        foreach ($this->usersOf($ids) as $id) {
            $changes = $this->placesOf($id, $ids);
            array_push($places, ...$changes);
            if (count($changes) === 0 && !isset($new[$id]) && $this->stillUsed($id, $ids)) {
                $manual[] = $id; //z. B. eine Zahl in einem Feld, das nach einem Port aussieht
            }
        }
        usort($places, fn ($a, $b) => [!in_array($a['f'], self::$certain, true), $a['m']] <=> [!in_array($b['f'], self::$certain, true), $b['m']]);
        return [$places, $manual];
    }

    /** Objekte, in deren Merkstand eine der alten IDs vorkommt */
    private function usersOf(array $ids): array
    {
        $found = [];
        for ($b = 0; $b < self::BUCKETS; $b++) {
            foreach ($this->unzip($this->buffer('S' . $b)) as $id => $object) {
                if (isset($ids[$object['link'] ?? 0])) {
                    $found[$id] = true;
                }
            }
            foreach (['C', 'T'] as $kind) {
                foreach ($this->unzip($this->buffer($kind . $b)) as $id => $text) {
                    if ($this->mentions($this->decodeText($text), $ids)) {
                        $found[$id] = true;
                    }
                }
            }
            foreach ($this->unzip($this->buffer('E' . $b)) as $id => $extra) {
                if ($this->mentions(json_encode($extra), $ids)) {
                    $found[$id] = true;
                }
            }
        }
        return array_values(array_filter(array_keys($found), 'IPS_ObjectExists'));
    }

    private function mentions($text, array $ids): bool
    {
        return count($this->oldIds($text, $ids)) > 0;
    }

    /** @return int[] alte IDs, die im Text als eigene Zahl vorkommen */
    private function oldIds($text, array $ids): array
    {
        preg_match_all('/(?<![\w.])\d{5}(?![\w.])/', (string) $text, $m);
        return array_keys(array_intersect_key(array_flip($m[0]), $ids));
    }

    /** Der Merkstand kann bei Ereignissen und Verbindungen bis zu 20 Minuten alt sein */
    private function stillUsed(int $id, array $ids): bool
    {
        $object = $this->readObject($id, 0);
        if ($object === null) {
            return false;
        }
        $extra = $this->readExtra($id, $object['t']);
        unset($extra['presentation']); //was dort jetzt noch übrig ist, ist eine Farbe
        array_walk_recursive($extra, function (&$value, $key) {
            $value = $this->isColor((string) $key) ? 0 : $value; //Wochenplan
        });
        return isset($ids[$object['link'] ?? 0]) || $this->mentions(json_encode($extra), $ids)
            || ($object['t'] === self::TYPE_INSTANCE && $this->mentions((string) @IPS_GetConfiguration($id), $ids))
            || ($object['t'] === self::TYPE_SCRIPT && $this->mentions((string) @IPS_GetScriptContent($id), $ids));
    }

    /** Die nötigen Änderungen an einem Objekt, gelesen aus seinem heutigen Stand */
    private function placesOf(int $id, array $ids): array
    {
        $object = IPS_ObjectExists($id) ? $this->readObject($id, 0) : null;
        if ($object === null || $id === $this->InstanceID) {
            return [];
        }
        $found = [];
        switch ($object['t']) {
            case self::TYPE_LINK:
                $found['link'] = [$object['link'], $ids[$object['link']] ?? $object['link']];
                break;
            case self::TYPE_SCRIPT:
                $text = (string) @IPS_GetScriptContent($id);
                $found['script'] = [$text, $this->remapText($text, $ids)];
                break;
            case self::TYPE_VARIABLE:
                foreach (['action', 'presentation'] as $field) {
                    $now = $this->liveValue($id, $field);
                    $found[$field] = [$now, $field === 'action' ? $ids[$now] ?? $now : $this->remapValue($now, $ids)];
                }
                break;
            case self::TYPE_EVENT:
                $now = $this->liveValue($id, 'event');
                $found['event'] = [$now, array_map(fn ($v) => $ids[$v] ?? $v, $now)];
                $now = $this->liveValue($id, 'eventaction');
                $found['eventaction'] = [$now, $this->remapAction($now, $ids)];
                break;
            case self::TYPE_INSTANCE:
                $now = $this->liveValue($id, 'connection');
                $before = $now > 0 ? $now : ($this->unzip($this->buffer('E' . $id % self::BUCKETS))[$id]['connection'] ?? 0);
                $found['connection'] = [$now, isset($ids[$before]) && $this->fits($id, $ids[$before]) ? $ids[$before] : $now];
                $now = json_decode((string) @IPS_GetConfiguration($id), true) ?: [];
                $new = $now;
                foreach ($now as $key => $value) {
                    $new[$key] = $this->remapValue($value, $ids, (string) $key);
                }
                $found['config'] = [$now, $new];
                break;
        }
        $changes = [];
        foreach ($found as $field => [$before, $after]) {
            if ($before === $after) {
                continue;
            }
            if (in_array($field, ['config', 'event', 'eventaction'], true)) {
                //Nur das aufheben, was sich ändert
                $after = array_filter($after, fn ($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH);
                $before = array_intersect_key($before, $after);
            }
            if ($field !== 'script' && json_encode([$before, $after]) === false) {
                continue; //Sonderzeichen in fremder Kodierung ließen sich nicht bytegenau aufheben
            }
            $changes[] = ['o' => $id, 'm' => $object['name'], 'f' => $field, 'b' => $before, 'a' => $after];
        }
        return $changes;
    }

    private function fits(int $id, int $parent): bool
    {
        return $id !== $parent && IPS_InstanceExists($parent) && @IPS_IsInstanceCompatible($id, $parent);
    }

    /** Wie remapValue, zusätzlich in Texten: Aktionen enthalten oft Skript. */
    private function remapAction($value, array $ids)
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->remapAction($v, $ids), $value);
        }
        return is_string($value) ? $this->remapText($value, $ids) : (is_int($value) ? $ids[$value] ?? $value : $value);
    }

    // ---------------------------------------------------------------- Anzeigen

    private function placeKey(array $change): string
    {
        return $change['o'] . ':' . $change['f'] . ':' . substr(md5(serialize([$change['b'], $change['a']])), 0, 12);
    }

    private function showPlaces(array $places): void
    {
        $ids = $this->movedIds();
        $rows = [];
        foreach ($places as $change) {
            $old = $change['f'] === 'connection' ? [array_search($change['a'], $ids, true)] : $this->oldIds(json_encode($change['b'], JSON_UNESCAPED_UNICODE), $ids);
            $rows[] = [
                'Use'    => in_array($change['f'], self::$certain, true),
                'Object' => $this->path($change['o']) . ' (#' . $change['o'] . ')',
                'Place'  => $this->placeName($change),
                'IDs'    => implode(', ', array_map(fn ($o) => sprintf('%s: #%d → #%d', @IPS_GetName($ids[$o]), $o, $ids[$o]), array_slice($old, 0, 3))) . (count($old) > 3 ? ' …' : ''),
                'Key'    => $this->placeKey($change)
            ];
        }
        $this->UpdateFormField('Places', 'values', json_encode($rows));
        foreach (['PlacesHint', 'Places', 'PlacesButton'] as $name) {
            $this->UpdateFormField($name, 'visible', count($rows) > 0);
        }
    }

    private function placeName(array $change): string
    {
        $names = [
            'link'         => 'Link target',
            'connection'   => 'Connection to the parent instance',
            'action'       => 'Action script',
            'presentation' => 'Presentation',
            'event'        => 'Trigger and conditions',
            'eventaction'  => 'Action of the event',
            'script'       => 'Script text',
            'config'       => 'Settings'
        ];
        //Einstellungen nur mit Namen, nie mit Wert
        return $this->Translate($names[$change['f']]) . ($change['f'] === 'config' ? ' (' . implode(', ', array_slice(array_keys($change['a']), 0, 5)) . (count($change['a']) > 5 ? ' …' : '') . ')' : '');
    }

    /** @param int[] $manual */
    private function placesText(array $places, array $manual): string
    {
        $lines = [];
        if (count($places) > 0) {
            $lines[] = '⚠️ ' . sprintf($this->Translate('Places that still use an old ID: %d. They are listed in the recycle bin panel. Tick what should be switched to the new ID, then press “Switch ticked places”.'), count($places));
        }
        if (count($manual) > 0) {
            $names = array_map(fn ($id) => $this->path($id) . ' (#' . $id . ')', $manual);
            $lines[] = '⚠️ ' . $this->Translate('Here the number may be an old ID or something else. Please check yourself:') . "\n" . $this->shorten($names);
        }
        if (count($lines) === 0) {
            $lines[] = 'ℹ️ ' . $this->Translate('No place found that still uses an old ID.');
        }
        if ($this->buffer('Skip') !== '') {
            $lines[] = $this->Translate('This installation is too large to search everywhere.');
        }
        return implode("\n\n", $lines);
    }

    // ---------------------------------------------------------------- In den Verlauf

    /** Teilt auf, was für einen Schritt zu groß ist. Was sich gar nicht aufheben lässt, wird nicht geändert. */
    private function batches(array $changes, array &$problems): array
    {
        if (count($changes) === 0) {
            return [];
        }
        if (strlen($this->zip(array_map(fn ($c) => $this->pack($c, 'encodeText'), $changes))) <= self::LIMIT_PAYLOAD) {
            return [$changes];
        }
        if (count($changes) === 1) {
            $problems[] = $this->label($changes[0]) . ': ' . $this->Translate('Too large for the history, so it was left alone. Please change it yourself.');
            return [];
        }
        $half = intdiv(count($changes), 2);
        return array_merge($this->batches(array_slice($changes, 0, $half), $problems), $this->batches(array_slice($changes, $half), $problems));
    }

    private function dropStep(int $number): void
    {
        if (!$this->lock(true)) {
            return;
        }
        try {
            $this->put('P' . $number, '');
            $this->saveSteps(array_filter($this->steps(), fn ($s) => $s['i'] !== $number));
        } finally {
            $this->unlock();
        }
    }

    // ---------------------------------------------------------------- Lesen und Schreiben der zusätzlichen Felder

    /** @return mixed null, wenn es das Feld hier nicht gibt */
    private function liveValue(int $id, string $field)
    {
        switch ($field) {
            case 'action':
                return (@IPS_GetVariable($id) ?: [])['VariableCustomAction'] ?? 0;
            case 'presentation':
                return (@IPS_GetVariable($id) ?: [])['VariableCustomPresentation'] ?? [];
            case 'connection':
                return (@IPS_GetInstance($id) ?: [])['ConnectionID'] ?? 0;
        }
        $e = @IPS_GetEvent($id) ?: [];
        $values = [];
        if ($field === 'event') {
            if (($e['EventType'] ?? -1) === 0) {
                $values['T'] = $e['TriggerVariableID'] ?? 0;
            }
            foreach ($e['EventConditions'] ?? [] as $c) {
                foreach ($c['VariableRules'] ?? [] as $r) {
                    $values['V:' . $c['ID'] . ':' . $r['ID']] = $r['VariableID'];
                    if (($r['Type'] ?? 0) === 1) {
                        $values['W:' . $c['ID'] . ':' . $r['ID']] = $r['Value'];
                    }
                }
            }
            return $values;
        }
        if (($e['EventActionID'] ?? '') !== '') {
            $values['P'] = $e['EventActionParameters'] ?? [];
        } elseif (($e['EventScript'] ?? '') !== '') {
            $values['S'] = $e['EventScript'];
        }
        foreach ($e['ScheduleActions'] ?? [] as $a) {
            if (($a['ActionID'] ?? '') !== '') {
                $values['A:' . $a['ID']] = $a['ActionParameters'] ?? [];
            } else {
                $values['X:' . $a['ID']] = $a['ScriptText'] ?? '';
            }
        }
        return $values;
    }

    private function isExtraField(string $field): bool
    {
        return in_array($field, ['action', 'presentation', 'connection', 'event', 'eventaction'], true);
    }

    /** Entspricht check() für die zusätzlichen Felder */
    private function checkExtra(array $change, string $source, string $target)
    {
        $live = $this->liveValue($change['o'], $change['f']);
        if (in_array($change['f'], ['event', 'eventaction'], true)) {
            $live = array_intersect_key($live, $change[$target]);
        }
        if ($live == $change[$target]) {
            return false;
        }
        //Teilweise umgestellt (Symcon hat einen Teil abgelehnt) zählt nicht als fremde Änderung
        $fremd = $live != $change[$source];
        if ($fremd && $change['f'] === 'event') {
            $fremd = count(array_filter($change[$target], fn ($v, $k) => !in_array($live[$k] ?? null, [$v, $change[$source][$k]], true), ARRAY_FILTER_USE_BOTH)) > 0;
        }
        if ($fremd) {
            return $this->Translate('It has been changed again since.');
        }
        return $this->targetsExist($change['f'], $change[$target]) ? true : $this->Translate('The object used before no longer exists.');
    }

    /** Symcon nimmt für Verknüpfungen, Aktionen, Verbindungen und Ereignisse nur Vorhandenes an. */
    private function targetsExist(string $field, $value): bool
    {
        if (!in_array($field, self::$certain, true)) {
            return true;
        }
        foreach ((array) $value as $id) {
            if ($id > 1 && !IPS_ObjectExists($id)) {
                return false;
            }
        }
        return true;
    }

    /** Entspricht write() für die zusätzlichen Felder */
    private function writeExtra(int $id, string $field, $value): bool
    {
        switch ($field) {
            case 'action':
                @IPS_SetVariableCustomAction($id, $value);
                break;
            case 'presentation':
                @IPS_SetVariableCustomPresentation($id, $value);
                break;
            case 'connection':
                if ($value > 0 && !$this->fits($id, $value)) {
                    return false; //sonst wäre die Instanz danach gar nicht mehr verbunden
                }
                if ($this->liveValue($id, 'connection') > 0) {
                    @IPS_DisconnectInstance($id);
                }
                if ($value > 0) {
                    @IPS_ConnectInstance($id, $value);
                }
                break;
            case 'event':
            case 'eventaction':
                $this->writeEvent($id, $value);
                return array_intersect_key($this->liveValue($id, $field), $value) == $value;
        }
        return $this->liveValue($id, $field) == $value;
    }

    /** Ändert nur die Verweise. Werte, Vergleiche und ob das Ereignis eingeschaltet ist, bleiben. */
    private function writeEvent(int $id, array $values): void
    {
        $e = IPS_GetEvent($id);
        if (isset($values['T'])) {
            @IPS_SetEventTrigger($id, $e['TriggerType'], $values['T']);
            if ($e['TriggerType'] >= 2 && $e['TriggerType'] <= 4) {
                @IPS_SetEventTriggerValue($id, $e['TriggerValue']);
                @IPS_SetEventTriggerSubsequentExecution($id, $e['TriggerSubsequentExecution']);
            }
        }
        foreach ($e['EventConditions'] ?? [] as $c) {
            foreach ($c['VariableRules'] ?? [] as $r) {
                $key = ':' . $c['ID'] . ':' . $r['ID'];
                if (!isset($values['V' . $key]) && !isset($values['W' . $key])) {
                    continue;
                }
                $variable = $values['V' . $key] ?? $r['VariableID'];
                if (($r['Type'] ?? 0) === 1) {
                    @IPS_SetEventConditionVariableDynamicRule($id, $c['ID'], $r['ID'], $variable, $r['Comparison'], $values['W' . $key] ?? $r['Value']);
                } else {
                    @IPS_SetEventConditionVariableStaticRule($id, $c['ID'], $r['ID'], $variable, $r['Comparison'], $r['Value']);
                }
            }
        }
        if (isset($values['P'])) {
            @IPS_SetEventAction($id, $e['EventActionID'], $values['P']);
        }
        if (isset($values['S'])) {
            @IPS_SetEventScript($id, $values['S']);
        }
        foreach ($e['ScheduleActions'] ?? [] as $a) {
            if (isset($values['A:' . $a['ID']])) {
                @IPS_SetEventScheduleActionEx($id, $a['ID'], $a['Name'], $a['Color'], $a['ActionID'], $values['A:' . $a['ID']]);
            } elseif (isset($values['X:' . $a['ID']])) {
                @IPS_SetEventScheduleAction($id, $a['ID'], $a['Name'], $a['Color'], $values['X:' . $a['ID']]);
            }
        }
        if (IPS_GetEvent($id)['EventActive'] !== $e['EventActive']) {
            @IPS_SetEventActive($id, $e['EventActive']);
        }
    }
}
