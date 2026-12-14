<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
 * scripts/apply-branch-ruleset.py: the required checks are built from a green pull request's
 * check runs, minus every job that could legitimately go red on the next one.
 *
 * A fake `gh` on PATH answers the four reads a dry run makes (the evidence pull request, the
 * repository's default branch, the runs and jobs on its head, and the workflow as the default
 * branch has it), so the selection is checked without touching GitHub.
 */
function runBranchRuleset(string $workflow, array $jobs, array $run = []): Process
{
    $root = dirname(__DIR__, 2);
    $bin = sys_get_temp_dir() . '/branch-ruleset-' . bin2hex(random_bytes(6));
    mkdir($bin, 0o755, true);

    $answers = [
        'pr view 7 --repo acme/widget --json headRefOid'                                     => ['headRefOid' => 'abc123'],
        'api repos/acme/widget'                                                              => ['default_branch' => 'main'],
        'api repos/acme/widget/actions/runs?head_sha=abc123&event=pull_request&per_page=100' => ['workflow_runs' => [[
            'path'     => '.github/workflows/tests.yml',
            'name'     => 'Tests',
            'jobs_url' => 'https://api.github.com/repos/acme/widget/actions/runs/1/jobs',
            ...$run,
        ]]],
        'api https://api.github.com/repos/acme/widget/actions/runs/1/jobs?per_page=100' => ['jobs' => $jobs],
        'api repos/acme/widget/contents/.github/workflows/tests.yml?ref=main'           => ['content' => base64_encode($workflow)],
    ];
    $cases = '';
    foreach ($answers as $call => $answer) {
        $file = $bin . '/' . md5($call) . '.json';
        file_put_contents($file, json_encode($answer, JSON_THROW_ON_ERROR));
        $cases .= sprintf("  %s) cat %s ;;\n", escapeshellarg($call), escapeshellarg($file));
    }
    file_put_contents($bin . '/gh', "#!/usr/bin/env bash\ncase \"\$*\" in\n{$cases}  *) echo \"unexpected gh \$*\" >&2; exit 1 ;;\nesac\n");
    chmod($bin . '/gh', 0o755);

    $process = new Process(['python3', $root . '/scripts/apply-branch-ruleset.py', 'acme/widget', '--pr', '7'], null, ['PATH' => $bin . ':' . getenv('PATH')]);
    $process->run();

    return $process;
}

const BRANCH_RULESET_WORKFLOW = <<<'YAML'
    name: Tests
    on:
      pull_request:
    jobs:
      pest:
        name: pest / PHP 8.5
        runs-on: ubuntu-latest
        steps:
          - run: vendor/bin/pest
            continue-on-error: true
      next:
        name: PHP 8.6 (nightly) · informational
        runs-on: ubuntu-latest
        continue-on-error: true
        steps:
          - run: vendor/bin/pest
      matrix-next:
        name: Matrix ${{ matrix.php }}
        runs-on: ubuntu-latest
        continue-on-error: ${{ matrix.next }}
        steps:
          - run: vendor/bin/pest
      pinned:
        name: Pinned
        runs-on: ubuntu-latest
        continue-on-error: false
        steps:
          - run: vendor/bin/pest
    YAML;

it('never requires a job that is allowed to fail', function (): void {
    $process = runBranchRuleset(BRANCH_RULESET_WORKFLOW, [
        ['name' => 'pest / PHP 8.5', 'conclusion' => 'success'],
        ['name' => 'PHP 8.6 (nightly) · informational', 'conclusion' => 'success'],
        ['name' => 'Matrix 8.6', 'conclusion' => 'failure'],
        ['name' => 'Pinned', 'conclusion' => 'success'],
    ]);
    $out = $process->getOutput();
    preg_match_all('/^\s+require\s+(.+)$/m', $out, $required);

    // A job's own continue-on-error decides; a step's does not change the job's conclusion,
    // and `false` is the default spelled out.
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($required[1])->toBe(['Pinned', 'pest / PHP 8.5'])
        ->and($out)->toMatch('/ALLOWED-TO-FAIL\s+Tests \/ PHP 8\.6 \(nightly\) · informational/')
        ->toMatch('/ALLOWED-TO-FAIL\s+Tests \/ Matrix 8\.6\s+.*matrix\.next/');
})->skipOnWindows();

it('still requires every passing job when none is allowed to fail', function (): void {
    $workflow = str_replace(['continue-on-error: true', 'continue-on-error: ${{ matrix.next }}'], 'continue-on-error: false', BRANCH_RULESET_WORKFLOW);
    $process = runBranchRuleset($workflow, [
        ['name' => 'pest / PHP 8.5', 'conclusion' => 'success'],
        ['name' => 'PHP 8.6 (nightly) · informational', 'conclusion' => 'success'],
        ['name' => 'Matrix 8.6', 'conclusion' => 'success'],
        ['name' => 'Pinned', 'conclusion' => 'success'],
    ]);
    preg_match_all('/^\s+require\s+(.+)$/m', $process->getOutput(), $required);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($required[1])->toHaveCount(4)
        ->and($process->getOutput())->not->toContain('ALLOWED-TO-FAIL');
})->skipOnWindows();

/*
 * The arguments and the failures are checked with a fake `gh` that logs every call and answers
 * none, so "GitHub was never asked" is something the log can prove.
 */
function runBranchRulesetArguments(array $args): array
{
    $bin = sys_get_temp_dir() . '/branch-ruleset-args-' . bin2hex(random_bytes(6));
    mkdir($bin, 0o755, true);
    $log = $bin . '/calls.log';
    file_put_contents($bin . '/gh', sprintf("#!/usr/bin/env bash\necho \"gh \$*\" >> %s\necho \"unexpected gh \$*\" >&2\nexit 1\n", escapeshellarg($log)));
    chmod($bin . '/gh', 0o755);

    $process = new Process(['python3', dirname(__DIR__, 2) . '/scripts/apply-branch-ruleset.py', ...$args], null, ['PATH' => $bin . ':' . getenv('PATH')]);
    $process->run();

    return [$process, is_file($log) ? (string) file_get_contents($log) : ''];
}

it('refuses a --pr that is not a number before asking GitHub anything', function (string $value): void {
    [$process, $calls] = runBranchRulesetArguments(['acme/widget', '--pr', $value, '--apply']);

    // A placeholder pasted as written ("NUMBER") used to reach `gh pr view NUMBER`, which reads it
    // as a branch name and answers with an unrelated traceback.
    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('--pr takes a pull request number')
        ->not->toContain('Traceback')
        ->and($calls)->toBe('');
})->with(['placeholder' => 'NUMBER', 'longer placeholder' => 'REAL_NUMBER', 'hash form' => '#7', 'branch name' => 'main', 'empty' => ''])->skipOnWindows();

it('refuses a --pr with no value', function (): void {
    [$process, $calls] = runBranchRulesetArguments(['acme/widget', '--pr']);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('--pr takes a pull request number')
        ->and($calls)->toBe('');
})->skipOnWindows();

it('accepts a real number, which proves the refusal above is about the value and not the flag', function (): void {
    [$process, $calls] = runBranchRulesetArguments(['acme/widget', '--pr', '7']);

    expect($calls)->toContain('gh pr view 7 --repo acme/widget --json headRefOid');
})->skipOnWindows();

it('reports a failed gh call in one line, without a traceback', function (): void {
    [$process] = runBranchRulesetArguments(['acme/widget', '--pr', '99']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toStartWith('error: ')
        ->not->toContain('Traceback');
})->skipOnWindows();

it('says a job that never started never started, rather than that it failed', function (): void {
    $process = runBranchRuleset(BRANCH_RULESET_WORKFLOW, [
        ['name' => 'Pinned', 'conclusion' => 'failure', 'steps' => []],
    ]);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('never started')->toContain('billing')
        ->not->toContain('Traceback');
})->skipOnWindows();

it('still calls a failed job that ran steps a failure', function (): void {
    $process = runBranchRuleset(BRANCH_RULESET_WORKFLOW, [
        ['name' => 'Pinned', 'conclusion' => 'failure', 'steps' => [['name' => 'Run tests', 'conclusion' => 'failure']]],
    ]);

    // The negative control for the test above: a real failure keeps its own message.
    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Tests / Pinned concluded failure')
        ->not->toContain('never started');
})->skipOnWindows();

it('says a run refused before it started was refused, instead of finding nothing to require', function (): void {
    $process = runBranchRuleset(BRANCH_RULESET_WORKFLOW, [], ['conclusion' => 'startup_failure']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('never started')->toContain('startup_failure')
        ->not->toContain('nothing to require');
})->skipOnWindows();
