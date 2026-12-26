# Changelog

## 0.5.6 (Build 15) — 26.12.2026

- Neu: Das Formular verweist auf den Forum-Thread für Rückmeldungen und zeigt künftig an, was sich mit einer Version geändert hat.

## 0.5.5 (Build 14) — 26.12.2026

- Erste Veröffentlichung als Beta.
- „Lizenztext ansehen“ öffnet die Lizenz dieses Moduls.
- Die Anleitung beschreibt genauer, wann Passwortfelder nachgeprüft werden und was im Protokoll steht.

## 0.5.4 (Build 13) — 26.12.2026

- Neu: „Passwortfelder in Formularen suchen“ lässt sich abschalten. Ab Werk ist es eingeschaltet.
- Neu: Die Rückfragen weisen darauf hin, dass Instanzen sich neu verbinden und Werte an das Gerät senden können.
- Neu: Schritte, die aus Speichermangel nur noch angezeigt werden, sind als „nur Anzeige (Speicher voll)“ gekennzeichnet und werden oben im Formular gezählt.
- Neu: Nimmt Symcon eine Änderung nicht an, steht der Grund im Protokoll, ohne Werte aus den Einstellungen.

## 0.5.3 (Build 12) — 26.12.2026

- Neu: Passwortfelder werden auch an den Formularen der installierten Module erkannt, nicht nur am Feldnamen. Schon gespeicherte Schritte werden nachgeprüft.
- Neu: Die Rückfrage im Papierkorb nennt, was nicht zurückkommt, zum Beispiel gelernte Codes, Anmeldungen oder die letzten Archivwerte.
- Neu: Nach dem Wiederherstellen einer Instanz weist das Modul darauf hin, dass sich Adressen mit ihrer ID geändert haben.

## 0.5.2 (Build 11) — 26.12.2026

- Behoben: Darstellungen mit Auswahlliste oder Farbbereichen galten irrtümlich als Zugangsdaten. Solche Schritte ließen sich nach einem Neustart oder Modul-Update nicht mehr zurücknehmen oder wiederherstellen.

## 0.5.1 (Build 10) — 26.12.2026

- Behoben: Eine Farbe, deren Zahl zufällig wie eine alte ID lautet, wurde zum Umhängen angeboten und beim Wiederherstellen ersetzt. Farben bleiben jetzt unverändert.

## 0.5.0 (Build 9) — 25.12.2026

- Neu: Rückgängig, Wiederholen und Umhängen fragen im Formular nach und zeigen vorher, was geändert wird. Der Knopf im Fenster gilt genau für das Gezeigte, auch wenn inzwischen ein neuer Schritt dazugekommen ist.
- Neu: `ZEIT_RedoStep` wiederholt einen bestimmten Schritt.

## 0.4.0 (Build 8) — 25.12.2026

- Neu: Nach dem Wiederherstellen listet der Papierkorb die Stellen auf, die noch eine alte ID verwenden, und hängt die angehakten auf die neue um: Verknüpfungen, Aktionsskripte, Verbindungen, Ereignisse, Instanz-Einstellungen, Skripte und Darstellungen. „Alte IDs suchen“ zeigt die Liste jederzeit wieder.
- Das Umhängen steht im Verlauf. Einstellungen, Skripte, Darstellungen und Ereignis-Aktionen lassen sich zurücknehmen. Eine Verbindung wird dabei wieder getrennt. Bei den anderen Stellen nimmt Symcon das gelöschte Objekt nicht mehr an.
- Behoben: Wurde ein wiederhergestelltes Objekt noch einmal gelöscht und zurückgeholt, war der Weg von der ersten ID zur neuesten verloren.

## 0.3.1 (Build 7) — 25.12.2026

- Neu im Formular: „Wozu dieses Modul?“ und „Über dieses Modul“ mit Lizenz und Kontakt, Erklärungen direkt unter den Feldern.
- Alle Knöpfe melden ihr Ergebnis mit ✅, ⚠️, ⛔ oder ℹ️. Geht ein Schritt nur teilweise zurück, steht dabei, wie viele Änderungen geblieben sind. „Aktualisieren“ zeigt die Uhrzeit.
- Behoben: Hilfsobjekte, die nur Millisekunden lebten, blieben als „angelegt“ im Verlauf stehen.
- Behoben: Der Automatik-Filter vergaß gelöschte Objekte nicht. Vergab Symcon die ID neu, fehlten Änderungen am neuen Objekt im Verlauf.

## 0.3.0 (Build 6) — 25.12.2026

- Papierkorb: Gelöschte Variablen bekommen ihr Archiv zurück, samt Aufzeichnung, Zählertyp, Graph und Summen.

## 0.2.2 — 25.12.2026

- Nach einem Start von Symcon ist der gespeicherte Verlauf sofort zu sehen. Rückgängig und Wiederherstellen sind gesperrt, bis der jetzige Stand eingelesen ist.

## 0.2.1 — 24.12.2026

- Rückfrage vor dem Wiederherstellen nennt den Eintrag und seine Objekte.

## 0.2.0 — 24.12.2026

- Papierkorb: Gelöschte Objekte lassen sich samt Einstellungen neu anlegen.

## 0.1.0 — 24.12.2026

- Verlauf der Änderungen mit Rückgängig und Wiederholen, automatische Änderungen werden weggelassen.
