# Commandes

![Langue](https://img.shields.io/badge/langue-Français-blue)

Les commandes font sur le serveur ce qu'aucune route ne fait : créer un stockage, purger la corbeille, vérifier les fichiers, transporter un catalogue.

**Une règle commune : une commande qui efface, déplace ou importe raconte d'abord ce qu'elle ferait. Elle n'agit qu'avec `--yes`.**

## Les déclarer

Ce sont des commandes [Symfony Console](https://symfony.com/doc/current/console.html). L'application choisit leur nom et leur donne leurs services :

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

Les noms de cette page sont ceux des exemples du code. `bin/console.php` est le point d'entrée de l'application.

## La liste

| Classe | Nom d'exemple | Ce qu'elle fait |
|---|---|---|
| `MediasCataloguesCommand` | `command:medias:catalogues` | Créer, changer, archiver, détruire, exporter les catalogues. Donner leurs droits |
| `MediasStoragesCommand` | `command:medias:storages` | Créer les stockages, déplacer les fichiers de l'un à l'autre |
| `MediasPropertiesCommand` | `command:medias:properties` | Installer, retirer, exporter les propriétés |
| `MediasCopiesCommand` | `command:medias:copies` | Fabriquer les copies qui manquent, retirer celles qui ne servent plus |
| `MediasTrashPurgeCommand` | `command:medias:trash:purge` | Effacer ce qui a fini son temps : corbeille, partages, liens, fichiers reçus |
| `MediasDoctorCommand` | `command:medias:doctor` | Comparer les fiches et les fichiers, mesurer la place |
| `MediasExportCommand` | `command:medias:export` | Écrire un catalogue entier dans une archive |
| `MediasImportCommand` | `command:medias:import` | Faire entrer une archive |
| `MediasDepositsExamineCommand` | `command:medias:deposits:examine` | Examiner les fichiers reçus par un lien |
| `MediasShareEventsForgetCommand` | `command:medias:shares:events:forget` | Effacer les adresses IP anciennes du journal |

## Créer un catalogue

```bash
bin/console.php command:medias:catalogues create posters --types 'image/*' --max-bytes 10485760 --max-pixels 40000000 --size thumb:160x160:cover
```

La commande crée le catalogue, puis ses droits. `list` montre l'état de chacun, et `types` les types de fichiers que l'instance connaît.

## Installer une instance

L'action `init` crée ce qui manque, et ne touche jamais à ce qui existe. Elle peut donc être lancée à chaque déploiement, dans cet ordre :

```bash
bin/console.php command:medias:storages init
```

```bash
bin/console.php command:medias:catalogues init
```

```bash
bin/console.php command:medias:properties init
```

Les valeurs viennent des options `MediasStoragesCommand::DEFAULT_STORAGE`, `MediasCataloguesCommand::DEFAULT_CATALOGUES` et `MediasPropertiesCommand::DEFAULT_PROPERTIES`.

## Le docteur

```bash
bin/console.php command:medias:doctor
```

Il lit tout, ne change ni une fiche ni un fichier, et signale : une fiche sans son fichier, un fichier abîmé ou que rien ne réclame, un lien vers un média disparu, un stockage bientôt plein, une propriété obligatoire restée vide, un média ou un dossier dont le chemin (`ancestors`) ou la marque de dossier fermé (`closedIn`) ne correspond pas à sa place.

| Option | Effet |
|---|---|
| `--verify` | Relire chaque fichier et recalculer son empreinte. Aussi long que de lire tout le disque |
| `--prune` | Lister ce qui peut partir : fichiers, copies et liens. Avec `--yes`, le retirer |
| `--only`, `--except` | Limiter `--prune` à `files`, `copies` ou `links` |

Un fichier que rien ne réclame n'est retiré que s'il a plus de sept jours, par défaut (`pruneAfterDays`).

Avec un `MediaRoomAlerter`, chaque passage ajoute aussi une mesure par catalogue, et par stockage dont la place est connue, dans la collection de `MediaHistory`. C'est ce qui permet de dire depuis quand un catalogue grossit.

| Champ | Ce qu'il dit d'un catalogue |
|---|---|
| `usedBytes` | Le poids de ses fichiers, corbeille comprise |
| `mediaCount` | Le nombre de ses médias, sans la corbeille |
| `trashCount`, `trashBytes` | Le nombre et le poids de ses médias à la corbeille |
| `addedCount` | Les médias entrés depuis la mesure précédente. Il manque à la première mesure, et quand le comptage a échoué |

Un média déplacé d'un autre catalogue n'est pas compté dans `addedCount`. On ne peut donc pas déduire de ces nombres combien de médias ont été supprimés.

Ces mesures se lisent ensuite par jour, par semaine ou par mois : voir [la courbe d'un catalogue](catalogues.md#la-courbe-dun-catalogue).

## Les tâches à planifier

| Commande | Rythme conseillé |
|---|---|
| `command:medias:trash:purge --yes` | Chaque jour |
| `command:medias:doctor` | Chaque jour |
| `command:medias:shares:events:forget --yes` | Chaque jour, si les liens de partage sont utilisés |
| `command:medias:copies` | Souvent, si un catalogue fait ses copies à l'envoi (`copies = upload`) |
| `command:medias:deposits:examine` | Toutes les quelques minutes, si des liens reçoivent des fichiers |

## Transporter un catalogue

```bash
bin/console.php command:medias:export posters posters.zip
```

```bash
bin/console.php command:medias:import posters.zip --yes
```

L'archive contient les fichiers, leurs fiches et leurs dossiers. La corbeille, les dossiers fermés et les partages n'y sont pas. Un import interrompu se relance : ce qui est déjà là reste, et le reste entre.

## La trace de chaque changement

Quatre commandes notent ce qu'elles changent dans le journal d'audit de l'application : les catalogues, les propriétés, les stockages et l'import. Chaque trace dit quel compte du serveur a lancé la commande, l'action, et l'état avant et après.

```php
MediasCataloguesCommand::AUDIT_LOGS_MODEL => 'models:audit' , // le modèle du journal ; sans lui, rien n'est noté
MediasCataloguesCommand::PURGE_AFTER      => 1825 ,           // cinq ans, en jours
```

Cinq changements peuvent durer longtemps : importer une archive, déplacer les fichiers d'un stockage, mettre un catalogue à la corbeille, supprimer un catalogue, supprimer une propriété. Leur trace est écrite **avant** le premier changement, puis complétée à la fin. Son champ `outcome` dit où en est le travail :

| `outcome` | Sens |
|:--|:--|
| `started` | Le travail a commencé. Si la commande ne tourne plus, il a été interrompu |
| `success` | Il est allé au bout. `result` donne les nombres |
| `failure` | Il s'est arrêté avant la fin. `errorMessage` dit pourquoi, quand une erreur l'a arrêté |

Un import qui refuse quelques fichiers va au bout : sa trace dit `success`, et `result` compte les refus.

Avec `PURGE_AFTER`, une trace porte la date de sa suppression, `purgeAt`. C'est un index TTL d'ArangoDB sur ce champ, posé par l'application, qui l'efface ce jour-là. Sans cette option, ou avec `0`, une trace est gardée pour toujours.

## Voir aussi

- Sources : [`commands/`](../../src/oihana/medias/commands/).
- [Stockages](storages.md) · [Dossiers et corbeille](folders.md) · [Sommaire](README.md)
