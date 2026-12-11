<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Database;

/**
 * The migration steps a package can guard.
 *
 * The two are not symmetrical, which is the whole reason this is an enum rather than a boolean:
 * a rollback is almost never intended in production, and a destructive `up()` is an ordinary part
 * of a reviewed deploy. {@see self::guardedByDefault()} carries that asymmetry so each package
 * does not have to restate it.
 */
enum GuardedOperation: string
{
    case Rollback = 'rollback';
    case Migrate = 'migrate';

    /**
     * Whether this operation is guarded when the application's configuration says nothing.
     */
    public function guardedByDefault(): bool
    {
        return match ($this) {
            // One keystroke from `migrate`, and almost never intended in production.
            self::Rollback => true,
            // A destructive `up()` is a normal, reviewed part of a production deploy. Guarding it
            // by default would refuse the deploy it is part of.
            self::Migrate => false,
        };
    }

    /**
     * The operation's name for a message, translated.
     *
     * @see GuardLines::line() for why a missing translation falls back rather than printing a key.
     */
    public function label(): string
    {
        return GuardLines::line("operations.{$this->value}", fallback: $this->value);
    }
}
