<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Database;

/**
 * Resolves this package's `migration-guard` lines, with a built-in English fallback.
 *
 * The fallback is the point. `trans()` returns the key unchanged when a namespace was never
 * loaded, so a guard whose message went only through the translator can refuse a production
 * rollback with the words `laranail/package-tools::migration-guard.refused` -- which tells the
 * operator nothing, at the one moment the message is the entire value of the guard. The package's
 * provider is auto-discovered and normally loads the namespace, but a consumer that disables
 * discovery, or a migration run before boot completes, must still get a sentence.
 *
 * Logs are deliberately NOT routed through here: they stay in fixed English so they stay
 * searchable across locales.
 */
final class GuardLines
{
    public const string NAMESPACE = 'laranail/package-tools';

    /**
     * Mirrors `lang/en/migration-guard.php`. A test asserts the two agree, so a new line cannot be
     * added to one and forgotten in the other.
     *
     * @var array<string, string>
     */
    public const array FALLBACKS = [
        'refused' => ':owner refuses to :action during a :operation in the ":environment" '
            . 'environment: :consequence, and the rows do not come back with the schema. '
            . 'Run it in :environments:override. Take a backup first.',
        'override'            => ', or set :key if it really is intended',
        'override_with_env'   => ', or set :key (:env=true) if it really is intended',
        'default_consequence' => 'this destroys data',
        'shared_note'         => '":environment" is deliberately not permitted by default: it is not '
            . 'production, but it is shared and often holds data nobody can rebuild. Add it to '
            . ':key to allow it there.',
        'operations.rollback' => 'rollback',
        'operations.migrate'  => 'migration',
        'actions.rollback'    => 'roll back :migration',
        'actions.migrate'     => 'run :migration',
    ];

    private const string GROUP = 'migration-guard';

    /**
     * @param array<string, string> $replace
     */
    public static function line(string $key, array $replace = [], ?string $fallback = null): string
    {
        $full = self::NAMESPACE . '::' . self::GROUP . '.' . $key;

        // @facade-call-exempt: a migration resolves nothing by injection; the listener is built in a provider.
        $line = (string) trans($full, $replace);

        // trans() hands back the key when it cannot resolve it. That is the signal, and the only
        // one available -- there is no "missing" return value to check.
        if ($line !== $full) {
            return $line;
        }

        return self::interpolate(self::FALLBACKS[$key] ?? $fallback ?? $key, $replace);
    }

    /**
     * @param array<string, string> $replace
     */
    private static function interpolate(string $line, array $replace): string
    {
        // Longest key first, which is what Laravel's own translator does and for the same reason:
        // `:environment` is a prefix of `:environments`, so replacing in the array's order turns
        // "Run it in :environments" into "Run it in productions". Found by the test, not by eye.
        uksort($replace, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($replace as $name => $value) {
            $line = str_replace(':' . $name, $value, $line);
        }

        return $line;
    }
}
