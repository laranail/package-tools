<?php

declare(strict_types=1);

use Simtabi\Laranail\Package\Tools\Support\RollbackGuard;

/**
 * `migrate:rollback` is one keystroke from `migrate`, and a package's `down()` drops whatever its
 * `up()` created. The schema comes back on the next migrate; the rows do not. These assertions pin
 * the three things a consuming package depends on: that production refuses, that the message names
 * the package and the switch, and that the switch works from configuration rather than the
 * environment file.
 */
const PACKAGE = 'laranail/example';

const CONFIG_KEY = 'laranail.example.rollback.allowed';

const ENV_VAR = 'LARANAIL_EXAMPLE_ROLLBACK_ALLOWED';

it('says what it refused, where, and how to allow it', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    $assert = static fn (string $operation = 'drop the password history'): Closure => static fn () => RollbackGuard::assertPermitted(
        operation: $operation,
        package: PACKAGE,
        configKey: CONFIG_KEY,
        envVar: ENV_VAR,
    );

    expect($assert('drop the password history'))
        ->toThrow(RuntimeException::class, 'drop the password history')
        ->and($assert())->toThrow(RuntimeException::class, PACKAGE)
        ->and($assert())->toThrow(RuntimeException::class, 'production')
        ->and($assert())->toThrow(RuntimeException::class, ENV_VAR . '=true');
});

it('lets an operator who means it through, from configuration rather than the environment file', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    expect(RollbackGuard::permitted(CONFIG_KEY))->toBeFalse();

    // config(), not env(): `config:cache` is routine on exactly these servers, and env() reads null
    // once the configuration is cached, which would shut the escape hatch when it is needed. Caching
    // is what this case reproduces -- the value is present in the config repository and absent from
    // the process environment, which is the state a cached configuration leaves behind.
    config()->set(CONFIG_KEY, true);

    expect(getenv(ENV_VAR))->toBeFalse()
        ->and(RollbackGuard::permitted(CONFIG_KEY))->toBeTrue();

    expect(static fn () => RollbackGuard::assertPermitted(
        operation: 'drop the password history',
        package: PACKAGE,
        configKey: CONFIG_KEY,
        envVar: ENV_VAR,
    ))->not->toThrow(RuntimeException::class);
});

it('allows a rollback in every environment that rebuilds its schema, this suite included', function (): void {
    // A suite rolls back on every run, so a guard that refused in `testing` would stop a package
    // being testable at all -- and `local` is where a developer rebuilds all day.
    expect(RollbackGuard::DEFAULT_ENVIRONMENTS)->toBe(['local', 'development', 'dev', 'testing']);

    foreach (RollbackGuard::DEFAULT_ENVIRONMENTS as $environment) {
        app()->detectEnvironment(static fn (): string => $environment);

        expect(RollbackGuard::permitted(CONFIG_KEY))->toBeTrue($environment . ' must be allowed to roll back');
    }

    app()->detectEnvironment(static fn (): string => 'staging');

    // The control: without a refusal somewhere, the loop above proves nothing.
    expect(RollbackGuard::permitted(CONFIG_KEY))->toBeFalse();
});

it('lets a package narrow or widen the environments it will roll back in', function (): void {
    app()->detectEnvironment(static fn (): string => 'staging');

    expect(RollbackGuard::permitted(CONFIG_KEY, ['staging']))->toBeTrue()
        ->and(RollbackGuard::permitted(CONFIG_KEY))->toBeFalse();

    // A caller's own list replaces the default rather than adding to it, so a narrowed list refuses
    // an environment the default would have allowed.
    app()->detectEnvironment(static fn (): string => 'local');

    expect(RollbackGuard::permitted(CONFIG_KEY, ['staging']))->toBeFalse();

    expect(static fn () => RollbackGuard::assertPermitted(
        operation: 'drop the password history',
        package: PACKAGE,
        configKey: CONFIG_KEY,
        envVar: ENV_VAR,
        environments: ['staging'],
    ))->toThrow(RuntimeException::class, 'staging');
});
