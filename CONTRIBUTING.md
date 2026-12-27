# Contributing

Thanks for helping improve **oihana/php-medias**.

## Requirements

- **PHP 8.4+**, with the extensions listed in `composer.json`, `imagick` and `pcntl` included
- **Composer**
- **Xdebug** or **PCOV** — only needed to measure the test coverage

## Setup

```bash
git clone https://github.com/BcommeBois/oihana-php-medias.git
cd oihana-php-medias
composer install
```

The tests need neither a database nor a network.

## Tests, static analysis and coverage

```bash
composer test            # the suite (PHPUnit, strict mode)
composer phpstan         # PHPStan, level max, without a baseline
composer coverage        # the suite and its coverage (text, Clover and HTML under build/coverage/)
composer coverage:md     # the same, then a readable summary : build/coverage/COVERAGE.md
composer wiki:links      # the links of the wiki, and their anchors
```

The suite runs in **strict mode** : a warning, a test that asserts nothing and a skipped test all fail the run.

The coverage is written under `build/coverage/`, which is **gitignored** : it goes stale at the next commit, so it is made again
on demand. `composer coverage:md` also keeps a small local log, to show what changed since the previous run.

- The coverage says which lines ran, **not** which behaviours are checked.
- A surprising behaviour of the existing code is first **frozen in a test**. A public behaviour is not changed without a
  discussion : an application may rely on it.
- PHPStan is answered by a real check, never by an annotation that silences it.

## Code

- The code, its comments and its tests are in English.
- One function by file, in `helpers/`, registered under `autoload.files` in `composer.json`, with its own test.
- No bare string for a key, a reason or an option : a constant of `enums/`.
- The change is told in `CHANGELOG.md`, under `[Unreleased]`, in the same commit.

## Wiki

The guides live in `wiki/en/` and `wiki/fr/`, the same pages with the same sections. A change of behaviour goes to both, in the
same commit, and an example is run before it is written.
