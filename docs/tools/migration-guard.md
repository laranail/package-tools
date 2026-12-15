# Migration guard

Refuses a destructive migration step outside the environments where rebuilding the schema is normal, from a per-operation config block, with no guard code in the migrations themselves.

## What it guards, and what it cannot

Two operations, and they are deliberately asymmetrical. A **rollback** is guarded by default: `migrate:rollback` is one keystroke from `migrate`, and a package's `down()` drops whatever its `up()` created. A destructive **migrate** is not guarded by default, because a destructive `up()` is an ordinary part of a reviewed deploy — refusing it would refuse the deploy it belongs to. `GuardedOperation::guardedByDefault()` carries that asymmetry so no package has to restate it.

`migrate:fresh` and `db:wipe` are **not covered**, and cannot be: they drop tables without running migration code, so no migration event fires. Block those with `DB::prohibitDestructiveCommands()` in a production-only provider. The two guards are complementary and neither substitutes for the other.

## Wiring it into a package

A package supplies its owner name, config key and env prefix, and registers one listener:

```php
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\Event;
use Simtabi\Laranail\Package\Tools\Database\GuardedOperation;
use Simtabi\Laranail\Package\Tools\Database\MigrationGuard;
use Simtabi\Laranail\Package\Tools\Listeners\GuardMigrations;

$migrations = $this->package()->basePath('/../database/migrations');

Event::listen(MigrationStarted::class, [new GuardMigrations(
    migrationsPath: $migrations,
    guard: static fn (GuardedOperation $operation): MigrationGuard => MigrationGuard::fromConfig(
        owner: 'laranail/authkit',
        configKey: 'laranail.authkit.guard',
        operation: $operation,
        envPrefix: 'AUTHKIT',
    ),
    defaultConsequence: 'laranail/authkit::guard.consequences.default',
), 'handle']);
```

The config block the guard reads:

```php
'guard' => [
    'rollback' => [
        'guarded'      => true,
        'allowed'      => env('AUTHKIT_ROLLBACK_ALLOWED', false),
        'environments' => MigrationGuard::DEFAULT_ENVIRONMENTS,
    ],

    // Off by default: a destructive migration is a normal part of a production deploy.
    'migrate' => [
        'guarded'      => env('AUTHKIT_MIGRATE_GUARDED', false),
        'allowed'      => env('AUTHKIT_MIGRATE_ALLOWED', false),
        'environments' => MigrationGuard::DEFAULT_ENVIRONMENTS,
    ],
],
```

## Marking a migration

A migration a package owns is guarded on rollback with no annotation at all. The attribute adds a per-migration consequence, and is the only way to guard the forward direction:

```php
use Simtabi\Laranail\Package\Tools\Attributes\Destructive;

return new #[Destructive(
    consequence: 'laranail/authkit::guard.consequences.legacy_secret',
    destructiveUp: true,
)] class extends Migration { /* ... */ };
```

The attribute goes on the **class**, after `new`. `#[Destructive] return new class ...` is a parse error — PHP rejects an attribute before a statement — so an example written that way cannot run.

## Which migrations a listener claims

A listener guards a migration that lives under its own `migrationsPath`, **or** one that carries `#[Destructive]` and is the application's own file rather than one inside a `vendor/` directory.

Both halves of that second clause matter. Without the attribute, a migration the application published out of a package into its own folder is invisible to the path test. Without the vendor test, the guard is actively wrong: every package that registers a listener sees every migration, so the first listener to run would refuse a sibling package's attributed migration naming its own owner, config key and env var — pointing the operator at a switch that does not control it.

The path test requires a trailing separator, so a sibling directory named `migrations-old` cannot match `migrations` by prefix.

## Environments

`MigrationGuard::DEFAULT_ENVIRONMENTS` lists names where the schema is routinely rebuilt and losing rows costs nothing — local machines, automated tests, throwaway environments.

`MigrationGuard::SHARED_ENVIRONMENTS` lists names that are not production but are shared and often hold data nobody can rebuild: `staging`, `uat`, `qa`, `demo` and the rest. These are **never** permitted by default. The constant is not a comment: a refusal in one of them names it and says which key opts in, and a test asserts the two lists stay disjoint, so nobody can quietly move `staging` into the defaults.

## Messages

User-facing text comes from `lang/en/migration-guard.php` under the `laranail/package-tools` namespace, publishable with `--tag=laranail::package-tools-lang`. Log lines stay in fixed English on purpose, so they remain searchable across locales.

Every line has a built-in English fallback in `GuardLines::FALLBACKS`, and a test asserts the two agree. That is load-bearing rather than defensive: `trans()` returns the key unchanged when a namespace was never loaded, so a guard that went only through the translator can refuse a production rollback with the words `laranail/package-tools::migration-guard.refused` — telling the operator nothing, at the one moment the message is the entire value of the guard.

## Relation to the earlier `RollbackGuard`

`Support\RollbackGuard` was the earlier, narrower form: rollback only, one flat boolean config key, called explicitly from each `down()`. It shipped in 0.1.18 together with this guard, was deprecated in that release, and is removed from the next. Nothing in the laranail or simtabi packages called it once `laranail/password-history` moved its migrations here; `laranail/authkit` carries its own standalone class of that name and never delegated to it. A package that still calls it moves to this guard: replace each `RollbackGuard::assertPermitted()` call with `#[Destructive]` on the migration class and register `GuardMigrations` once, as above.

---

[← Docs index](../../README.md#documentation)
