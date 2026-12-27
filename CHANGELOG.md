# Oihana PHP Medias - Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/) and this project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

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
