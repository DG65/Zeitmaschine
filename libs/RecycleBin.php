<?php

declare(strict_types=1);

/**
 * Papierkorb: legt gelöschte Objekte aus dem aufgehobenen Merkstand neu an.
 *
 * Symcon vergibt dabei neue IDs. Innerhalb der wiederhergestellten Objekte werden die alten IDs
 * ersetzt. An allem anderen ändert das Modul nichts, es nennt nur die Stellen.
 */
trait ZEIT_RecycleBin
{
    /** Öffnet im Formular die Rückfrage mit dem Inhalt des Eintrags. Liefert nur im Fehlerfall einen Text. */
    public function AskRestore(int $StepID)
    {
        if ($StepID <= 0) {
            return '⚠️ ' . $this->Translate('Please select an entry in the recycle bin first.');
        }
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        foreach ($this->steps() as $step) {
            if ($step['i'] !== $StepID || $step['s'] !== self::STATE_BIN) {
                continue;
            }
            $lines = [];
            $objects = array_column($this->payload($StepID), 'b', 'o');
            foreach ($objects as $id => $object) {
                $lines[] = $object['name'] . ' (#' . $id . ')';
            }
            $text = sprintf($this->Translate('Entry %d, deleted on %s:'), $StepID, date('d.m.Y H:i:s', $step['t'])) . "\n" . $this->shorten($lines)
                . "\n\n" . $this->Translate('Restored instances start working right away. Depending on the module, they reconnect and send values to the device. The objects get new IDs.');
            $losses = $this->losses($objects);
            if (count($losses) > 0) {
                $text .= "\n\n" . $this->Translate('This will not come back:') . "\n– " . implode("\n– ", $losses);
            }
            $this->UpdateFormField('BinAskText', 'caption', $text);
            //Die Nummer steht fest im Knopf: Eine verrutschte Markierung in der Liste ändert daran nichts
            $this->UpdateFormField('BinAskButton', 'onClick', 'echo ZEIT_Restore($id, ' . $StepID . ');');
            $this->UpdateFormField('BinAsk', 'visible', false);
            $this->UpdateFormField('BinAsk', 'visible', true);
            return '';
        }
        $this->refreshForm();
        return '⚠️ ' . $this->Translate('This entry cannot be restored any more.');
    }

    /** Was der Papierkorb bei diesen Objekten nicht zurückholen kann, für die Rückfrage */
    private function losses(array $objects): array
    {
        $texts = [];
        foreach ($objects as $object) {
            if ($object['t'] === self::TYPE_INSTANCE) {
                $texts[0] = 'What a module has stored internally, such as learned codes, calibrations or sign-ins.';
            } elseif ($object['t'] === self::TYPE_VARIABLE && count($object['extra']['log'] ?? []) > 0) {
                $texts[1] = 'Archive values from the last seconds before the deletion. If recording had been running for less than about a minute, all of them are missing.';
            } elseif ($object['t'] === self::TYPE_VARIABLE) {
                $texts[2] = 'Values of variables without an archive.';
            } elseif ($object['t'] === self::TYPE_MEDIA) {
                $texts[3] = 'Media objects, because Symcon deletes their file.';
            }
        }
        ksort($texts);
        return array_map(fn ($text) => $this->Translate($text), array_values($texts));
    }

    /** Stellt alle Objekte eines Lösch-Schritts wieder her. Liefert einen Text für den Nutzer. */
    public function Restore(int $StepID)
    {
        if ($StepID <= 0) {
            return '⚠️ ' . $this->Translate('Please select an entry in the recycle bin first.');
        }
        if ($this->starting()) {
            return '⚠️ ' . $this->Translate(self::TEXT_STARTING);
        }
        if (!$this->lock()) {
            return '⚠️ ' . $this->Translate('The module is busy. Please try again.');
        }
        try {
            $objects = [];
            foreach ($this->steps() as $step) {
                if ($step['i'] === $StepID && $step['s'] === self::STATE_BIN) {
                    foreach ($this->payload($StepID) as $change) {
                        $objects[$change['o']] = $change['b'];
                    }
                }
            }
            if (count($objects) === 0) {
                return '⚠️ ' . $this->Translate('This entry cannot be restored any more.');
            }
            //Vorab umstellen, damit ein zweiter Klick nicht alles doppelt anlegt
            $this->setStepState($StepID, self::STATE_RESTORED);
            $moved = $this->movedIds();
        } finally {
            $this->unlock();
        }

        //Ohne Sperre: Das Übernehmen einer Instanz kann dauern
        $notes = [];
        $map = [];
        $present = [];
        $count = [];
        $open = [];
        try {
            $this->rebuild($objects, $moved, $map, $present, $count, $notes);
            $open = $this->sumUp($count, self::SUM_TRIES);
        } catch (Throwable $e) {
            $open = $count;
            throw $e;
        } finally {
            if ($this->lock(true)) {
                try {
                    $this->keepRest($StepID, array_diff_key($objects, $map, $present));
                    if (count($open) > 0) {
                        $this->WriteAttributeString('Sums', json_encode(array_values(array_unique(array_merge($this->openSums(), $open)))));
                        $this->SetTimerInterval('Refresh', self::REFRESH_SECONDS * 1000);
                    }
                    if (count($map) + count($present) > 0) {
                        $this->WriteAttributeString('Moved', json_encode((object) array_slice($map + $present + $this->allMoved(), 0, self::MAX_MOVED, true)));
                    }
                } finally {
                    $this->unlock();
                }
            }
        }
        $this->refreshForm();
        $this->UpdateFormField('BinAsk', 'visible', false);
        if (count($open) > 0) {
            $notes[] = $this->Translate('Daily and monthly totals of restored meters are still being calculated. This can take a few minutes.');
        }

        foreach (array_keys($map) as $old) {
            if ($objects[$old]['t'] === self::TYPE_INSTANCE) {
                //Vorn, damit es bei vielen Hinweisen nicht abgeschnitten wird
                array_unshift($notes, $this->Translate('Addresses that contain the ID of an instance (such as /hook/…) have changed. Please enter them again wherever they are used, for example in IPSView or Apple Home.'));
                break;
            }
        }

        [$places, $manual] = $this->places($this->movedIds());
        $this->showPlaces($places);

        if (count($map) === 0) {
            return ($this->attached > 0 ? '✅ ' : '⛔ ') . $this->Translate($this->attached > 0 ? 'Only the archive was restored.' : 'Nothing was restored.') . "\n" . implode("\n", $notes);
        }
        $lines = [];
        foreach ($map as $old => $new) {
            $lines[] = sprintf('%s: #%d → #%d', $objects[$old]['name'], $old, $new);
        }
        $text = (count($map) + count($present) < count($objects) ? '⚠️ ' : '✅ ') . sprintf($this->Translate('Restored: %d of %d objects (old ID → new ID)'), count($map), count($objects)) . "\n" . $this->shorten($lines);
        if (count($notes) > 0) {
            $text .= "\n\n" . $this->Translate('Please note:') . "\n" . $this->shorten($notes);
        }
        if (count($places) + count($manual) > 0) {
            $names = array_map(fn ($id) => $this->path($id) . ' (#' . $id . ')', array_values(array_unique(array_merge(array_column($places, 'o'), $manual))));
            $text .= "\n\n" . $this->Translate('An old ID still seems to be used here:') . "\n" . $this->shorten($names);
            $text .= "\n\n" . $this->placesText($places, []);
        }
        return $text;
    }

    private function shorten(array $lines): string
    {
        $rest = count($lines) - 20;
        if ($rest > 0) {
            $lines = array_slice($lines, 0, 20);
            $lines[] = sprintf($this->Translate('and %d more'), $rest);
        }
        return implode("\n", $lines);
    }

    /** Was sich nicht wiederherstellen ließ, bleibt im Papierkorb. */
    private function keepRest(int $number, array $rest): void
    {
        $steps = $this->steps();
        foreach ($steps as $i => $step) {
            if ($step['i'] !== $number) {
                continue;
            }
            if (count($rest) === 0) {
                $this->put('P' . $number, '');
                continue;
            }
            $steps[$i]['s'] = self::STATE_BIN;
            $steps[$i] = $this->storePayload($steps[$i], array_values(array_filter($this->payload($number), fn ($c) => isset($rest[$c['o']]))));
        }
        $this->saveSteps($steps);
    }

    private function setStepState(int $number, string $state): void
    {
        $steps = $this->steps();
        foreach ($steps as &$step) {
            if ($step['i'] === $number) {
                $step['s'] = $state;
            }
        }
        unset($step);
        $this->saveSteps($steps);
    }

    /**
     * Früher wiederhergestellte Objekte: alte ID => neue ID, soweit es die neuen noch gibt. Wurde ein
     * Wiederhergestelltes noch einmal gelöscht und zurückgeholt, gilt die neueste ID.
     */
    private function movedIds(): array
    {
        $all = $this->allMoved();
        $moved = [];
        foreach ($all as $old => $new) {
            for ($n = 0; $n < 100 && !IPS_ObjectExists($new) && isset($all[$new]); $n++) {
                $new = $all[$new];
            }
            if (!IPS_ObjectExists($old) && IPS_ObjectExists($new)) {
                $moved[$old] = $new;
            }
        }
        return $moved;
    }

    private function allMoved(): array
    {
        return array_map('intval', json_decode((string) $this->ReadAttributeString('Moved'), true) ?: []);
    }

    /** Was über Name, Ort und Einstellungen hinaus zum Neuanlegen nötig ist. Leer, wenn nichts Besonderes. */
    private function readExtra(int $id, int $type): array
    {
        $extra = [];
        switch ($type) {
            case self::TYPE_INSTANCE:
                $extra['connection'] = (@IPS_GetInstance($id) ?: [])['ConnectionID'] ?? 0;
                break;
            case self::TYPE_VARIABLE:
                $v = @IPS_GetVariable($id) ?: [];
                $extra['profile'] = $v['VariableCustomProfile'] ?? '';
                $extra['action'] = $v['VariableCustomAction'] ?? 0;
                $extra['presentation'] = $v['VariableCustomPresentation'] ?? [];
                $extra['log'] = $this->readLogging($id);
                break;
            case self::TYPE_SCRIPT:
                $extra['scripttype'] = (@IPS_GetScript($id) ?: [])['ScriptType'] ?? 0;
                break;
            case self::TYPE_EVENT:
                $extra['event'] = array_diff_key(@IPS_GetEvent($id) ?: [], array_flip(['EventID', 'LastRun', 'NextRun', 'LastActionID', 'NextActionID']));
                break;
        }
        return array_filter($extra);
    }

    // ---------------------------------------------------------------- Neu anlegen

    /**
     * @param array $objects alte ID => Merkstand
     * @param array $moved   früher ersetzte IDs
     * @param array $map     Ergebnis: alte ID => neue ID (auch gefüllt, wenn etwas abbricht)
     * @param array $present alte ID => ID eines Objekts, das es inzwischen wieder gibt
     * @param array $count   Zähler, deren Summen neu zu berechnen sind
     * @param array $notes   Hinweise für den Nutzer
     */
    private function rebuild(array $objects, array $moved, array &$map, array &$present, array &$count, array &$notes): void
    {
        $this->records = null;
        $this->attached = 0;
        $pending = $objects;
        $failed = [];
        $open = [];      //angelegte Instanzen, deren Einstellungen noch fehlen
        $applied = [];   //alte ID => zuletzt übernommene Einstellungen
        $events = 0;
        while (count($pending) > 0) {
            $progress = false;
            foreach ($pending as $old => $object) {
                //Erst das Übergeordnete. Bei Instanzen erst nach dem Übernehmen, weil sie ihre Variablen selbst anlegen
                if (isset($pending[$object['parent']]) || isset($open[$object['parent']])) {
                    continue;
                }
                unset($pending[$old]);
                $progress = true;
                if (isset($failed[$object['parent']])) {
                    $failed[$old] = true; //bleibt mit dem Übergeordneten im Papierkorb
                    continue;
                }
                $new = $this->createObject($old, $object, $map, $present + $moved, $present, $notes);
                if ($new === null) {
                    if (!isset($present[$old])) {
                        $failed[$old] = true;
                    }
                    continue;
                }
                $map[$old] = $new;
                if ($object['t'] === self::TYPE_INSTANCE) {
                    $open[$old] = true;
                }
            }
            if (count($open) > 0) {
                foreach ($this->byConnection(array_keys($open), $objects) as $old) {
                    $applied[$old] = $this->setUpInstance($map[$old], $objects[$old], $map + $present + $moved, $notes);
                }
                $open = [];
                $progress = true;
            }
            if (!$progress) {
                break; //nur bei beschädigten Daten: Objekte, die gegenseitig ineinander liegen
            }
        }

        //Erst jetzt sind alle neuen IDs bekannt
        $ids = $map + $present + $moved;
        foreach ($map as $old => $new) {
            $object = $objects[$old];
            $extra = $object['extra'] ?? [];
            switch ($object['t']) {
                case self::TYPE_INSTANCE:
                    if ($applied[$old] !== null && $this->wantedConfig($new, $object, $ids) !== $applied[$old]) {
                        $this->setUpInstance($new, $object, $ids, $notes);
                    }
                    break;
                case self::TYPE_VARIABLE:
                    $this->setUpVariable($new, $object, $extra, $ids, $notes);
                    $this->restoreArchive($old, $new, $object, $extra['log'] ?? [], true, $count, $notes);
                    break;
                case self::TYPE_SCRIPT:
                    if (is_string($object['script'] ?? null)) {
                        IPS_SetScriptContent($new, $this->remapText($object['script'], $ids));
                    } else {
                        $notes[] = $this->note($object, 'The script text is not known.');
                    }
                    break;
                case self::TYPE_LINK:
                    $target = $ids[$object['link']] ?? $object['link'];
                    if ($target > 0 && IPS_ObjectExists($target)) {
                        IPS_SetLinkTargetID($new, $target);
                    } else {
                        $notes[] = $this->note($object, 'The target of the link no longer exists.');
                    }
                    break;
                case self::TYPE_EVENT:
                    $events++;
                    if (!$this->setUpEvent($new, $this->remapValue($extra['event'] ?? [], $ids))) {
                        $notes[] = $this->note($object, 'The event could not be set up completely. Please check it.');
                    }
                    break;
            }
        }
        //Hat ein Modul seine Statusvariable schon selbst neu angelegt, fehlt ihr noch das alte Archiv
        foreach ($present as $old => $new) {
            if (($objects[$old]['t'] ?? 0) === self::TYPE_VARIABLE) {
                $this->restoreArchive($old, $new, $objects[$old], $objects[$old]['extra']['log'] ?? [], false, $count, $notes);
            }
        }
        if ($events > 0) {
            $notes[] = $this->Translate('Restored events are switched off. Please check them and switch them on yourself.');
        }
    }

    private function note(array $object, string $text): string
    {
        return $object['name'] . ': ' . $this->Translate($text);
    }

    private function createObject(int $old, array $object, array $map, array $moved, array &$present, array &$notes): ?int
    {
        $parent = $map[$object['parent']] ?? $moved[$object['parent']] ?? $object['parent'];
        if ($parent !== 0 && !IPS_ObjectExists($parent)) {
            $parent = 0;
            $notes[] = $this->note($object, 'The former location no longer exists. The object is now at the top level.');
        }

        $new = null;
        if ($object['ident'] !== '') {
            $found = (int) @IPS_GetObjectIDByIdent($object['ident'], $parent);
            if ($found > 0) {
                $same = IPS_GetObject($found)['ObjectType'] === $object['t']
                    && ($object['t'] !== self::TYPE_VARIABLE || IPS_GetVariable($found)['VariableType'] === $object['vartype']);
                if (!$same || !isset($map[$object['parent']])) {
                    //Gehört nicht zu dem, was gerade wiederhergestellt wird: nicht anfassen
                    $notes[] = sprintf($this->Translate('%s: already exists again (#%d) and was not created a second time.'), $object['name'], $found);
                    if ($same) {
                        $present[$old] = $found;
                    }
                    return null;
                }
                $new = $found; //von der wiederhergestellten Instanz selbst angelegt
            }
        }
        if ($new === null) {
            $new = $this->createByType($object, $notes);
            if ($new === null) {
                return null;
            }
            IPS_SetParent($new, $parent);
            if ($object['ident'] !== '') {
                IPS_SetIdent($new, $object['ident']);
            }
        }
        IPS_SetName($new, $object['name']);
        IPS_SetInfo($new, $object['info']);
        IPS_SetPosition($new, $object['position']);
        IPS_SetHidden($new, $object['hidden']);
        IPS_SetIcon($new, $object['icon']);
        IPS_SetDisabled($new, $object['disabled']);
        return $new;
    }

    private function createByType(array $object, array &$notes): ?int
    {
        switch ($object['t']) {
            case self::TYPE_CATEGORY:
                $new = @IPS_CreateCategory();
                break;
            case self::TYPE_INSTANCE:
                if (!IPS_ModuleExists($object['module'])) {
                    $notes[] = $this->note($object, 'The module of this instance is no longer installed.');
                    return null;
                }
                $new = @IPS_CreateInstance($object['module']);
                break;
            case self::TYPE_VARIABLE:
                $new = @IPS_CreateVariable($object['vartype']);
                break;
            case self::TYPE_SCRIPT:
                $new = @IPS_CreateScript($object['extra']['scripttype'] ?? 0);
                break;
            case self::TYPE_EVENT:
                if (!isset($object['extra']['event']['EventType'])) {
                    $notes[] = $this->note($object, 'The settings of the event are not known.');
                    return null;
                }
                $new = @IPS_CreateEvent($object['extra']['event']['EventType']);
                break;
            case self::TYPE_LINK:
                $new = @IPS_CreateLink();
                break;
            default:
                $notes[] = $this->note($object, 'Media objects cannot be restored because their file has been deleted.');
                return null;
        }
        //Ohne gültige ID darf nichts folgen: IPS_SetName(false, ...) würde das Wurzelobjekt umbenennen
        if (!is_int($new) || $new <= 0) {
            $notes[] = $this->note($object, 'Symcon could not create the object.');
            return null;
        }
        return $new;
    }

    // ---------------------------------------------------------------- Instanzen

    /** Übergeordnete Instanzen (Schnittstellen) zuerst */
    private function byConnection(array $ids, array $objects): array
    {
        $depth = [];
        foreach ($ids as $id) {
            $n = 0;
            for ($at = $id; $n < 20 && isset($objects[$at]); $n++) {
                $at = $objects[$at]['extra']['connection'] ?? 0;
            }
            $depth[$id] = $n;
        }
        asort($depth);
        return array_keys($depth);
    }

    /** @return string|null übernommene Einstellungen, null wenn sie nicht bekannt sind */
    private function setUpInstance(int $id, array $object, array $ids, array &$notes): ?string
    {
        $wanted = $object['extra']['connection'] ?? 0;
        $wanted = $ids[$wanted] ?? $wanted;
        $now = IPS_GetInstance($id)['ConnectionID'];
        if ($wanted > 0 && $now !== $wanted) {
            if (!IPS_InstanceExists($wanted)) {
                $notes[] = $this->note($object, 'The former parent instance no longer exists.');
            } else {
                if ($now > 0) {
                    IPS_DisconnectInstance($id);
                }
                if (!@IPS_ConnectInstance($id, $wanted)) {
                    $notes[] = $this->note($object, 'The connection to the parent instance could not be restored.');
                } elseif ($now > 0 && count(array_filter(IPS_GetInstanceList(), fn ($i) => ((@IPS_GetInstance($i) ?: [])['ConnectionID'] ?? 0) === $now)) === 0) {
                    //Manche Module legen sich beim Erstellen eine eigene Schnittstelle an
                    $notes[] = sprintf($this->Translate('%s: the instance #%d is not used by any other instance. It may have been created just now and can then be deleted.'), $object['name'], $now);
                }
            }
        }
        $config = $this->wantedConfig($id, $object, $ids);
        if ($config === null) {
            $notes[] = $this->note($object, 'The settings of the instance are not known.');
            return null;
        }
        error_clear_last();
        if (!@IPS_SetConfiguration($id, $config) || !@IPS_ApplyChanges($id)) {
            $this->logReason($object['name'] . ' (#' . $id . ')', [$config]);
            $notes[] = $this->note($object, 'The settings could not be applied completely. Please check the instance.');
        }
        return $config;
    }

    /** Aufgehobene Einstellungen mit neuen IDs. Was das Modul nicht mehr kennt, entfällt. */
    private function wantedConfig(int $id, array $object, array $ids): ?string
    {
        if (!is_array($object['config'] ?? null)) {
            return null;
        }
        $live = json_decode(IPS_GetConfiguration($id), true) ?: [];
        $known = array_intersect_key($object['config'], $live);
        foreach ($known as $key => $value) {
            $known[$key] = $this->remapValue($value, $ids, (string) $key);
        }
        return json_encode((object) array_merge($live, $known), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    // ---------------------------------------------------------------- Variablen und Ereignisse

    private function setUpVariable(int $id, array $object, array $extra, array $ids, array &$notes): void
    {
        $profile = $extra['profile'] ?? '';
        if ($profile !== '' && (!IPS_VariableProfileExists($profile) || !@IPS_SetVariableCustomProfile($id, $profile))) {
            $notes[] = $this->note($object, 'The variable profile no longer exists.');
        }
        if (count($extra['presentation'] ?? []) > 0 && !@IPS_SetVariableCustomPresentation($id, $this->remapValue($extra['presentation'], $ids))) {
            $notes[] = $this->note($object, 'The presentation could not be restored.');
        }
        $action = $extra['action'] ?? 0;
        $action = $ids[$action] ?? $action;
        if ($action !== 0) {
            if (($action !== 1 && !IPS_ObjectExists($action)) || !@IPS_SetVariableCustomAction($id, $action)) {
                $notes[] = $this->note($object, 'The action script no longer exists.');
            }
        }
    }

    /** Richtet ein Ereignis ein und lässt es ausgeschaltet. */
    private function setUpEvent(int $id, array $e): bool
    {
        $ok = [];
        $date = fn (array $d) => [$d['Day'], $d['Month'], $d['Year']];
        $time = fn (array $t) => [$t['Hour'], $t['Minute'], $t['Second']];
        switch ($e['EventType']) {
            case 0:
                if ($e['TriggerVariableID'] > 0) {
                    $ok[] = IPS_VariableExists($e['TriggerVariableID'])
                        && @IPS_SetEventTrigger($id, $e['TriggerType'], $e['TriggerVariableID']);
                    if ($e['TriggerType'] >= 2 && $e['TriggerType'] <= 4) { //Grenzwerte und bestimmter Wert
                        $ok[] = @IPS_SetEventTriggerValue($id, $e['TriggerValue']);
                        $ok[] = @IPS_SetEventTriggerSubsequentExecution($id, $e['TriggerSubsequentExecution']);
                    }
                }
                break;
            case 1:
                $ok[] = @IPS_SetEventCyclic($id, $e['CyclicDateType'], $e['CyclicDateValue'], $e['CyclicDateDay'], $e['CyclicDateDayValue'], $e['CyclicTimeType'], $e['CyclicTimeValue']);
                $ok[] = @IPS_SetEventCyclicDateFrom($id, ...$date($e['CyclicDateFrom']));
                $ok[] = @IPS_SetEventCyclicDateTo($id, ...$date($e['CyclicDateTo']));
                $ok[] = @IPS_SetEventCyclicTimeFrom($id, ...$time($e['CyclicTimeFrom']));
                $ok[] = @IPS_SetEventCyclicTimeTo($id, ...$time($e['CyclicTimeTo']));
                break;
            case 2:
                foreach ($e['ScheduleActions'] as $a) {
                    $ok[] = ($a['ActionID'] ?? '') !== ''
                        ? @IPS_SetEventScheduleActionEx($id, $a['ID'], $a['Name'], $a['Color'], $a['ActionID'], $a['ActionParameters'])
                        : @IPS_SetEventScheduleAction($id, $a['ID'], $a['Name'], $a['Color'], $a['ScriptText'] ?? '');
                }
                foreach ($e['ScheduleGroups'] as $g) {
                    $ok[] = @IPS_SetEventScheduleGroup($id, $g['ID'], $g['Days']);
                    foreach ($g['Points'] as $p) {
                        $ok[] = @IPS_SetEventScheduleGroupPoint($id, $g['ID'], $p['ID'], ...array_merge($time($p['Start']), [$p['ActionID']]));
                    }
                }
                break;
        }
        foreach ($this->parentsFirst($e['EventConditions'] ?? []) as $c) {
            $ok[] = @IPS_SetEventCondition($id, $c['ID'], $c['ParentID'], $c['Operation']);
            foreach ($c['VariableRules'] ?? [] as $r) {
                $ok[] = IPS_VariableExists($r['VariableID']) && (($r['Type'] ?? 0) === 1
                    ? @IPS_SetEventConditionVariableDynamicRule($id, $c['ID'], $r['ID'], $r['VariableID'], $r['Comparison'], $r['Value'])
                    : @IPS_SetEventConditionVariableStaticRule($id, $c['ID'], $r['ID'], $r['VariableID'], $r['Comparison'], $r['Value']));
            }
            foreach ($c['DateRules'] ?? [] as $r) {
                $ok[] = @IPS_SetEventConditionDateRule($id, $c['ID'], $r['ID'], $r['Comparison'], ...$date($r['Value']));
            }
            foreach ($c['TimeRules'] ?? [] as $r) {
                $ok[] = @IPS_SetEventConditionTimeRule($id, $c['ID'], $r['ID'], $r['Comparison'], ...$time($r['Value']));
            }
            foreach ($c['DayOfTheWeekRules'] ?? [] as $r) {
                $ok[] = @IPS_SetEventConditionDayOfTheWeekRule($id, $c['ID'], $r['ID'], $r['Comparison'], $r['Value']);
            }
        }
        if (($e['EventActionID'] ?? '') !== '') {
            $ok[] = @IPS_SetEventAction($id, $e['EventActionID'], $e['EventActionParameters'] ?? []);
        } elseif (($e['EventScript'] ?? '') !== '') {
            $ok[] = @IPS_SetEventScript($id, $e['EventScript']);
        }
        if (($e['EventLimit'] ?? 0) > 0) {
            $ok[] = @IPS_SetEventLimit($id, $e['EventLimit']);
        }
        IPS_SetEventActive($id, false);
        return !in_array(false, $ok, true);
    }

    private function parentsFirst(array $conditions): array
    {
        $sorted = [];
        $done = [];
        while (count($conditions) > 0) {
            $before = count($conditions);
            foreach ($conditions as $i => $c) {
                if ($c['ID'] === 0 || isset($done[$c['ParentID']])) {
                    $sorted[] = $c;
                    $done[$c['ID']] = true;
                    unset($conditions[$i]);
                }
            }
            if (count($conditions) === $before) {
                break;
            }
        }
        return $sorted;
    }

    // ---------------------------------------------------------------- Alte IDs

    /** Ersetzt alte IDs in Einstellungen, auch in Listen, die als JSON-Text gespeichert sind. */
    private function remapValue($value, array $ids, string $key = '')
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->remapValue($v, $ids, is_int($k) ? $key : (string) $k);
            }
            return $value;
        }
        if (is_int($value)) {
            //Ein Port oder eine Farbe kann zufällig genauso lauten wie eine ID
            return isset($ids[$value]) && stripos($key, 'port') === false && !$this->isColor($key) ? $ids[$value] : $value;
        }
        if (is_string($value) && $value !== '' && ($value[0] === '[' || $value[0] === '{')) {
            $data = json_decode($value, true);
            if (is_array($data)) {
                $new = $this->remapValue($data, $ids, $key);
                if ($new !== $data) {
                    return json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                }
            }
        }
        return $value;
    }

    /** „BackgroundColor“ ist eine Farbe, „ColorVariableID“ dagegen ein Objekt */
    private function isColor(string $key): bool
    {
        return preg_match('/colou?r|farb/i', $key) === 1 && preg_match('/I[Dd]$|(?i:variable|object|objekt|instan[cz]|s[ck]ript)/', $key) !== 1;
    }

    private function remapText(string $text, array $ids): string
    {
        return (string) preg_replace_callback('/(?<![\w.])\d{5}(?![\w.])/', fn ($m) => (string) ($ids[(int) $m[0]] ?? $m[0]), $text);
    }
}
