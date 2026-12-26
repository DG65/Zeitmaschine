# DG65-Toolkit Zeitmaschine

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Modul Version](https://img.shields.io/badge/Modul%20Version-0.5.6-blue.svg)](https://github.com/DG65/Zeitmaschine)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.0%2B-blue.svg)](https://www.symcon.de/de/service/dokumentation/installation/)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-green.svg)](LICENSE)
[![PayPal](https://img.shields.io/badge/PayPal-Spenden-00457C.svg)](https://paypal.me/DietmarGureth)

🇬🇧 [English version](README.en.md)

Teil des **DG65-Toolkit** — Werkzeuge ohne Energiebezug, für jede Symcon-Installation.

Zeigt, was in Symcon geändert wurde, macht einzelne Schritte rückgängig und legt Gelöschtes neu an.

**Stand:** Beta. Änderungen stehen im [CHANGELOG](CHANGELOG.md). Rückmeldungen, Fehler und Wünsche gern im [Forum-Thread](https://community.symcon.de/t/beta-modul-dg65-toolkit-zeitmaschine-aenderungen-rueckgaengig-machen-geloeschtes-zurueckholen/145342).

## Was das Modul kann

- **Verlauf:** Jeder Schritt hat einen Namen im Klartext, zum Beispiel „Licht Flur (#12345): verschoben von „Erdgeschoss“ nach „Obergeschoss““.
- **Rückgängig und Wiederholen:** der letzte Schritt oder ein beliebiger Schritt aus der Liste.
- **100 Schritte** ab Werk, einstellbar von 10 bis 300. Der Verlauf zeigt bis zu 500 Einträge, ältere nur zur Anzeige.
- **Automatische Änderungen** von Modulen und Skripten werden erkannt und weggelassen.

| Änderung | Rückgängig? |
|---|---|
| Name, Ort im Objektbaum, Beschreibung, Position, Sichtbarkeit, Bedienbarkeit, Symbol | ja |
| Ziel einer Verknüpfung | ja |
| Instanz-Einstellungen | ja, nur die geänderten Eigenschaften, die Instanz wird neu übernommen |
| Skripttexte | ja |
| Gelöschte Objekte | über den Papierkorb |
| Angelegte Objekte | nur Anzeige |
| Änderungen an Ereignissen, Profilen, Darstellungen, Archiv-Einstellungen | nein, werden nicht aufgezeichnet |
| Schaltungen und Variablenwerte (Licht ein/aus) | nein, werden nicht aufgezeichnet |

## Installation

Voraussetzung ist Symcon ab Version 9.0.

1. Im Module Store nach dem genauen Namen `DG65-Toolkit Zeitmaschine` suchen und installieren. Eine Beta zeigt der Store nur bei genauem Namen an.
2. Eine Instanz „DG65-Toolkit Zeitmaschine“ anlegen, eine einzige genügt für die ganze Installation.
3. Kurz warten, bis im Formular steht, wie viele Objekte beobachtet werden. Ab dann wird aufgezeichnet.

Einzustellen ist nichts. Auf Wunsch lassen sich die Zahl der Schritte ändern, Objekte samt allem darunter ausnehmen und die Suche nach Passwortfeldern abschalten.

## Papierkorb

Zusammen Gelöschtes ist ein Eintrag und kommt zusammen zurück. Wird sehr viel auf einmal gelöscht, verteilt es sich auf mehrere Einträge.

| Objekt | Was zurückkommt |
|---|---|
| Kategorie, Verknüpfung | alles |
| Instanz | Einstellungen und Verbindung, sie arbeitet sofort wieder. Statusvariablen legt das Modul selbst an, Name, Ort, Symbol und eigenes Profil kommen aus dem Papierkorb. **Nicht:** was das Modul intern gespeichert hat, zum Beispiel gelernte Codes, Kalibrierungen oder Anmeldungen. Symcon gibt das anderen Modulen nicht heraus |
| Variable | Typ, eigenes Profil, eigene Darstellung und Aktion. Mit Archiv auch alle aufgezeichneten Werte, Aufzeichnung, Zählertyp, Graph und der letzte Wert. **Nicht:** der Wert einer Variable ohne Archiv |
| Skript | Text und Art |
| Ereignis | Auslöser, Zyklus oder Wochenplan, Bedingungen und Aktion. Es bleibt ausgeschaltet, bis du es geprüft hast |
| Medienobjekt | nichts, weil Symcon die Datei löscht |

- **Rückfrage:** Vor dem Anlegen zeigt ein Fenster, welcher Eintrag mit welchen Objekten wiederhergestellt wird und was davon nicht zurückkommt.
- **Neue IDs:** Symcon vergibt immer neue IDs. Innerhalb des Wiederhergestellten werden die alten ersetzt, in Einstellungen, Skripten, Verknüpfungen und Ereignissen. Farben und Felder mit „Port“ im Namen bleiben unangetastet, weil die Zahl zufällig wie eine ID aussehen kann. Ohne deine Zustimmung wird sonst nichts geändert, siehe nächster Abschnitt.
- **Adressen mit ID:** Enthält eine Adresse die ID einer Instanz (etwa `/hook/…`), ändert sie sich beim Wiederherstellen. Trage sie dort neu ein, wo du sie verwendest, zum Beispiel in IPSView oder Apple Home.
- **Was nicht klappt, bleibt im Papierkorb**, zum Beispiel wenn ein Modul fehlt. Nach dem Installieren lässt es sich nachholen.
- **Schon wieder da:** Hat ein Modul eine gelöschte Statusvariable selbst neu angelegt, bleibt diese unverändert.
- **Archiv:** Symcon behält die Archivdaten gelöschter Variablen unter der alten ID. Der Papierkorb ordnet sie der neuen Variable zu, bei Zählern lässt er die Tages- und Monatssummen neu berechnen. Das klappt nicht, wenn die Archivdaten selbst gelöscht wurden oder die Aufzeichnung erst seit weniger als etwa einer Minute lief. Auch die Werte der letzten Sekunden vor dem Löschen können fehlen. Hat eine schon wieder vorhandene Variable ein eigenes Archiv, bleiben beide unverändert. Zwischen Löschen und Wiederherstellen fehlen die Werte.
- **Gespeicherte Auswertungen:** Module, die Tageswerte selbst speichern (etwa EMS oder das Dashboard), bemerken ein wiederhergestelltes Archiv nicht von allein. Im EMS bringt „Bilanz neu berechnen“ die Bilanz auf Stand.
- **Verzögerung:** Änderungen an Ereignissen, Verbindungen, Profilen, Darstellungen und Archiv-Einstellungen kennt der Papierkorb nach spätestens etwa 20 Minuten.
- **Nicht im Papierkorb:** was binnen zehn Minuten nach dem Anlegen wieder gelöscht wurde, und alles vor dem Einschalten des Moduls.

## Auf die neue ID umhängen

Nach dem Wiederherstellen listet der Bereich „Papierkorb“ die Stellen auf, die noch eine alte ID verwenden. „Alte IDs suchen“ zeigt die Liste jederzeit wieder. Geändert wird nur, was angehakt ist, und erst, wenn du „Markierte Stellen umhängen“ drückst und die Rückfrage bestätigst.

| Stelle | Vorab angehakt? | Rückgängig? |
|---|---|---|
| Ziel einer Verknüpfung, Aktionsskript einer Variable, Auslöser und Bedingungen eines Ereignisses | ja | nein, weil Symcon hier kein gelöschtes Objekt annimmt |
| Verbindung zur übergeordneten Instanz | ja | die Instanz ist danach wieder getrennt, so wie nach dem Löschen |
| Instanz-Einstellungen, Skripte, Darstellungen, Aktionen eines Ereignisses | nein, die Zahl könnte etwas anderes bedeuten | ja |

- Instanzen und eingeschaltete Ereignisse arbeiten sofort mit dem neuen Objekt.
- Hat sich eine Stelle seit der Anzeige geändert, bleibt sie, wie sie ist.
- Farben und Felder mit „Port“ im Namen werden nie umgehängt. In Instanz-Einstellungen nennt das Modul sie, wenn die Zahl wie eine alte ID lautet.
- In einer Auswahl-Darstellung ändert sich nur die Auswahlliste. Der gespeicherte Wert der Variable bleibt, wie er ist.
- **Nicht gefunden** werden IPSView, Diagramme und andere Mediendateien.

## Gut zu wissen

- **Rückfrage vor jeder Änderung:** Rückgängig, Wiederholen, Wiederherstellen und Umhängen zeigen im Formular zuerst, was geändert wird. Erst der Knopf im Fenster führt es aus. Aus Skripten aufgerufen arbeiten die Funktionen ohne Rückfrage. Kommt währenddessen ein neuer Schritt dazu, bleibt die Markierung auf derselben Zeile und steht dann auf einem anderen Schritt, also vor dem Bestätigen Nummer und Inhalt im Fenster ansehen.
- **Geräte können Werte bekommen:** Schaltbefehle sendet das Modul nie. Nimmst du aber Einstellungen einer Instanz zurück, stellst eine Instanz wieder her oder hängst Stellen in ihr um, übernimmt sie die Einstellungen sofort. Je nach Modul verbindet sie sich dabei neu und sendet Werte an das Gerät.
- **Nichts wird überschrieben:** Wurde etwas nach dem Schritt noch einmal anders geändert, bleibt es, wie es ist, und das Modul sagt es.
- **Zusammengehöriges ist ein Schritt:** mehrere auf einmal verschobene Objekte, oder was ein Modul beim Übernehmen selbst nachzieht.
- **Automatik-Erkennung:** Symcon nennt keinen Verursacher. Ändert sich dasselbe Objekt an einem Tag mehrfach auf dieselbe Art (Sichtbarkeit, Bedienbarkeit, Symbol, Beschreibung 3-mal, Name und Position 5-mal, Einstellungen 30-mal) oder in gleichmäßigem Takt, gilt das als automatisch. Bis dahin können einzelne Einträge kurz auftauchen, danach werden sie entfernt. Verschieben, Skripte und Verknüpfungen werden nie ausgefiltert. Nach sieben Tagen ohne Änderung vergisst der Filter ein Objekt.
- **Zugangsdaten:** Texteinstellungen erscheinen nur mit ihrem Namen, nie mit dem Wert. Schritte mit erkannten Zugangsdaten liegen nur im Arbeitsspeicher und sind nach einem Neustart oder einem Update des Moduls nicht mehr rückgängig zu machen. Erkannt werden Passwortfelder aus den Formularen der installierten Module sowie verdächtige Feldnamen und Muster. Dafür öffnet das Modul im Hintergrund nach und nach je Modul ein Formular, erneut nach einem Update oder wenn Einstellungen geändert werden, und merkt sich nur die Feldnamen. Findet es ein neues Passwortfeld, prüft es den gespeicherten Verlauf nach. Manche Module fragen beim Öffnen ihres Formulars ihr Gerät ab. „Passwortfelder in Formularen suchen“ schaltet das ab, dann zählen nur noch Feldnamen, Muster und schon Gelerntes. Formulare von Konfiguratoren und Gerätesuchen öffnet es nicht, weil sie das Netz durchsuchen können. Ein Kennwort in einem gewöhnlichen Textfeld mit unauffälligem Namen wird nicht angezeigt, kann aber im gespeicherten Verlauf stehen, so wie Symcon selbst es in seinen Einstellungen speichert.
- **Neustart:** Der übrige Verlauf bleibt erhalten und ist sofort zu sehen. Aufzeichnung, Rückgängig und Wiederherstellen beginnen, sobald Symcon hochgefahren und der Stand eingelesen ist. Das kann auf großen Anlagen einige Minuten dauern. Was in dieser Zeit geändert wird, steht nicht im Verlauf.
- **Große Anlagen:** Symcon gibt einer Instanz 1.024 kB Arbeitsspeicher. Reicht das nicht, werden zuerst die ältesten Schritte zur reinen Anzeige, danach entfallen Zusatzdaten für den Papierkorb, Einstellungen und Skripttexte. Das Formular sagt, wenn etwas entfällt, und wie viele Schritte nur noch angezeigt werden. Wie viele Objekte passen, hängt vor allem vom Umfang der Einstellungen und Skripte ab. Im Nachbau waren 20.000 Objekte mit kleinen Einstellungen vollständig möglich, mit umfangreichen entfielen Einstellungen und Zusatzdaten. Bei 40.000 Objekten arbeitet das Modul nicht mehr und meldet das.
- **Abgelehnte Änderungen:** Nimmt Symcon beim Zurücknehmen oder Wiederholen etwas nicht an oder beim Wiederherstellen die Einstellungen einer Instanz, steht der Grund im Protokoll, soweit bekannt. Werte aus Einstellungen sind dort durch `***` ersetzt, auch Dateipfade können unkenntlich sein.
- **Kein Ersatz für eine Datensicherung.**

## Funktionen

| Funktion | Zweck |
|---|---|
| `ZEIT_Undo(int $InstanzID)` | letzten Schritt rückgängig machen |
| `ZEIT_Redo(int $InstanzID)` | zuletzt zurückgenommenen Schritt wiederholen |
| `ZEIT_UndoStep(int $InstanzID, int $StepID)` | einen bestimmten Schritt rückgängig machen |
| `ZEIT_RedoStep(int $InstanzID, int $StepID)` | einen bestimmten Schritt wiederholen |
| `ZEIT_AskUndo`, `ZEIT_AskUndoStep`, `ZEIT_AskRedo`, `ZEIT_AskRestore`, `ZEIT_AskRewire` | nur fürs Formular: öffnen die Rückfrage |
| `ZEIT_Restore(int $InstanzID, int $StepID)` | einen Eintrag aus dem Papierkorb wiederherstellen |
| `ZEIT_FindOldIDs(int $InstanzID)` | Stellen auflisten, die noch eine alte ID verwenden (Anzeige im Formular) |
| `ZEIT_Rewire(int $InstanzID, string $Places)` | nur fürs Formular: angehakte Stellen umhängen |
| `ZEIT_GetHistory(int $InstanzID)` | Verlauf als JSON, neueste zuerst |
| `ZEIT_ClearHistory(int $InstanzID)` | Verlauf und Papierkorb leeren |
| `ZEIT_ResetFilter(int $InstanzID)` | erkannte automatische Änderungen vergessen |

Die Rückgabe von Rückgängig, Wiederholen, Wiederherstellen und Leeren ist ein Text zum Lesen (✅ geklappt, ⚠️ teilweise oder gerade nicht möglich, ⛔ nichts geändert, ℹ️ nichts zu tun). Skripte sollten ihn nicht auswerten.

## Lizenz und Spenden

PolyForm Noncommercial 1.0.0: privat und nicht-kommerziell frei nutzbar, gewerbliche Nutzung braucht eine gesonderte Lizenz, siehe [LICENSE](LICENSE). Spenden sind willkommen und freiwillig: [paypal.me/DietmarGureth](https://paypal.me/DietmarGureth).

## Prüfungen

`php .tools/test.php`
