<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Package\Tools\Testing;

use PHPUnit\Framework\Assert;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

/**
 * Holds a package's migrations to three rules that fail silently when broken.
 *
 * - **A dated name.** `YYYY_MM_DD_HHMMSS_snake_case.php`, or the application skeleton's own
 *   `0001_01_01_00000N_` prefix for a file that replaces one of the skeleton's. The migrator orders
 *   and records migrations by name.
 * - **Safe to run twice.** A file that creates a table checks `hasTable` first, and one that adds a
 *   column checks `hasColumn`, so a database that already has it, or an application that published an
 *   older copy, is left as it is. Comments do not count: a guard named only in prose is no guard.
 * - **A `down()`.**
 *
 * ```php
 * uses(AssertsMigrationStandard::class);
 *
 * it('follows the migration standard', function (): void {
 *     $this->assertMigrationStandardIn(dirname(__DIR__, 2) . '/database/migrations', minFiles: 3);
 * });
 * ```
 *
 * The directory is read recursively, so a package that keeps one folder per publish tag is covered
 * as well as one with a flat directory.
 */
trait AssertsMigrationStandard
{
    /**
     * @param string $dir The migrations directory, usually `database/migrations`.
     * @param int $minFiles The fewest migrations the scan may inspect, so a path typo fails
     *                      rather than reporting a clean package.
     * @param array<string, string> $exempt Basename => the reason it is exempt. A reason is required,
     *                                      and an entry that matches no file fails, so the list cannot
     *                                      quietly cover something new.
     */
    protected function assertMigrationStandardIn(string $dir, int $minFiles = 1, array $exempt = []): void
    {
        Assert::assertDirectoryExists($dir);

        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        Assert::assertGreaterThanOrEqual($minFiles, count($files), sprintf(
            'Only %d migration(s) were scanned, fewer than the floor of %d, so this assertion proved '
            . 'little. Check the directory passed to it.',
            count($files),
            $minFiles,
        ));

        foreach ($exempt as $name => $reason) {
            Assert::assertNotSame('', trim($reason), "The exemption for [{$name}] needs a reason.");
        }

        $names = array_map(basename(...), $files);
        Assert::assertSame(
            [],
            array_values(array_diff(array_keys($exempt), $names)),
            'These exemptions match no migration, so they are stale: ' . implode(', ', array_diff(array_keys($exempt), $names)),
        );

        $offenders = [];

        foreach ($files as $path) {
            $name = basename($path);

            if (array_key_exists($name, $exempt)) {
                continue;
            }

            $code = self::migrationCode($path);

            if (preg_match('/^(\d{4}_\d{2}_\d{2}_\d{6}|0001_01_01_00000\d)_[a-z0-9_]+\.php$/', $name) !== 1) {
                $offenders[] = "{$name}: not named YYYY_MM_DD_HHMMSS_snake_case.php";
            }

            // A schema alter is `Schema::table()` or a `table()` given a Blueprint closure. `$this->table()` (a helper
            // that names the table) and `$db->table('x')` (the query builder) are neither, so they are not counted.
            if (preg_match('/->create\(|Schema::create\(/', $code) === 1 && preg_match('/hasTable\(/', $code) !== 1) {
                $offenders[] = "{$name}: creates a table without checking hasTable() first";
            }

            if (preg_match('/Schema::table\(|->table\((?:[^(),]|\([^()]*\))*,\s*(?:static\s+)?(?:function|fn)\s*\(\s*Blueprint/', $code) === 1 && preg_match('/hasColumn\(/', $code) !== 1) {
                $offenders[] = "{$name}: alters a table without checking hasColumn() first";
            }

            if (! str_contains($code, 'function down(')) {
                $offenders[] = "{$name}: has no down()";
            }
        }

        Assert::assertSame([], $offenders, "These migrations break the migration standard:\n  " . implode("\n  ", $offenders));
    }

    /** The code of a file with its comments removed. */
    private static function migrationCode(string $path): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
