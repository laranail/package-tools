# Rollback guard

`Support\RollbackGuard` refuses a migration rollback that would destroy data the package cannot put

> **Deprecated.** [`Database\MigrationGuard`](migration-guard.md) supersedes this: it guards `up()` as well as
> `down()`, reads a per-operation config block, and pairs with a listener so migrations carry no guard code at
> all. This class is frozen rather than delegating — its message and its four-entry environment list are
> asserted by committed tests in two packages — and keeps working unchanged. Earliest release that could
> remove it: 1.0.
back, outside the environments where rebuilding the schema is part of the normal workflow.

## Why

`php artisan migrate:rollback` is one keystroke from `php artisan migrate`, and a package's `down()`
drops whatever its `up()` created — columns holding enrolled two-factor secrets and recovery codes,
tables holding issued tokens, passkeys or password history. Nothing in the framework asks whether
that is intended, and the operation is not reversible: the schema comes back on the next migrate,
the rows do not.

A guard on the first line of `down()` turns that into a refusal naming the package, the environment
and the switch that would allow it.

## Usage

Each package keeps a thin class of its own supplying its name, config key and environment-variable
name, and delegates here:

```php
namespace Simtabi\Laranail\AuthKit\Support;

use Simtabi\Laranail\Package\Tools\Support\RollbackGuard as Shared;

final class RollbackGuard
{
    /** @var list<string> */
    public const array DEFAULT_ENVIRONMENTS = Shared::DEFAULT_ENVIRONMENTS;

    public static function assertPermitted(string $operation): void
    {
        Shared::assertPermitted(
            operation: $operation,
            package: 'laranail/authkit',
            configKey: 'laranail.authkit.rollback.allowed',
            envVar: 'AUTHKIT_ROLLBACK_ALLOWED',
        );
    }

    public static function permitted(): bool
    {
        return Shared::permitted('laranail.authkit.rollback.allowed');
    }
}
```

Then the first line of every destructive `down()`:

```php
public function down(): void
{
    RollbackGuard::assertPermitted('drop the password-change columns');

    // ...
}
```

**Keep the thin class rather than calling this one from the migration.** The call text in a `down()`
stays the package's own, which is what a package's architecture test scans for — authkit's
`MigrationStandardTest` and `RollbackGuardTest` both match the literal
`RollbackGuard::assertPermitted(`. Delegating also keeps the package's public surface where it was,
so a package that already shipped its own guard loses nothing by adopting this one.

## The escape hatch is configuration, not the environment file

`permitted()` reads its flag with `config()`, never `env()`. `config:cache` is routine on exactly the
servers where the guard matters, and `env()` reads null once the configuration is cached — which
would shut the escape hatch for the one operator who needs it, at the worst possible moment. The
message still names the environment variable, because that is how an operator sets the key.

Add the key to the package's own config file, defaulting to `false`:

```php
'rollback' => [
    'allowed' => env('AUTHKIT_ROLLBACK_ALLOWED', false),
],
```

## Which environments may roll back

`DEFAULT_ENVIRONMENTS` is `local`, `development`, `dev`, `testing`. `testing` is on the list because
a suite rebuilds its schema on every run, so a guard that refused there would stop the package being
testable at all.

A caller may pass its own list, which **replaces** the default rather than adding to it:

```php
Shared::permitted('laranail.authkit.rollback.allowed', environments: ['local']);
```

## Guard

`tests/Feature/RollbackGuardTest.php` pins four things: that production refuses; that the message
names the operation, the package, the environment and `<ENV_VAR>=true`; that the flag works from the
config repository while the process environment holds nothing, which is the state a cached
configuration leaves behind; and that a caller's own environment list replaces the default. The
environment loop carries a `staging` control, because without a refusal somewhere a loop of
permitted environments proves nothing.

Each assertion was checked for teeth by breaking the guard three ways — removing the `config()`
branch, ignoring the caller's list, dropping the env var from the message — and confirming that
each break reddens exactly one case.

---

[← Docs index](../../README.md#documentation)
