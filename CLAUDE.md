# DG65-Toolkit Zeitmaschine — Hinweise für die Arbeit an diesem Repository

## Einordnung

- **Marke: DG65-Toolkit**, nicht NRG-Stack. Arbeitet mit jeder Symcon-Installation und setzt kein anderes Modul voraus.
- Klasse und Modulordner `Zeitmaschine`, Präfix `ZEIT`. GUIDs, Präfix, Eigenschaften und Attribute nach der Veröffentlichung nicht mehr umbenennen.
- Quelltexte im Code sind englisch, Deutsch steht in `Zeitmaschine/locale.json`. Deutsch ist fachlich die Referenz.

## Aufbau

| Datei | Inhalt |
|---|---|
| `Zeitmaschine/module.php` | Merkstand, Aufzeichnung, Verlauf, Rückgängig und Wiederholen, Automatik-Filter, Formular |
| `libs/RecycleBin.php` | Papierkorb: Gelöschtes neu anlegen |
| `libs/ArchiveData.php` | Archivdaten auf die neue Variable umziehen |
| `libs/Rewire.php` | Stellen mit alter ID finden und umhängen |
| `libs/SecretFilter.php` | Zugangsdaten erkennen |
| `libs/PasswordFields.php` | Passwortfelder aus den Formularen der Module lernen (nie unter der eigenen Sperre) |
| `.tools/symcon.php`, `.tools/test.php` | nachgebildetes Symcon und Prüfungen |

## Nicht verhandelbar

1. **Fremde Objekte ändert das Modul nur auf Knopfdruck** (oder wenn ein Skript die Funktion aufruft), nie von sich aus und nie in `ApplyChanges()`.
2. **Vor jedem Schreiben prüfen**, ob der jetzige Wert noch der erwartete ist. Sonst bleibt die Stelle, wie sie ist, und die Meldung nennt den Grund.
3. **Zugangsdaten nie anzeigen und nie dauerhaft speichern**, wenn sie erkannt wurden. Texteinstellungen erscheinen nur mit ihrem Namen.
4. **Wiederhergestellte Ereignisse bleiben ausgeschaltet.** Beim Umhängen bleibt ihr Zustand, wie er ist.
5. **Vermutete IDs nie vorab anhaken** (Einstellungen, Skripte, Darstellungen, Ereignis-Aktionen). Die Zahl kann etwas anderes bedeuten.
6. **Jeder Knopf meldet sein Ergebnis** mit ✅, ⚠️, ⛔ oder ℹ️.

## Am echten Symcon gemessen

- Überschreiten die Buffer einer Instanz zusammen 1.024 kB, löscht Symcon alle. Der Merkstand liegt deshalb gepackt in Töpfen, mit festen Grenzen (`LIMIT_…`).
- `RegisterMessage` für sehr viele Meldungen dauert je nach Last Sekunden, daher in Portionen über den Timer `Sync`.
- Beim Neuladen des Moduls laufen alte Verarbeitungen mit leeren Buffern weiter. Die Kennung `Generation` verhindert, dass sie den gespeicherten Verlauf überschreiben. Das Protokoll kann dabei einmal „InstanceInterface is not available“ zeigen, das ist harmlos.
- Hilfsobjekte können mitten im Lesen verschwinden, daher `@IPS_GetObject` und Prüfung auf das Ergebnis.
- Verknüpfung, Auslöser und Aktionsskript nehmen kein gelöschtes Ziel an. Umhängen ist dort nicht rücknehmbar.
- Wird eine übergeordnete Instanz gelöscht, setzt Symcon die Verbindung der Kinder auf 0. Das Modul merkt sich deshalb die alte.
- Archivdaten gelöschter Variablen bleiben unter der alten ID liegen und lassen sich mit `AC_ChangeVariableID` umziehen.

## Vor jedem Push

- `php .tools/test.php` muss ohne Fehler enden.
- Version in `library.json`, `Zeitmaschine/module.php` (`VERSION`), beiden READMEs und `CHANGELOG.md` gleich halten.
- Neue Texte in `locale.json` eintragen und beide READMEs nachziehen.
