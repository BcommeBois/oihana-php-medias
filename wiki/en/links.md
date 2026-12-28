# Links

![Language](https://img.shields.io/badge/language-English-blue)

A link opens a file or a folder to someone **without an account**. The library knows three kinds, for three needs :

| Kind | What for | Duration |
|---|---|---|
| The **published media** | An image of a public website | As long as the media is published |
| The **signed link** | Show or download a private file for a few minutes | One hour by default, seven days at most |
| The **share link** | Send a folder to a customer | 30 days by default, 90 at most |

## The published media

A media is read without an account when three conditions are met : its catalogue is `public`, it was published by someone who has the right to, and its rights of use have not ended.

```http
PATCH /medias/42

{ "published" : true }
```

## The signed link

`MediaLinks` signs the address of a file and adds an end to it. Nothing is stored :

```php
use oihana\medias\MediaLinks ;

$links = new MediaLinks( $secret ) ;

$path = $links->sign( '/files/42?size=medium' , 600 ) ;

$links->verify( $path                          ) ; // true, for ten minutes
$links->verify( '/files/43?size=medium&exp=1'  ) ; // false
```

Changing the secret cancels every link at once. An empty secret makes none, and accepts none.

## The share link

Lea sends the folder “Spring” to a printer, with a password :

```http
POST /medias/folders/200/shares/links

{ "name" : "Printer" , "password" : "oak-and-pine" , "expires" : "2030-04-30T22:00:00Z" }
```

A share link **always has an end**. On top of that, it may :

| Field | Effect |
|---|---|
| `password` | Ask for a password. It is never read again : only its hash is kept |
| `canDownload` | When `false`, let see without downloading |
| `maxDownloads` | Limit the number of downloads |
| `email` | Make the link **personal** : only this recipient opens it, with a six-digit code received by email. There is then no password |

A link may be paused without being removed : the account of its author is disabled, its object is in the trash, the catalogue no longer allows this kind of link, or the folder has just been closed. For the visitor, a link that is absent, ended or paused gives the same answer, `404` : nothing tells them it ever existed.

The routes of the visitor :

| Route | Effect |
|---|---|
| `GET /links/{token}` | What the link opens, or what it asks for |
| `POST /links/{token}/code` | Send the code of a personal link |
| `POST /links/{token}/open` | Give the password or the code |
| `GET /links/{token}/medias` | The content of the folder, page by page |
| `GET /links/{token}/medias/{id}/content` | A file |
| `GET /links/{token}/archive` | The whole folder, in a ZIP archive |
| `POST /links/{token}/files` | Send a file, when the link takes some |

### The address of the link

`MediaShareLinkSigner` makes the address from a secret and a template, `https://app.example.org/s/{token}`. The address is never stored : it is computed again at each reading. Without a secret, there is no share link.

## What the catalogue allows

By default, **nothing leaves** a catalogue by a share link. The setting `security` opens what is wanted :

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

| Key | Purpose |
|---|---|
| `external` | The links allowed : `link` (anyone who has the address), `code` (a personal link), `closed` (a personal link to a closed folder) |
| `maxExpires` | The longest duration, in days. It shortens the one of the configuration, and never lengthens it |
| `passwordRequired` | Ask for a password on every link that is not personal |
| `canDownload` | When `false`, no link lets download |
| `closedFolders` | When `false`, no folder of the catalogue can be closed |
| `notifyManagers` | Tell the other managers of a closed folder by email, when a link to this folder is made or resumed |
| `deposit` | Allow the links that receive files |
| `scan` | When `false`, the antivirus does not examine the files sent into the catalogue by someone who has an account. `true` by default : see [The antivirus](security.md#the-antivirus) |

## The deposit link

A deposit link lets an outside person **send** files into a folder, without seeing anything of what it holds. It is always personal, and bounded : 20 MiB by file, 200 files and 2 GiB in all, when the application says nothing else.

A file received does not enter the folder directly. It waits, apart, to be examined :

| State | Meaning |
|---|---|
| `pending` | It waits for the examination |
| `admitted` | It entered the folder |
| `held` | The examiner could not open it (an encrypted archive, for example) : a person decides |
| `refused` | It will never enter |

The examiner is a class that follows the interface `MediaScanner`. The library provides `ClamavScanner`, for the antivirus [ClamAV](https://www.clamav.net/) :

```php
use oihana\medias\ClamavScanner ;

$scanner = new ClamavScanner( 'unix:///var/run/clamav/clamd.ctl' ) ;
```

> ⚠️ An antivirus badly set answers that all is well. In `clamd.conf`, set `AlertEncrypted` and `AlertExceedsMax` to `yes`, and `MaxFileSize` above `MaxScanSize`. `MediaDepositDoctor` checks it with four small harmless test files, and the [doctor](commands.md#the-doctor) reports what it finds.

## The journal

`MediaShareEvents` notes each opening, each download and each refusal. A line never holds the address of the link, nor its password, nor a code. The IP address of the visitor is erased after 180 days, and the line after 365 days, by default. Erasing the line needs a TTL index on `purgeAt` ; erasing the IP address goes through a [command](commands.md).

## See also

- Sources : [`MediaLinks`](../../src/oihana/medias/MediaLinks.php), [`MediaShareLinks`](../../src/oihana/medias/MediaShareLinks.php), [`MediaShareLinkSigner`](../../src/oihana/medias/MediaShareLinkSigner.php), [`MediaSecurity`](../../src/oihana/medias/MediaSecurity.php), [`MediaDeposits`](../../src/oihana/medias/MediaDeposits.php), [`MediaSharePublicController`](../../src/oihana/medias/controllers/MediaSharePublicController.php).
- [Shares](shares.md) · [Security and rights](security.md) · [Contents](README.md)
