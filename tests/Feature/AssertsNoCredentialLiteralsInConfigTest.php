<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use Simtabi\Laranail\Package\Tools\Testing\CredentialLiterals;
use Simtabi\Laranail\Package\Tools\Testing\AssertsNoLiteralCredentials;

uses(AssertsNoLiteralCredentials::class);

/**
 * A directory holding test-config files, removed afterwards.
 *
 * @param array<string, string> $files basename => contents
 */
function configFixtureDir(array $files): string
{
    $dir = sys_get_temp_dir() . '/no-config-credentials-' . bin2hex(random_bytes(6));
    mkdir($dir);

    foreach ($files as $name => $contents) {
        file_put_contents("{$dir}/{$name}", $contents);
    }

    configFixtureDirs($dir);

    return $dir;
}

/**
 * @return list<string>
 */
function configFixtureDirs(?string $add = null): array
{
    static $dirs = [];

    if ($add !== null) {
        $dirs[] = $add;
    }

    return $dirs;
}

/** An env line assembled from its parts, so this file is not itself a name-and-literal pair. */
function configEnv(string $name, string $value): string
{
    return '        <env name="' . $name . '" value="' . $value . '"/>' . "\n";
}

/** An env-file line assembled from its parts, for the same reason. */
function configEnvLine(string $name, string $value): string
{
    return $name . '=' . $value . "\n";
}

function phpunitConfig(string $body = ''): string
{
    return "<?xml version=\"1.0\"?>\n<phpunit>\n    <php>\n" . $body . "    </php>\n</phpunit>\n";
}

afterAll(function (): void {
    foreach (configFixtureDirs() as $dir) {
        foreach ((array) glob("{$dir}/{*,.[!.]*}", GLOB_BRACE) as $file) {
            @unlink((string) $file);
        }
        @rmdir($dir);
    }
});

it('passes a config that sets no credential', function (): void {
    $dir = configFixtureDir(['phpunit.xml' => phpunitConfig(
        configEnv('APP_ENV', 'testing') . configEnv('DB_CONNECTION', 'sqlite'),
    )]);

    $this->assertNoCredentialLiteralsInConfig($dir);
});

it('fails on an APP_KEY literal, which the PHP-source rules do not match', function (): void {
    $dir = configFixtureDir(['phpunit.xml' => phpunitConfig(
        configEnv('APP_KEY', 'base64:' . base64_encode(random_bytes(32))),
    )]);

    expect(fn () => $this->assertNoCredentialLiteralsInConfig($dir))
        ->toThrow(AssertionFailedError::class, 'sets APP_KEY to a literal');
});

it('fails on a password in an env file', function (): void {
    $dir = configFixtureDir(['.env.testing' => configEnvLine('MAIL_PASSWORD', bin2hex(random_bytes(8)))]);

    expect(fn () => $this->assertNoCredentialLiteralsInConfig($dir))
        ->toThrow(AssertionFailedError::class, 'sets MAIL_PASSWORD to a literal');
});

it('never prints the value it found', function (): void {
    $value = bin2hex(random_bytes(16));
    $dir = configFixtureDir(['phpunit.xml' => phpunitConfig(configEnv('API_TOKEN', $value))]);

    try {
        $this->assertNoCredentialLiteralsInConfig($dir);
        $this->fail('expected the assertion to fail');
    } catch (AssertionFailedError $e) {
        expect($e->getMessage())->toContain('sets API_TOKEN to a literal')
            ->and($e->getMessage())->not->toContain($value);
    }
});

it('accepts a value that announces itself as no credential', function (): void {
    $dir = configFixtureDir(['phpunit.xml' => phpunitConfig(
        configEnv('DB_PASSWORD', '') . configEnv('REDIS_PASSWORD', 'null'),
    )]);

    $this->assertNoCredentialLiteralsInConfig($dir);
});

it('honours an exemption marker on the line above', function (): void {
    $body = '        <!-- ' . CredentialLiterals::EXEMPTION . ': RFC test vector -->' . "\n"
        . configEnv('SCRAM_SECRET', 'QSXCR+Q6sek8bf92');

    $dir = configFixtureDir(['phpunit.xml' => phpunitConfig($body)]);

    $this->assertNoCredentialLiteralsInConfig($dir);
});

it('fails when it inspected no config at all, rather than reporting a clean repository', function (): void {
    $dir = configFixtureDir(['README.md' => "nothing here\n"]);

    expect(fn () => $this->assertNoCredentialLiteralsInConfig($dir))
        ->toThrow(AssertionFailedError::class, 'fewer than the floor');
});

it('guards this package itself', function (): void {
    // package-tools' own phpunit.xml carried an APP_KEY literal until 2026-11-30.
    $this->assertNoCredentialLiteralsInConfig(dirname(__DIR__, 2));
});
