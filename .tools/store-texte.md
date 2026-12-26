# Store-Texte (Bundle eu.dg.zeitmaschine)

Entwurf für die erste Beta. Kategorien: Komfort (3) und Informationen (5).

## de — Name
DG65-Toolkit Zeitmaschine

## en — Name
DG65-Toolkit Zeitmaschine

## de — Beschreibung
Die Zeitmaschine zeigt im Klartext, was in deinem Symcon geändert wurde, macht einzelne Schritte rückgängig und holt Gelöschtes aus einem Papierkorb zurück. Ein falscher Klick, ein versehentlich verschobener Zweig oder eine gelöschte Variable ist damit kein Grund mehr, eine komplette Sicherung zurückzuspielen.

• Verlauf: Jeder Schritt hat einen verständlichen Namen, zum Beispiel „Licht Flur: verschoben von Erdgeschoss nach Obergeschoss“.
• Rückgängig und Wiederholen: der letzte Schritt oder ein beliebiger aus der Liste. Das geht mit Name, Ort, Beschreibung, Position, Sichtbarkeit, Symbol, Verknüpfungen, Instanz-Einstellungen und Skripttexten. Ab Werk sind es 100 Schritte.
• Papierkorb: Kategorien, Variablen, Instanzen, Skripte, Ereignisse und Verknüpfungen lassen sich neu anlegen, Variablen mit Archiv samt ihren aufgezeichneten Werten. Ereignisse bleiben ausgeschaltet, bis du sie geprüft hast.
• Neue IDs: Symcon vergibt beim Wiederherstellen neue IDs. Das Modul listet die Stellen auf, die noch die alte verwenden, und hängt die angehakten um.
• Automatische Änderungen von Modulen und Skripten werden erkannt und weggelassen.

Fremde Objekte ändert das Modul nur, wenn du es mit einem Knopf auslöst, und zeigt dir vorher, was geschieht. Wurde etwas inzwischen anders geändert, bleibt es unverändert.

Nicht aufgezeichnet werden Schaltungen und Variablenwerte. Medienobjekte, die Werte von Variablen ohne Archiv und was ein Modul intern gespeichert hat, etwa gelernte Codes oder Anmeldungen, lassen sich nicht zurückholen. Aufgezeichnet wird erst ab dem Anlegen der Instanz. Die Zeitmaschine ersetzt keine Datensicherung.

Das Modul folgt der Sprache deines Symcon (Deutsch oder Englisch).

Lizenz: PolyForm Noncommercial 1.0.0. Die private Nutzung ist frei, gewerbliche Nutzung braucht eine gesonderte Lizenz.

## en — Description
Zeitmaschine (German for time machine) shows in plain words what has been changed in your Symcon, undoes single steps and brings deleted objects back from a recycle bin. A wrong click, an accidentally moved branch or a deleted variable is no longer a reason to restore a complete backup.

• History: every step has a readable name, for example "Hall light: moved from Ground floor to Upper floor".
• Undo and redo: the last step or any step from the list. This covers name, location, description, position, visibility, icon, links, instance settings and script texts. The default is 100 steps.
• Recycle bin: categories, variables, instances, scripts, events and links can be created again, variables with an archive including their recorded values. Events stay switched off until you have checked them.
• New IDs: Symcon assigns new IDs when objects are restored. The module lists the places that still use the old one and switches those you tick.
• Automatic changes made by modules and scripts are recognized and left out.

The module changes other objects only when you trigger it with a button, and shows you beforehand what will happen. If something has been changed differently in the meantime, it stays as it is.

Switched devices and variable values are not recorded. Media objects, the values of variables without an archive and what a module has stored internally, such as learned codes or sign-ins, cannot be brought back. Recording starts when the instance is created. Zeitmaschine does not replace a backup.

The module follows the language of your Symcon (English or German).

License: PolyForm Noncommercial 1.0.0. Private use is free, commercial use requires a separate license.

## de — Versionsinformation (0.5.5)
Erste Beta-Veröffentlichung
- Neu: Verlauf der Änderungen im Klartext, mit Rückgängig und Wiederholen
- Neu: Papierkorb für gelöschte Objekte, Variablen samt Archiv
- Neu: Stellen mit alter ID finden und auf die neue umhängen
- Neu: Automatische Änderungen werden erkannt und weggelassen
- Hinweis: Bisher nur mit Symcon 10.0 geprüft

## en — Release notes (0.5.5)
First beta release
- New: history of changes in plain words, with undo and redo
- New: recycle bin for deleted objects, variables including their archive
- New: find places with an old ID and switch them to the new one
- New: automatic changes are recognized and left out
- Note: tested with Symcon 10.0 only so far

## Dokumentation (de und en)
https://github.com/DG65/Zeitmaschine/blob/main/README.md
