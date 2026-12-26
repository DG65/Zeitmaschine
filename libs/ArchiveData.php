<?php

declare(strict_types=1);

/**
 * Archiv gelöschter Variablen.
 *
 * Symcon behält die Archivdaten einer gelöschten Variable unter ihrer alten ID, vergisst aber, ob sie
 * aufgezeichnet wurde, ob sie ein Zähler war und ob ihr Graph sichtbar war (gemessen am 25.12.2026,
 * Symcon 10.0). Verdichtung und „Nullen ignorieren“ ziehen mit den Daten um.
 */
trait ZEIT_ArchiveData
{
    /** Vorhandene Datensätze: ID => Angaben des Archivs. Nur für die Dauer eines Aufrufs */
    private $records = null;
    private $archive = null;
    private $attached = 0; //so viele Archive bekam eine schon wieder vorhandene Variable

    private function archiveId(): int
    {
        return $this->archive ??= (int) ((@IPS_GetInstanceListByModuleID(self::MODULE_ARCHIVE) ?: [])[0] ?? 0);
    }

    /** Archiv-Einstellung für den Merkstand: [Zähler?, Graph sichtbar?]. Leer, wenn nicht aufgezeichnet wird. */
    private function readLogging(int $id): array
    {
        $archive = $this->archiveId();
        if ($archive === 0 || !@AC_GetLoggingStatus($archive, $id)) {
            return [];
        }
        return [(int) @AC_GetAggregationType($archive, $id), (bool) @AC_GetGraphStatus($archive, $id)];
    }

    private function archiveRecords(int $archive): array
    {
        if ($this->records === null) {
            $this->records = array_column(@AC_GetAggregationVariables($archive, false) ?: [], null, 'VariableID');
        }
        return $this->records;
    }

    /**
     * Ordnet der neuen Variable das Archiv der gelöschten zu.
     *
     * @param array $log   Einstellung aus dem Merkstand, leer wenn unbekannt
     * @param bool  $own   gerade vom Modul angelegt. Sonst gab es die Variable schon wieder
     * @param array $count Zähler, deren Tages- und Monatssummen neu zu berechnen sind (wird ergänzt)
     */
    private function restoreArchive(int $old, int $new, array $object, array $log, bool $own, array &$count, array &$notes): void
    {
        $archive = $this->archiveId();
        if ($archive === 0) {
            return;
        }
        $data = isset($this->archiveRecords($archive)[$old]);
        if ($data && IPS_ObjectExists($old)) {
            return; //Symcon hat die ID neu vergeben, die Daten gehören jetzt dorthin
        }
        if (!$data && ($log === [] || !$own)) {
            return;
        }
        $active = (bool) @AC_GetLoggingStatus($archive, $new);
        if (!$own && ($active || isset($this->archiveRecords($archive)[$new]))) {
            $notes[] = sprintf($this->Translate('%s: the variable already has an archive of its own. The old archive data are still stored under #%d.'), $object['name'], $old);
            return;
        }
        if ($log === [] && $active) { //Das Modul der Instanz zeichnet selbst auf
            $log = [(int) @AC_GetAggregationType($archive, $new), (bool) @AC_GetGraphStatus($archive, $new)];
        }

        $moved = false;
        if ($data) {
            if ($active) {
                @AC_SetLoggingStatus($archive, $new, false); //sonst lehnt Symcon den Umzug ab
            }
            $moved = (bool) @AC_ChangeVariableID($archive, $old, $new);
            if (!$moved) {
                $notes[] = sprintf($this->Translate('%s: Symcon could not assign the archive data. They are still stored under #%d.'), $object['name'], $old);
            } elseif (!$own) {
                $this->attached++;
            } else {
                $this->setLastValue($archive, $new, (int) $object['vartype']);
            }
        } else {
            $notes[] = $this->note($object, 'There are no archive data any more. Only recording has been switched on again.');
        }
        if ($log === []) {
            if ($moved) {
                $notes[] = $this->note($object, 'The archive data are back, but recording is switched off because the former setting is not known. Please check it in the archive.');
            }
            return;
        }

        //Erst einschalten: Vorher nimmt Symcon Zählertyp und Graph nicht an
        $ok = (bool) @AC_SetLoggingStatus($archive, $new, true);
        if ((int) @AC_GetAggregationType($archive, $new) !== $log[0]) {
            $ok = @AC_SetAggregationType($archive, $new, $log[0]) && $ok; //löscht alle Summen
            if ($moved) {
                $count[] = $new;
            }
        }
        if ((bool) @AC_GetGraphStatus($archive, $new) !== $log[1]) {
            $ok = @AC_SetGraphStatus($archive, $new, $log[1]) && $ok;
        }
        if (!$ok) {
            $notes[] = $this->note($object, 'The archive setting could not be restored completely. Please check it in the archive.');
        } elseif ($moved && !$own) {
            $notes[] = $this->note($object, 'The old archive data were assigned to the variable that already exists again.');
        }
    }

    /** Ohne den letzten Wert stünde die neue Variable auf 0, und diese 0 könnte ins Archiv geraten. */
    private function setLastValue(int $archive, int $id, int $type): void
    {
        if (((@IPS_GetVariable($id) ?: [])['VariableUpdated'] ?? 1) !== 0) {
            return; //hat schon einen echten Wert
        }
        $value = (@AC_GetLoggedValues($archive, $id, 0, 0, 1) ?: [])[0]['Value'] ?? null;
        if ($value !== null) {
            settype($value, ['boolean', 'integer', 'double', 'string'][$type]);
            @SetValue($id, $value);
        }
    }

    /**
     * Berechnet Summen neu. Symcon macht das im Hintergrund, immer nur eine zur Zeit, und meldet eine
     * Ablehnung nicht zurück. Darum wird nachgesehen.
     *
     * @return array was noch nicht fertig ist
     */
    private function sumUp(array $ids, int $tries): array
    {
        $archive = $this->archiveId();
        $left = [];
        foreach ($ids as $id) {
            if ($archive === 0 || !IPS_VariableExists($id) || $this->hasSums($archive, $id)) {
                continue;
            }
            @AC_ReAggregateVariable($archive, $id);
            for ($n = 0; $n < $tries && !$this->hasSums($archive, $id); $n++) {
                IPS_Sleep(100);
            }
            if (!$this->hasSums($archive, $id)) {
                $left[] = $id;
                $tries = 0; //die übrigen kommen nach und nach dran
            }
        }
        return $left;
    }

    /** Gibt es die Tagessumme des ersten Tages? */
    private function hasSums(int $archive, int $id): bool
    {
        $first = $this->archiveRecords($archive)[$id]['FirstTime'] ?? 0;
        if ($first === 0) {
            $this->records = null;
            $first = $this->archiveRecords($archive)[$id]['FirstTime'] ?? 0;
        }
        return $first === 0 || count(@AC_GetAggregatedValues($archive, $id, 1, $first - self::DAY, $first + self::DAY, 1) ?: []) > 0;
    }

    private function openSums(): array
    {
        return array_map('intval', json_decode((string) $this->ReadAttributeString('Sums'), true) ?: []);
    }

    /** Holt nach, was beim Wiederherstellen nicht fertig wurde (Timer, einmal je Minute). */
    private function continueSums(): void
    {
        $open = $this->openSums();
        if (count($open) === 0) {
            return;
        }
        $this->records = null;
        $left = $this->sumUp($open, 0);
        if ($left !== $open) {
            $this->WriteAttributeString('Sums', json_encode($left));
        }
    }
}
