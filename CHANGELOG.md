# Oihana PHP Medias - Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/) and this project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- 2026-12-30 — The media a text shows may be linked to its page : `MediaAttacher::assertLinkable()` checks a list of media before the
  page is written, `sync()` sets the links after. Until then a list was checked only while it was written, too late to refuse the page.
  - It writes nothing. The refusal names the media in its detail `media`.
  - Only the media the list adds are checked : a page one of whose media went to the trash may still be corrected.
- 2026-12-30 — A type of resource may keep some of its resources from a caller : `MediaResource::GUARD` names a `MediaResourceGuard`,
  which tells those he may not know. Whoever saw an icon could read the key of every record that uses it, even one kept from him, and a
  key may tell a lot.
  - The link stays, for the media is used ; `_from`, `resource.id` and `resource.name` are null.
  - It holds for where a media is used, for the media a property no longer takes, and for the links that refuse a move.
  - A type without a guard changes nothing. A guard that is missing, or fails, closes the answer.
- 2026-12-30 — The records that show a media, or show none, may be found : a filter by property, `true` or `false`, and its count.
  To add the logos that are missing, one had to go through the list of the shops page by page.
  - `mediaHeldCondition()` writes the condition of the filter, `mediaHeldExpression()` the value a facet counts. An application
    declares them in the model of its records, with the collection of its links and the name of the property.
  - A media of the trash or of a closed folder does not count : the record does not show it.
  - The filter does not look at the catalogues the caller reads : it is for a property whose catalogue is read by everyone who reads
    the records.
- 2026-12-29 — The measures of a catalogue and of a storage may be read, by day, by week or by month. They were kept every day, and
  nothing gave them : an interface could tell what a catalogue weighs, never since when.
  - `MediaCataloguesController::history()` and `MediaStoragesController::history()` answer `GET …/{id}/history`, with `by`, `since`
    and `until`. Each period has its last measure, and the sum of the media added ; one without a measure is missing.
  - The option `JOURNAL` of the controllers names the `MediaHistory`, `ControllerParam::TIMEZONE` the timezone the days are cut in.
    Without the journal, the routes answer `404`.
  - The history of a catalogue is read with the capability `manage.<key>`. The map `can` of a catalogue and of a storage has one
    more key, `history`.
  - The measures older than the catalogue are never read : they are those of another one, destroyed, that had the same key.
- 2026-12-29 — Every catalogue is measured by the daily diagnosis, and no longer those with a limit only. Nothing told since when
  a catalogue grows : the diagnosis counted them all, then kept the measure of those that have a `maxTotalBytes`.
  - The measure of a catalogue tells more, under the names of its resource : `mediaCount`, `trashCount` and `trashBytes`, beside
    `usedBytes`. An archived catalogue is measured too, its files still take room.
  - `addedCount` tells the media that entered since the measure before, whatever the days between the two. It is missing from the
    first measure, and when it cannot be counted. A media moved from another catalogue is not counted.
  - A measure carries the time of its count (`MediaDiagnosis::$countedAt`), and no longer that of its writing.
  - A catalogue without a limit sends no email, as before.
- 2026-12-28 — The antivirus may examine the files sent by someone who has an account, and no longer those of the share links only.
  A colleague who puts in the library a table received by mail does not know what it carries.
  - `MediaFileExaminer` is given to `MediaRecorder`, `MediaSubtitler` and `MediaMover` (`examiner`). Without it, nothing changes.
  - An infected file is refused : `422`, `infected`. When the antivirus does not answer, the file is refused for now : `503`,
    `scannerUnavailable`. A file it could not read whole, as a document with a password, enters, and the log says so.
  - The security of a catalogue has one more key, `scan`, `true` by default : `false` leaves its files alone. A media that goes
    from such a catalogue to another is examined on the way, with its subtitles. A file of a share link is always examined.
  - `MediaRecorder::record()` takes `examined`, for a caller that had the file examined already. What an archive tells of where a
    file comes from does not count.
- 2026-12-28 — The media no record shows may be found : the filter `used`, `true` or `false`, and its count. A logo stays in
  its catalogue when its shop is gone ; until then, one had to open each media to know which ones still serve.
  - `mediaUsedCondition()` writes the condition of the filter, `mediaUsedExpression()` the value a facet counts. An application
    declares them in the model of its media, with the collection of its links.
  - The rule is the one that refuses to throw away a media that is used (`409`, `used`) : a link whose record is gone is no use.
- 2026-12-28 — A catalogue may keep an image in another type than the one received : a PNG sent as a logo is kept as a WebP. Its
  rule `conversions` lists them, each a `MediaConversion` — the type received (`from`), the type kept (`to`), and how :
  `lossless`, or a `quality`. None by default : a catalogue without it changes nothing.
  - Every way in converts : a sending, a file received by a link, an import. The record tells the file kept — its type, its
    weight, its hash, and the extension of its name — ; the file received is not kept.
  - The types converted may be sent, without being in `mimeTypes` : `Catalogue::received()` and `receives()` tell them, as do the
    rule of a property and a link that takes files. `Catalogue::conversion()` tells what becomes of a type.
  - The routes of the catalogues and of the shares serve `conversions`, always a list ; `command:medias:catalogues` writes it
    (`--convert image/png=image/webp:lossless`).
  - An import run again knows an image it converted.
- 2026-12-28 — The media of a record may be read apart from it, as those of the records it holds : the path `MediaRelation::ITSELF`
  of `MediaRelation::HELD` is the record itself. A list of shops shows their logos with one more reading, and the model of the
  shops names no relation of a media.
- 2026-12-27 — The media library, until then a part of `oihana/php-api` (`oihana\api\medias`), as a library of its own :
  - `oihana\medias` : the catalogues and their rights, the storages, the way in and the way out of a file, the copies of an
    image, the folders, the trash, the shares, the public links and the file drops, the media of a record and their
    properties, the subtitles, the export and the import, the doctors ;
  - `oihana\medias\controllers` : the controllers of the routes, and the traits a controller of an application uses ;
  - `oihana\medias\commands` : the console commands ;
  - `oihana\medias\embeds` : the services whose videos and sounds may be embedded ;
  - `oihana\medias\enums` : the options, the properties and the reasons of a refusal ;
  - `oihana\medias\helpers` : the functions, one by file ;
  - `oihana\medias\interfaces` : what the application brings — `MediaMailer`, `MediaDeferrer`, `MediaCaller`.

  Coming from `oihana/php-api`, a class keeps its name : `oihana\api\medias\…` becomes `oihana\medias\…`, and
  `oihana\api\commands\medias\…` becomes `oihana\medias\commands\…`.
- 2026-12-27 — The photo of a person has their name in its catalogue, the given one then the family one, instead of none :
  `MediaPortraits` takes the model of the persons (`persons`, optional). The name is the one of the person when the photo is
  sent. Without the model, or for a person without a name, a photo has no name, as before. The function `mediaPersonName()`
  names a person.
- 2026-12-27 — A wiki, in English and in French : getting started, catalogues, storages, folders and trash, shares, links,
  properties, security and rights, commands, tests. `composer wiki:links` checks its links and their anchors, and the CI runs
  it.
- 2026-12-27 — A record may show the photo of a person it is linked to : the record of a colleague, with the photo of their
  account. The application tells whose photo each record shows, with the interface `MediaPortraitOwners`, given to
  `MediaPortraits::show()` or to a controller (`MediaRelation::PORTRAIT_OWNERS`). The photo is read, never copied.
  `MediaDocumentsController` shows the photo of the persons too (`MediaRelation::PORTRAITS`). Without these options, nothing
  changes.

### Changed

- 2026-12-28 — The traces the commands leave in the audit may have an end : with the option `purgeAfter`, a number of days, each
  carries the date it is removed (`purgeAt`), as those of the routes do. It is an option of the commands of the catalogues, of
  the properties, of the storages and of the import. Without it, or with `0`, a trace is kept for ever, as before.
- 2026-12-27 — A browser keeps an image that has no copies, as it keeps a copy : a drawing (SVG), or an image of a catalogue
  without sizes. Its `contentUrl` carries its version (`?v=…`), and `GET /medias/{id}/content` with the right one answers
  `private, max-age=31536000, immutable`. Until then a page of icons asked for each of them again at every visit. A wrong or
  missing version still gives the file, with `no-cache` ; a document, a video, a sound and the original of an image that has
  copies do not change, nor does the address without a token of a published media. An application that adds something to a
  `contentUrl` must know that it may already have a query. The function `mediaIsShownByItself()` tells these images ;
  `mediaSubtitleVersion()` becomes `mediaFileVersion()`, the version of any file sent as it is.
- 2026-12-27 — `MediaTypes` asks ImageMagick for its formats when it has to tell whether an image can be read, no longer when it
  is created : the first question of a PHP process loads every module of ImageMagick, and most requests do not need the answer.
  The types taken and refused do not change.
- 2026-12-27 — Every line of the library is run by a test. What a test cannot cause — the temporary directory of the system
  that cannot be written — is marked in the code (`@codeCoverageIgnore`), four places in all. Four checks that could never
  apply are gone : `MediaPurger` and `mediaKeptPhotoData()` go through what they read, the `init` of
  `command:medias:catalogues` no longer checks a key twice. Nothing changes for an application.
- 2026-12-27 — The tests need the extension `pcntl`, on top of `imagick`.

### Fixed

- 2026-12-31 — The same file sent twice at the same moment, by two people or by a double click, has one record in a catalogue that does
  not allow the duplicates. The rule `duplicates` was applied before the file was stored, and the record written after : both sendings
  found nothing, and both were written.
  - **`MediaRecorder` and `MediaEmbedRecorder` take a transaction as their last parameter, `atomic`**, which holds the collection of
    the media. The rule is applied once more in it, just before the record is written : with `reuse`, the second sending gets the
    record of the first, and with `refuse` it is refused with `duplicate`.
  - The antivirus, the conversion and the storage stay out of it : a long sending keeps nobody waiting.
  - A catalogue that allows the duplicates runs no transaction. Without a transaction, nothing changes.
- 2026-12-31 — Two people who change the media of a record at the same moment no longer break the rules of its property. The links were
  counted first, written after : a shop could have two logos, a gallery one image too many or two at the same rank, and a property
  that needs its media could be left empty. Both were told it was done.
  - **`MediaAttacher` takes a transaction as its last parameter, `atomic`**, which holds the collection of the links. Reading, checking
    and writing are in it, for a media attached, replaced, moved or removed, for the links a source sets, and for those removed with a
    media or a resource. Of two people who choose a logo, the last one is kept ; of two who fill a gallery, the second one receives
    `propertyFull`.
  - A replacement that fails leaves the media there. Without a transaction, nothing changes.
- 2026-12-31 — A media thrown away while someone puts it in a record is no longer in both places : the record showed nothing, and who
  threw it away was not told it was used. `DELETE /medias/{id}` reads its uses and writes in the transaction of `MediaFolders`.
  - **This transaction must declare the collection of the links between the media and the resources**, besides the folders, the media,
    the shares and the share links. A media chosen first answers `409` with `used` to who throws it away ; one thrown away first is
    refused with `unknownMedia` to who chooses it.
  - Without a transaction, nothing changes.
- 2026-12-31 — Two people who change a catalogue at the same moment no longer undo each other's change. A change writes the catalogue
  whole, read a moment before : a new color could bring back the download someone had just forbidden, or open a catalogue just
  archived, and both were told it was done. The properties of media had the same defect.
  - **`MediaCatalogues` takes a transaction as its last parameter, `atomic`**, which holds the collections of the catalogues and of
    the properties. Reading, checking and writing are in it. Two changes that go together are both kept ; of two that do not, as
    `autoPublish` and a catalogue made not public, the second one is refused with the usual message.
  - Two catalogues opened again at once no longer have the same rank, and a key asked for twice at once is told taken.
  - **`MediaProperties` takes `atomic` too**, which holds the collection of the properties, and `latest`, which reads the catalogues
    as they are now : a property is checked against them when it is written. Both are given together.
  - An import that writes runs in one transaction, all or none. A dry run has none.
  - Without a transaction, nothing changes.
- 2026-12-31 — Two people who change the folders at the same moment no longer break their rules. A rule was checked first, the folder
  written after : two folders each moved into the other were in no list any more, a place could hold two folders of the same name, and
  a media could be filed in a folder just removed.
  - The check and the writing are in the transaction given to `MediaFolders`, for a folder made, renamed, moved or removed, for a
    media filed, moved to another catalogue or taken out of the trash, and for the folders an import makes. The second one receives
    the usual answer : `foreignFolder`, `nameTaken` or `notEmpty`. Without a transaction, nothing changes.
  - `MediaFolders::assertAtomic()` refuses to close or to open a folder without a transaction, with the same `LogicException`.
- 2026-12-31 — A closed folder no longer loses its last two managers at once. Each one who left still saw the other, and nobody could
  open the folder any more : the second one now receives `409` with `lastManager`.
  - **`MediaShares` takes a transaction as its last parameter, `atomic`**, which holds the collection of the shares. Without it,
    nothing changes.
  - `MediaShares::atomic()` runs a work in it. `MediaSharesController` uses it to change a share and to remove one ; the mails leave
    after.
- 2026-12-31 — A file sent while its folder moves receives the new path of the folder. It kept the former one : whoever read the
  former place could still read the file, and whoever read the new one could not. One sent while its folder is removed no longer
  stays in a folder that is not there.
  - An upload answers `422` with `foreignFolder`, and the file is erased. A file of a deposit stays in the waiting room, with
    `folderGone`. A media of an archive is refused with `foreignFolder`, and the import goes on.
  - `MediaImporter` and `MediaDepositExaminer` take a `MediaPurger` as their last parameter, `MediaAttachmentsController` its option
    `PURGER`. Without it, the media stays in the folder that is gone, as before.
  - `DELETE /medias/folders/{id}` checks that the folder is empty and removes it in one transaction : a file sent in between was
    left without a folder. **The transaction given to `MediaFolders` must declare the collection of the share links**, besides the
    folders, the media and the shares ; without it, the removal of a folder that has a share link fails.
  - `command:medias:doctor` also tells the media and the folders whose path is not the one of their place. It repairs none.
  - `MediaFolders::settle()` takes the path the document was written with, and returns false when the folder is gone.
- 2026-12-31 — A media taken out of the trash while the purge runs is kept. The command listed the media to purge, then removed them
  one by one without looking again : one restored in between was told restored, then erased for good, with its links and its file.
  - `MediaPurger::purgeTrashed()` removes a record on the condition that it is still in the trash, since the same date. When it is
    not, it answers null and touches nothing. The command and `DELETE /medias/trash/{id}` use it.
  - `MediaPurger::purge()` stays as it was, for a media to remove wherever it is.
  - `command:medias:trash:purge` tells the media it kept, and no longer counts them among those purged.
  - `POST /medias/trash/{id}` answers `404` when the media was purged meanwhile, and `DELETE /medias/trash/{id}` when it was
    restored meanwhile.
- 2026-12-29 — A line that groups the media of the trash (`?group=`) no longer has an empty `purgeDate` : the day of a purge is that
  of one media.
- 2026-12-29 — The download of a whole folder by a share link names its catalogue in the journal. Its line was the only one that
  told none : the folder was read without its catalogue. The visitor is served nothing more. The lines written before stay so.
- 2026-12-28 — A media of an archive is written whole (`MediaImporter`). Its record was written first, its subtitles and its
  publication after : an import cut between the two left a film without them, and the import run again never added them, the film
  being there.
  - `MediaRecorder::record()` takes `companions`, the files stored already that go with the media, and `published`, to publish it
    as it enters. Without them, nothing changes.
  - `MediaImporter` only reads the model of the media : it asks a `ListModel`, and no longer an `UpdateManyModel`.
  - A media an earlier import left incomplete stays so : put in the trash, it enters again with the next import.
- 2026-12-28 — `GET /medias?admitted=false` lists a media whose record holds no type, or no name of its site
  (`mediaAdmissionCondition()`). It was counted among those the catalogue no longer takes, and listed among those it takes. The
  way in always writes a type : only a record written by hand is concerned.
- 2026-12-28 — An import cut on the way leaves its trace in the audit. It was written at the end alone : an import whose base went
  away, or whose command was killed, let media enter without a word. `move` of the storages, `trash` and `destroy` of the
  catalogues and `destroy` of the properties had the same defect.
  - `MediaTraceTrait::traced()` opens the trace before the change, and closes the same row after. `outcome`
    (`MediaTraceOutcome`) tells `started`, `success` or `failure`, and `errorMessage` what stopped it.
  - `MediaImporter::import()` takes `$starts`, called once before the first write.
  - An import that finds everything there leaves a trace too, which counts nothing. A destruction refused once it is confirmed
    leaves one, which tells why.
- 2026-12-28 — A SVG that starts with a comment, an empty line or spaces is taken as a SVG (`mediaMimeType()`). It was refused as
  a type the catalogue does not take, or entered as a text, without the check of what a SVG holds. An unsafe one is now
  refused for what it is : `unsafeSvg`. A catalogue of texts still takes it as a text. `oihana/php-files` recognizes it, with
  `getSvgMimeType()`.
- 2026-12-28 — A media someone else erases, or throws away, while its record is removed is no longer counted among those that
  left with it (`MediaReleaser::release()`) : `command:medias:properties destroy`, its trace in the audit and
  `command:medias:doctor` told one too many. A media thrown away meanwhile keeps the day and the person written on it.
- 2026-12-28 — A media thrown away while its record is written (`MediaDocumentsController`, `MediaPropertyWriteTrait`) is refused
  with its `reason` and its `property`, as when it is refused before the write : the answer had its sentence alone. The rest of
  the record is written, as before. An application that overrides `fail()` in such a controller calls `parent::fail()`.
- 2026-12-27 — An icon thrown away while its catalogue is written is refused with its `reason` and its `property`, as when it is
  refused before the write : the answer had its message alone.
