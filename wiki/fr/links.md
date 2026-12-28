# Liens

![Langue](https://img.shields.io/badge/langue-Français-blue)

Un lien ouvre un fichier ou un dossier à quelqu'un **sans compte**. La bibliothèque en connaît trois sortes, pour trois besoins :

| Sorte | Pour quoi faire | Durée |
|---|---|---|
| Le **média publié** | Une image d'un site public | Tant que le média est publié |
| Le **lien signé** | Afficher ou télécharger un fichier privé pendant quelques minutes | Une heure par défaut, sept jours au plus |
| Le **lien de partage** | Envoyer un dossier à un client | 30 jours par défaut, 90 au plus |

## Le média publié

Un média se lit sans compte quand trois conditions sont réunies : son catalogue est `public`, il a été publié par une personne qui en a le droit, et ses droits d'utilisation n'ont pas pris fin.

```http
PATCH /medias/42

{ "published" : true }
```

## Le lien signé

`MediaLinks` signe l'adresse d'un fichier et y ajoute une fin. Rien n'est enregistré :

```php
use oihana\medias\MediaLinks ;

$links = new MediaLinks( $secret ) ;

$path = $links->sign( '/files/42?size=medium' , 600 ) ;

$links->verify( $path                          ) ; // true, pendant dix minutes
$links->verify( '/files/43?size=medium&exp=1'  ) ; // false
```

Changer le secret annule tous les liens d'un coup. Un secret vide n'en fait aucun, et n'en accepte aucun.

## Le lien de partage

Léa envoie le dossier « Printemps » à un imprimeur, avec un mot de passe :

```http
POST /medias/folders/200/shares/links

{ "name" : "Printer" , "password" : "oak-and-pine" , "expires" : "2030-04-30T22:00:00Z" }
```

Un lien de partage a **toujours une fin**. En plus, il peut :

| Champ | Effet |
|---|---|
| `password` | Demander un mot de passe. Il n'est jamais relu : seule son empreinte est gardée |
| `canDownload` | À `false`, laisser voir sans télécharger |
| `maxDownloads` | Limiter le nombre de téléchargements |
| `email` | Rendre le lien **personnel** : seul ce destinataire l'ouvre, avec un code à six chiffres reçu par courriel. Il n'y a alors pas de mot de passe |

Un lien peut être mis en pause sans être retiré : le compte de son auteur est désactivé, son objet est dans la corbeille, le catalogue n'autorise plus ce genre de lien, ou le dossier vient d'être fermé. Pour le visiteur, un lien absent, terminé ou en pause donne la même réponse, `404` : rien ne lui dit qu'il a existé.

Les routes du visiteur :

| Route | Effet |
|---|---|
| `GET /links/{token}` | Ce que le lien ouvre, ou ce qu'il demande |
| `POST /links/{token}/code` | Envoyer le code d'un lien personnel |
| `POST /links/{token}/open` | Donner le mot de passe ou le code |
| `GET /links/{token}/medias` | Le contenu du dossier, page par page |
| `GET /links/{token}/medias/{id}/content` | Un fichier |
| `GET /links/{token}/archive` | Le dossier entier, dans une archive ZIP |
| `POST /links/{token}/files` | Envoyer un fichier, si le lien en reçoit |

### L'adresse du lien

`MediaShareLinkSigner` fabrique l'adresse à partir d'un secret et d'un modèle, `https://app.example.org/s/{token}`. L'adresse n'est jamais enregistrée : elle est recalculée à chaque lecture. Sans secret, aucun lien de partage n'existe.

## Ce que le catalogue autorise

Par défaut, **rien ne sort** d'un catalogue par un lien de partage. Le réglage `security` ouvre ce qui est voulu :

```php
use oihana\medias\enums\MediaExternal ;
use oihana\medias\MediaSecurity ;

$security = MediaSecurity::fromArray
([
    'external'         => [ 'link' , 'code' ] ,
    'maxExpires'       => 15 ,
    'passwordRequired' => true ,
]) ;

$security->allows( MediaExternal::LINK   ) ; // true
$security->allows( MediaExternal::CLOSED ) ; // false
```

| Clé | Rôle |
|---|---|
| `external` | Les liens permis : `link` (toute personne qui a l'adresse), `code` (lien personnel), `closed` (lien personnel vers un dossier fermé) |
| `maxExpires` | La durée maximale en jours. Elle raccourcit celle de la configuration, sans jamais l'allonger |
| `passwordRequired` | Demander un mot de passe à tout lien qui n'est pas personnel |
| `canDownload` | À `false`, aucun lien ne laisse télécharger |
| `closedFolders` | À `false`, aucun dossier du catalogue ne peut être fermé |
| `notifyManagers` | Prévenir par courriel les autres gérants d'un dossier fermé, quand un lien vers ce dossier est créé ou relancé |
| `deposit` | Permettre les liens qui reçoivent des fichiers |
| `scan` | À `false`, l'antivirus n'examine pas les fichiers envoyés dans le catalogue par une personne qui a un compte. `true` par défaut : voir [L'antivirus](security.md#lantivirus) |

## Le lien de dépôt

Un lien de dépôt permet à une personne extérieure **d'envoyer** des fichiers dans un dossier, sans rien voir de ce qu'il contient. Il est toujours personnel, et borné : 20 Mio par fichier, 200 fichiers et 2 Gio en tout, si l'application ne dit rien d'autre.

Un fichier reçu n'entre pas directement dans le dossier. Il attend, à part, d'être examiné :

| État | Sens |
|---|---|
| `pending` | Il attend l'examen |
| `admitted` | Il est entré dans le dossier |
| `held` | L'examinateur n'a pas pu l'ouvrir (une archive chiffrée, par exemple) : une personne décide |
| `refused` | Il n'entrera jamais |

L'examinateur est une classe qui respecte l'interface `MediaScanner`. La bibliothèque fournit `ClamavScanner`, pour l'antivirus [ClamAV](https://www.clamav.net/) :

```php
use oihana\medias\ClamavScanner ;

$scanner = new ClamavScanner( 'unix:///var/run/clamav/clamd.ctl' ) ;
```

> ⚠️ Un antivirus mal réglé répond que tout va bien. Dans `clamd.conf`, mettez `AlertEncrypted` et `AlertExceedsMax` à `yes`, et `MaxFileSize` au-dessus de `MaxScanSize`. `MediaDepositDoctor` le vérifie avec quatre petits fichiers d'essai sans danger, et le [docteur](commands.md#le-docteur) rapporte ce qu'il trouve.

## Le journal

`MediaShareEvents` note chaque ouverture, chaque téléchargement et chaque refus. Une ligne ne contient jamais l'adresse du lien, ni son mot de passe, ni un code. L'adresse IP du visiteur est effacée après 180 jours, et la ligne après 365 jours, par défaut. L'effacement de la ligne demande un index TTL sur `purgeAt` ; celui de l'adresse IP passe par une [commande](commands.md).

## Voir aussi

- Sources : [`MediaLinks`](../../src/oihana/medias/MediaLinks.php), [`MediaShareLinks`](../../src/oihana/medias/MediaShareLinks.php), [`MediaShareLinkSigner`](../../src/oihana/medias/MediaShareLinkSigner.php), [`MediaSecurity`](../../src/oihana/medias/MediaSecurity.php), [`MediaDeposits`](../../src/oihana/medias/MediaDeposits.php), [`MediaSharePublicController`](../../src/oihana/medias/controllers/MediaSharePublicController.php).
- [Partages](shares.md) · [Sécurité et droits](security.md) · [Sommaire](README.md)
