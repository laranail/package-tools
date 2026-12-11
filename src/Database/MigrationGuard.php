<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Database;

use Psr\Log\LoggerInterface;
use Simtabi\Laranail\Package\Tools\Exceptions\MigrationRefused;

/**
 * Refuses a destructive migration step outside the environments where rebuilding the schema is
 * normal. The schema comes back; the rows do not.
 *
 * Each operation has its own config block under `{$configKey}.{$operation}`:
 *
 *   guarded       whether the operation is checked at all
 *   allowed       an escape hatch that permits it anywhere
 *   environments  where it is always permitted
 *
 * A package supplies its own owner name, config key and env prefix, so the refusal names the
 * package that refused and the switch that would allow it. Nothing is hardcoded here but the
 * environment lists.
 *
 * NOT covered: `migrate:fresh` and `db:wipe` drop tables without running migration code, so no
 * migration event fires and nothing below is consulted. Block those with
 * `DB::prohibitDestructiveCommands()` in a production-only provider -- the two guards are
 * complementary, and neither substitutes for the other.
 */
final readonly class MigrationGuard
{
    /**
     * Environments where the schema is routinely rebuilt and losing rows costs nothing.
     *
     * @var list<string>
     */
    public const array DEFAULT_ENVIRONMENTS = [
        // local machines
        'local', 'localhost', 'dev', 'devel', 'develop', 'development',
        // automated tests
        'test', 'tests', 'testing', 'ci', 'dusk', 'e2e',
        // throwaway environments
        'sandbox', 'scratch', 'playground', 'ephemeral',
    ];

    /**
     * Not production, but shared, and often holding real or hard-to-rebuild data. Never permitted
     * by default; an application opts in by naming one in its own `environments` list.
     *
     * This is not documentation: a refusal in one of these names it and says how to allow it
     * ({@see self::sharedEnvironmentNote()}), and a test asserts the two lists stay disjoint, so
     * nobody can quietly move `staging` into the defaults.
     *
     * @var list<string>
     */
    public const array SHARED_ENVIRONMENTS = [
        'staging', 'stage', 'preprod', 'pre-production',
        'uat', 'qa', 'demo', 'preview', 'review', 'integration',
    ];

    /** @param list<string> $environments */
    public function __construct(
        private string $owner,
        private GuardedOperation $operation,
        private string $environment,
        private bool $guarded,
        private bool $overridden,
        private array $environments = self::DEFAULT_ENVIRONMENTS,
        private string $overrideKey = '',
        private ?string $overrideEnvVar = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * Builds a guard for one operation from a package's config block.
     *
     * `$envPrefix` names the escape hatch shown in the refusal: `AUTHKIT` gives
     * `AUTHKIT_ROLLBACK_ALLOWED` or `AUTHKIT_MIGRATE_ALLOWED`.
     */
    public static function fromConfig(
        string $owner,
        string $configKey,
        GuardedOperation $operation,
        ?string $envPrefix = null,
    ): self {
        $key = "{$configKey}.{$operation->value}";

        // @facade-call-exempt: migrations resolve nothing by injection.
        $environments = config("{$key}.environments", self::DEFAULT_ENVIRONMENTS);

        return new self(
            owner: $owner,
            operation: $operation,
            // @facade-call-exempt: the live environment, read where the migration runs.
            environment: self::normalise((string) app()->environment()),
            guarded: filter_var(
                // @facade-call-exempt: as above.
                config("{$key}.guarded", $operation->guardedByDefault()),
                FILTER_VALIDATE_BOOLEAN,
            ),
            // `config()`, not `env()`: `config:cache` is routine on exactly the servers where this
            // guard matters, and `env()` reads null once the configuration is cached -- which would
            // shut the escape hatch for the one operator who needs it, at the worst moment.
            // @facade-call-exempt: as above.
            overridden: filter_var(config("{$key}.allowed", false), FILTER_VALIDATE_BOOLEAN),
            environments: array_values(array_map(
                static fn (mixed $name): string => self::normalise((string) $name),
                is_array($environments) ? $environments : self::DEFAULT_ENVIRONMENTS,
            )),
            overrideKey: "{$key}.allowed",
            overrideEnvVar: $envPrefix === null
                ? null
                : strtoupper("{$envPrefix}_{$operation->value}_ALLOWED"),
            // @facade-call-exempt: the listener is built in a provider; the logger is optional.
            logger: logger(),
        );
    }

    /** @throws MigrationRefused */
    public function check(string $action, ?string $consequence = null): void
    {
        if ($this->permitted()) {
            if ($this->guarded && $this->overridden && ! $this->inSafeEnvironment()) {
                // Fixed English on purpose: a log line has to stay greppable across locales.
                $this->logger?->warning("{$this->owner} {$this->operation->value} guard override used", [
                    'action'      => $action,
                    'environment' => $this->environment,
                ]);
            }

            return;
        }

        throw MigrationRefused::for(
            owner: $this->owner,
            operation: $this->operation,
            action: $action,
            consequence: $consequence,
            environment: $this->environment,
            environments: $this->environments,
            overrideKey: $this->overrideKey,
            overrideEnvVar: $this->overrideEnvVar,
            note: $this->sharedEnvironmentNote(),
        );
    }

    public function permitted(): bool
    {
        return ! $this->guarded || $this->overridden || $this->inSafeEnvironment();
    }

    public function inSafeEnvironment(): bool
    {
        return in_array($this->environment, $this->environments, true);
    }

    /**
     * Whether this is a shared non-production environment the application has not opted in.
     */
    public function inSharedEnvironment(): bool
    {
        return in_array($this->environment, self::SHARED_ENVIRONMENTS, true)
            && ! $this->inSafeEnvironment();
    }

    private static function normalise(string $name): string
    {
        return strtolower(trim($name));
    }

    private function sharedEnvironmentNote(): ?string
    {
        if (! $this->inSharedEnvironment() || $this->overrideKey === '') {
            return null;
        }

        return GuardLines::line('shared_note', [
            'environment' => $this->environment,
            'key'         => str_replace('.allowed', '.environments', $this->overrideKey),
        ]);
    }
}
