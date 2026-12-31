# Propriétés

![Langue](https://img.shields.io/badge/langue-Français-blue)

Une **propriété** relie des médias à une fiche de l'application : le logo d'un magasin, les photos d'un produit, la notice d'une machine.

## Un exemple

Un magasin a un logo et des photos. Il faut deux déclarations, l'une dans le code, l'autre dans les données.

**Dans le code**, la ressource : quelle collection, quel modèle, quelles routes.

```php
use oihana\medias\MediaResource ;

$shops = MediaResource::fromArray( 'shops' ,
[
    MediaResource::COLLECTION => 'shops' ,
    MediaResource::MODEL      => 'models:shops' ,
    MediaResource::PATH       => '/shops' ,
    MediaResource::FIELDS     => [ 'logo' => false , 'photos' => true ] ,
]) ;
```

`FIELDS` annonce ce que la fiche montre : `false` pour un seul média, `true` pour une liste.

**Dans les données**, la propriété et ses règles. Un administrateur peut les changer sans déploiement :

```php
use oihana\medias\enums\MediaPropertyField ;
use oihana\medias\MediaProperty ;

$photos = MediaProperty::fromArray
([
    MediaPropertyField::RESOURCE   => 'shops' ,
    MediaPropertyField::NAME       => 'photos' ,
    MediaPropertyField::MAX        => 20 ,
    MediaPropertyField::CATALOGUES => [ 'posters' ] ,
    MediaPropertyField::MIN_WIDTH  => 800 ,
]) ;

$photos->key()    ; // 'shops.photos'
$photos->isList() ; // true
```

## Les règles d'une propriété

| Clé | Rôle |
|---|---|
| `max` | `1` pour un seul média, plus pour une liste ordonnée |
| `catalogues` | Les catalogues où choisir le média |
| `mimeTypes`, `maxBytes` | Des limites plus étroites que celles du catalogue. Jamais plus larges |
| `minWidth`, `minHeight` | Des dimensions minimales, contre une image floue. Un SVG les passe toujours |
| `required` | La fiche a besoin de ce média : il se remplace, il ne se retire pas |
| `onRemove` | Ce que devient le média qui s'en va (voir plus bas) |
| `active` | À `false`, on ne relie plus rien de nouveau |
| `system` | L'application en a besoin : ni retirée, ni fermée |

### Deux personnes au même moment

Modifier une propriété réécrit toute sa fiche. Exemple : Léa change la taille maximale du logo pendant que Paul change sa largeur minimale. Les deux limites sont gardées, si `MediaProperties` reçoit une transaction :

```php
$properties = new MediaProperties
(
    $model , $resources , $catalogues ,
    latest : fn() :Catalogues => Catalogues::fromDocuments( $documents->list( [ Arango::QUERY_FIELDS => MediaCatalogues::FIELDS ] ) ) ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_properties' ] )
) ;
```

`latest` relit les catalogues au moment d'écrire (`$documents` est leur modèle). La propriété est ainsi comparée à ce que son catalogue accepte maintenant, même si quelqu'un vient de le modifier. Donnez toujours les deux ensemble.

Sans la transaction, le dernier changement écrit peut annuler l'autre.

### Deux images choisies au même moment

La règle `max` et la règle `required` tiennent aussi quand deux personnes changent les images d'une même fiche au même moment. La bibliothèque compte les images et écrit en une seule fois : la seconde personne attend la première.

Exemple : le magasin n'a pas de logo. Léa et Paul en choisissent chacun un au même moment. La fiche garde un seul logo, le dernier choisi.

| Ce que font deux personnes en même temps | Ce qui se passe |
|---|---|
| Elles choisissent chacune un logo | Le dernier choisi reste. L'autre s'en va, comme un logo remplacé |
| Elles ajoutent chacune une photo, et il reste une place | La seconde reçoit `propertyFull` |
| Elles retirent chacune une photo d'une propriété obligatoire qui en a deux | La seconde reçoit `requiredProperty` |
| Elles changent l'ordre des photos | Les deux changements sont faits l'un après l'autre |

Pour cela, `MediaAttacher` reçoit une transaction, qui réserve la collection des liens :

```php
$attacher = new MediaAttacher
(
    $links , $medias , $properties , 'medias' , $catalogues ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'shop_has_media' ] )
) ;
```

N'appelez jamais `MediaAttacher` dans une transaction qui réserve déjà cette collection : la seconde attendrait la première sans fin.

Sans transaction, les règles sont vérifiées juste avant d'écrire, et deux gestes simultanés peuvent encore passer.

## Écrire et lire

`MediaDocumentsController` écrit le média avec le reste de la fiche. Une seule requête change le nom et le logo :

```http
PATCH /shops/12

{ "name" : "North shop" , "logo" : "1048576" }
```

`logo` est la clé du média, et `null` le retire. Si le média est refusé, **rien** n'est écrit, pas même le nom : la réponse donne la raison (`reason`) et le champ en cause (`property`).

Un cas rare fait exception : quelqu'un jette le média pendant que la fiche s'enregistre. Le média est refusé, avec la même réponse, mais le reste de la fiche est déjà écrit. Relisez la fiche après un refus.

Pour montrer ces médias dans la fiche, le modèle ArangoDB déclare une relation par propriété :

```php
AQL::BINDS  => mediaRelationBinds() ,
AQL::EDGES  => [ 'logo' => mediaPropertyRelation( 'shopHasMedia' , 'logo' , '/medias' ) ] ,
AQL::FIELDS => mediaPropertyField( $fields , 'logo' , false ) ,
```

Une fiche ne montre que les médias que son lecteur a le droit de lire. Pour les autres, le champ est vide, sans erreur.

### Lire les médias à part

Le modèle des magasins sert peut-être à beaucoup d'autres choses : des calculs, des imports, des commandes. Pour ne pas lui ajouter la lecture des logos, déclarez la relation dans un **second modèle**, sur la même collection, qui ne connaît que les logos. Le contrôleur lit d'abord les magasins, puis leurs logos :

```php
new MediaDocumentsController( $container ,
[
    // …
    MediaRelation::HELD        => [ 'logo' => [ MediaRelation::ITSELF => 'model:shops:logos' ] ] ,
    MediaRelation::HELD_READER => MediaHeldReader::class ,
]) ;
```

- Une liste de cinquante magasins demande une seule lecture de plus par propriété, et non cinquante.
- Le logo a sa forme courte : sa clé, son type, ses adresses et ses copies.
- Si la lecture des logos échoue, les magasins sont servis quand même, sans logo, et l'erreur est écrite dans le journal.
- `MediaRelation::ITSELF` désigne la fiche elle-même. Un chemin, comme `owner`, désigne une fiche qu'elle contient.
- Un champ lu de cette façon ne se met pas dans `MediaRelation::FIELDS`. Il s'écrit comme les autres.

`MediaAttachmentsController` donne aussi des routes à part, `/shops/12/medias`, pour ajouter une photo à une galerie, la déplacer ou la retirer. Dans le code, `MediaAttacher` fait la même chose :

```php
$attacher->attach( $shops , '12' , 'photos' , '1048576' , author : 'lea' ) ;
```

### Les images d'un texte

Une page montre des images dans son texte. Les relier à la page les protège : la médiathèque sait qu'elles servent, et prévient avant de les jeter.

Ces liens suivent le texte, personne ne les pose à la main. L'application relève les clés des images, les fait contrôler, écrit la page, puis pose les liens :

```php
$attacher->assertLinkable( $pages , 'about' , 'medias' , [ '1048576' , '1048577' ] , 'text' ) ;

// … la page est écrite …

$attacher->sync( $pages , 'about' , 'text' , [ 'medias' => [ '1048576' , '1048577' ] ] ) ;
```

- `assertLinkable()` n'écrit rien. Si une image est refusée, la page reste comme elle était, et le refus donne la clé de l'image (`media`).
- Seules les images **ajoutées** sont contrôlées. Une page dont une image a disparu se corrige donc encore.
- `text` est le nom de la source. Les routes `/pages/about/medias` ne peuvent ni déplacer ni retirer ces liens.

### Trouver les fiches sans logo

Marie veut ajouter les logos qui manquent. Elle filtre la liste des magasins :

```text
GET /shops?filter={"key":"logo","val":false}     les magasins sans logo
GET /shops?filter={"key":"logo","val":true}      les autres
```

Un magasin est « avec logo » quand sa fiche montre un logo. Un logo mis à la corbeille ou rangé dans un dossier fermé ne compte donc pas.

L'application déclare le filtre dans le modèle des magasins, avec la collection des liens entre les magasins et les médias :

```php
AQL::FILTERS =>
[
    'logo' => fn( array $init , array &$binds , string $docRef ) :string
        => mediaHeldCondition( 'shop_has_media' , 'logo' , $init , $docRef ) ,
]
```

`mediaHeldExpression()` donne seulement la valeur, `true` ou `false`, pour une facette qui compte les deux.

> 🚨 Le filtre ne regarde pas les droits sur les catalogues. Si certaines personnes voient les magasins sans avoir le droit de lire le catalogue des logos, le filtre leur dit quand même quels magasins ont un logo. Déclarez-le seulement quand tous les lecteurs des fiches lisent aussi ce catalogue.

## Quand un média s'en va

Le logo est remplacé, ou le magasin est supprimé. Que devient l'ancien fichier ? `onRemove` le dit :

| Valeur | Effet |
|---|---|
| `keep` | Il reste dans la médiathèque. C'est la valeur par défaut |
| `trash` | Il va dans la corbeille |
| `purge` | Il est effacé tout de suite. Pour une donnée personnelle, comme une photo de profil |

Un média ne part que s'il a été envoyé **pour** cette fiche, et si rien d'autre ne l'utilise. Dans le doute, il reste.

## La photo d'une personne

`MediaPortraits` est un cas particulier : chacun change sa propre photo et voit celle des autres, sans avoir aucun droit sur le catalogue des photos.

```php
$portraits->replace( '12' , '/tmp/upload-7f3a' , 'lea' ) ;
$portraits->clear  ( '12' , 'lea' ) ;
```

Une personne sans photo peut en avoir une ailleurs, chez son fournisseur d'identité par exemple : une classe qui respecte l'interface `MediaPortraitFallback` en donne l'adresse.

**Une fiche peut montrer la photo d'une autre personne.** Par exemple, Paul a un compte avec une photo, et sa fiche de collègue est rangée ailleurs. La bibliothèque ne sait pas que les deux vont ensemble : l'application le lui dit, avec une classe qui respecte l'interface `MediaPortraitOwners`.

```php
$portraits->show( $colleagues , $owners ) ; // chaque fiche reçoit la photo de son compte
```

Dans un contrôleur, ce sont deux options de `MediaDocumentsController` : `MediaRelation::PORTRAITS` et `MediaRelation::PORTRAIT_OWNERS`. La photo n'est pas copiée : si Paul la change, sa fiche suit. Une fiche sans compte, ou dont le compte n'a pas de photo, reçoit `null`.

## Une fiche que tout le monde ne doit pas connaître

`GET /medias/{id}/usages` dit où un média est utilisé, à toute personne qui voit ce média. Le **nom** d'une fiche n'est donné qu'à qui peut la lire, mais sa **clé** est donnée à tous. C'est gênant quand la clé parle d'elle-même : une page encore en préparation, `new-prices-2031`, utilise une icône que tout le monde voit.

Le type de ressource nomme alors son gardien, une classe qui respecte l'interface `MediaResourceGuard` :

```php
MediaResource::GUARD => PagesGuard::class ,
```

Le gardien reçoit la requête et les clés des pages, et répond celles que cette personne ne doit pas connaître. Le lien reste, parce que le média est bien utilisé, mais il ne dit plus par quoi : `_from`, `resource.id` et `resource.name` valent `null`.

La même règle vaut pour les médias qu'une propriété n'accepte plus (`/medias/properties/{id}/unadmitted`) et pour les liens qui empêchent de changer un média de catalogue. Si le gardien manque ou échoue, rien n'est répondu.

## Dans la base

Un lien est une arête, de la fiche vers le média, avec le nom de la propriété et la position. Un index **unique** sur `[ _from , _to , property ]` empêche de relier deux fois le même média.

## Voir aussi

- Sources : [`MediaResource`](../../src/oihana/medias/MediaResource.php), [`MediaProperty`](../../src/oihana/medias/MediaProperty.php), [`MediaAttacher`](../../src/oihana/medias/MediaAttacher.php), [`MediaReleaser`](../../src/oihana/medias/MediaReleaser.php), [`MediaPortraits`](../../src/oihana/medias/MediaPortraits.php), [`MediaDocumentsController`](../../src/oihana/medias/controllers/MediaDocumentsController.php).
- [Catalogues](catalogues.md) · [Commandes](commands.md) · [Sommaire](README.md)
