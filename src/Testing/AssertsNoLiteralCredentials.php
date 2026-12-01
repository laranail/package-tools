<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Testing;

use PHPUnit\Framework\Assert;

/**
 * Keeps literal credentials out of a test suite, so secret scanning has nothing to report.
 *
 * A secret scanner cannot tell a test password from a leaked one, and reports both. It matches on
 * shape -- a long string mixing case, digits and symbols -- and on name: any literal assigned to
 * something called `password`, `secret` or `token`, however weak, and the password in a URL such
 * as `mysql://admin:<password>@db.example.com`. GitGuardian raised 28 incidents across laranail by
 * 2026-10-18, and 27 of them were test literals or false positives, every one closed by hand.
 *
 * Tests take their credentials from {@see TestCredentials} (or the package's own generator)
 * instead, and this assertion fails on any literal left behind:
 *
 * ```php
 * uses(AssertsNoLiteralCredentials::class);
 *
 * it('keeps literal credentials out of the tests', function (): void {
 *     $this->assertNoLiteralCredentialsIn(dirname(__DIR__), minFiles: 20);
 * });
 * ```
 *
 * A value a test must hold exactly -- an RFC test vector, a public key whose fingerprint is
 * asserted, a weak input fed to a strength rule -- stays, marked on its line or the line above
 * with {@see CREDENTIAL_LITERAL_EXEMPTION} and a reason. Keep such values out of credential-named positions where
 * the test allows it (`RFC7677_SALT`, not `ADMIN_PASSWORD`).
 *
 * {@see assertNoLiteralCredentialsIn()} scans PHP source only. A credential in a test *config* --
 * `phpunit.xml`, `phpunit.xml.dist`, `.env.testing` -- is covered by
 * {@see assertNoCredentialLiteralsInConfig()} instead. A workflow file is still outside both.
 */
trait AssertsNoLiteralCredentials
{
    /**
     * Mark a line (or the line above it) holding a deliberate fixed value, with a reason:
     * `// @credential-literal-exempt: RFC 7677 test vector`.
     */
    public const string CREDENTIAL_LITERAL_EXEMPTION = CredentialLiterals::EXEMPTION;

    /**
     * Env names whose value is a credential wherever one appears in a test config.
     *
     * Deliberately wider than {@see CredentialLiterals}' PHP-source rules, which match
     * `password|passwd|secret|token|api_key|private_key` and so do **not** match `APP_KEY`. In PHP
     * source a bare `*_KEY` is often innocent -- a cache key, a route key, an array key -- and
     * widening the shared rules there would both add noise and force a RULES_VERSION bump into
     * every local copy. An env name in a test config carries no such ambiguity, so this assertion
     * keeps its own set rather than changing rules four other repositories mirror.
     */
    private const string CONFIG_CREDENTIAL_NAMES = '/(?:^|_)(?:KEY|SECRET|TOKEN|PASSWORD|PASSWD|DSN|CREDENTIALS?)$/i';

    /** Values that announce themselves as no credential at all. */
    private const array CONFIG_HARMLESS = ['', 'null', 'true', 'false', 'testing', 'local', 'sync',
        'array', 'none', 'memory', ':memory:', 'changeme', 'secret', 'password'];

    /**
     * Assert that no PHP file under $dirs holds a literal credential. What counts as one is
     * {@see CredentialLiterals::in()}.
     *
     * @param string|list<string> $dirs Test directories to scan, e.g. `tests/` and
     *                                  `database/factories/`.
     * @param int $minFiles The fewest PHP files the scan may inspect. A scan that finds fewer --
     *                      a path typo, a renamed directory -- fails rather than reporting a
     *                      clean suite.
     * @param list<string> $exemptFiles Basenames to skip. Prefer the line marker
     *                                  {@see CREDENTIAL_LITERAL_EXEMPTION}: a file-wide skip also
     *                                  covers literals added to that file later.
     */
    protected function assertNoLiteralCredentialsIn(string|array $dirs, int $minFiles = 1, array $exemptFiles = []): void
    {
        $dirs = (array) $dirs;
        foreach ($dirs as $dir) {
            Assert::assertDirectoryExists($dir);
        }

        [$scanned, $offenders] = CredentialLiterals::scan($dirs, $exemptFiles);

        Assert::assertGreaterThanOrEqual($minFiles, $scanned, sprintf(
            'Only %d PHP file(s) were scanned, fewer than the floor of %d, so this assertion proved '
            . 'little. Check the directories passed to it.',
            $scanned,
            $minFiles,
        ));

        Assert::assertSame([], $offenders, sprintf(
            'These tests hold a literal credential, which secret scanning reports as a leak. Generate it '
            . "with TestCredentials (or the package's own generator), or mark a deliberate fixed value "
            . "with %s and a reason:\n  %s",
            self::CREDENTIAL_LITERAL_EXEMPTION,
            implode("\n  ", $offenders),
        ));
    }

    /**
     * Assert that every purpose passed to {@see TestCredentials} under $dirs is a single plain
     * lowercase word. Opt in alongside {@see assertNoLiteralCredentialsIn()}: GitGuardian reads a
     * compound purpose such as `'smtp-new'` as the password itself. What counts is
     * {@see CredentialLiterals::purposesIn()}.
     *
     * @param string|list<string> $dirs
     */
    protected function assertCredentialPurposesAreWordsIn(string|array $dirs, int $minFiles = 1): void
    {
        $dirs = (array) $dirs;
        foreach ($dirs as $dir) {
            Assert::assertDirectoryExists($dir);
        }

        [$scanned, $offenders] = CredentialLiterals::scanPurposes($dirs);

        Assert::assertGreaterThanOrEqual($minFiles, $scanned, sprintf(
            'Only %d PHP file(s) were scanned, fewer than the floor of %d, so this assertion proved '
            . 'little. Check the directories passed to it.',
            $scanned,
            $minFiles,
        ));

        Assert::assertSame([], $offenders, sprintf(
            'These TestCredentials purposes are not single lowercase words, and secret scanning reads a '
            . "compound one as the password itself. Use one plain word ('user', 'wrong', 'renewed'), or "
            . "no purpose where the value need not differ from another:\n  %s",
            implode("\n  ", $offenders),
        ));
    }

    /**
     * Assert that no test *config* under $roots sets a credential-named value to a literal.
     *
     * The gap this closes: every credential literal found across laranail on 2026-11-30 -- 7 of
     * them, in 6 packages -- sat in a `phpunit.xml`, and four of those packages already called
     * {@see assertNoLiteralCredentialsIn()} and were green, because it reads `.php` files only.
     *
     * Generate the value at run time instead: a package sets it in its testbench
     * `defineEnvironment()`, an application in its `TestCase`. A deliberate fixed value is marked
     * on its line or the line above with {@see CREDENTIAL_LITERAL_EXEMPTION} and a reason.
     *
     * @param string|list<string> $roots Package roots to look in, e.g. `dirname(__DIR__)`.
     * @param int $minFiles The fewest config files the scan may inspect. A scan that finds fewer
     *                      fails rather than reporting a clean repository.
     */
    protected function assertNoCredentialLiteralsInConfig(string|array $roots, int $minFiles = 1): void
    {
        $scanned = 0;
        $offenders = [];

        foreach ((array) $roots as $root) {
            Assert::assertDirectoryExists($root);

            foreach (['phpunit.xml', 'phpunit.xml.dist', '.env.testing'] as $name) {
                $path = rtrim($root, '/') . '/' . $name;

                if (! is_file($path)) {
                    continue;
                }

                $scanned++;
                $contents = (string) file_get_contents($path);
                $lines = explode("\n", $contents);

                foreach (self::configLiteralsIn($contents) as [$line, $envName]) {
                    if (str_contains($lines[$line - 1] ?? '', self::CREDENTIAL_LITERAL_EXEMPTION)
                        || str_contains($lines[$line - 2] ?? '', self::CREDENTIAL_LITERAL_EXEMPTION)) {
                        continue;
                    }

                    // Never the value itself: this message lands in CI logs.
                    $offenders[] = sprintf('%s:%d sets %s to a literal', $path, $line, $envName);
                }
            }
        }

        Assert::assertGreaterThanOrEqual($minFiles, $scanned, sprintf(
            'Only %d test config file(s) were scanned, fewer than the floor of %d, so this assertion '
            . 'proved little. Check the roots passed to it.',
            $scanned,
            $minFiles,
        ));

        Assert::assertSame([], $offenders, sprintf(
            'These test configs hold a literal credential, which secret scanning reports as a leak and '
            . 'which no source scan sees. Generate the value at run time -- in defineEnvironment() for a '
            . 'package, in the TestCase for an application -- or mark a deliberate fixed value with %s '
            . "and a reason:\n  %s",
            self::CREDENTIAL_LITERAL_EXEMPTION,
            implode("\n  ", $offenders),
        ));
    }

    /**
     * @return list<array{int, string}> [line, env name] of each credential-named literal
     */
    private static function configLiteralsIn(string $contents): array
    {
        $found = [];

        // <env name="X" value="Y"/> in a phpunit config, and X=Y in an env file.
        $patterns = [
            '/<env\s+name="([^"]+)"\s+value="([^"]*)"/',
            '/^([A-Z0-9_]+)[ \t]*=[ \t]*(.*)$/m',
        ];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

            foreach ($matches as $match) {
                $name = $match[1][0];
                $value = trim($match[2][0], " \t\"'");

                if (preg_match(self::CONFIG_CREDENTIAL_NAMES, $name) !== 1) {
                    continue;
                }

                if (in_array(strtolower($value), self::CONFIG_HARMLESS, true)) {
                    continue;
                }

                $found[] = [substr_count($contents, "\n", 0, (int) $match[0][1]) + 1, $name];
            }
        }

        return $found;
    }
}
