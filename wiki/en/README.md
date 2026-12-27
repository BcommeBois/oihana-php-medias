# oihana/php-medias — A media library for PHP APIs

![Language](https://img.shields.io/badge/language-English-blue)

`oihana/php-medias` gives an API a complete media library : it receives files, checks them, stores them, makes smaller copies of them, shares them, and links them to the records of the application. The records are kept in [ArangoDB](https://arangodb.com/), the files on the disk.

## What it answers

| Question | Page |
|---|---|
| How to receive a first image ? | [Getting started](getting-started.md) |
| Which files to take, and within which limits ? | [Catalogues](catalogues.md) |
| Where are the files kept ? What happens when the disk fills up ? | [Storages](storages.md) |
| How to file, move, throw away ? | [Folders and trash](folders.md) |
| How to give a folder to a colleague ? | [Shares](shares.md) |
| And to someone without an account ? | [Links](links.md) |
| How to give a logo to a shop ? | [Properties](properties.md) |
| Who may do what ? | [Security and rights](security.md) |
| What to run on the server ? | [Commands](commands.md) |
| How to run the tests ? | [Tests](testing.md) |

## Four ideas to find your way

- **A catalogue carries the rules.** A media belongs to a single catalogue, which says what it takes and who reads it.
- **Everything is closed by default.** Read, send, publish, share outside : each thing opens by a decision.
- **A refusal says why.** Each error answer of the media library may carry a stable word, `reason`, which the application translates for the person.
- **A rule that changes does not break what exists.** It applies to what comes next.

## What the application brings

The library can neither send an email, nor run a task after the response, nor recognize a service that calls. It asks for it by three interfaces, all optional, of `oihana\medias\interfaces` :

| Interface | What it does |
|---|---|
| `MediaMailer` | Send an email from a template |
| `MediaDeferrer` | Run a task once the response is sent |
| `MediaCaller` | Tell which service calls, when it is not a person |

## The addresses of this wiki

The library provides the controllers, the application declares the routes. The addresses named in these pages, `/medias/42` or `/medias/folders`, are those of the examples of the code : an application may choose others.

## See also

- [Project README](../../README.md) · [Change log](../../CHANGELOG.md) · [Contributing](../../CONTRIBUTING.md)
- [API reference](https://bcommebois.github.io/oihana-php-medias), generated from the code.
- [Documentation française](../fr/README.md)
