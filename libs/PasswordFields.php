<?php

declare(strict_types=1);

/**
 * Lernt aus den Formularen der installierten Module, welche Einstellungen Passwortfelder sind.
 * Der Feldname allein reicht nicht: „InstallCode“ oder „DisarmCode“ verrät er nicht.
 * Gemerkt werden nur Feldnamen, nie das Formular oder ein Wert.
 */
trait ZEIT_PasswordFields
{
    /** Zwischenspeicher für diesen Aufruf, siehe passwordForms() */
    private ?array $forms = null;

    /**
     * Liest je Durchgang einige Formulare, die noch fehlen: je Modul eines, nach einem Update neu. Manche
     * Module zeigen ihre Passwortfelder nur je nach Einstellung, darum auch das jeder geänderten Instanz.
     * Läuft ohne Sperre, weil eine beschäftigte Instanz mit ihrem Formular auf sich warten lässt.
     */
    private function learnPasswordFields(): void
    {
        $this->forms = null;
        $forms = $this->passwordForms();
        $known = $forms;
        $changed = [];
        foreach ($this->steps() as $step) {
            foreach ($step['d'] as $d) {
                if ($d['f'] === 'config') {
                    $changed[$d['o']] = true;
                }
            }
        }

        $new = [];
        $versions = [];
        $count = 0;
        $start = microtime(true);
        foreach (IPS_GetInstanceList() as $id) {
            $instance = @IPS_GetInstance($id);
            //Konfiguratoren und Gerätesuchen durchsuchen beim Öffnen oft das Netz, das soll niemand ungefragt auslösen
            if ($id === $this->InstanceID || !is_array($instance) || in_array($instance['ModuleInfo']['ModuleType'], [4, 5], true)
                || in_array($instance['InstanceStatus'], [101, 103], true)) {
                continue;
            }
            $module = $instance['ModuleInfo']['ModuleID'];
            $versions[$module] ??= $this->moduleVersion($module);
            $form = $forms[$module] ?? ['f' => []];
            if (($form['v'] ?? null) !== $versions[$module]) {
                $form = ['v' => $versions[$module], 'i' => [], 'e' => 0, 'f' => $form['f']];
            }
            $wanted = count($form['i']) === 0 || isset($changed[$id]);
            if (!$wanted || in_array($id, $form['i'], true) || $form['e'] >= self::FORM_TRIES) {
                continue;
            }
            $data = json_decode((string) @IPS_GetConfigurationForm($id), true);
            if (is_array($data)) {
                $form['i'][] = $id;
                $fields = array_diff(ZEIT_SecretFilter::passwordFieldsFromForm($data), $form['f']);
                if (count($fields) > 0) {
                    $form['f'] = array_merge($form['f'], array_values($fields));
                    $new[$module] = true;
                }
            } else {
                $form['e']++;
            }
            $forms[$module] = $form;
            if (++$count >= self::FORMS_AT_ONCE || microtime(true) - $start > self::FORM_SECONDS) {
                break;
            }
        }
        if ($forms === $known || !$this->lock()) {
            return;
        }
        try {
            if ($this->reloaded()) {
                return;
            }
            $this->WriteAttributeString('Forms', json_encode((object) $forms));
            $this->forms = $forms;
            if (count($new) > 0) {
                $this->recheckSteps();
            }
        } finally {
            $this->unlock();
        }
    }

    /** @return array<string,array{v:string,i:int[],e:int,f:string[]}> Modul => Version, gelesene Instanzen, Fehlversuche, Feldnamen */
    private function passwordForms(): array
    {
        return $this->forms ??= json_decode((string) $this->ReadAttributeString('Forms'), true) ?: [];
    }

    private function moduleVersion(string $module): string
    {
        $library = @IPS_GetLibrary((@IPS_GetModule($module) ?: [])['LibraryID'] ?? '') ?: [];
        return ($library['Version'] ?? '') . '/' . ($library['Build'] ?? '');
    }

    /**
     * Passwortfelder des Moduls, zu dem ein Objekt gehört. Ist es nicht mehr zu ermitteln, gelten die aller Module.
     *
     * @return string[]
     */
    private function passwordFields(int $id, string $module = ''): array
    {
        if ($module === '') {
            $module = $this->shadow($id)['module'] ?? '';
        }
        $forms = $this->passwordForms();
        return $module === '' ? array_merge([], ...array_column($forms, 'f')) : ($forms[$module]['f'] ?? []);
    }

    /** Wendet neu gelernte Passwortfelder auf den schon gespeicherten Verlauf an. */
    private function recheckSteps(): void
    {
        $steps = $this->steps();
        $filter = new ZEIT_SecretFilter();
        foreach ($steps as $i => $step) {
            foreach ($step['d'] as $j => $d) {
                if ($d['f'] !== 'config') {
                    continue;
                }
                $fields = $this->passwordFields($d['o']);
                foreach ($d['c'] as $k => $c) {
                    if (in_array($c[0], $fields, true)) {
                        $steps[$i]['d'][$j]['c'][$k] = [$c[0], null, null];
                    }
                }
            }
            if ($step['r'] ?? false) {
                continue;
            }
            foreach ($this->payload($step['i']) as $change) {
                if ($this->hasSecret($filter, $change)) {
                    $steps[$i]['r'] = true;
                    break;
                }
            }
        }
        $this->saveSteps($steps);
    }
}
