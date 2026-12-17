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
/**
 * The interpreter the script runs under, chosen here rather than inherited from PATH.
 *
 * `scripts/apply-branch-ruleset.py` imports PyYAML, and the `python3` first on PATH may not
 * have it. This file therefore used to pass or fail on the ambient environment: 28 passed with
 * the venv apply-rulesets.sh builds first on PATH and 14 failed without it, for reasons that
 * have nothing to do with the code under test. A guard whose verdict comes from the developer's
 * PATH reports on the machine, not on the script.
 *
 * `-I` stays, so PYTHONPATH cannot stand in: an isolated interpreter ignores it, which is the
 * whole point of running the script that way. A venv's own interpreter still finds its
 * site-packages under `-I`, which is why the venv is the first candidate.
 *
 * Returns the interpreter and whether it can import yaml, so the cases that read a workflow can
 * skip with a named reason while the argument-validation cases, which need no YAML at all, keep
 * running either way.
 *
 * @return array{python: string, yaml: bool}
 */
function branchRulesetInterpreter(): array
{
    static $found = null;

    if ($found !== null) {
        return $found;
    }

    $home = getenv('HOME') ?: '';
    $candidates = [];

    // Where the wrapper installs PyYAML, rather than into the system Python. `APPLY_RULESETS_VENV`
    // is the override docs/tools/repository-rulesets.md documents, so the test reads it too: a test
    // that ignored it would disagree with the contract the wrapper publishes.
    $roots = array_filter([
        getenv('APPLY_RULESETS_VENV') ?: null,
        $home !== '' ? $home . '/.local/share/py-ruleset' : null,
    ]);

    foreach ($roots as $root) {
        if (is_file($venv = rtrim((string) $root, '/') . '/bin/python3')) {
            $candidates[] = $venv;
        }
    }

    $candidates[] = 'python3';

    foreach ($candidates as $candidate) {
        $probe = new Process([$candidate, '-I', '-c', 'import yaml']);
        $probe->run();

        if ($probe->isSuccessful()) {
            return $found = ['python' => $candidate, 'yaml' => true];
        }
    }

    return $found = ['python' => 'python3', 'yaml' => false];
}

/**
 * Refuse to pretend a case ran when PyYAML is missing: skip locally, fail in CI.
 *
 * The split is deliberate, and it is the mitigation for what the seam above would otherwise
 * arm. Before it, a machine without PyYAML turned these cases RED -- loud, and in CI the only
 * thing that would ever say so. Skipping them everywhere would trade that for a green run with
 * 20 of 28 cases quietly not run, which is the worse failure of the two: it reports success.
 *
 * So a developer's machine skips, because the ambient interpreter is not what this file is
 * testing, and CI fails, because there the absence of PyYAML is a real gap in what ran and
 * somebody should see it. No workflow currently installs PyYAML (measured across all 7 files in
 * .github/workflows), so if a leg goes red here that is a true finding about that leg, surfaced
 * rather than hidden.
 */
function branchRulesetRequiresYaml(): void
{
    if (branchRulesetInterpreter()['yaml']) {
        return;
    }

    $message = 'No python3 here can import PyYAML, so the cases that read a workflow did not run. '
        . 'Tried ~/.local/share/py-ruleset/bin/python3 and python3 on PATH; '
        . 'scripts/apply-rulesets.sh builds the first one.';

    if (getenv('CI') !== false) {
        test()->fail($message . ' In CI this is a failure, not a skip: nothing else reports it.');
    }

    test()->markTestSkipped($message);
}

function runBranchRuleset(string $workflow, array $jobs, array $run = []): Process
{
    branchRulesetRequiresYaml();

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

    $process = new Process([branchRulesetInterpreter()['python'], '-I', $root . '/scripts/apply-branch-ruleset.py', 'acme/widget', '--pr', '7'], null, ['PATH' => $bin . ':' . getenv('PATH')]);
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

    $process = new Process([branchRulesetInterpreter()['python'], '-I', dirname(__DIR__, 2) . '/scripts/apply-branch-ruleset.py', ...$args], null, ['PATH' => $bin . ':' . getenv('PATH')]);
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

/*
 * --checks NAME: the required checks named by hand, for a repository whose Actions cannot run
 * (billing, quota) and so has no pull request that ran green.
 *
 * Nothing about a pull request is read. What stands in for the evidence is the default branch's
 * own workflows: a name is accepted only when a job there can render it, in a workflow that
 * reports on pull requests, so a typo or a deleted job cannot become a required check that
 * nothing ever produces and that no pull request can then merge past.
 */
function runBranchRulesetChecks(array $workflows, array $args, bool $listed = true): array
{
    branchRulesetRequiresYaml();

    $bin = sys_get_temp_dir() . '/branch-ruleset-checks-' . bin2hex(random_bytes(6));
    mkdir($bin, 0o755, true);
    $log = $bin . '/calls.log';

    $listing = [];
    $answers = ['api repos/acme/widget' => ['default_branch' => 'main']];
    foreach ($workflows as $file => $yaml) {
        $listing[] = ['name' => $file, 'path' => '.github/workflows/' . $file, 'type' => 'file'];
        $answers['api repos/acme/widget/contents/.github/workflows/' . $file . '?ref=main'] = ['content' => base64_encode($yaml)];
    }
    if ($listed) {
        $answers['api repos/acme/widget/contents/.github/workflows?ref=main'] = $listing;
    }

    $cases = '';
    foreach ($answers as $call => $answer) {
        $file = $bin . '/' . md5($call) . '.json';
        file_put_contents($file, json_encode($answer, JSON_THROW_ON_ERROR));
        $cases .= sprintf("  %s) cat %s ;;\n", escapeshellarg($call), escapeshellarg($file));
    }
    file_put_contents($bin . '/gh', sprintf(
        "#!/usr/bin/env bash\necho \"gh \$*\" >> %s\ncase \"\$*\" in\n%s  *) echo \"gh: Not Found (HTTP 404)\" >&2; exit 1 ;;\nesac\n",
        escapeshellarg($log),
        $cases,
    ));
    chmod($bin . '/gh', 0o755);

    $process = new Process([branchRulesetInterpreter()['python'], '-I', dirname(__DIR__, 2) . '/scripts/apply-branch-ruleset.py', 'acme/widget', ...$args], null, ['PATH' => $bin . ':' . getenv('PATH')]);
    $process->run();

    return [$process, is_file($log) ? (string) file_get_contents($log) : ''];
}

const CHECKS_WORKFLOW = <<<'YAML'
    name: Tests
    on:
      pull_request:
    jobs:
      pest:
        name: PHP ${{ matrix.php }} - ${{ matrix.os }}
        runs-on: ${{ matrix.os }}
        steps:
          - run: vendor/bin/pest
      static:
        name: Static analysis
        runs-on: ubuntu-latest
        steps:
          - run: vendor/bin/phpstan
      next:
        name: Next PHP
        runs-on: ubuntu-latest
        continue-on-error: true
        steps:
          - run: vendor/bin/pest
      leg:
        name: Leg ${{ matrix.php }}
        runs-on: ubuntu-latest
        continue-on-error: ${{ matrix.php == '8.6' }}
        steps:
          - run: vendor/bin/pest
    YAML;

it('requires exactly the checks it is given, without asking GitHub for a pull request', function (): void {
    [$process, $calls] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis', '--checks', 'PHP 8.5 - ubuntu-latest']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('2 required check(s) named by hand')
        ->and($process->getOutput())->toContain('require        Static analysis')
        ->and($process->getOutput())->toContain('require        PHP 8.5 - ubuntu-latest')
        ->and($process->getOutput())->toContain('"integration_id": 15368')
        ->and($calls)->not->toContain('pr view')
        ->and($calls)->not->toContain('actions/runs');
})->skipOnWindows();

it('says how many workflows it read, so a listing that found nothing cannot pass', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis']);

    expect($process->getOutput())->toContain('read 1 workflow(s) on main');
})->skipOnWindows();

it('counts a name given twice once', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis', '--checks', 'Static analysis']);

    expect($process->getOutput())->toContain('1 required check(s) named by hand');
})->skipOnWindows();

it('refuses a name no job can render, since nothing would ever report it', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analyis']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("no job on main renders 'Static analyis'")
        ->and($process->getOutput())->not->toContain('Dry run');
})->skipOnWindows();

it('refuses a job in a workflow with a path filter, which never reports on some pull requests', function (): void {
    $filtered = "name: Docs\non:\n  pull_request:\n    paths: ['docs/**']\njobs:\n  lint:\n    name: Docs lint\n    runs-on: ubuntu-latest\n    steps:\n      - run: true\n";
    [$process] = runBranchRulesetChecks(['docs.yml' => $filtered], ['--checks', 'Docs lint']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('path filter');
})->skipOnWindows();

it('refuses a job in a workflow that does not run on pull requests', function (): void {
    $weekly = "name: Weekly\non:\n  schedule:\n    - cron: '0 0 * * 1'\njobs:\n  full:\n    name: Full matrix\n    runs-on: ubuntu-latest\n    steps:\n      - run: true\n";
    [$process] = runBranchRulesetChecks(['weekly.yml' => $weekly], ['--checks', 'Full matrix']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('does not run on pull requests');
})->skipOnWindows();

it('refuses a job that is always allowed to fail', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Next PHP']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('continue-on-error: true');
})->skipOnWindows();

it('accepts a leg of a job whose continue-on-error is an expression, and says it could not judge it', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Leg 8.5']);

    // Naming the leg is the person's judgement that this one gates; the script cannot read it.
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain("continue-on-error is an expression (\${{ matrix.php == '8.6' }})");
})->skipOnWindows();

it('refuses --checks together with --pr, since each says where the required set comes from', function (): void {
    [$process, $calls] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis', '--pr', '7']);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('--checks and --pr')
        ->and($calls)->toBe('');
})->skipOnWindows();

it('refuses --checks with no name, or with a flag where the name should be', function (array $args): void {
    [$process, $calls] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], $args);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('--checks takes a check name')
        ->and($calls)->toBe('');
})->with([
    'no value'       => [['--checks']],
    'a flag instead' => [['--checks', '--apply']],
    'empty'          => [['--checks', '']],
])->skipOnWindows();

it('refuses when the default branch has no workflows at all', function (): void {
    [$process] = runBranchRulesetChecks([], ['--checks', 'Static analysis'], listed: false);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('no workflows on main');
})->skipOnWindows();

/*
 * The admin bypass. The required set is only as available as Actions is, so a ruleset with no
 * bypass turns an outage into a default branch nobody can merge to -- fixed only by deleting the
 * protection. `pull_request` mode is the narrow form: it lets a pull request merge past checks
 * that cannot report, and still refuses a direct push to the default branch.
 */
it('grants the repository admin role a bypass, so an Actions outage cannot strand the branch', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('"bypass_actors"')
        ->toContain('"actor_type": "RepositoryRole"')
        ->toContain('"actor_id": 5');
})->skipOnWindows();

it('grants it in pull_request mode only, so a direct push to the default branch is still refused', function (): void {
    [$process] = runBranchRulesetChecks(['tests.yml' => CHECKS_WORKFLOW], ['--checks', 'Static analysis']);

    // `always` would let the owner push straight to main, which is the rule this ruleset exists
    // to hold. The bypass is for merging a pull request, not for skipping one.
    expect($process->getOutput())->toContain('"bypass_mode": "pull_request"')
        ->not->toContain('"bypass_mode": "always"');
})->skipOnWindows();
