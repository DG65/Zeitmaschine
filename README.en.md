🇩🇪 [Deutsche Fassung](README.md)

# DG65-Toolkit Zeitmaschine

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/Module%20Version-0.5.6-blue.svg)](https://github.com/DG65/Zeitmaschine)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.0%2B-blue.svg)](https://www.symcon.de/en/service/documentation/installation/)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-green.svg)](LICENSE)
[![PayPal](https://img.shields.io/badge/PayPal-Donate-00457C.svg)](https://paypal.me/DietmarGureth)

Part of the **DG65-Toolkit** — tools without an energy focus, for every Symcon installation.

Shows what has been changed in Symcon, undoes single steps and creates deleted objects again.

**Status:** beta. Changes are listed in the [CHANGELOG](CHANGELOG.md) (German). Feedback, bugs and wishes are welcome in the [forum thread](https://community.symcon.de/t/beta-modul-dg65-toolkit-zeitmaschine-aenderungen-rueckgaengig-machen-geloeschtes-zurueckholen/145342) (German).

## What the module does

- **History:** every step has a plain name, for example “Hall light (#12345): moved from “Ground floor” to “Upper floor””.
- **Undo and redo:** the last step or any step from the list.
- **100 steps** by default, adjustable from 10 to 300. The history shows up to 500 entries, older ones for display only.
- **Automatic changes** made by modules and scripts are detected and left out.

| Change | Can be undone? |
|---|---|
| Name, location in the object tree, description, position, visibility, usability, icon | yes |
| Link target | yes |
| Instance settings | yes, only the changed properties; the instance is applied again |
| Script texts | yes |
| Deleted objects | through the recycle bin |
| Created objects | display only |
| Changes to events, profiles, presentations, archive settings | no, not recorded |
| Switching and variable values (light on/off) | no, not recorded |

## Installation

Symcon 9.0 or later is required.

1. Search the Module Store for the exact name `DG65-Toolkit Zeitmaschine` and install it. The store shows a beta only for the exact name.
2. Create an instance “DG65-Toolkit Zeitmaschine”. One is enough for the whole installation.
3. Wait a moment until the form says how many objects are being watched. Recording starts then.

There is nothing you have to set up. If you like, you can change the number of steps, exclude objects including everything below them and switch off the search for password fields.

## Recycle bin

Objects deleted together are one entry and come back together. If a great deal is deleted at once, it is spread over several entries.

| Object | What comes back |
|---|---|
| Category, link | everything |
| Instance | settings and connection; it starts working right away. The module creates its status variables itself; name, location, icon and custom profile come from the recycle bin. **Not:** what the module has stored internally, such as learned codes, calibrations or sign-ins. Symcon does not make this available to other modules |
| Variable | type, custom profile, custom presentation and action. With an archive also all recorded values, recording, meter type, graph and the last value. **Not:** the value of a variable without an archive |
| Script | text and type |
| Event | trigger, cycle or weekly schedule, conditions and action. It stays switched off until you have checked it |
| Media object | nothing, because Symcon deletes the file |

- **Confirmation:** before anything is created, a window shows which entry with which objects will be restored and what will not come back.
- **New IDs:** Symcon always assigns new IDs. Within the restored objects the old ones are replaced, in settings, scripts, links and events. Colors and fields with “Port” in their name are left alone, because the number may look like an ID by chance. Nothing else is changed without your consent, see the next section.
- **Addresses with an ID:** if an address contains the ID of an instance (such as `/hook/…`), it changes when the instance is restored. Enter it again wherever you use it, for example in IPSView or Apple Home.
- **Whatever fails stays in the recycle bin**, for example if a module is missing. It can be restored once the module is installed.
- **Already back:** if a module has created a deleted status variable again by itself, that variable stays unchanged.
- **Archive:** Symcon keeps the archive data of deleted variables under the old ID. The recycle bin assigns them to the new variable and has the daily and monthly totals of meters recalculated. This does not work if the archive data themselves were deleted or recording had been running for less than about a minute. Values from the last seconds before the deletion can also be missing. If a variable that already exists again has an archive of its own, both stay unchanged. Values between deletion and restoring are missing.
- **Stored evaluations:** modules that store their own daily values (EMS or the dashboard, for example) do not notice a restored archive by themselves. In EMS, “Bilanz neu berechnen” brings the balance up to date.
- **Delay:** changes to events, connections, profiles, presentations and archive settings reach the recycle bin after about 20 minutes at the latest.
- **Not in the recycle bin:** objects deleted within ten minutes of being created, and everything from before the module was switched on.

## Switching to the new ID

After restoring, the recycle bin panel lists the places that still use an old ID. “Find old IDs” shows the list again at any time. Only what is ticked is changed, and only when you press “Switch ticked places” and confirm.

| Place | Ticked by default? | Can be undone? |
|---|---|---|
| Link target, action script of a variable, trigger and conditions of an event | yes | no, because Symcon does not accept a deleted object here |
| Connection to the parent instance | yes | the instance is disconnected again, as it was after the deletion |
| Instance settings, scripts, presentations, actions of an event | no, the number could mean something else | yes |

- Instances and active events work with the new object right away.
- If a place has changed since it was listed, it stays as it is.
- Colors and fields with “Port” in their name are never switched. In instance settings the module mentions them if the number looks like an old ID.
- In an enumeration presentation only the list of options changes. The stored value of the variable stays as it is.
- **Not found:** IPSView, charts and other media files.

## Good to know

- **Confirmation before every change:** in the form, undo, redo, restore and switching first show what will be changed. Only the button in the window carries it out. When called from scripts, the functions work without a confirmation. If a new step is added in the meantime, the selection stays on the same row and then points to a different step, so check the number and content in the window before confirming.
- **Devices may receive values:** the module never sends switching commands. But if you undo settings of an instance, restore an instance or switch places in it, the instance applies the settings right away. Depending on the module, it reconnects and sends values to the device.
- **Nothing is overwritten:** if something has been changed again after the step, it stays as it is and the module says so.
- **What belongs together is one step:** several objects moved at once, or whatever a module adjusts itself when it is applied.
- **Detecting automatic changes:** Symcon does not say who made a change. If the same object changes several times a day in the same way (visibility, usability, icon, description 3 times, name and position 5 times, settings 30 times) or at a steady pace, this counts as automatic. Until then single entries may appear briefly; they are removed afterwards. Moving, scripts and links are never filtered out. After seven days without a change the filter forgets an object.
- **Access data:** text settings appear only by name, never with their value. Steps with recognized access data are kept in memory only and cannot be undone after a restart or an update of the module. Recognized are password fields from the forms of the installed modules as well as suspicious field names and patterns. For this, the module gradually opens one form per module in the background, again after an update or when settings are changed, and remembers only the field names. If it finds a new password field, it rechecks the saved history. Some modules query their device when their form is opened. “Find password fields in module forms” switches this off; then only field names, patterns and what has already been learned count. It does not open the forms of configurators and discovery instances, because these may search the network. A password in an ordinary text field with an inconspicuous name is not shown, but may be part of the saved history, just as Symcon itself stores it in its settings.
- **Restart:** the rest of the history is kept and is visible right away. Recording, undoing and restoring begin once Symcon has started and the current state has been read. This can take a few minutes on large installations. Changes made during that time are not in the history.
- **Large installations:** Symcon gives an instance 1,024 kB of memory. If that is not enough, the oldest steps become display only first, then additional data for the recycle bin, settings and script texts are dropped. The form says so and shows how many steps are only displayed. How many objects fit depends mainly on the size of the settings and scripts. In the simulation, 20,000 objects with small settings were fully possible; with extensive settings, settings and additional data were dropped. With 40,000 objects the module stops working and says so.
- **Rejected changes:** if Symcon does not accept something while undoing or redoing, or the settings of an instance while restoring, the reason is in the log where known. Values from settings are replaced with `***` there, and file paths may be masked as well.
- **Not a replacement for a backup.**

## Functions

| Function | Purpose |
|---|---|
| `ZEIT_Undo(int $InstanceID)` | undo the last step |
| `ZEIT_Redo(int $InstanceID)` | redo the step undone last |
| `ZEIT_UndoStep(int $InstanceID, int $StepID)` | undo a certain step |
| `ZEIT_RedoStep(int $InstanceID, int $StepID)` | redo a certain step |
| `ZEIT_AskUndo`, `ZEIT_AskUndoStep`, `ZEIT_AskRedo`, `ZEIT_AskRestore`, `ZEIT_AskRewire` | for the form only: open the confirmation |
| `ZEIT_Restore(int $InstanceID, int $StepID)` | restore an entry from the recycle bin |
| `ZEIT_FindOldIDs(int $InstanceID)` | list places that still use an old ID (shown in the form) |
| `ZEIT_Rewire(int $InstanceID, string $Places)` | for the form only: switch the ticked places |
| `ZEIT_GetHistory(int $InstanceID)` | history as JSON, latest first |
| `ZEIT_ClearHistory(int $InstanceID)` | clear history and recycle bin |
| `ZEIT_ResetFilter(int $InstanceID)` | forget the automatic changes detected so far |

Undo, redo, restore and clear return a text to be read (✅ done, ⚠️ partly done or not possible right now, ⛔ nothing changed, ℹ️ nothing to do). Scripts should not evaluate it.

## License and donations

PolyForm Noncommercial 1.0.0: free for private and non-commercial use; commercial use requires a separate license, see [LICENSE](LICENSE). Donations are welcome and voluntary: [paypal.me/DietmarGureth](https://paypal.me/DietmarGureth).

## Tests

`php .tools/test.php`
