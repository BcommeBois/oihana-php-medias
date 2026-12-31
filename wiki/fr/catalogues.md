# Catalogues

![Langue](https://img.shields.io/badge/langue-Français-blue)

Un **catalogue** est un ensemble de médias qui suivent les mêmes règles : ce qu'il accepte, ce qu'il garde, et qui a le droit de le lire. Chaque média appartient à un catalogue, et à un seul.

## Un exemple

Le catalogue des affiches prend des images de 10 Mio au plus, en fait deux tailles, et garde un mois ce que l'on jette :

```php
use oihana\medias\Catalogue ;
use oihana\medias\enums\MediaConfig ;

$posters = Catalogue::fromArray
([
    MediaConfig::KEY        => 'posters' ,
    MediaConfig::NAME       => 'Posters' ,
    MediaConfig::MIME_TYPES => [ 'image/*' ] ,
    MediaConfig::MAX_BYTES  => 10485760 ,
    MediaConfig::MAX_PIXELS => 40000000 ,
    MediaConfig::TRASH_DAYS => 30 ,
    MediaConfig::SIZES      =>
    [
        [ MediaConfig::NAME => 'thumb'  , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => 'cover' ] ,
        [ MediaConfig::NAME => 'medium' , MediaConfig::WIDTH => 640 ] ,
    ] ,
]) ;

$posters->admits( 'image/png'       ) ; // true
$posters->admits( 'application/pdf' ) ; // false
```

Une déclaration que la bibliothèque ne sait pas lire est refusée au démarrage. Elle n'est jamais devinée.

## Les règles

### Ce qu'il accepte

| Clé | Rôle |
|---|---|
| `mimeTypes` | Les types acceptés : `application/pdf`, `image/png`, ou une famille entière, `image/*`, `audio/*`, `video/*`. `image/*` ne comprend pas le SVG, à nommer exprès : `image/svg+xml` |
| `maxBytes` | Le poids maximal d'un fichier, en octets |
| `maxPixels` | Le nombre maximal de pixels d'une image. Obligatoire dès que le catalogue prend des images |
| `maxTotalBytes` | Le poids maximal de tout le catalogue, sa corbeille comprise |
| `duplicates` | Que faire d'un fichier déjà présent : `allow` (par défaut) écrit une fiche de plus, `refuse` refuse l'envoi, `reuse` rend la fiche existante |
| `embeds` | Les sites dont le catalogue prend les vidéos ou les sons par leur adresse : `youtube`, `vimeo`, `soundcloud`. Aucun par défaut |
| `conversions` | Les images que le catalogue garde dans un autre type que celui reçu (voir plus bas). Aucune par défaut |
| `photoData` | Ce que l'on garde des informations contenues dans une photo (voir plus bas) |

### Les copies des images

| Clé | Rôle |
|---|---|
| `sizes` | Les tailles des copies. `fit` vaut `contain` (l'image entière, par défaut) ou `cover` (l'image recadrée) |
| `copies` | Quand les faire : `demand` (à la première demande, par défaut), `upload` (après l'envoi, par une tâche planifiée), `none` (jamais) |
| `formats` | Les formats des copies, dans l'ordre préféré. WebP par défaut |
| `quality` | La qualité des copies, 80 par défaut |

Une copie n'est jamais plus grande que l'original. Un nouveau catalogue d'images doit nommer ses tailles, ou dire `copies = none`.

### La lecture et la vie d'un média

| Clé | Rôle |
|---|---|
| `public` | Les médias publiés du catalogue se lisent sans compte |
| `autoPublish` | Un fichier est publié dès son entrée. Demande `public` |
| `security` | Ce qui peut sortir par un lien de partage, rien par défaut ; et l'examen des fichiers par un antivirus, actif par défaut : voir [Liens](links.md#ce-que-le-catalogue-autorise) |
| `storage` | Le [stockage](storages.md) où ranger les fichiers |
| `trashDays` | Le nombre de jours passés dans la corbeille, 30 par défaut |

### Ce que voit le lecteur

| Clé | Rôle |
|---|---|
| `key` | L'identifiant : des minuscules, des chiffres, des tirets bas. Il ne change jamais |
| `name` | Le nom technique. La clé, si rien n'est dit |
| `alternateName`, `description` | Un texte, ou un texte par langue : `[ 'en' => 'Posters' , 'fr' => 'Affiches' ]` |
| `color`, `order` | La couleur (`#RRGGBB`) et le rang parmi les autres catalogues |
| `captures` | Ce que l'application propose d'enregistrer sur place, avec une durée maximale en secondes : `[ [ 'additionalType' => 'voice' , 'maxDuration' => 120 ] ]`. Les genres sont `voice`, `video` et `photo` |

### Les drapeaux

| Clé | Rôle |
|---|---|
| `active` | `false` pour un catalogue archivé : on le lit toujours, il ne prend plus rien |
| `system` | L'application en a besoin : il n'est ni archivé, ni détruit |
| `protected` | Ses règles ne changent plus par une route, seulement par la [commande](commands.md) |

## Garder une image dans un autre type

Un catalogue de logos peut vouloir un seul format léger, quel que soit celui que les gens ont sous la main. Léa envoie `logo.png` ; le catalogue garde `logo.webp`.

```php
use oihana\medias\Catalogue ;

$logos = Catalogue::fromArray
([
    'key'         => 'logos' ,
    'mimeTypes'   => [ 'image/svg+xml' , 'image/webp' ] ,
    'maxBytes'    => 2097152 ,
    'maxPixels'   => 20000000 ,
    'conversions' =>
    [
        [ 'from' => 'image/png'  , 'to' => 'image/webp' , 'lossless' => true ] ,
        [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'quality'  => 90   ] ,
    ] ,
]) ;

$logos->received() ; // [ 'image/svg+xml' , 'image/webp' , 'image/png' , 'image/jpeg' ]
```

| Clé | Rôle |
|---|---|
| `from` | Le type reçu : une image faite de pixels, par son nom complet. Ni `image/*`, ni un SVG |
| `to` | Le type gardé : `image/webp`, `image/png` ou `image/jpeg`. Il doit être dans `mimeTypes` |
| `lossless` | `true` garde chaque point de l'image. À choisir pour un logo ou un dessin ; une photo pèserait bien plus |
| `quality` | Sinon, la qualité, de 1 à 100. 80 par défaut |

Un PNG est toujours gardé sans perte, un JPEG ne l'est jamais.

Ce qu'il faut savoir :

- Un type nommé dans `from` peut être envoyé, même s'il n'est pas dans `mimeTypes`. Une application propose donc les deux : `received()` en donne la liste.
- Le fichier reçu n'est pas gardé. D'une image animée, seule la première image reste.
- La fiche décrit le fichier gardé : son type, son poids, son empreinte. L'extension de son nom suit : `logo.png` devient `logo.webp`.
- Les informations d'une photo sont lues avant la conversion, puis rangées dans la fiche selon `photoData`. Le nouveau fichier n'en contient plus aucune.
- `maxBytes` vaut pour le fichier reçu et pour le fichier gardé.
- Un JPEG n'a pas de transparence : ce qui était transparent devient blanc.
- La règle vaut pour ce qui entre ensuite. Les médias déjà là restent comme ils sont, et un média déplacé depuis un autre catalogue n'est pas converti : il est refusé si son type n'est pas dans `mimeTypes`.

La commande l'écrit aussi :

```bash
bin/console.php command:medias:catalogues change logos --convert image/png=image/webp:lossless --convert image/jpeg=image/webp:90
```

## Les informations contenues dans une photo

Une photo de téléphone dit souvent où et quand elle a été prise. Pour chaque information, le catalogue choisit une règle :

| Règle | Effet |
|---|---|
| `keep` | L'information est gardée, sauf si l'envoi demande de la retirer |
| `ask` | Elle est retirée, sauf si l'envoi demande de la garder |
| `drop` | Elle n'est jamais gardée |

Les informations sont `author`, `camera`, `caption`, `dateCreated`, `keywords` et `location`. Tout est gardé par défaut, sauf la position (`location`), qui suit la règle `ask`.

## Ce que vérifie un envoi

Tout fichier passe par `MediaRecorder`, quelle que soit son origine. Les contrôles se font dans cet ordre, et le premier qui échoue refuse le fichier :

1. le catalogue existe ;
2. le fichier n'est pas vide, et ne dépasse pas le poids permis ;
3. son type, **lu dans son contenu** et non dans son nom, est accepté. Un SVG qui commence par un commentaire ou une ligne vide est bien reconnu ;
4. un SVG ne contient ni code ni élément chargé d'ailleurs ;
5. une image n'a pas trop de pixels ;
6. si le catalogue la garde dans un autre type, l'image est convertie : la suite porte sur le nouveau fichier ;
7. l'empreinte du fichier (SHA-256) est calculée, et la règle des doublons s'applique ;
8. il reste assez de place, dans le catalogue et sur le disque ;
9. le fichier est rangé sous son empreinte, puis sa fiche est écrite.

```php
use oihana\medias\exceptions\MediaRejectedException ;

try
{
    $media = $recorder->record( 'posters' , '/tmp/fair.png' , 'uploaded' , [ 'name' => 'Spring fair' ] ) ;
}
catch ( MediaRejectedException $refusal )
{
    $refusal->reason ; // 'typeNotAllowed', 'tooLarge', 'duplicate'…
}
```

Le fichier donné n'est ni déplacé ni supprimé : c'est à l'appelant de nettoyer son dossier temporaire. `check()` fait les mêmes contrôles sans rien écrire.

Les raisons d'un refus sont les constantes de `oihana\medias\enums\MediaRejection`.

### Le même fichier envoyé deux fois au même moment

Exemple : Léa et Paul envoient le même « plan.pdf » au même moment, dans un catalogue réglé sur `reuse`. Il n'y a qu'une seule fiche : le second envoi reçoit celle du premier. Avec `refuse`, le second envoi est refusé (`duplicate`). Un double clic de la même personne donne le même résultat.

Pour cela, `MediaRecorder` reçoit une transaction, qui réserve la collection des médias :

```php
$recorder = new MediaRecorder
(
    $catalogues , $storages , $model ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias' ] )
) ;
```

La règle des doublons y est appliquée une seconde fois, juste avant d'écrire la fiche. L'antivirus, la conversion et le rangement du fichier restent en dehors : un long envoi ne fait attendre personne. `MediaEmbedRecorder` reçoit la même transaction, pour l'adresse d'une vidéo.

N'appelez jamais `record()` dans une transaction qui réserve déjà cette collection : la seconde attendrait la première sans fin.

Sans transaction, deux envois simultanés peuvent écrire deux fiches.

## Les types connus

`MediaTypes` tient la liste des types que la médiathèque sait servir : images, documents, sons, vidéos, et archives ZIP. Une application peut la réduire (`types`) ou l'étendre (`extraTypes`). Une page HTML, un script, un programme ou un document avec des macros ne peuvent jamais y entrer.

## Où vivent les catalogues

| Façon | Quand la choisir |
|---|---|
| Dans le code, `new Catalogues( [ … ] )` | Un essai, ou une petite application |
| Dans la configuration, `Catalogues::fromConfig( $config[ 'medias' ] )` | Des catalogues qui ne changent qu'au déploiement |
| Dans la base, `Catalogues::fromDocuments( $documents )` | Des catalogues créés et modifiés par un administrateur, sans déploiement |

La même déclaration en TOML :

```toml
[[medias.catalogues]]
key        = "posters"
name       = "Posters"
mimeTypes  = [ "image/*" ]
maxBytes   = 10485760
maxPixels  = 40000000

[[medias.catalogues.sizes]]
name   = "thumb"
width  = 160
height = 160
fit    = "cover"
```

`MediaCatalogues` écrit les catalogues de la base. `MediaCataloguesController` les sert et les modifie par des routes.

> Une règle qui change ne casse jamais l'existant : un média que son catalogue ne prendrait plus reste lisible, et garde ses liens. La règle s'applique aux gestes suivants. `GET /medias?admitted=false` donne la liste de ces médias.

### Deux personnes au même moment

Modifier un catalogue réécrit toute sa fiche. Exemple : Paul interdit le téléchargement dans « Affiches » pendant que Léa en change la couleur. Les deux changements sont gardés.

Deux changements qui ne vont pas ensemble ne sont pas écrits tous les deux. Exemple : Léa demande que les fichiers soient publiés dès leur envoi, et Paul rend le catalogue non public. Le premier est fait, le second est refusé (`422`), parce qu'un tel catalogue doit être public.

Pour cela, `MediaCatalogues` reçoit une transaction, qui réserve la collection des catalogues et celle des propriétés :

```php
$catalogues = new MediaCatalogues
(
    $model , $medias , $storages , $properties ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_catalogues' , 'medias_properties' ] )
) ;
```

Sans elle, le dernier changement écrit peut annuler l'autre.

## La courbe d'un catalogue

Le [docteur](commands.md#le-docteur) mesure chaque catalogue à son passage. `MediaCataloguesController::history()` rend ces mesures, et `MediaStoragesController::history()` celles d'un stockage :

```
GET /medias/catalogues/posters/history?by=month&since=2030-02-01
```

```json
[
  { "date" : "2030-02-01" , "usedBytes" : 2147483648 , "mediaCount" : 610 , "trashCount" : 4 , "trashBytes" : 9437184  , "addedCount" : 22  } ,
  { "date" : "2030-03-01" , "usedBytes" : 6227702579 , "mediaCount" : 748 , "trashCount" : 6 , "trashBytes" : 12582912 , "addedCount" : 140 }
]
```

| Paramètre | Ce qu'il dit |
|---|---|
| `by` | `day` (par défaut), `week` ou `month`. `date` est le premier jour de la période : une semaine commence le lundi |
| `since`, `until` | Des jours, comme `2030-02-01`. Celui d'`until` n'est pas lu |

- Les poids et les nombres sont ceux de la dernière mesure de la période. Les médias ajoutés (`addedCount`) s'additionnent.
- Une période sans mesure est absente : elle ne vaut pas zéro.
- `since` et `until` coupent où ils tombent : avec `by=month`, un mois commencé avant `since` ne compte que ses mesures à partir de ce jour.
- Un catalogue détruit puis recréé avec la même clé repart de zéro : les mesures plus anciennes que lui ne sont pas lues.

Pour ouvrir ces routes, donnez le journal aux contrôleurs, et le fuseau où les jours sont coupés :

```php
MediaCataloguesController::JOURNAL => MediaHistory::class ,
ControllerParam::TIMEZONE          => 'Europe/Paris' ,
```

Lire la courbe d'un catalogue demande le droit de la route et la capacité `manage.<clé>` ; celle d'un stockage, le droit de la route. La clé `history` de `can` dit si l'appelant la lit.

## Voir aussi

- Sources : [`Catalogue`](../../src/oihana/medias/Catalogue.php), [`Catalogues`](../../src/oihana/medias/Catalogues.php), [`MediaRecorder`](../../src/oihana/medias/MediaRecorder.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Stockages](storages.md) · [Sécurité et droits](security.md) · [Sommaire](README.md)
