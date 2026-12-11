<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Attributes;

use Attribute;

/**
 * Marks a migration as destroying data.
 *
 * On its own it describes the rollback, which {@see \Simtabi\Laranail\Package\Tools\Listeners\GuardMigrations}
 * already guards for every migration a package owns; its value there is the per-migration
 * `$consequence`. Set `$destructiveUp` when `up()` itself destroys data -- dropping a column whose
 * contents were moved somewhere else, say -- which is the only way that direction is guarded at all.
 *
 * `$consequence` is plain text or a translation key, such as
 * `laranail/authkit::guard.consequences.legacy_secret`. A key that resolves to nothing is printed
 * as given, so a typo degrades to an odd-looking sentence rather than to silence.
 *
 * A migration file is an anonymous class, and the attribute goes on the CLASS, not before `return`:
 *
 *     return new #[Destructive(destructiveUp: true)] class extends Migration { ... };
 *
 * `#[Destructive] return new class ...` is a parse error -- PHP rejects an attribute before a
 * statement -- so a package that documents that form ships an example nobody can run.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Destructive
{
    public function __construct(
        public ?string $consequence = null,
        public bool $destructiveUp = false,
    ) {}
}
