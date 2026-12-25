# Changelog

All notable changes to `laranail/package-tools` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.20] - 2027-01-05

### Changed

- The package's author address is now the community inbox, `opensource@simtabi.com`.
- The issue form's security link now goes to `security@simtabi.com`, the disclosure address.
- The `v0.1.19` GitHub release has no `package-tools.cdx.json` SBOM asset. Its Release workflow run was
  refused before any step ran, because the GitHub account was billing-locked, and the release was then
  published without the SBOM. GitHub does not accept assets on a published release once immutable
  releases are on, so the file cannot be added afterwards, and deleting the release would retire the
  `v0.1.19` tag name for good. The code, tag and release notes are complete; only the SBOM is missing,
  and `v0.1.20` carries it again once the Release workflow can run.

## [0.1.19] - 2026-12-15

### Changed -- `laravel/framework` floor raised to 13.46

- `laravel/framework` now requires `^13.46`. Releases from 13.0.0 to 13.45.x are named by security
  advisories published on 2026-11-17, 2026-11-24, 2026-12-02 and 2026-12-09, and Composer's security
  blocking refuses them, so no installation could resolve to them anyway; the constraint now says so.

### Fixed

- The script tests run `python3 -I`, so a child cannot import a module out of the script's own
  directory or the working directory. `VerifyReleasePublishScriptTest`'s controls case writes a
  sabotaged copy of `verify-release-publish.py` into the temp directory and runs it from there; a
  stray `enum.py` left in that shared directory was imported in place of the stdlib's, so `import re`
  failed, the script died before printing anything, and the case read as a broken matcher on a
  correct script. The copy now also gets a directory of its own. The script itself is unchanged, and
  the case still fails when the control reporting is removed.
- `VerifyReleasePublishScriptTest` removes the temp directories and script copies it creates. Each
  run had been leaving ten `release-publish-*` repositories and a sabotaged copy of the script
  behind: 424 directories and 36 copies had built up in the shared temp directory, which is the same
  directory whose contents broke the controls case, so the leak and the failure share a cause.
- Every script test runs its python with `-I`, not only the release-publish ones: 10 further
  invocations across `ApplyBranchRulesetScriptTest`, `ApplyTagRulesetScriptTest`,
  `ResetReleaseTagsScriptTest`, `VerifyActionPinsFormTest`, `VerifyCredentialGuardCopiesScriptTest`
  and `VerifyTraitCopiesScriptTest`. With a module named after a stdlib one planted beside a copy of
  `apply-tag-ruleset.py` or `apply-branch-ruleset.py`, a bare `python3` loads it and the script dies;
  under `-I` both run. `apply-branch-ruleset.py` still finds PyYAML, because a virtualenv interpreter
  resolves its own `site-packages` and `-I` does not touch that.

- `scripts/apply-rulesets.sh` reads `delete_branch_on_merge` back out of the API's own response and
  fails when it disagrees with what was asked for. It used to pipe the response to `/dev/null` and
  echo its own intent, so a PATCH that was accepted and did not take effect reported success:
  `laranail/password` printed `delete_branch_on_merge=true` on 2026-12-15 while the setting read
  back `false`, and nothing failed. The successful line now says the value was read back.

- The README sent vulnerability reports to `opensource@simtabi.com`, the community inbox. It now names
  `security@simtabi.com`, the address `SECURITY.md` already used.
- The branch ruleset grants the repository admin role a bypass, in `pull_request` mode: a pull
  request can be merged when its checks cannot report, and a direct push to the default branch is
  still refused. Without it, an outage that stops checks reporting leaves the default branch
  unmergeable by everyone, and the only way out is deleting the ruleset that is meant to protect
  it. `laranail/username` reached that state on 2026-12-15, refusing an administrator's merge with
  "7 of 7 required status checks are failing" while every Actions job on the account was refused
  before running a step.
- `scripts/apply-rulesets.sh` and `scripts/apply-branch-ruleset.py` refuse a `--pr` that is not a
  number, or has no value, with exit 2 before anything is written. A placeholder pasted as written
  (`--pr NUMBER`) used to reach `gh pr view NUMBER`, which reads it as a branch name, and the wrapper
  had already changed `delete_branch_on_merge` by then.
- A failing branch ruleset no longer skips the tag ruleset (`set -e` ended the wrapper). Each exit
  status is kept, both are named, and the first failure becomes the wrapper's own.
- A failed `gh` call in either ruleset script is one `error:` line, not a Python traceback.
- A job that ended with no steps, or a run that ended `startup_failure`, is reported as never
  having started (a billing or quota block) instead of as a failing test, or as "nothing to
  require".
- `scripts/apply-branch-ruleset.py` imports PyYAML only when it reads a workflow, so its argument
  checks and GitHub errors report themselves on a Python without it.

### Added

- `apply-branch-ruleset.py --checks NAME` (repeatable) names the required checks by hand, for a
  repository whose Actions cannot run and so has no pull request that ran green. Each name must be
  renderable by a job on the default branch, in a workflow that runs on pull requests and has no path
  filter; `continue-on-error: true` is refused, and an expression is accepted and marked `NOT CHECKED`.
  Refused together with `--pr`. See [repository rulesets](docs/tools/repository-rulesets.md).
- `Testing\AssertsMigrationStandard::assertMigrationStandardIn()` holds a package's migrations to a
  dated name, a `hasTable()` check before a create, a `hasColumn()` check before an add-column, and a
  `down()`. Comments do not count as a check, the scan asserts a file floor, and an exemption needs a
  reason and fails when stale. See [migration standard](docs/tools/migration-standard.md).

### Removed

- `DoctorStatus::ansiColor()`, deprecated in 0.1.2 in favour of `color()` with `<fg=…>` markup, on the owner's
  instruction. Its only caller in the opensource and clientwork trees was this package's own `DoctorServiceTest`,
  whose two assertions now check `color()` instead. **Action on upgrade**: code calling it uses `color()` inside
  `<fg=…>` markup, which `--no-ansi` and piped output drop, as a raw escape sequence did not.
- `Support\RollbackGuard`, deprecated in 0.1.18, the release that introduced it, on the owner's
  instruction. It shipped in exactly one tag, `v0.1.18`. Measured across 245,761 PHP, Markdown, JSON and YAML
  files in the whole opensource and clientwork trees (vendor, node_modules, .git and caches pruned), the only references to it were its own test and
  docs, plus design notes; `laranail/password-history` moved its migrations to
  `Database\MigrationGuard` and dropped its delegator, and `laranail/authkit`'s class of the same name
  is a standalone implementation that never called this one. **Action on upgrade**: code calling it
  moves to `#[Destructive]` plus the `GuardMigrations` listener; see
  [migration guard](docs/tools/migration-guard.md). The released 0.1.18 section below is unchanged.

## [0.1.18] - 2026-12-11

### Added

- `Support\RollbackGuard` refuses a `migrate:rollback` that would destroy data the package cannot
  put back, outside `local`/`development`/`dev`/`testing`. Each package passes its own name, config
  key and environment-variable name, so the refusal names the package that refused and the switch
  that would allow it, and a package keeps a thin class of its own that delegates, so the call text
  in its `down()` stays its own. The escape hatch is read with `config()`, never `env()`, because
  `config:cache` is routine on exactly the servers where the guard matters and `env()` reads null
  once cached. See [rollback guard](docs/tools/rollback-guard.md).
- `Database\MigrationGuard` generalises that guard so each package's implementation is independent
  and reusable: two operations rather than one (`GuardedOperation::Rollback` and `Migrate`, with the
  asymmetry that a rollback is guarded by default and a destructive `up()` is not, because a
  destructive `up()` is an ordinary part of a reviewed deploy), a per-operation config block
  (`guarded`, `allowed`, `environments`), and `Listeners\GuardMigrations`, which checks the guard on
  the `MigrationStarted` event so migrations carry no guard code at all. `Attributes\Destructive`
  marks a migration with its own consequence and opts its `up()` into the guard. Messages come from
  `lang/en/migration-guard.php` under the `laranail/package-tools` namespace
  (`--tag=laranail::package-tools-lang`); log lines stay in fixed English so they remain searchable
  across locales. See [migration guard](docs/tools/migration-guard.md).
- `MigrationGuard::SHARED_ENVIRONMENTS` names the environments that are not production but are
  shared and often hold data nobody can rebuild (`staging`, `uat`, `qa`, `demo`, …). They are never
  permitted by default, a refusal in one of them says which key opts in, and a test asserts the list
  stays disjoint from the defaults.

### Deprecated

- `Support\RollbackGuard`, superseded by `Database\MigrationGuard`. It is frozen in place rather
  than delegating, and keeps working unchanged: its message text and its four-entry
  `DEFAULT_ENVIRONMENTS` are asserted by committed tests in `laranail/authkit` and
  `laranail/password-history`, so routing it through the new guard would change observable
  behaviour in packages that have not opted in. Earliest release that could remove it: 1.0.

### Fixed

- `scripts/apply-branch-ruleset.py` no longer requires a job that sets its own `continue-on-error`.
  Such a job passed on the evidence pull request often enough to be required, and then blocked
  every merge the first time it failed, since its check run still concludes failure. On 2026-12-10
  it made the informational PHP 8.6 legs of `laranail/authkit-social-login` and
  `laranail/authkit-preset` required. They are now printed as `ALLOWED-TO-FAIL` and left out; an
  expression value such as `${{ matrix.next }}` leaves the whole job out, since the script cannot
  tell which legs it lets fail.

## [0.1.17] - 2026-12-01

### Added

- `laranail-test-db` takes `principal: creator`: a PostgreSQL role with `LOGIN CREATEDB CREATEROLE
  NOSUPERUSER`, for a suite that asserts it runs as a restricted admin (db-console-webui's live
  tests). The helper asks dbpantry's `new-project` for it with `CREATOR=1` and reads it from
  `endpoints` as role `creator`. It refuses the principal with any connection but `pgsql`, and
  refuses by name a dbpantry that does not report the role.

### Fixed

- The release window's `reopen` run is scheduled at 12:47, 13:17 and 15:17 New York time on Tuesday,
  where it ran once at 12:47, which GitHub had dropped on both Tuesdays since it was added (#120,
  following simtabi/.github#45).
- `PruneMergedBranchesScriptTest` no longer inherits git config through `GIT_CONFIG_PARAMETERS` or
  `GIT_CONFIG_COUNT`: with `safe.bareRepository=explicit` set that way, git refused the test's bare
  remote and two tests failed on a developer machine while CI passed (#120).

## [0.1.16] - 2026-12-01

### Added

- `AssertsNoLiteralCredentials::assertNoCredentialLiteralsInConfig()` fails on a credential written
  into `phpunit.xml`, `phpunit.xml.dist` or `.env.testing`. The PHP-source rules never read those
  files and their name pattern never matched `APP_KEY`, so a literal in a test config was invisible
  to the guard that exists to find exactly that -- and this package's own `phpunit.xml` carried one,
  as did `console`, `toolkit` and `watchtower`. The check honours the `@credential-literal-exempt`
  marker on the line above, never prints the value it found, and fails when it inspected no config
  at all rather than reporting a clean repository. `CredentialLiterals` is untouched, so the four
  repositories mirroring it need no change.

- `laranail-test-db` takes `command`: a list run instead of Pest or PHPUnit, with the same variables
  and `args`, for a package that isolates its own runs (laranail/tenancy-boilerplate's
  `composer test`, which gives each run and each worker a database of its own). `group` must be
  `null` with it, and a first word of `php` is the PHP running the helper.

### Changed

- The dist archive no longer ships `scripts/` (Simtabi's GitHub administration scripts), so
  `vendor/laranail/package-tools/scripts/` disappears on update. Nothing read them from there: CI
  runs them from a checkout of this repository, and `export-ignore` governs only the archive
  (#110; 393 archive entries before, 381 after).

### Fixed

- `laranail-test-db` refuses a `project` prefix longer than 8 characters when `mysql` is a connection, and
  says why: MySQL stops a user name at 32 characters and dbpantry names the read-only user
  `<project>_r<8 hex>_user_readonly`. dbpantry's `new-project` failed on such a name with "provisioning
  failed on mysql; is it running?", which sent the laranail/impersonator and laranail/waitlist-kit
  rollouts looking at the fixture instead of the name.
- **The shared Rector preset could not be loaded.** `presets/rector.php` enabled
  `SetList::EARLY_RETURN`, which Rector 2.9.0 removed, so applying the preset threw
  `Undefined constant` and the first package to adopt it would have failed before a line was
  inspected. It had no consumers yet, which is the only reason nothing broke. No rules are lost:
  upstream moved all early-return rules into `CODE_QUALITY`, which the preset already enables.
- This package's `phpunit.xml` no longer sets an `APP_KEY` literal; nothing read it.

## [0.1.15] - 2026-11-18

### Added

- `laranail-test-db` fits suites that do not read Laravel's `DB_*` or run one group: `env` maps the
  variables a run gets (`{connection}` `{CONNECTION}` `{engine}` `{host}` `{port}` `{database}` `{user}`
  `{password}` in names and values), `together` gives one run every connection's variables (names
  must name the connection), `group: null` and `args` run every test or a fixed list, and
  `principal: admin` uses the engine's superuser where dbpantry's `endpoints` names it. Callers:
  impersonator, waitlist-kit, db-console-webui and db-tools, whose CI read `IMPERSONATOR_TEST_DB_*`,
  `WAITLIST_KIT_TEST_*`, `DB_CONSOLE_LIVE_*` and `DB_MYSQL_*`/`DB_PGSQL_*`.

## [0.1.14] - 2026-11-17

### Fixed

- `laranail-test-db` lost every connection's output after the first when its output was redirected
  into a file with `>` (truncate): it handed its `STDOUT`/`STDERR` streams to `proc_open`, PHP seeked
  each to that stream's stale position, and the next run wrote over earlier output, so a log read as
  if PostgreSQL never ran. The child now inherits the descriptors untouched. Reported by the
  laranail/settings pilot; a test runs the helper through a real `> file 2>&1`.

### Added

- `laranail-test-db --connection=<name>` (repeatable) runs only the connections named, so engines can be
  compared one at a time and a failed one rerun alone; it boots and provisions only those engines.
  Asked for by the laranail/settings pilot.

### Changed

- `laranail-test-db env <connection>` masks `DB_PASSWORD` (`***`) unless `--reveal` is given, as
  laranail/settings' `bin/test-db` did: `env` output lands in terminals, scrollback and pasted logs.
  Reported by the settings pilot. `docs/release.md` no longer says Packagist syncs from the tag: the
  package is consumed through its GitHub VCS repository while registry publishing is paused.
- `laranail-test-db --help` prints its whole usage; it printed a fixed slice of lines, which cut the
  text short once the usage grew.

## [0.1.13] - 2026-11-17

### Added

- **`vendor/bin/laranail-test-db` runs a package's database tests on simtabi/dbpantry, one database
  per run.** A package names its connections under `extra.laranail.test-db` in `composer.json`; the
  helper boots dbpantry's fixture, creates a `<project>_r<8 hex>` project on each engine, reads ports
  and credentials from `make endpoints`, and runs the test group once per connection. It generalises
  laranail/settings' `bin/test-db` pilot. See `docs/tools/test-db.md`.
- **Merged branches are deleted by default, and release tags can be reset on purpose.**
  `scripts/apply-rulesets.sh` now also sets `delete_branch_on_merge` to `true` with `--apply`
  (`--keep-branches` sets it to `false`); with the branch ruleset requiring passing checks, a branch
  is deleted only after a merge that passed them. `scripts/prune-merged-branches.sh [CHECKOUT]
  [--apply]` removes the local copies: after `git fetch --prune` it deletes a branch only when its
  upstream is gone and its tip is on the default branch, keeps the current, default, never-pushed
  and unmerged ones with the reason printed, and removes each deleted branch's config section.
  `scripts/reset-release-tags.py OWNER/REPO (--move | --fresh) vX.Y.Z --to SHA` moves one tag, or
  replaces every `v*`/`src/v*` tag and release with one; it is a dry run listing every tag, release
  and cached copy it contradicts (Packagist, Composer dist caches, the Go proxy), needs
  `--apply --confirm OWNER/REPO` typed exactly, refuses a commit not on the default branch, never
  deletes a non-version tag, and disables the "Protect release tags" ruleset only for the work,
  re-enabling it in a `finally`. See `docs/tools/repository-rulesets.md`.
- **`scripts/apply-tag-ruleset.py` and `scripts/apply-rulesets.sh` — branch and release-tag
  protection for any repository in one command.** The tag script creates or updates, by name, a
  ruleset blocking update and deletion of `v*` and `src/v*`; the wrapper runs it after
  `apply-branch-ruleset.py`, works from any directory for any `owner/repo`, and installs PyYAML
  once into its own environment instead of the system Python. Both dry-run unless `--apply`, and
  exit 3 on a free-plan private repository. See `docs/tools/repository-rulesets.md`.
- **`AssertsNoStateLeak` and `AssertsNoFacadeCalls` — the two rules of a framework-native package,
  made checkable.** `assertNoStateLeaksBetweenRequests()` runs two requests in one container with
  Octane's flush between them (`forgetScopedInstances()` and a fresh `request`) and fails when the
  second still exposes the first request's marker; it also fails when the first result never held
  its own marker, so a callback that observes nothing cannot pass. Testbench rebuilds the container
  per test, so a singleton that captures a request passes every ordinary test and leaks only under
  Octane. `assertNoFacadeCallsIn()` fails on facade static calls and service-locating helpers
  (`app()`, `config()`, `cache()` …) in a package's own classes, skipping `Providers/` and facade
  classes, with a file floor and a `@facade-call-exempt` line marker. Logic lives in `StateLeaks`
  and `FacadeCalls`, which PHPStan analyses. Both assertions were proven red: a singleton capturing
  the tenant fails the first, a `Cache::` call fails the second. Opt-in: this package's own `src/`
  holds 336 such calls (measured 2026-11-09), so adopting the facade guard is a refactor.

- **`scripts/verify-release-publish.py` — no workflow may leave a GitHub release as a draft.**
  Deleting a tag does not delete its release, it reverts it to a *draft*: the release keeps its body
  and assets and stops being visible, and the state outlives the tag — `laranail/validation` still
  holds `v1.0.0` and `v1.0.1` as drafts from tags withdrawn on 2026-08-24, neither of which exists
  on the remote any more. `gh release edit` leaves that flag exactly as it finds it, so an edit after
  a tag is deleted and re-pushed republishes nothing on a run that still goes **green**. Nothing else
  reports it: the tag resolves, `composer` installs, and `verify-tag-currency.sh` next door passes,
  because none of them reads the release. Found by reading one, in `laranail/validation-js`, whose
  release had to be published by hand. Measured 2026-11-08 across the 286 workflow files in
  `laranail/packages`: four hand-rolled call sites in three repositories, all with green runs behind
  them. The check takes the caller's path like `verify-action-pins.py`, so the reusable hygiene
  workflow can point it at another repository, and it needs no network and no token.

  **Most repositories pass by having no `gh release edit` at all** — `softprops/action-gh-release`
  publishes an existing draft unless told to keep it — so "found nothing" is the normal result, and a
  matcher that silently stopped matching would report the whole estate clean. The script therefore
  drives its matcher against five built-in controls on every invocation and refuses to report
  anything if one misbehaves, with the workflow-file floor covering a glob that goes empty.
  `tests/Feature/VerifyReleasePublishScriptTest.php` sabotages the pattern in a copy of the script
  and asserts the controls catch it.

### Changed

- `scripts/verify-tag-currency.sh` follows the immutable-tag model. A live-line or highest tag that
  trails `main` by shipped code is now a release that is due: the script prints a `::warning`
  naming the next patch to cut, adds it to the job summary, and exits 0. It never suggests moving
  or force-pushing a tag. A tag that is not an ancestor of the default branch, and a branch-alias
  line with no tag, still fail. `VerifyTagCurrencyScriptTest` pins each outcome against a stub `gh`.

## [0.1.12] - 2026-10-20

### Added

- `CredentialLiterals::RULES_VERSION` (`0.1.10`), the release in which the scanner's rules last
  changed. `CredentialLiteralsRulesVersionTest` pins a fingerprint of the scanner's source, so a
  rule cannot change without the version moving.
- `scripts/verify-credential-guard-copies.py`, run by the scheduled hygiene job over laranail and
  simtabi. Every local port of the scanner must declare
  `@credential-guard-copy reason=… mirrors=…`. The script fails a copy that is undeclared, whose
  reason (`php-floor-below-package-tools` or `outside-laranail`) no longer holds, or that mirrors
  older rules than `RULES_VERSION`. notifications' copy had fallen behind 0.1.10 unnoticed before
  this existed.

## [0.1.11] - 2026-10-19

### Fixed

- `bin/laranail-pint` runs Pint under its own interpreter (`PHP_BINARY`) instead of executing
  `vendor/bin/pint`, whose `#!/usr/bin/env php` shebang took the first `php` on `PATH`. With an
  older PHP there, Pint parsed 8.5 code under 8.4: chrono reported six parse errors in valid
  files, and emojis failed a fixer, locally only. On Windows a shebang does not run at all.
  Pinned by `LaranailPintScriptTest`, which fails with "Permission denied" (exit 126) against
  the old wrapper.

## [0.1.10] - 2026-10-19

### Added

- `AssertsNoLiteralCredentials::assertCredentialPurposesAreWordsIn()`, an opt-in check that every
  purpose passed to `TestCredentials` is a single lowercase word. GitGuardian read compound
  purposes such as `'smtp-new'` and `'unreachable-db'` as the password itself during the 2026-10
  sweep of 33 repos; no single-word purpose was reported. The scanner behind it is
  `CredentialLiterals::purposesIn()`.

### Changed

- `CredentialLiterals` no longer reports seven shapes the sweep had to exempt by hand. A dotted
  key is judged by its last segment, so `laranail.password-history.on_store_error`, a
  `secrets.reference.provider` and a `…_tokens_table.php` filename key are not credential names.
  It also leaves alone the metadata suffixes `_ref`, `_reference`, `_provider` and `_id`, dotted
  identifiers such as route and rate-limiter names, the `hashed` and `encrypted` casts, and a
  single validation rule such as `'required'` or `'min:12'`. A `password` key whose value is the
  word `password` is still reported, because a factory's default password has the same syntax.
- `docs/tools/test-credentials.md` now says to name purposes with one word or none, to build
  prefixed formats and URLs with `sprintf`, and to put the exemption marker on the line above:
  a trailing marker pulls a literal already on `main` into the pull request's diff, where secret
  scanning reports it.

## [0.1.9] - 2026-10-19

### Added

- `Testing\TestCredentials` generates test passwords, secrets and keys at run time, memoised per
  purpose for the run, so no credential literal reaches the repository for secret scanning to
  report. GitGuardian raised 28 incidents across laranail by 2026-10-18; 27 were test literals or
  false positives.
- `Testing\AssertsNoLiteralCredentials::assertNoLiteralCredentialsIn()` fails a suite on any
  literal credential:
  - a literal of any strength under a credential name, including array keys and URL passwords,
    which the guard copied into `laranail/db-console` did not catch;
  - a strong-looking literal passed to `new Password()`.

  Deliberate fixed values are marked `@credential-literal-exempt` with a reason. A scan that
  inspects fewer files than its floor fails. See `docs/tools/test-credentials.md`.

## [0.1.8] - 2026-10-13

### Fixed

- `scripts/verify-trait-copies.py` no longer reports `laranail/db-tools` as an undeclared carrier.
  db-tools 0.1.5 restored `Console/Concerns/SupportsNamespacedNames` as a deprecated forwarder that
  imports this package's trait; the script recognised only console's trait as one a same-named file
  may compose, so the forwarder read as a copy and the hygiene job's "Trait copies" step failed on
  every run. Both carried traits now count. Pinned by `VerifyTraitCopiesScriptTest`.

## [0.1.7] - 2026-10-06

### Fixed

- `scripts/verify-tag-currency.sh` now passes a single-moving-tag package whose tag is behind `main` only by commits that touch `.github/`, as it already did for released packages. Those commits ship nothing, and Dependabot adds one weekly, so every moving-tag package's scheduled check went red on a workflow bump.

## [0.1.6] - 2026-10-05

### Changed

- `laravel/framework ^13.0` is now declared in `require`. `src/` uses `AliasLoader`, `Application`, `AuthorizesRequests`, `DispatchesJobs` and others from `Illuminate\Foundation`, which no `illuminate/*` component ships, so the dependency only arrived through the host application.

### Fixed

- `scripts/verify-tag-currency.sh` told a package on real releases to force-move its published tag, and went red whenever main gained a commit, Dependabot's weekly `.github/` bumps included. A package with more than one `v*` tag is now treated as released: commits since the release that touch only `.github/` pass, and unreleased shipped code asks for the next patch release instead of a moved tag. Single-moving-tag packages behave as before. Pinned by `VerifyTagCurrencyScriptTest` against a stub `gh`.

## [0.1.5] - 2026-10-05

### Fixed

- **`assertLivewireComponentsScoped()` accepts a Livewire name derived from the package's own
  class.** Filament registers its pages and widgets with Livewire under a name Livewire derives from
  the class, not one the package chooses, so an adopter's own Filament page was reported as a bare
  name (ai-compliance listed every page class as a sanctioned prefix to get past it). A Livewire name
  that is a class name now has the scoped shape, as a class-name container alias already did, and
  counts toward the floor only when the class is the package's. `NamingScope::isNamedAfterOwnClass()`
  also accepts Livewire 4's `lw<crc32>` hash name and the class name kebab-cased and dotted
  (`simtabi.laranail.atlas.filament.pages.report`, `.index` dropped), when the component maps to a
  class the package owns. A bare `foo-panel`, the kebab-cased basename alone, or a dotted tail of
  the derived name still fails. Pinned by regression tests in both directions.

## [0.1.4] - 2026-10-05

### Fixed

- `EventRegistry::registerListener()` wraps an invokable object or other plain callable in a
  Closure before handing it to the dispatcher, whose contract takes no plain callable (the
  current Larastan rejects it). Class strings and `[class, method]` arrays pass through unchanged,
  so the container still resolves them lazily.

- **`NamingScope` no longer counts the package's own `vendor/` and `tests/` as the package's.** The
  base path defaults to the package root, which in the package's own test suite also holds the
  installed framework and the harness, so every framework closure and every name the TestCase
  defined read as the package's: license-kit's `assertContainerAliasesScoped()` reported `events`,
  `log` and `router`, and a TestCase-defined `api` limiter would have been reported the same way.
  `ownsPath()`, and with it closure ownership by file, now rejects anything under `vendor/` or
  `tests/` directly beneath the base path, including when a caller passes the root explicitly.
  `resources/`, `routes/` and `config/` stay the package's. Pinned by three regression tests over a
  fixture package laid out like an adopter, each run with an explicit and an autoloader-derived base.

## [0.1.3] - 2026-10-05

### Changed

- **Translations register the `vendor-package` alias beside `vendor/package` by default**, over the
  same files, plus any alias passed to `hasTranslations()`. Views registered under the hyphen form
  of the package's own name (`hasViews('laranail-confetti')`) now also register the canonical
  `laranail/confetti` form over the same resolved paths. Both are additive: nothing previously
  registered is removed, and a custom view namespace that is not the package's own name is
  unchanged. `Package::viewNamespaces()` and `translationNamespaces()` list what is registered.
- **The base `Command` warns when invoked by a deprecated alias.** An alias outside the command's
  vendor scope is deprecated automatically; a scoped one is deprecated by listing it in
  `deprecatedAliases()`. The command prints one line naming its replacement and then runs as before.
  No command in the family that extends this base declares an alias today (measured 2026-10-05), so
  no existing output changes.
- `composer.json` declares `illuminate/cache`, `container`, `pagination`, `routing`, `translation`
  and `view`, which `src/` imports. Testbench installs the whole framework, so the gap was invisible
  to this suite. `tests/Unit/DeclaredRequirementsTest.php` now fails on an undeclared component.
  `Illuminate\Foundation` (7 imports) has no split package and stays undeclared, pending a decision
  on requiring `laravel/framework`.

- `AssertsDocsConformance::assertReadmeHasAQuickStart()` checks the README standard of 2026-10-03:
  a `## Quick start guide and usage` section with `### Getting started` then `### Usage`, between
  `Install` and `Documentation`. A README still headed `## Quick start` now fails with a message
  naming the new heading.

### Added

- **`Support\Routing\BareRouteNameAliases`** keeps a package's deprecated bare route names resolving
  to its vendor-scoped routes, through `URL::resolveMissingNamedRoutesUsing()`. It replaces five
  hand-rolled copies (error-pages, env-kit-webui, db-console-webui, installer-web, authkit-preset)
  and is a superset of them: an exact map and prefix pairs, chaining to the resolver installed
  before it, accepting that resolver's answer only if it is a string, asking the public `Router`
  rather than `UrlGenerator::$routes`, and announcing each name once per process as an
  `E_USER_DEPRECATED`, a log warning, or not at all (`Enums\DeprecationNotice`). `has()` and
  `currentIs()` answer what `Route::has()` and `routeIs()` cannot, since neither consults the
  resolver. The protected `UrlGenerator::$missingNamedRouteResolver` is read in one place that throws
  if it is gone, and a contract test pins it against the installed framework.
  `$package->hasDeprecatedRouteNames(map: …, prefixes: …)` installs it from the provider.
- **`Testing\AssertsRegisteredNames`**: live-registry naming assertions for routes, rate limiters,
  commands and their aliases, middleware aliases, view and translation namespaces, Livewire
  components, gate abilities, Blade components and container aliases. Each takes a
  `Testing\NamingScope`, an allow-list of deprecated aliases and a non-vacuity floor, and fails on an
  owned bare name, a stale allow-list entry, or too few scoped names.
  `assertDeprecatedRouteNamesResolve()` checks bare route names behave as aliases.
- **`Support\NamespaceForms::mirror($app, 'vendor/package')`** adds the missing spelling of a view or
  translation namespace a package registered by hand.
- `Commands\Concerns\WarnsOnDeprecatedAliases`, generalised from laranail/package-scaffolder's
  `WarnsOnDeprecatedAlias`, for commands that extend something other than the base.

- **`scripts/verify-vcs-urls.py`** — a hygiene check for the one repository-level change every
  other check passes over: a rename.

  The family resolves inter-package dependencies through VCS urls, and GitHub keeps redirecting the
  old name after a rename. A stale url therefore keeps working, and keeps working until somebody
  creates a repository under the freed name — at which point consumers silently resolve a different
  project. `laranail/authkit-social` was renamed to `laranail/authkit-social-login` while
  `authkit-preset` went on declaring the old url, and every gate stayed green throughout, because a
  redirect works.

  Reports `REDIRECT` (renamed), `MISSING` (no such repository), `UNREACHABLE` (could not ask) and
  `SPLIT` (a package's composer name no longer matches its own repository).

  `MISSING` and `UNREACHABLE` are separate deliberately. The first run reported `laranail/email` as
  missing on a TLS handshake timeout, for a repository that is public and fine — so a transport error
  is retried and then reported under its own name, and exit 2 means "could not look" rather than
  "found something".

  The slug comes from `origin`, never from the directory name: seven directories in the tree are
  named differently from their repository (`pdf-toolkit` is `laranail/pdf`), and trusting the name
  reports a SPLIT that is a local naming choice.

  Sources are `verify-trait-copies.py`'s, imported rather than copied, so local and CI runs cannot
  drift into checking different things. Wired into `hygiene.yml` as an org-wide scheduled drift
  detector on this caller alone, for the reason the trait-copies job states.

- **`scripts/apply-branch-ruleset.py`** applies the family's default-branch ruleset: pull request,
  conversation resolution, no force pushes or deletion, and now **required status checks**. The
  previous ruleset required a pull request but let one with red CI merge. Required checks are read
  from a pull request that already merged green, because job names differ per repository; jobs from
  path-filtered workflows, skipped jobs and other apps are left out and listed, since a required
  check that never reports blocks every merge. Each check is pinned to the GitHub Actions app. Dry
  run by default; `--apply` creates or updates the ruleset in place. Path filters are read from the
  default branch as it is now, and the evidence is the most recent merged pull request whose checks
  ran green, so a docs-only merge with nothing to read no longer stops it.

### Fixed

- **`assertReadsConfigAtRegisteredKey()` scans each file whole**, and so finds the `key:` named
  argument, `Config::get()` / `Config::has()`, `->has()`, digits and hyphens in segments, keys
  interpolated after a dot, and calls split across lines. It now fails on a directory holding no PHP
  file. The three packages calling it (barua, artisan-ui, emojis) report no new offender.
- **`laranail::package-tools.doctor` wrote raw ANSI escape codes.** The status glyph was wrapped in
  `\033[32m…\033[0m`, which `--no-ansi` and piped output cannot strip, so CI logs and redirected
  output carried the codes. The glyph is `<fg=…>` markup now. `DoctorStatus::color()` gives the
  formatter colour, and `glyph()` uses laranail/console's shared `Symbols` when console is installed,
  so it follows the terminal's Unicode/ASCII capability. `DoctorReporter`'s table cell is rendered
  the same way. `DoctorStatus::ansiColor()` is deprecated.

## [0.1.2] - 2026-09-26

### Added

- **`laranail.package-tools.seeders.postgres_foreign_keys`** (`defer` | `replica`, env
  `PACKAGE_TOOLS_POSTGRES_FOREIGN_KEYS`).
  - `ForeignKeyCheckGuard`, which wraps every bundle by default, only deferred constraints on
    PostgreSQL. An ordinary foreign key stayed enforced there, unlike on every other driver, and the
    docs said "FK checks off".
  - `defer` stays the default and is documented as exactly that.
  - `replica` uses `session_replication_role`, which really switches foreign keys off and suspends
    ordinary triggers. It fails loudly, without running the bundle, when the role lacks the privilege.
  - This mirrors laranail/db-tools' `ForeignKeySwitch`. It is a copy rather than a dependency
    because db-tools requires this package.

## [0.1.1] - 2026-09-26

### Added

- **`Services\Database\ChunkedBatchDispatcher`** runs one job per chunk of a large seeding workload,
  either as a queued `Bus::batch()` (`dispatch()`) or inline (`runInline()`, which returns a
  `ValueObjects\ChunkRunResult`). `drain()` works a queue until it is empty. Progress is tracked in
  items through `SeederRunTracker`. The dispatcher's batch callbacks capture only scalars, so they
  serialize onto any queue.
- **`SeederRunTracker::advance()` takes `int $by = 1`**, so a run can count rows or files rather than
  one unit per call. A non-positive step records nothing. Existing callers are unchanged.

- **`Commands\Concerns\ReadsOptions`** — one concern for console-input normalisation, applied by
  the base `Command`. Seven accessors: `strOption()`, `stringOption()`, `strArg()`, `boolOption()`,
  `intOption()`, `arrayOption()`, `listOption()` and `strArgOrNull()`.

  `strArgOrNull()` is the nullable counterpart to `strArg()`, which is shaped for a REQUIRED
  argument and so never sees `''`. An OPTIONAL argument is the case that needs absence preserved,
  because the next step is usually a fallback — and `argument('key') ?? config(...)` covers an
  omitted argument but not `artisan cmd ""`. Five commands in `laranail/license-verifier` had
  exactly that.

  `intOption()` carries a conditional return type (`@return ($default is null ? int|null : int)`),
  so a caller passing a non-null default does not have to restate it to satisfy a parameter typed
  `int`.

  `strOption()`, `strArg()` and `listOption()` came from `laranail/db-tools`, where they were the
  only copy in the family and nothing else could reach them. `stringOption()` moved off the base
  `Command` into the trait, so both string accessors sit together and the difference between them is
  visible. `boolOption()`, `intOption()` and `arrayOption()` are new, and were chosen by measuring
  the family rather than by guessing — 54 raw `(bool)` casts at option call sites, 14 `(array)` and
  13 `(int)`.

  Each replaces a cast that is wrong in a specific case and silent about it: `(bool) 'false'` is
  **true**, so `--force=false` sets the flag; `(int) 'twenty'` is `0`, which looks like a deliberate
  limit, port or timeout; `(string)` on `--connection=` yields `''`, which forks anything keyed on
  the resolved connection. See `docs/tools/command-options.md`.

  It lands here rather than in `laranail/console`, where command concerns otherwise live, because
  neither package can depend on the other — both keep `require` free of every `laranail/*` entry —
  and `stringOption()` is here. 18 of the 19 packages whose commands extend console's base already
  require this package.

- **`Testing\AssertsDriverContract::assertNoNullOnlyOptionGuards()`** — a third source-scanning
  guard, for the failure mode no type system sees. Symfony returns `null` for an option that was not
  supplied and `''` for one supplied without a value (`--days=`, which a shell produces readily from
  an unset variable). Code defaulting with `??`, `!== null` or `=== null` covers only half of "the
  caller gave me nothing", and `''` walks through into a cast that turns it into `0`, `0.0` or
  `false`. The command then succeeds on a number nobody chose.

  `laranail/license-verifier` shipped both halves: `watch --cycles=` never terminated, and
  `reminder skip --days=` wrote an already-expired reminder. `laranail/license-kit` issued a signing
  key with an empty `kid`.

  Scans source, because the defect is in a branch the suite does not take. `?? ''` is exempt, since
  the default is the empty string and the two cases coincide. A genuinely correct null-only test is
  annotated with `@option-guard-exempt` **on its own line or in the comment block above it** — not
  by filename, because a whole-file skip also covers reads added to that file later, which is how a
  guard stops guarding without anyone deciding that it should.

- **`Testing\AssertsDriverContract`** — a trait guarding the two package defects a mocked test
  structurally cannot reach: a driver name the configuration can produce but the manager cannot
  build, and a config key read where nothing is registered.

  `assertEveryDriverIsBuildable()` checks each name against the `create*Driver()` method
  `Illuminate\Support\Manager` interpolates it into, studly-casing the way Manager does, and
  **fails on an empty list** so a fixture that silently read nothing cannot pass as coverage.
  `assertReadsConfigAtRegisteredKey()` scans the package source for reads at the bare key, matching
  dotted keys of any depth and interpolated suffixes, with an `$exempt` list for the segments that
  belong to a different registry (container tags, gate abilities).

  Both are covered by tests that assert they *fail* correctly, not merely that they pass — a shared
  helper that cannot fail hands a green tick to every package that adopts it. See
  `docs/tools/driver-contract.md`, which also sets out when to prefer an exhaustive `match` over an
  enum to a `Manager` in the first place.

  `IsolatedTestCase` now `use`s it, alongside `AssertsPublishedConfigOverrides`, so the 24 packages
  extending the shared base get both assertions without a `uses()` line. No method name collides
  anywhere in the family — checked before wiring it in.

- **`Validation\Predicates\Pattern`** -- canonical patterns and one total matcher, so
  `console` and `validation` can share them without either depending on the other.

- **A shared `pint.json`**, no longer `export-ignore`d, consumed org-wide via
  `--config vendor/laranail/package-tools/pint.json`. See `docs/tools/pint.md`.

- **`vendor/bin/laranail-dist-integrity`** — verifies that every path `composer.json` references
  survives `git archive`, so a package cannot ship a manifest pointing at a file a dist install
  strips. Checks `extra.phpstan.includes`, `bin`, `autoload.psr-4`/`psr-0` and `autoload.files`.

  This existed as `scripts/verify-dist-integrity.php`, pasted into 15 packages. Every copy was
  byte-identical once whitespace was stripped — what differed was formatting, because each package's
  own `pint.json` reformatted it differently. One variant tripped `no_blank_lines_after_phpdoc` and
  took seven repositories red at once, with no shared place to fix it. A file copied into fifteen
  repositories cannot satisfy fifteen formatters.

  The logic now lives in `DistIntegrityAuditor` behind a `RevisionReader` seam, so it is unit-testable
  without a git checkout. The binary deliberately runs **without `vendor/`** — a check that guards
  what a dist install receives must not be blocked by a dependency resolution failure.

- **`php artisan laranail::package-tools.packages`** and the `PackageRegistry` behind it: every
  package built on `PackageServiceProvider`, what each one claimed, and whether any two claimed the
  same name.

  Laravel keeps view namespaces, translation namespaces, config keys and publish tags in flat global
  maps, so a second package claiming a key does not collide loudly — it silently replaces the first,
  and the failure surfaces far away as a missing view or the wrong file published. Nothing in the
  framework can answer that afterwards. `--collisions` exits non-zero, so it works as a CI gate.

  The report reads description, authors, licence, keywords and docs from each package's own
  `composer.json` rather than asking for them again — that file is the copy composer already forces
  an author to keep correct. `describedAs()`, `maintainedBy()`, `documentedAt()` and
  `withStability()` override it where a package wants to say something different at runtime.

  See [Package registry](docs/tools/package-registry.md).

- `Package::componentPrefix()`, the hyphen form of the view namespace. Blade component tags are the
  one registry that cannot take a slash: `ComponentTagCompiler` captures the name with
  `[\w\-\:\.]`, so `<x-laranail/atlas::card />` truncates at the slash and is emitted as literal
  text rather than compiled. `bootPackageViews()` registers the prefix as an alias over the paths
  `loadViewsFrom()` just resolved -- the published override directory included -- so both spellings
  find the same file and an override still wins for component tags. A custom view namespace is
  mirrored rather than ignored, so a package that opts out of the default still gets a tag-safe
  prefix.
- `tests/Feature/NamespaceSeparatorTest.php`, pinning the split against Blade's own name pattern
  rather than against a comment, so an upstream change to that pattern fails a test here.

### Changed

- **`Command::stringOption()` falls back to `$default` for `--flag=`**, not just when the option is
  absent. Previously the documented fallback did not apply to an option written without a value, so
  `stringOption('format', 'csv')` answered `''` for `--format=`. Pass `''` explicitly to keep an
  empty string. The method is otherwise unchanged and still resolves on the base `Command`, which
  now applies the trait that holds it.

- **`laranail/console` is a suggestion, not a requirement.** It was reached by exactly one class out
  of roughly 270 -- `SeederConsoleFormatter`, which renders styled seeder output -- and this package
  is the base class for the whole family, so that one file put a console library into every
  application that installed anything built on `PackageServiceProvider`, whether or not it ever
  seeded anything.

  `PlainSeederConsoleFormatter` implements the same contract with no dependency, and the container
  binds whichever is available. Styled output where laranail/console is installed, plain lines where
  it is not. Verified against a real `--no-dev` install, not just a `class_exists` branch.

  **The `require` block now contains no `laranail/*` entry at all**, and a test asserts that, because
  the cost of one is paid at install time by consumers who never boot the class responsible. In a
  Laravel application every remaining requirement is already present: `laravel/framework` provides
  every `illuminate/*` and `symfony/process`.

  Nothing changes for anyone already depending on `laranail/console` directly.

- **Breaking.** The default view and translation namespaces are now the composer package name,
  `vendor/package`, rather than `vendor-package`, so a key names the package that ships it:
  `view('laranail/atlas::page')`, `__('laranail/atlas::messages.saved')`. Published files follow the
  namespace into `resources/views/vendor/laranail/atlas` and `lang/vendor/laranail/atlas`, which is
  where Laravel then reads them from -- `FileLoader::loadNamespaceOverrides()` interpolates the
  namespace into `{$path}/vendor/{$namespace}/{$locale}/{$group}.php`, and `loadViewsFrom()` does the
  same for views -- so the nesting groups a vendor's packages under one directory instead of
  scattering them across the `lang/vendor` root. A package passing an explicit namespace to
  `hasViews()` is unaffected.

- **Breaking.** The package's OWN config publish tag is now
  `laranail::package-tools-config` (was the bare `package-tools-config`) — the same
  namespacing this package mints for everyone else's tags, enforced by a live-registry test.
  `vendor:publish --tag=package-tools-config` becomes
  `vendor:publish --tag=laranail::package-tools-config`.

### Removed

- **`Enums\Timezone`** (419 cases, 454 lines) and its generator. It was already
  `@deprecated` in favour of `laranail/chrono`'s, which has identical case names and
  values plus `city()`, `kind()`, `canonical()` and the alias map. Nothing in this
  package used it, and nothing anywhere in the org did -- verified before removal.
  A timezone enum has no business in a package-authoring toolkit that 51 packages
  install. Migration is a one-line `use` change; `timezone()` also takes a plain
  string. The `sync-check` script and its static-analysis step go with it.

### Fixed

- **`assertNoNullOnlyOptionGuards()` scanned files that have nothing to do with the console.**
  `$this->option()` is not exclusively `Illuminate\Console\Command`'s — an adapter, value object or
  widget may expose its own `option()` over an options array, and the guard matched on call shape
  alone. `laranail/captcha`'s ReCaptcha adapters are the worked example: they read a widget's
  options, extend `SiteVerifyAdapter`, and were flagged for a defect that cannot exist there.

  Now only command-shaped files are scanned — `extends *Command`, or a declared `$signature`.
  Verified against every package that has adopted the guard: no file they read options in falls
  outside that shape, so nothing stops being covered.

  This is a whole class of false positive removed rather than exempted one line at a time. An
  exemption should mark a real guard that is correct anyway, not a file the guard should never have
  opened.

- **`docs/tools/config-namespacing.md` described the default backwards, and two packages shipped a
  broken config because of it.** It said `hasConfigFile('foo')` registers `config('foo.*')`, "flat
  — unchanged, exactly like Laravel". It does not: `setName()` *requires* `vendor/package` and
  rejects a bare name, so `configVendor` is never null, `hasConfigNamespacing()` reduces to the
  `$configNamespacing` flag, and that flag defaults to **true**. A package named `acme/widget`
  registers at `config('acme.widget.*')`.

  Reading the bare key is silent — `config()` returns null or the call site's inline default — so
  `laranail/env-tools` and `laranail/env-kit-webui` both ran entirely on inline defaults, with
  protected keys that were therefore writable and secret-masking that masked nothing. Both are
  fixed in their own repositories; this is the documentation that produced them.

  `tests/Feature/ConfigNamespacingDefaultTest.php` now pins the behaviour, including that a bare
  package name throws, so the page cannot drift from the code again.

## [0.1.0] - 2026-08-15

### Changed — breaking

- **The config key is `laranail.package-tools`,** published to `config/laranail/package-tools.php`;
  `config('package-tools.seeders.autorun.in_tests')` is now
  `config('laranail.package-tools.seeders.autorun.in_tests')`. Laravel's config repository is a flat
  map, and this package — which exists to namespace *other* packages' config — was reading a bare key
  of its own.

  The deferred-hook **event names** (`package-tools.test.event`) are unchanged; they are a different
  registry and not part of this change.

- **The three defaults that register a package's name into a shared registry are
  now vendor-scoped.** Laravel keeps view namespaces, translation namespaces and
  Artisan command names in **flat maps keyed by the name**, so a second package
  claiming the same key does not collide loudly — it silently replaces the first,
  and the damage surfaces far away as a missing view, an untranslated string, or
  a command that runs someone else's code. A bare slug like `icons`, `console` or
  `auth` is a plausible collision with a sibling package, a third-party one, or
  the consuming application's own.

  | Call | Was | Is |
  |---|---|---|
  | `hasViews()` | `view('widget::…')` | `view('acme-widget::…')` |
  | `translationNamespace()` | `acme/widget` | `acme-widget` |
  | `InstallCommand` default signature | `widget:install` | `acme::widget.install` |

  Each separator is forced by the registry that parses it, not chosen for
  consistency — do not unify them. A command name may use `::` because Symfony
  resolves an exact name before splitting on `:`. A translation namespace may
  **not** use a slash: `lang/vendor/{namespace}` is a single published
  directory, so `acme/widget` nests the published files one level deeper than
  `vendor:publish` and every consumer's override path expect. That one was a
  real bug, not only a convention.

  Passing an explicit argument still wins in both cases, so
  `hasViews('widget')` and `hasTranslations('widget')` restore the old names —
  but prefer not to, since that re-introduces exactly the collision the default
  exists to prevent. `InstallCommand`'s `$signature` parameter is unchanged.

  `InstallCommand` now uses `SupportsNamespacedNames`, without which Symfony's
  `validateName()` rejects the empty segment in `::`.

  **Upgrading:** a package that called `hasViews()` / `hasTranslations()` with no
  argument and referenced the old names must update its `view()` / `__()` calls
  and any published paths, or pass the old slug explicitly. Anything documenting
  `{package}:install` needs the new name.

### Fixed

- **External publish tags were invisible to the publish command, and `--tag=` rejected them.**
  `ServiceProvider::publishableGroups()` already returns the tag *names*; both call sites wrapped it
  in `array_keys()`, which yields `0, 1, 2 …` — and every one of those failed the `is_string()`
  guard that followed. So `--list` never printed the `(external)` rows its own comment describes,
  and `knownTags()` was always empty of them, meaning `--tag=livewire:assets` was refused as unknown
  even though the application published it.

- **`Services\Config\ConfigService::forget()` could not remove a top-level
  key.** It pruned a copy of `all()` and re-seeded the survivors — but a removed
  top-level key is simply absent from that copy, so nothing ever touched it and
  `get()` kept returning the old value. Nested keys worked, which is why it went
  unnoticed.

- **Booting a package no longer deletes published assets.**
  `PackageServiceProvider::bootPackageCustomPublishes()` and
  `ProcessAssets::bootPackageAssetRegistry()` deleted the destination of every
  publish tag marked `cleanBeforePublish` / `clean: true`. The only guard was
  `runningInConsole()`, and every console command boots every provider — so
  `php artisan route:list` removed the published assets of any package that had
  asked for a clean, and they did not come back until someone re-published.

  Boot now records the request rather than acting on it. See
  [UPGRADING.md](UPGRADING.md#boot-no-longer-deletes-published-assets) for what
  changes for a package that used the flag.

### Added

- **`--external`** on `laranail::package-tools.publish` — publish every tag this package did not
  register. Replaces the pattern of hardcoding provider class names
  (`Livewire\LivewireServiceProvider`, `Laravel\Horizon\HorizonServiceProvider`), which published
  exactly the packages someone thought of and guarded each with `class_exists` so a missing one
  failed silently. Combines with `--all` to publish both sets.

- **`Services\Doctor\Checks\UnregisteredPublishableCheck`** — reports package directories that
  registered no publish tag. The failure is silent by construction: a module whose provider forgot
  `setPublishTagId()` works fine and simply never publishes, so the symptom arrives later as a
  missing asset. Warns rather than fails, because a module with nothing to publish is ordinary, and
  **never publishes or deletes anything** — the command this idea comes from answered the same
  question by publishing each directory under a guessed tag name.

- **`Services\Config\ConfigManager`** (+ `Contracts\ConfigManagerInterface`) —
  a fluent, chainable runtime configuration manager, relocated here from
  `laranail/toolkit`. Config machinery belongs with the package-authoring
  runtime, which already owns the resolver, merger, validator and pattern
  resolver under `Services/Config/`.

  It sits alongside `ConfigService` rather than replacing it, and the boundary is
  now documented: `ConfigService` is boot-time `mergeConfigFrom` semantics where
  app config wins, `ConfigManager` is runtime override where the caller wins.
  Bound with `bind()`, not `singleton()` — it carries a base path and an
  operation log, so two callers configuring two module roots must not share one.

  Two things changed on the way over. `remove()` now makes both `get()` and
  `has()` miss for a top-level key, where before it could only null the value —
  the pruned array replaces the repository's item store via
  `Services\Config\ConfigItemStore`, degrading to nulling against a custom
  `Repository`. And `dump()` / `dd()` were added.

  See [docs/tools/config-manager.md](docs/tools/config-manager.md).

- **`Services\Config\ConfigItemStore`** — the one place that knows how to remove
  a config key, so `ConfigManager::remove()` and `ConfigService::forget()` cannot
  drift into disagreeing about what "forget" means.

- **`Services\Asset\PublishTagRegistry`** (+ `PublishTagEntry`) — a singleton
  recording every publish tag a laranail package registers, which package owns
  it, and whether it asked for its destination to be cleaned first. Laravel's own
  `ServiceProvider::$publishGroups` records tag => paths but knows nothing about
  ownership or cleaning. Repeat records for one tag merge their paths, and
  `cleanable` is sticky — one call site asking for a clean is enough.

- **`Services\Asset\PublishPathGuard`** (+ `PublishRoot`, `Exceptions\UnsafeAssetPath`)
  — every destructive asset operation now proves a path may be deleted before
  deleting it. A publish root must normalise cleanly, resolve inside the project,
  survive a non-overridable deny-list (the project root, `app`, `bootstrap`,
  `config`, `database`, `node_modules`, bare `public`, `resources`, `routes`,
  `src`, `storage`, `tests`, `vendor`), sit at least two levels below the project
  root, and still land inside its root once symlinks are followed.

  The deny-list is deliberately not configurable: config can narrow the blast
  radius, never widen it. Containment is strict descendancy with a trailing
  separator, so a root of `public/vendor` does not capture `public/vendor2`, and
  the root itself is never deletable — only its contents. An empty root list
  makes nothing deletable, which fails closed.

- **`laranail::package-tools.publish`** — publish package assets by tag,
  package, or all at once, with `--list`, `--dry-run` and `--json`.

  **`--force` overwrites and `--clean` deletes; they are separate flags.**
  Conflating them is how published assets get lost: in the implementation this
  replaces, `--force` meant "recursively delete every destination, then
  republish", and it ran for every module in the application. A destination
  outside every configured prune root is skipped and reported rather than
  deleted, because packages publish to `config/` and `database/migrations/` too.

- **`laranail::package-tools.assets-prune`** (+ `Services\Asset\OrphanScanner`,
  `OrphanReport`, `OrphanEntry`) — finds published files that nothing publishes
  any more. Every other cleanup here is destination-registry driven and so can
  only remove what something registered in the current process; an uninstalled
  package registers nothing, and its files stay forever.

  The expected set comes from **every** publish group the application exposes,
  not just laranail's, or Livewire's and Horizon's asset directories would read
  as orphans. It reports by default — `--prune` deletes, `--force` skips the
  confirmation, production refuses without `--force`, and a run exceeding
  `assets.prune.max_deletions` aborts before deleting anything. Symlinks are
  recorded as leaves and never descended.

- **`Concerns\Database\InteractsWithSeedFiles`** — a memoized Faker generator
  plus fixture-file resolution for package seeders. `fake()` **throws**
  `SeederException::missingFaker()` when `fakerphp/faker` is absent rather than
  installing it; the code this generalises ran `composer install` from inside the
  method and then called `exit(1)`, taking the process with it. Memoization is
  for reproducibility, not speed: `Factory::create()` reseeds the RNG per call.

- **`package-tools.assets.*` and `package-tools.seeders.{files_path,faker_locale}`**
  config blocks.

### Security

- **Two recursive-delete paths were bypassing `PublishPathGuard`.** The guard's
  docblock has always claimed it is the one place in this package that deletes
  anything, and that it exists because a registered destination of `''` resolves
  to the document root. Both claims were false.

  `AssetRegistry::cleanup()` and `HasAssetPublisher::cleanAsset()` called
  `File::deleteDirectory()` directly — no containment check, no `..` rejection,
  no minimum depth, and no `is_link()` dispatch, so a symlinked destination was
  followed and its target emptied. `cleanAsset()` took the registered
  destination straight into `public_path()`, where `''` is the document root.

  Both now route through the guard. A target outside every configured prune root
  is **skipped and reported** rather than deleted: packages publish into
  `config/` and `database/migrations/` as well as `public/vendor/`, and silently
  removing a published config file is a worse surprise than declining to.

  `AssetRegistry::cleanup()` now returns `list<string>` — the refused targets —
  instead of `void`. It is not on `RegistryInterface`, and the one caller
  ignored the return, so nothing breaks.

### Changed

- **A symlink inside a publish root is now deletable.** `PublishPathGuard`
  previously refused any path resolving outside its root, which caught symlink
  leaves too — so a stray link in `public/vendor` could never be removed, since
  every route to deleting it went through that check. `delete()` dispatches on
  `is_link()` and unlinks, which never touches the target, so the leaf is now
  exempt from resolution while its parent is still checked and an intermediate
  directory swap is still refused.

Initial public release.

[Unreleased]: https://github.com/laranail/package-tools/compare/v0.1.20...HEAD
[0.1.20]: https://github.com/laranail/package-tools/compare/v0.1.19...v0.1.20
[0.1.19]: https://github.com/laranail/package-tools/compare/v0.1.18...v0.1.19
[0.1.18]: https://github.com/laranail/package-tools/compare/v0.1.17...v0.1.18
[0.1.17]: https://github.com/laranail/package-tools/compare/v0.1.16...v0.1.17
[0.1.16]: https://github.com/laranail/package-tools/compare/v0.1.15...v0.1.16
[0.1.15]: https://github.com/laranail/package-tools/compare/v0.1.14...v0.1.15
[0.1.14]: https://github.com/laranail/package-tools/compare/v0.1.13...v0.1.14
[0.1.13]: https://github.com/laranail/package-tools/compare/v0.1.12...v0.1.13
[0.1.12]: https://github.com/laranail/package-tools/compare/v0.1.11...v0.1.12
[0.1.11]: https://github.com/laranail/package-tools/compare/v0.1.10...v0.1.11
[0.1.10]: https://github.com/laranail/package-tools/compare/v0.1.9...v0.1.10
[0.1.9]: https://github.com/laranail/package-tools/compare/v0.1.8...v0.1.9
[0.1.8]: https://github.com/laranail/package-tools/compare/v0.1.7...v0.1.8
[0.1.7]: https://github.com/laranail/package-tools/compare/v0.1.6...v0.1.7
[0.1.6]: https://github.com/laranail/package-tools/compare/v0.1.5...v0.1.6
[0.1.5]: https://github.com/laranail/package-tools/compare/v0.1.4...v0.1.5
[0.1.4]: https://github.com/laranail/package-tools/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/laranail/package-tools/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/laranail/package-tools/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/laranail/package-tools/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/laranail/package-tools/releases/tag/v0.1.0
