# Migration standard

One test assertion, `Simtabi\Laranail\Package\Tools\Testing\AssertsMigrationStandard`, holds a package's migrations to the three rules that fail silently when broken. It lives in `src/`, so a package needs only `laranail/package-tools` in `require-dev`.

## Why

The migrator orders and records migrations by name and runs each once. Three mistakes pass every test on a fresh database and break on a real one:

- **A create that does not check first** fails with "table already exists" on any application that has the table, or that published an older copy of the file under another name.
- **An add-column that does not check first** fails the same way.
- **A file with no `down()`** makes `migrate:rollback` throw part-way through a batch.

## Use

```php
use Simtabi\Laranail\Package\Tools\Testing\AssertsMigrationStandard;

uses(AssertsMigrationStandard::class);

it('follows the migration standard', function (): void {
    $this->assertMigrationStandardIn(dirname(__DIR__, 2) . '/database/migrations', minFiles: 3);
});
```

The directory is read recursively, so a package with one folder per publish tag is covered as well as one with a flat directory.

## What it asserts

| Rule | Failure reads |
| --- | --- |
| A dated name, `YYYY_MM_DD_HHMMSS_snake_case.php`, or the skeleton's `0001_01_01_00000N_` prefix | `not named YYYY_MM_DD_HHMMSS_snake_case.php` |
| A file that creates a table checks `hasTable()` | `creates a table without checking hasTable() first` |
| A file that alters a table checks `hasColumn()` | `alters a table without checking hasColumn() first` |
| A `down()` | `has no down()` |

Comments are removed before the check, so a guard that is only named in prose does not count. `minFiles` is the fewest migrations the scan may inspect: a wrong path fails instead of reporting a clean package.

## Exemptions

```php
$this->assertMigrationStandardIn($dir, minFiles: 3, exempt: [
    '2024_05_01_000000_create_legacy_table.php' => 'vendored from an upstream package',
]);
```

Each entry is a basename and the reason it is exempt. An empty reason fails, and so does an entry that matches no file, so the list cannot quietly cover something new.

## Where it applies

It is for a package whose migrations run on a database it does not own, so a second run, or a
published older copy, must leave that database alone. An application template (a boilerplate or
starter whose migrations *are* the database) runs its migrations once on a fresh one and does not need
it; `db-console-boilerplate`, `tenancy-boilerplate` and `waitlist-starter` are left out for that reason.

## What it does not assert

Whether a package should ship one migration per directory, publish some of them only on request, or replace a framework file by name are decisions a package makes for itself, and each package asserts its own. `laranail/authkit` documents its set under *Migrations* in its architecture page.

---

[← Docs index](../../README.md#documentation)
