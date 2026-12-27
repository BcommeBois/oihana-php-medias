# Stockages

![Langue](https://img.shields.io/badge/langue-Français-blue)

Un **stockage** est l'endroit où les fichiers sont rangés. Une médiathèque en a au moins un, et chaque catalogue peut choisir le sien.

## Un exemple

```toml
[[medias.storages]]
key            = "disk"
driver         = "disk"
root           = "/srv/library/files"
cache          = "/srv/library/copies"
minFreeBytes   = 10737418240 # 10 Gio
alertFreeBytes = 26843545600 # 25 Gio
```

```php
use oihana\medias\Storages ;

$storages = Storages::fromConfig( $config[ 'medias' ] ) ;
```

| Clé | Rôle |
|---|---|
| `key` | L'identifiant, que les catalogues nomment dans `storage` |
| `driver` | La sorte de stockage. `disk` est la seule que la configuration connaisse |
| `root` | Le dossier des originaux |
| `cache` | Le dossier des copies réduites. Sans lui, les catalogues de ce stockage ne font aucune copie |
| `minFreeBytes` | La place à garder libre : un fichier qui la ferait descendre plus bas est refusé (`507`) |
| `alertFreeBytes` | La place sous laquelle le [docteur](commands.md#le-docteur) donne l'alerte |

Quand il n'y a qu'un seul stockage, un catalogue n'a pas besoin de le nommer.

## Comment les fichiers sont rangés

Un fichier est rangé sous son empreinte SHA-256, et non sous son nom. Deux conséquences :

- **le même fichier envoyé deux fois n'occupe la place qu'une fois** : deux fiches peuvent partager un fichier ;
- **un fichier n'est effacé qu'avec sa dernière fiche**, au moment de la purge de la corbeille.

Les originaux et les copies vivent dans deux dossiers séparés, parce qu'ils n'ont pas la même valeur. Une copie perdue se refait toute seule ; un original perdu l'est pour toujours. Le dossier `root` doit donc être sauvegardé, le dossier `cache` peut ne pas l'être.

## Les copies

`MediaCopier` fabrique les copies aux tailles du catalogue, droites, jamais agrandies, et sans les informations de la photo. Le lecteur reçoit le premier format du catalogue que son navigateur accepte.

```http
GET /medias/42/content?size=thumb
```

Un média qui n'est pas une image peut avoir les siennes : une image envoyée avec un PDF ou une vidéo (`thumbnail`) lui sert de couverture, et reçoit les mêmes tailles.

## Ce que le navigateur garde

La fiche d'un média donne des adresses qui contiennent une version, `v` : celles des copies, des sous-titres, et le `contentUrl` d'une image sans copies (un SVG, ou une image d'un catalogue sans tailles).

```http
GET /medias/43/content?v=3f9a1c2e5b7d4a60
Cache-Control: private, max-age=31536000, immutable
```

Avec la bonne version, le navigateur garde le fichier un an et ne le redemande pas. Un autre fichier a une autre adresse. Si la version est fausse ou absente, le fichier est envoyé quand même, avec `private, no-cache` : le navigateur vérifie à chaque fois. C'est aussi le cas d'un document, d'une vidéo, d'un son et de l'original d'une image qui a des copies.

L'adresse sans jeton d'un média publié ne suit pas cette règle : la version y est ignorée, pour qu'un média dépublié cesse d'être visible.

## Tenir les stockages dans la base

`MediaStorages` écrit les stockages comme des documents, et `Storages::fromDocuments()` les lit. La [commande des stockages](commands.md) les crée, déplace les fichiers de l'un vers l'autre, et vérifie d'abord que tout tiendra :

```bash
bin/console.php command:medias:storages create archive --driver disk --root /srv/library/archive
```

```bash
bin/console.php command:medias:storages move disk --to archive --catalogue posters
```

Sans `--yes`, le déplacement est seulement raconté.

## Un autre genre de stockage

Le disque n'est pas une obligation. Un stockage d'objets, par exemple, est une classe de l'application qui respecte l'interface `oihana\files\storage\Storage`, donnée au constructeur :

```php
use oihana\medias\Storages ;

$storages = new Storages( [ 'bucket' => $bucket ] ) ;
```

## Voir aussi

- Sources : [`Storages`](../../src/oihana/medias/Storages.php), [`MediaStorages`](../../src/oihana/medias/MediaStorages.php), [`MediaStorageMover`](../../src/oihana/medias/MediaStorageMover.php), [`MediaCopier`](../../src/oihana/medias/MediaCopier.php).
- [Catalogues](catalogues.md) · [Commandes](commands.md) · [Sommaire](README.md)
