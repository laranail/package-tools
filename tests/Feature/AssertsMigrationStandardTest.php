<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use Simtabi\Laranail\Package\Tools\Testing\AssertsMigrationStandard;

uses(AssertsMigrationStandard::class);

const GOOD_CREATE = '<?php return new class { public function up(): void { if (Schema::hasTable("t")) { return; } Schema::create("t", fn () => 1); } public function down(): void {} };';

/**
 * A directory holding the given files (relative path => source), left for the OS to clear.
 *
 * @param array<string, string> $files
 */
function migrationFixtureDir(array $files): string
{
    $dir = sys_get_temp_dir() . '/migration-standard-' . bin2hex(random_bytes(6));
    foreach ($files as $path => $source) {
        @mkdir(dirname("{$dir}/{$path}"), 0777, true);
        file_put_contents("{$dir}/{$path}", $source);
    }

    return $dir;
}

it('passes a guarded, dated migration with a down(), in a flat or nested directory', function (): void {
    $this->assertMigrationStandardIn(migrationFixtureDir([
        '2026_01_01_000000_create_things_table.php'     => GOOD_CREATE,
        'tag/2026_01_02_000000_create_others_table.php' => GOOD_CREATE,
        '0001_01_01_000000_create_users_table.php'      => GOOD_CREATE,
        '2026_01_03_000000_add_flag_to_things.php'      => '<?php return new class { public function up(): void { if (! Schema::hasColumn("t", "c")) { Schema::table("t", fn () => 1); } } public function down(): void {} };',
    ]), minFiles: 4);

    expect(true)->toBeTrue();
});

it('fails a create that does not check hasTable first', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php return new class { public function up(): void { Schema::create("t", fn () => 1); } public function down(): void {} };']);

    expect(fn () => $this->assertMigrationStandardIn($dir))->toThrow(AssertionFailedError::class, 'creates a table without checking hasTable()');
});

it('does not count a guard that is only named in a comment', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php // checks hasTable() first' . "\n" . 'return new class { public function up(): void { Schema::create("t", fn () => 1); } public function down(): void {} };']);

    expect(fn () => $this->assertMigrationStandardIn($dir))->toThrow(AssertionFailedError::class, 'hasTable()');
});

it('fails an alter that does not check hasColumn first', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_add_flag.php' => '<?php return new class { public function up(): void { Schema::table("t", fn () => 1); } public function down(): void {} };']);

    expect(fn () => $this->assertMigrationStandardIn($dir))->toThrow(AssertionFailedError::class, 'hasColumn()');
});

it('fails a migration with no down() or an undated name', function (): void {
    $noDown = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php return new class { public function up(): void { if (Schema::hasTable("t")) { return; } Schema::create("t", fn () => 1); } };']);
    $undated = migrationFixtureDir(['create_things_table.php' => GOOD_CREATE]);

    expect(fn () => $this->assertMigrationStandardIn($noDown))->toThrow(AssertionFailedError::class, 'has no down()')
        ->and(fn () => $this->assertMigrationStandardIn($undated))->toThrow(AssertionFailedError::class, 'not named YYYY_MM_DD_HHMMSS');
});

it('fails below the floor, so a wrong path cannot report clean', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => GOOD_CREATE]);

    expect(fn () => $this->assertMigrationStandardIn($dir, minFiles: 2))->toThrow(AssertionFailedError::class, 'floor of 2');
});

it('exempts a named file for a stated reason, and fails a stale or unexplained exemption', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php return new class { public function up(): void { Schema::create("t", fn () => 1); } public function down(): void {} };']);

    $this->assertMigrationStandardIn($dir, exempt: ['2026_01_01_000000_create_things_table.php' => 'a vendored copy']);

    expect(fn () => $this->assertMigrationStandardIn($dir, exempt: ['2026_01_01_000000_create_things_table.php' => ' ']))->toThrow(AssertionFailedError::class, 'needs a reason')
        ->and(fn () => $this->assertMigrationStandardIn($dir, exempt: ['gone.php' => 'was here', '2026_01_01_000000_create_things_table.php' => 'a vendored copy']))->toThrow(AssertionFailedError::class, 'stale');
});

it('does not mistake a helper method named table() for a schema alter', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php return new class { public function up(): void { if (Schema::hasTable($this->table())) { return; } Schema::create($this->table(), fn () => 1); } public function down(): void { Schema::dropIfExists($this->table()); } private function table(): string { return "t"; } };']);

    $this->assertMigrationStandardIn($dir);

    expect(true)->toBeTrue();
});

it('does not mistake the query builder\'s table() for a schema alter, but still catches a Blueprint alter', function (): void {
    $query = migrationFixtureDir(['2026_01_01_000000_move_rows.php' => '<?php return new class { public function up(): void { $db = DB::connection(); $db->table("t")->update(["a" => 1]); } public function down(): void {} };']);
    $alter = migrationFixtureDir(['2026_01_01_000000_add_flag.php' => '<?php return new class { public function up(): void { Schema::connection("x")->table("t", function (Blueprint $table) { $table->string("c"); }); } public function down(): void {} };']);

    $this->assertMigrationStandardIn($query);

    expect(fn () => $this->assertMigrationStandardIn($alter))->toThrow(AssertionFailedError::class, 'hasColumn()');
});

it('does not mistake a create whose table name comes from a helper for an alter', function (): void {
    $dir = migrationFixtureDir(['2026_01_01_000000_create_things_table.php' => '<?php return new class { public function up(): void { if (Schema::connection($this->c())->hasTable($this->table())) { return; } Schema::connection($this->c())->create($this->table(), function (Blueprint $table) { $table->id(); }); $this->x()->create($this->table("a"), function (Blueprint $table) {}); } public function down(): void {} };']);

    $this->assertMigrationStandardIn($dir);

    expect(true)->toBeTrue();
});
