# AGENTS.md — dejwcake/admin-listing

Query-building helper for admin listings of Eloquent models: ordering, multi-token search,
pagination, bulk mode and translatable columns. Composer `dejwcake/admin-listing`, namespace
`Brackets\AdminListing` (fork of `brackets/admin-listing`). Part of the Craftable ecosystem — see README.md.

## Layout

- `src/Builders/ListingBuilder.php` — singleton; `for(Model|string)` returns a clone,
  `build()` returns a `ListingService`.
- `src/Builders/ListingQueryBuilder.php` — turns a `Request` into the `ListingQuery` DTO.
- `src/Dtos/ListingQuery.php` — `final readonly` value object; keeps `ListingService` HTTP-free.
- `src/Services/ListingService.php` — ordering, LIKE/ILIKE search (AND across tokens),
  pagination, bulk (IDs only), JSON-locale access for translatable models.
- `src/Contracts/Listing.php`, `src/Exceptions/`, `admin-listing:install` command.

## Commands

Everything runs in Docker from the package root — never against a host PHP. The full,
copy-pasteable list (composer, every QA tool, both databases and
the "whole PHP suite" one-liner) is in **README.md → "How to develop this project"**.
The ones you need most:

```shell
docker compose run --rm test composer update
docker compose run --rm test ./vendor/bin/phpunit                         # MariaDB (default)
docker compose run --rm -e DB_CONNECTION=pgsql test ./vendor/bin/phpunit   # PostgreSQL
docker compose run --rm php-qa phpcs -s --colors --extensions=php
docker compose run --rm php-qa phpcbf -s --colors --extensions=php       # auto-fix style
docker compose run --rm php-qa phpstan analyse --configuration=phpstan.neon
docker compose run --rm php-qa phpmd analyze
docker compose run --rm php-qa phpcs --standard=.phpcs.compatibility.xml --cache=.phpcs.cache
docker compose run --rm php-qa composer normalize
```

A change is done when phpcs, phpstan, phpmd and the test suite are green.

## Code conventions

- PHP `^8.5`, Laravel 13. Every file starts with `declare(strict_types=1);`.
- **No Facades** — inject contracts through the constructor.
- **No helpers**, with these exceptions: `trans()` / `__()` are allowed everywhere; `app()` only in
  models, traits and places where DI is genuinely hard to provide.
- Constructor property promotion. `final` classes and `readonly` wherever possible — prefer a
  `final readonly class`, otherwise readonly properties. A readonly property is public rather than
  hidden behind a getter.
- Always import with `use`; never inline `\Fully\Qualified\Names`.
- Alias the colliding `Repository` contracts:
  `use Illuminate\Contracts\Config\Repository as Config;`,
  `use Illuminate\Contracts\Cache\Repository as Cache;`.
- Name a property after its type: `TranslationImportService $translationImportService`, not `$service`.
- Build strings with `sprintf()` — no `"{$var}"` interpolation and no `.` concatenation.
- Mark overrides with `#[Override]` — **except** a method that overrides a *trait* method
  (e.g. `HasFactory::newFactory()`): PHP 8.5.3 segfaults on that.
- Before adding a native type to an overriding property/parameter, check the parent. If the parent
  is untyped (Laravel's `$fillable`, `$hidden`, a command's `$description`, …) the child must stay
  untyped too.
- Fix new phpstan/phpmd findings in code. Baselines are for accepted, existing debt only — inspect
  the baseline diff before committing it.

## Testing conventions

- PHPUnit 13 + Orchestra Testbench 11. Test namespaces mirror `src/`.
- Several tested methods of one class → a directory named after the class with one
  `<Method>Test.php` per method.
- Feature tests when several real classes collaborate; Unit tests for isolated logic (mock the
  rest). Don't write tests for service providers or install commands.
- PHPUnit assertions are static: `self::assert*()`. Laravel's instance assertions
  (`$this->assertDatabaseHas()`, response asserts) stay on `$this`.
- Resolve services with `$this->app->make()`, never `app()`.
- Test-only models and stubs live in the `tests/` root.

## Package notes

- Search uses `ILIKE` on PostgreSQL and `LIKE` elsewhere — run the suite against both MariaDB and
  PostgreSQL when touching search or ordering.
- Translatable detection goes through the `admin-listing.with-translations-class` config
  (defaults to `WithTranslations` from `craftable-translatable`, a dev dependency only).

## Versioning

The package is on **2.x** and stays there through the Laravel 13 / PHP 8.5 upgrade — don't add
v3 upgrade sections or bump the `branch-alias`. User-facing changes go to `UPGRADE.md` when
consumers have to act.

Require other `dejwcake/*` packages at their **current minor** (`^2.7`, not `^2.0`), so Composer
cannot pair this release with a dependency that lacks what it uses. When a `dejwcake/*` package
ships a minor, raise its floor in every package that requires it and release those as patches in
the same round.
