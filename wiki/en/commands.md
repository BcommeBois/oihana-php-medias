# Commands

![Language](https://img.shields.io/badge/language-English-blue)

The commands do on the server what no route does : make a storage, purge the trash, check the files, carry a catalogue.

**One common rule : a command that erases, moves or imports first tells what it would do. It only acts with `--yes`.**

## Declaring them

They are [Symfony Console](https://symfony.com/doc/current/console.html) commands. The application chooses their name and gives them their services :

```php
use oihana\medias\commands\MediasTrashPurgeCommand ;
use oihana\medias\MediaPurger ;

$purge = new MediasTrashPurgeCommand
(
    name      : 'command:medias:trash:purge' ,
    container : $container ,
    init      : [ MediasTrashPurgeCommand::PURGER => MediaPurger::class ] ,
) ;
```

The names of this page are those of the examples of the code. `bin/console.php` is the entry point of the application.

## The list

| Class | Example name | What it does |
|---|---|---|
| `MediasCataloguesCommand` | `command:medias:catalogues` | Make, change, archive, destroy, export the catalogues. Give their rights |
| `MediasStoragesCommand` | `command:medias:storages` | Make the storages, move the files from one to another |
| `MediasPropertiesCommand` | `command:medias:properties` | Install, remove, export the properties |
| `MediasCopiesCommand` | `command:medias:copies` | Make the missing copies, remove those no longer used |
| `MediasTrashPurgeCommand` | `command:medias:trash:purge` | Erase what has run its time : trash, shares, links, received files |
| `MediasDoctorCommand` | `command:medias:doctor` | Compare the records and the files, measure the room |
| `MediasExportCommand` | `command:medias:export` | Write a whole catalogue in an archive |
| `MediasImportCommand` | `command:medias:import` | Bring an archive in |
| `MediasDepositsExamineCommand` | `command:medias:deposits:examine` | Examine the files received by a link |
| `MediasShareEventsForgetCommand` | `command:medias:shares:events:forget` | Erase the old IP addresses of the journal |

## Making a catalogue

```bash
bin/console.php command:medias:catalogues create posters --types 'image/*' --max-bytes 10485760 --max-pixels 40000000 --size thumb:160x160:cover
```

The command makes the catalogue, then its rights. `list` shows the state of each one, and `types` the file types the instance knows.

## Installing an instance

The action `init` makes what is missing, and never touches what exists. It may therefore run at each deployment, in this order :

```bash
bin/console.php command:medias:storages init
```

```bash
bin/console.php command:medias:catalogues init
```

```bash
bin/console.php command:medias:properties init
```

The values come from the options `MediasStoragesCommand::DEFAULT_STORAGE`, `MediasCataloguesCommand::DEFAULT_CATALOGUES` and `MediasPropertiesCommand::DEFAULT_PROPERTIES`.

## The doctor

```bash
bin/console.php command:medias:doctor
```

It reads everything, changes neither a record nor a file, and reports : a record without its file, a file damaged or that nothing claims, a link to a media that is gone, a storage nearly full, a required property left empty, a media or a folder whose path (`ancestors`) or mark of a closed folder (`closedIn`) does not match its place.

| Option | Effect |
|---|---|
| `--verify` | Read each file again and compute its hash. As long as reading the whole disk |
| `--prune` | List what may go : files, copies and links. With `--yes`, remove it |
| `--only`, `--except` | Limit `--prune` to `files`, `copies` or `links` |

A file nothing claims is only removed when it is more than seven days old, by default (`pruneAfterDays`).

With a `MediaRoomAlerter`, each run also adds a measure by catalogue, and by storage whose room is known, to the collection of `MediaHistory`. This is what tells since when a catalogue grows.

| Field | What it tells of a catalogue |
|---|---|
| `usedBytes` | The weight of its files, the trash included |
| `mediaCount` | How many media it holds, out of the trash |
| `trashCount`, `trashBytes` | How many media are in its trash, and their weight |
| `addedCount` | The media that entered since the measure before. It is missing from the first measure, and when the count failed |

A media moved from another catalogue is not counted in `addedCount`. These numbers therefore do not tell how many media were removed.

These measures are then read by day, by week or by month : see [the curve of a catalogue](catalogues.md#the-curve-of-a-catalogue).

## The tasks to schedule

| Command | Advised pace |
|---|---|
| `command:medias:trash:purge --yes` | Every day |
| `command:medias:doctor` | Every day |
| `command:medias:shares:events:forget --yes` | Every day, when the share links are used |
| `command:medias:copies` | Often, when a catalogue makes its copies after the sending (`copies = upload`) |
| `command:medias:deposits:examine` | Every few minutes, when links receive files |

## Carrying a catalogue

```bash
bin/console.php command:medias:export posters posters.zip
```

```bash
bin/console.php command:medias:import posters.zip --yes
```

The archive holds the files, their records and their folders. The trash, the closed folders and the shares are left out. An import that stopped is run again : what is already there stays, and the rest enters.

## The trace of each change

Four commands write what they change in the audit of the application : the catalogues, the properties, the storages and the import. Each trace tells which account of the server ran the command, the action, and the state before and after.

```php
MediasCataloguesCommand::AUDIT_LOGS_MODEL => 'models:audit' , // the model of the audit ; without it, nothing is written
MediasCataloguesCommand::PURGE_AFTER      => 1825 ,           // five years, in days
```

Five changes may take long : importing an archive, moving the files of a storage, throwing a catalogue away, destroying a catalogue, destroying a property. Their trace is written **before** the first change, then completed at the end. Its field `outcome` tells how far the work went :

| `outcome` | Meaning |
|:--|:--|
| `started` | The work started. When the command no longer runs, it was cut |
| `success` | It went to its end. `result` gives the counts |
| `failure` | It stopped before its end. `errorMessage` tells why, when an error stopped it |

An import that refuses a few files goes to its end : its trace says `success`, and `result` counts the refusals.

With `PURGE_AFTER`, a trace carries the date it is removed, `purgeAt`. An ArangoDB TTL index on that field, made by the application, removes it that day. Without this option, or with `0`, a trace is kept for ever.

## See also

- Sources : [`commands/`](../../src/oihana/medias/commands/).
- [Storages](storages.md) · [Folders and trash](folders.md) · [Contents](README.md)
