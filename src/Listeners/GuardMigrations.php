<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Listeners;

use Closure;
use ReflectionClass;
use Illuminate\Database\Events\MigrationStarted;
use Simtabi\Laranail\Package\Tools\Database\GuardLines;
use Simtabi\Laranail\Package\Tools\Attributes\Destructive;
use Simtabi\Laranail\Package\Tools\Database\MigrationGuard;
use Simtabi\Laranail\Package\Tools\Database\GuardedOperation;
use Simtabi\Laranail\Package\Tools\Exceptions\MigrationRefused;

/**
 * Guards a package's migrations before each `up()` or `down()` runs, so the migrations themselves
 * carry no guard code at all.
 *
 * A package registers one of these in its provider:
 *
 *     Event::listen(MigrationStarted::class, [new GuardMigrations(
 *         migrationsPath: $migrations,
 *         guard: AuthKitMigrations::guard(...),
 *         defaultConsequence: 'laranail/authkit::guard.consequences.default',
 *     ), 'handle']);
 *
 * Two things decide whether a migration is this package's business, and the second is narrower
 * than it looks:
 *
 *  - it lives under `$migrationsPath` (with a trailing separator, so `migrations-old` cannot match
 *    `migrations` by prefix); or
 *  - it carries {@see Destructive} AND is the application's own file, not one inside `vendor/`.
 *
 * That second clause covers a migration the application published out of a package into its own
 * folder, which the path check cannot see. It deliberately does NOT cover an attributed migration
 * in someone else's vendor directory: every package that registers a listener sees every
 * migration, so without the vendor test the first listener to run would guard a sibling package's
 * migration under its own owner name, config key and env var -- refusing with a switch that does
 * not control it.
 */
final readonly class GuardMigrations
{
    /**
     * @param Closure(GuardedOperation): MigrationGuard $guard builds this package's guard
     * @param string|null $defaultConsequence plain text or a translation key
     */
    public function __construct(
        private string $migrationsPath,
        private Closure $guard,
        private ?string $defaultConsequence = null,
    ) {}

    /** @throws MigrationRefused */
    public function handle(MigrationStarted $event): void
    {
        $reflection = new ReflectionClass($event->migration);
        $file = (string) $reflection->getFileName();
        $marker = ($reflection->getAttributes(Destructive::class)[0] ?? null)?->newInstance();

        if (! $this->concerns($file, $marker)) {
            return;
        }

        // The consequence travels with the operation: a migration reaches the forward direction
        // only by carrying the attribute, so there the attribute's own wording always applies.
        [$operation, $consequence] = match ($event->method) {
            'down' => [GuardedOperation::Rollback, $marker?->consequence],
            // Only an explicit marker guards the forward direction. A destructive `up()` is
            // otherwise a normal part of a deploy.
            'up' => $marker?->destructiveUp === true
                ? [GuardedOperation::Migrate, $marker->consequence]
                : [null, null],
            default => [null, null],
        };

        if ($operation === null) {
            return;
        }

        $action = GuardLines::line("actions.{$operation->value}", [
            // $event->name is the migration's own name, which the migrator already resolved --
            // no need to re-derive it from the path.
            'migration' => (string) ($event->name ?? pathinfo($file, PATHINFO_FILENAME)),
        ]);

        ($this->guard)($operation)->check($action, $consequence ?? $this->defaultConsequence);
    }

    private function concerns(string $file, ?Destructive $marker): bool
    {
        if ($this->ownsFile($file)) {
            return true;
        }

        return $marker instanceof Destructive && ! $this->insideVendor($file);
    }

    private function ownsFile(string $file): bool
    {
        $path = realpath($this->migrationsPath) ?: $this->migrationsPath;

        // The trailing separator is load-bearing: without it `…/migrations` matches
        // `…/migrations-old/2026_01_01_x.php` by prefix and guards a directory it does not own.
        return str_starts_with(
            realpath($file) ?: $file,
            rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR,
        );
    }

    private function insideVendor(string $file): bool
    {
        $real = realpath($file) ?: $file;
        $sep = DIRECTORY_SEPARATOR;

        return str_contains($real, $sep . 'vendor' . $sep);
    }
}
