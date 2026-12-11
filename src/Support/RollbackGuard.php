<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Support;

use RuntimeException;

/**
 * Refuse a migration rollback that would destroy data the package cannot put back, outside the
 * environments where rebuilding the schema is part of the normal workflow.
 *
 * `php artisan migrate:rollback` is one keystroke from `php artisan migrate`, and a package's
 * `down()` drops whatever its `up()` created: columns holding enrolled two-factor secrets and
 * recovery codes, tables holding issued tokens, passkeys or password history. Nothing in the
 * framework asks whether that is intended, and a rollback is not a reversible operation -- the
 * schema comes back, the rows do not.
 *
 * `testing` is on the default list because a suite rebuilds its schema on every run, and a suite
 * that could not roll back could not run.
 *
 * Each package passes its own name, config key and environment-variable name, so the refusal names
 * the package that refused and the switch that would allow it. A package keeps a thin class of its
 * own that supplies those three and delegates here, rather than calling this directly from its
 * migrations: the call text in a `down()` stays the package's own, which is what its architecture
 * tests scan for. `laranail/authkit`'s `Support\RollbackGuard` is the reference.
 *
 * @deprecated 0.1.18 Superseded by {@see \Simtabi\Laranail\Package\Tools\Database\MigrationGuard},
 *             which guards `up()` as well as `down()`, takes its settings from a per-operation
 *             config block, and pairs with
 *             {@see \Simtabi\Laranail\Package\Tools\Listeners\GuardMigrations} so migrations
 *             carry no guard code at all. Earliest release that could remove this: 1.0.
 *
 *             This class is frozen rather than delegating, and that is deliberate. Its message
 *             text and its four-entry {@see self::DEFAULT_ENVIRONMENTS} are asserted by committed
 *             tests in two packages (`laranail/authkit`'s `RollbackGuardTest` reads the constant;
 *             `laranail/password-history`'s matches the message), so routing it through the new
 *             guard would change observable behaviour in packages that have not opted in --
 *             a removal in disguise. New code uses `MigrationGuard`; existing callers keep
 *             working, unchanged, until they migrate deliberately.
 */
final class RollbackGuard
{
    /** @var list<string> */
    public const array DEFAULT_ENVIRONMENTS = ['local', 'development', 'dev', 'testing'];

    /**
     * @param string $operation what the rollback would do, as a verb phrase: "drop the password-change columns"
     * @param string $package the composer name of the package refusing, e.g. "laranail/authkit"
     * @param string $configKey the boolean config key that allows it, e.g. "laranail.authkit.rollback.allowed"
     * @param string $envVar the environment variable that sets that key, named in the message
     * @param list<string>|null $environments the environments that may roll back; null uses DEFAULT_ENVIRONMENTS
     *
     * @throws RuntimeException
     */
    public static function assertPermitted(
        string $operation,
        string $package,
        string $configKey,
        string $envVar,
        ?array $environments = null,
    ): void {
        $environments ??= self::DEFAULT_ENVIRONMENTS;

        if (self::permitted($configKey, $environments)) {
            return;
        }

        // @facade-call-exempt: a migration has no container to inject into; the guard reads the live environment.
        $environment = (string) app()->environment();

        throw new RuntimeException(sprintf(
            '%s refuses to %s in the "%s" environment: this destroys data, and the rows do not come '
            . 'back with the schema. Roll back in %s, or set %s=true if it really is intended -- '
            . 'take a backup first.',
            $package,
            $operation,
            $environment,
            implode('/', $environments),
            $envVar,
        ));
    }

    /**
     * @param list<string>|null $environments null uses DEFAULT_ENVIRONMENTS
     */
    public static function permitted(string $configKey, ?array $environments = null): bool
    {
        // `config()`, not `env()`: `config:cache` is routine on exactly the servers where this
        // guard matters, and `env()` reads null once the configuration is cached -- which would shut
        // the escape hatch for the one operator who needs it, at the worst possible moment.
        // @facade-call-exempt: a migration has no container to inject into; the guard reads the live configuration.
        if (filter_var(config($configKey, false), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        // @facade-call-exempt: a migration has no container to inject into; the guard reads the live environment.
        return in_array(strtolower((string) app()->environment()), $environments ?? self::DEFAULT_ENVIRONMENTS, true);
    }
}
