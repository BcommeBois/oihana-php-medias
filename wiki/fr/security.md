# Sécurité et droits

![Langue](https://img.shields.io/badge/langue-Français-blue)

Une règle passe avant toutes les autres : **ce qui n'est pas permis est fermé**. Une personne sans droit lit une liste vide. Un média qu'elle ne peut pas lire répond `404`, exactement comme un média qui n'existe pas : la réponse ne trahit pas son existence.

## Les droits d'un catalogue

Chaque catalogue a quatre droits, qui portent sa clé :

| Droit | Ce qu'il permet | Fonction |
|---|---|---|
| `catalogue.posters` | Lire le catalogue | `mediaCatalogueCapability()` |
| `upload.posters` | Y envoyer un fichier | `mediaUploadCapability()` |
| `manage.posters` | Modifier, déplacer, jeter, effacer | `mediaManageCapability()` |
| `publish.posters` | Publier, donc rendre lisible sans compte | `mediaPublishCapability()` |

Un droit n'en donne pas un autre : lire un catalogue ne permet pas d'y envoyer un fichier.

## Les droits de toute la médiathèque

| Droit | Ce qu'il permet |
|---|---|
| `content.original` | Lire l'original d'une image qui a des copies. Sans lui, seules les copies se lisent |
| `location.read` | Voir la position d'une photo |
| `rights.update` | Écrire la licence, le crédit, le titulaire des droits et leur fin |
| `rules.update` | Changer les règles d'un catalogue, ou la place d'un stockage |
| `storage.update` | Changer le stockage d'un catalogue |
| `closed.admin` | Administrer les dossiers fermés, sans les lire |
| `links.admin` | Voir et retirer tous les liens de partage |

## Donner un droit

Les droits sont vérifiés par [Casbin](https://casbin.org/), à travers `CapabilityEnforcerInterface` de `oihana/php-auth`. Une ligne dit : cette personne, dans ce domaine, sur cet objet, peut faire cette action.

```php
$casbin->addPolicy( 'lea' , 'api' , '/medias' , 'PARAM:upload.posters'    , 'allow' ) ;
$casbin->addPolicy( 'lea' , 'api' , '/medias' , 'FIELDS:content.original' , 'allow' ) ;
```

L'action porte un préfixe :

- `PARAM:` pour les quatre droits d'un catalogue, `closed.admin` et `links.admin` ;
- `FIELDS:` pour `content.original`, `location.read`, `rights.update`, `rules.update` et `storage.update`.

L'objet (`/medias`) est celui que le contrôleur déclare :

```php
ControllerParam::CAPABILITIES => [ Capability::OBJECT => '/medias' ] ,
```

> ⚠️ Un conteneur qui ne donne aucune `CapabilityEnforcerInterface` n'ouvre rien : toutes les listes sont vides, et tous les envois sont refusés.

Ces droits s'ajoutent au contrôle des routes de l'application, ils ne le remplacent pas.

## Ce qui ouvre un média

`MediaAccess` réunit les trois façons d'accéder à un média :

1. le **droit** sur son catalogue ;
2. un **partage**, reçu en son nom ou par un rôle : voir [Partages](shares.md) ;
3. un **lien personnel avec le média** : en être le propriétaire (`owner`) ou l'auteur (`author`), ou y avoir contribué.

Un dossier fermé n'écoute que les partages directs à une personne : voir [Dossiers fermés](folders.md#les-dossiers-fermés).

## Ce qui protège un envoi

- **Le type est lu dans le contenu.** Un programme renommé `photo.png` est refusé.
- **Les types dangereux sont interdits pour toujours** : page HTML, script, programme, document avec des macros. Aucune configuration ne les autorise.
- **Un SVG est inspecté.** S'il contient du code ou charge quelque chose d'ailleurs, il est refusé (`unsafeSvg`), et la réponse donne la liste de ce qui a été trouvé (`threats`). Il n'est jamais modifié.
- **Une image est mesurée avant d'être ouverte.** Une image minuscule en poids mais immense en pixels ne peut pas épuiser la mémoire.
- **La position d'une photo est retirée**, sauf demande contraire.
- **Un antivirus examine le fichier** avant qu'il entre, si l'application en donne un : voir ci-dessous.

## L'antivirus

`MediaFileExaminer` fait examiner un fichier envoyé par une personne qui a un compte. L'application le donne à `MediaRecorder` pour les fichiers, à `MediaSubtitler` pour les sous-titres, et à `MediaMover` pour les déplacements. Sans lui, ces fichiers ne sont pas examinés.

```php
use oihana\medias\ClamavScanner ;
use oihana\medias\MediaFileExaminer ;
use oihana\medias\MediaMover ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaSubtitler ;

$examiner = new MediaFileExaminer( $catalogues , new ClamavScanner( timeout : 30 ) , $logger ) ;

$recorder  = new MediaRecorder ( $catalogues , $storages , $model , examiner : $examiner ) ;
$subtitler = new MediaSubtitler( $storages , examiner : $examiner ) ;
$mover     = new MediaMover    ( $catalogues , $model , storages : $storages , examiner : $examiner ) ;
```

La personne attend la réponse de l'antivirus : donnez-lui un délai court (`timeout`).

| Ce que dit l'antivirus | Ce que devient le fichier |
|---|---|
| Il est sain | Il entre |
| Il est infecté | Il est refusé : `422`, `infected`. Le journal de l'application dit ce qui a été trouvé |
| Il n'a pas pu le lire en entier (un document protégé par un mot de passe, par exemple) | Il entre, et le journal de l'application le dit |
| Rien : l'antivirus ne répond pas | Il est refusé : `503`, `scannerUnavailable`. La personne peut le renvoyer plus tard |

Un catalogue peut s'en passer, avec `scan` à `false` dans sa [sécurité](links.md#ce-que-le-catalogue-autorise). Deux règles restent :

- **Un fichier reçu par un lien de dépôt est toujours examiné**, avec des règles plus strictes : voir [Lien de dépôt](links.md#le-lien-de-dépôt).
- **Un média qui passe d'un catalogue sans examen à un catalogue avec examen est examiné à ce moment-là**, avec ses sous-titres. Le premier catalogue ne permet donc pas de contourner l'antivirus.

Un fichier déjà présent n'est pas examiné de nouveau.

## Les secrets

| Secret | Sert à | S'il change |
|---|---|---|
| Celui de `MediaLinks` | Les liens signés | Tous les liens signés s'arrêtent |
| Celui de `MediaShareLinkSigner` | Les liens de partage | Toutes les adresses déjà envoyées s'arrêtent |

Gardez-les hors du dépôt de code. Un secret vide coupe la fonction.

## Voir aussi

- Sources : [`MediaAccess`](../../src/oihana/medias/MediaAccess.php), [`MediaCapability`](../../src/oihana/medias/enums/MediaCapability.php), [`MediaCatalogueRights`](../../src/oihana/medias/MediaCatalogueRights.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Liens](links.md) · [Partages](shares.md) · [Sommaire](README.md)
