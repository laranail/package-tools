<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Exceptions;

use RuntimeException;
use Simtabi\Laranail\Package\Tools\Database\GuardLines;
use Simtabi\Laranail\Package\Tools\Database\GuardedOperation;

/**
 * A destructive migration step this environment is not allowed to run.
 *
 * Extends `RuntimeException` so existing `expect(...)->toThrow(RuntimeException::class)` guards in
 * consuming packages keep matching; catch this class when the distinction matters.
 */
final class MigrationRefused extends RuntimeException
{
    /**
     * @param list<string> $environments
     */
    public static function for(
        string $owner,
        GuardedOperation $operation,
        string $action,
        ?string $consequence,
        string $environment,
        array $environments,
        string $overrideKey,
        ?string $overrideEnvVar,
        ?string $note = null,
    ): self {
        $override = match (true) {
            // No key to name: a guard built by hand in a test, not from config.
            $overrideKey === ''      => '',
            $overrideEnvVar === null => GuardLines::line('override', ['key' => $overrideKey]),
            default                  => GuardLines::line('override_with_env', [
                'key' => $overrideKey,
                'env' => $overrideEnvVar,
            ]),
        };

        return new self(trim(GuardLines::line('refused', [
            'owner'        => $owner,
            'action'       => $action,
            'operation'    => $operation->label(),
            'environment'  => $environment,
            'consequence'  => self::resolveConsequence($consequence),
            'environments' => implode('/', $environments),
            'override'     => $override,
        ]) . ($note === null ? '' : ' ' . $note)));
    }

    /**
     * Accepts plain text or a translation key. An unresolvable key comes back unchanged, so a typo
     * reads as an odd sentence rather than vanishing.
     */
    private static function resolveConsequence(?string $consequence): string
    {
        if ($consequence === null || $consequence === '') {
            return GuardLines::line('default_consequence');
        }

        // @facade-call-exempt: resolved at throw time, outside the container.
        return (string) trans($consequence);
    }
}
