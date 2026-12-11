<?php

declare(strict_types=1);

use Illuminate\Database\Events\MigrationStarted;
use Simtabi\Laranail\Package\Tools\Database\GuardLines;
use Simtabi\Laranail\Package\Tools\Attributes\Destructive;
use Simtabi\Laranail\Package\Tools\Database\MigrationGuard;
use Simtabi\Laranail\Package\Tools\Database\GuardedOperation;
use Simtabi\Laranail\Package\Tools\Listeners\GuardMigrations;
use Simtabi\Laranail\Package\Tools\Exceptions\MigrationRefused;
use Simtabi\Laranail\Package\Tools\Providers\PackageToolsServiceProvider;

/**
 * The guard's whole value is that it refuses the right thing and says why, so these pin the
 * refusal, the message, every opt-out, and -- the two that cost most if wrong -- that one
 * package's listener cannot guard another package's migration, and that a missing translation
 * still produces a sentence rather than a translation key.
 */
const OWNER = 'laranail/example';

const GUARD_KEY = 'laranail.example.guard';

function guardFor(GuardedOperation $operation, string $environment = 'production'): MigrationGuard
{
    return new MigrationGuard(
        owner: OWNER,
        operation: $operation,
        environment: $environment,
        guarded: true,
        overridden: false,
        environments: ['local', 'testing'],
        overrideKey: GUARD_KEY . '.' . $operation->value . '.allowed',
        overrideEnvVar: 'EXAMPLE_' . strtoupper($operation->value) . '_ALLOWED',
    );
}

/** Writes a real migration file and returns the instance, so the listener sees a real path. */
function migrationFile(string $dir, string $name, string $attribute = ''): object
{
    if (! is_dir($dir)) {
        mkdir($dir, 0o777, true);
    }

    $file = $dir . DIRECTORY_SEPARATOR . $name . '.php';

    // This is the attribute placement the docs show. If it were wrong, this require would be a
    // parse error and every listener case below would fail -- which is the point.
    file_put_contents($file, <<<SOURCE
        <?php
        use Illuminate\\Database\\Migrations\\Migration;
        return new {$attribute} class extends Migration {
            public function up(): void {}
            public function down(): void {}
        };
        SOURCE);

    return require $file;
}

it('refuses a rollback in production and says how to allow it', function (): void {
    $refuse = static fn (): never => throw_unless(false, 'unreachable');

    try {
        guardFor(GuardedOperation::Rollback)->check('roll back 2026_01_01_create_tokens');
        $refuse();
    } catch (MigrationRefused $e) {
        expect($e->getMessage())
            ->toContain(OWNER)
            ->toContain('refuses to')
            ->toContain('roll back 2026_01_01_create_tokens')
            ->toContain('production')
            ->toContain('local/testing')
            ->toContain('EXAMPLE_ROLLBACK_ALLOWED=true')
            // The default consequence, since this migration carries no attribute.
            ->toContain('this destroys data')
            // Never the raw translation key.
            ->not->toContain('migration-guard.refused');
    }
});

it('permits a rollback in the environments the package named', function (): void {
    expect(guardFor(GuardedOperation::Rollback, 'local')->permitted())->toBeTrue()
        ->and(guardFor(GuardedOperation::Rollback, 'testing')->permitted())->toBeTrue()
        ->and(guardFor(GuardedOperation::Rollback, 'production')->permitted())->toBeFalse();
});

it('guards the forward direction only when a package asks for it', function (): void {
    // The asymmetry is the reason this is an enum rather than a boolean.
    expect(GuardedOperation::Rollback->guardedByDefault())->toBeTrue()
        ->and(GuardedOperation::Migrate->guardedByDefault())->toBeFalse();
});

it('tells an operator in a shared environment that it is excluded on purpose', function (): void {
    $message = '';

    try {
        guardFor(GuardedOperation::Rollback, 'staging')->check('roll back x');
    } catch (MigrationRefused $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBeEmpty()
        ->and($message)->toContain('"staging" is deliberately not permitted by default')
        // It names the key that opts in, not the one that forces it through.
        ->and($message)->toContain(GUARD_KEY . '.rollback.environments');
});

it('never treats a shared environment as a safe one', function (): void {
    // This is SHARED_ENVIRONMENTS' caller: without it the constant would only be a comment, and
    // nothing would stop a later edit moving "staging" into the defaults.
    $overlap = array_intersect(
        MigrationGuard::DEFAULT_ENVIRONMENTS,
        MigrationGuard::SHARED_ENVIRONMENTS,
    );

    expect(MigrationGuard::DEFAULT_ENVIRONMENTS)->not->toBeEmpty()
        ->and(MigrationGuard::SHARED_ENVIRONMENTS)->not->toBeEmpty()
        ->and($overlap)->toBe([]);
});

it('produces a sentence even when no translation resolves', function (): void {
    // trans() hands back the key it was given when a namespace was never loaded. A guard that
    // printed that would refuse a production rollback with the words
    // "laranail/package-tools::migration-guard.refused".
    expect(GuardLines::line('no_such_line', [], fallback: 'a plain sentence'))
        ->toBe('a plain sentence');

    $flatten = static function (array $lines, string $prefix = '') use (&$flatten): array {
        $flat = [];

        foreach ($lines as $key => $value) {
            $flat = is_array($value)
                ? $flat + $flatten($value, $prefix . $key . '.')
                : $flat + [$prefix . $key => $value];
        }

        return $flat;
    };

    $shipped = $flatten(require __DIR__ . '/../../lang/en/migration-guard.php');

    expect($shipped)->toHaveCount(count(GuardLines::FALLBACKS))
        ->and($shipped)->toBe(GuardLines::FALLBACKS);
});

it('registers the translation namespace from its own provider', function (): void {
    // This package's suite does not boot its own provider, so the fallback above would carry every
    // message and nothing would notice the wiring was wrong. Register it the way a consumer's
    // application does -- discovery -- and read the live loader rather than the provider source.
    expect(array_keys(Lang::getLoader()->namespaces()))->not->toContain(GuardLines::NAMESPACE);

    app()->register(PackageToolsServiceProvider::class);

    expect(array_keys(Lang::getLoader()->namespaces()))->toContain(GuardLines::NAMESPACE)
        // The slash form, so a published override is read back from lang/vendor/laranail/package-tools.
        ->and(GuardLines::NAMESPACE)->toBe('laranail/package-tools')
        // Resolved through the translator, not through the fallback.
        ->and(trans(GuardLines::NAMESPACE . '::migration-guard.default_consequence'))
        ->toBe('this destroys data');

    // And the real message now comes out of the lang file with its placeholders in the right
    // order -- the bug the fallback had, which Laravel's own translator sorts around.
    try {
        guardFor(GuardedOperation::Rollback)->check('roll back x');
    } catch (MigrationRefused $e) {
        expect($e->getMessage())->toContain('Run it in local/testing');
    }
});

it('guards the migrations a package owns, and no others', function (): void {
    $root = sys_get_temp_dir() . '/laranail-guard-' . bin2hex(random_bytes(6));
    $owned = $root . '/package/database/migrations';

    $listener = new GuardMigrations(
        migrationsPath: $owned,
        guard: static fn (GuardedOperation $operation): MigrationGuard => guardFor($operation),
    );

    $ours = migrationFile($owned, '2026_01_01_000000_create_tokens_table');
    $sibling = migrationFile($root . '/other/database/migrations', '2026_01_01_000001_create_other_table');
    // A sibling directory whose name merely starts the same way. Without the trailing separator
    // in the path test, this one is guarded as if it were ours.
    $lookalike = migrationFile($owned . '-old', '2026_01_01_000002_create_legacy_table');

    expect(static fn () => $listener->handle(new MigrationStarted($ours, 'down', 'create_tokens_table')))
        ->toThrow(MigrationRefused::class)
        ->and(static fn () => $listener->handle(new MigrationStarted($sibling, 'down', 'create_other_table')))
        ->not->toThrow(MigrationRefused::class)
        ->and(static fn () => $listener->handle(new MigrationStarted($lookalike, 'down', 'create_legacy_table')))
        ->not->toThrow(MigrationRefused::class)
        // up() is untouched without the attribute, whoever owns the file.
        ->and(static fn () => $listener->handle(new MigrationStarted($ours, 'up', 'create_tokens_table')))
        ->not->toThrow(MigrationRefused::class);
});

it('honours the attribute on a published migration but not inside another package', function (): void {
    $root = sys_get_temp_dir() . '/laranail-guard-' . bin2hex(random_bytes(6));
    $owned = $root . '/package/database/migrations';
    $mark = '#[\\' . Destructive::class . '(consequence: "the legacy secrets are lost", destructiveUp: true)]';

    $listener = new GuardMigrations(
        migrationsPath: $owned,
        guard: static fn (GuardedOperation $operation): MigrationGuard => guardFor($operation),
    );

    // Published out of the package into the application's own folder: the path test cannot see it,
    // so the attribute is what brings it back under the guard.
    $published = migrationFile($root . '/app/database/migrations', '2026_01_01_000003_drop_legacy_secret', $mark);
    // The same attribute inside a sibling package's vendor directory. Every listening package sees
    // every migration, so without the vendor test the first listener to run would refuse this one
    // naming its own package, config key and env var -- a switch that does not control it.
    $vendored = migrationFile($root . '/app/vendor/other/pkg/database/migrations', '2026_01_01_000004_drop_theirs', $mark);

    expect(static fn () => $listener->handle(new MigrationStarted($published, 'up', 'drop_legacy_secret')))
        ->toThrow(MigrationRefused::class, 'the legacy secrets are lost')
        ->and(static fn () => $listener->handle(new MigrationStarted($vendored, 'up', 'drop_theirs')))
        ->not->toThrow(MigrationRefused::class)
        ->and(static fn () => $listener->handle(new MigrationStarted($vendored, 'down', 'drop_theirs')))
        ->not->toThrow(MigrationRefused::class);
});
