#!/usr/bin/env python3
"""Apply the family's default-branch ruleset: pull request, passing checks, no rewrites.

The ruleset this replaces required a pull request and blocked force pushes and
deletion, and nothing else. A pull request with red CI could still be merged, so
"everything on main went through the gate" was true of the review step and not
of the checks, which are the part that actually catches defects.

Required status checks cannot live in a static payload, because a check is named
by its job, and job names differ per repository (`pest / PHP 8.4 ·
prefer-lowest`, `Tests/windows-latest · PHP 8.5`, ...). So the payload is built
from evidence: the check runs of a pull request that already merged green. Only
what has demonstrably run and passed on a pull request is required, which is the
difference between a gate and a merge button that never lights up.

Six things are deliberately left out of the required set, each because
requiring it would block merges forever:

  PATH-FILTERED  a workflow with `paths` / `paths-ignore` on `pull_request`
                 never reports on a PR that touches only the ignored paths, and a
                 required check that never reports is a PR that cannot merge.
                 Listed, so the fix (drop the filter) is visible.
  SKIPPED        a conditional job (CodeQL gated on visibility, a release-only
                 hygiene step) may not run on the next PR either.
  OTHER APPS     only GitHub Actions check runs are required, and each is pinned
                 to the Actions app (integration 15368), so a commit status
                 posted by anything else under the same name cannot satisfy it.
  NON-PR RUNS    schedule and workflow_dispatch jobs (the weekly macOS run) are
                 never on a pull request.
  ALLOWED-TO-FAIL  a job with `continue-on-error` (an informational next-PHP leg)
                 keeps its workflow green when it fails, but its own check run
                 still concludes failure, so requiring it blocks the merges the
                 setting exists to let through. A value that is an expression
                 (`${{ matrix.next }}`) cannot be judged per leg here, so the
                 whole job is left out, and the line printed says so. Read from
                 the default branch, like the path filters. A step's
                 `continue-on-error` does not change the job's conclusion.
  REMOVED        a workflow that ran on the evidence pull request but is no
                 longer on the default branch -- or a job deleted from a workflow
                 that still is. The evidence can be months old when every newer
                 merge was a Dependabot bump, and a job removed since would be
                 required forever by a check nothing produces any more.

Path filters are read from the default branch as it is now, not from the
evidence commit, since a filter added later is exactly what would strand a
required check.

Branches need not be up to date before merging (`strict` off): every change here
goes through a pull request, CI tests the merge result, and on a one-maintainer
repository the rebase churn buys nothing. Zero approvals, because a sole
maintainer cannot approve their own pull request; conversation resolution is on.

The repository's admin role keeps a bypass, in `pull_request` mode: the owner can
merge a pull request whose checks cannot report, and still cannot push to the
default branch directly. The required set is only as available as Actions is, so
without this a billing lock or a GitHub incident leaves the default branch
unmergeable by everyone, and the only way out is deleting the ruleset that is
meant to protect it. That is a worse state than a merge the checks did not gate,
because it is reached by accident and fixed by removing the protection.

Dry run by default: prints the payload and what was excluded, changes nothing.
`--apply` creates the ruleset, or updates it in place when one made by this
script (or its predecessor) already exists, so re-running after adding a
workflow is how the required set is refreshed.

Rulesets are unavailable on private repositories on the free plan; the API
answers 403 and this exits 3 without pretending otherwise.

--checks NAME names a required check by hand, for a repository whose Actions cannot run
(billing, quota, an outage) and so has no pull request that ran green. Repeat it for each check;
it takes the name as GitHub shows it (`PHP 8.5 - ubuntu-latest - prefer-stable`). No pull request
is read. What stands in for the evidence is the default branch's own workflows: a name is
accepted only when a job there can render it, in a workflow that runs on pull requests and has
no path filter, so a typo or a deleted job cannot become a required check that nothing produces
and that no pull request can then merge past. A job with `continue-on-error: true` is refused;
one whose value is an expression is accepted, because naming the leg is the person's judgement
that it gates, and the line printed says the script could not check it. --checks and --pr are
alternatives and are refused together.

Usage:
    apply-branch-ruleset.py OWNER/REPO [--pr NUMBER | --checks NAME ...] [--apply]
"""

from __future__ import annotations

import base64
import json
import re
import subprocess
import sys

NAME = "default branch: pull request and passing checks"
# Rulesets this script replaces in place rather than stacking a second one beside.
KNOWN_NAMES = {NAME, "main: pull requests only"}
GITHUB_ACTIONS_APP = 15368

# Repository role 5 is admin. The ruleset grants it a bypass in `pull_request` mode only, so the
# owner can merge a pull request whose checks cannot report, and still cannot push to the default
# branch directly. Without it, an outage that stops checks reporting at all leaves the default
# branch unmergeable by everyone, and the only way out is deleting the ruleset that is meant to
# protect it. Measured 2026-12-15: laranail/username, whose ruleset this script wrote, refused an
# administrator's merge with "7 of 7 required status checks are failing" while every Actions job
# on the account was refused before running a step. laranail/authkit and laranail/validation,
# whose rulesets carry this bypass, merged the same day.
REPOSITORY_ADMIN_ROLE = 5


def load_yaml(text: str) -> object:
    """Parse YAML, importing PyYAML only when a workflow is actually read.

    Argument checks and GitHub failures then report themselves on a machine whose Python
    has no PyYAML, instead of dying on the import before anything is said.
    """
    try:
        import yaml
    except ImportError:
        raise SystemExit("PyYAML is required to read workflows (pip install pyyaml); apply-rulesets.sh installs it for you.")
    return yaml.safe_load(text)


def gh(*args: str, stdin: str | None = None) -> str:
    result = subprocess.run(
        ["gh", *args], input=stdin, capture_output=True, text=True, check=False
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or f"gh {' '.join(args)} failed")
    return result.stdout


def gh_json(*args: str) -> object:
    return json.loads(gh(*args))


def pr_runs(repo: str, sha: str) -> list[dict]:
    return gh_json("api", f"repos/{repo}/actions/runs?head_sha={sha}&event=pull_request&per_page=100")["workflow_runs"]


def green(runs: list[dict]) -> bool:
    """Ran something, and nothing it ran failed."""
    return bool(runs) and all(r["conclusion"] in ("success", "skipped") for r in runs)


def evidence_pr(repo: str, number: str | None) -> tuple[str, str]:
    """The pull request whose green checks define the required set.

    The newest merged pull request is often a docs-only one on which every
    path-filtered workflow stayed silent, so it can carry no runs at all. Walk
    back through recent merges to the first that actually ran something, and ran it green,
    then, for a repository that has never merged one, to any other pull request.
    """
    if number is not None:
        pr = gh_json("pr", "view", number, "--repo", repo, "--json", "headRefOid")
        return number, pr["headRefOid"]

    merged = gh_json("pr", "list", "--repo", repo, "--state", "merged",
                     "--limit", "15", "--json", "number,headRefOid,author")
    for pr in merged:
        # Dependabot pull requests run the same workflows, but prefer a human one when
        # there is a choice: it is the shape the next pull request will have.
        if pr["author"]["login"].startswith("app/"):
            continue
        if green(pr_runs(repo, pr["headRefOid"])):
            return str(pr["number"]), pr["headRefOid"]
    for pr in merged:
        if green(pr_runs(repo, pr["headRefOid"])):
            return str(pr["number"]), pr["headRefOid"]

    # A repository that has never merged a pull request can still have open or closed ones
    # (Dependabot's, usually) whose checks ran: job names are the same on any pull request.
    # Skip any that edit the workflows, since those can rename the very jobs being required.
    others = gh_json("pr", "list", "--repo", repo, "--state", "all",
                     "--limit", "30", "--json", "number,headRefOid,files")
    for pr in others:
        if any(f["path"].startswith(".github/workflows/") for f in pr.get("files") or []):
            continue
        if green(pr_runs(repo, pr["headRefOid"])):
            return str(pr["number"]), pr["headRefOid"]

    raise SystemExit(f"{repo}: no merged, open or closed pull request ran its checks green; pass --pr.")


def pull_request_filter(workflow_yaml: str) -> str | None:
    """The path filter on the workflow's pull_request trigger, if it has one."""
    doc = load_yaml(workflow_yaml) or {}
    # YAML 1.1 reads a bare `on:` key as the boolean True.
    triggers = doc.get("on", doc.get(True))
    if isinstance(triggers, dict):
        pr = triggers.get("pull_request")
        if isinstance(pr, dict):
            for key in ("paths", "paths-ignore"):
                if key in pr:
                    return key
    return None


def job_pattern(key: str, job: object) -> re.Pattern[str]:
    """The check-run names one job can render.

    GitHub names a check run from the job's `name` (with any `${{ }}` expression
    expanded) or else its key, appends ` (a, b)` for a matrix when the name does not
    already carry the matrix, and prefixes a reusable workflow's jobs with the
    caller's name and ` / `.
    """
    name = job.get("name") if isinstance(job, dict) else None
    parts = re.split(r"\$\{\{.*?\}\}", str(name if name else key))
    stem = ".+".join(re.escape(p) for p in parts)
    return re.compile(rf"{stem}(?: \(.+\))?(?: / .+)?")


def job_names(workflow_yaml: str) -> list[re.Pattern[str]]:
    """A pattern per job for the check-run names that job can render."""
    doc = load_yaml(workflow_yaml) or {}
    return [job_pattern(key, job) for key, job in (doc.get("jobs") or {}).items()]


def allowed_to_fail(workflow_yaml: str) -> list[tuple[re.Pattern[str], str]]:
    """The jobs whose own `continue-on-error` is set, with the value as written.

    Only the job-level key counts: a step's `continue-on-error` keeps that step from
    failing the job, so the job's check run still reports the job's real result.
    YAML reads `true` as a boolean and `${{ ... }}` as a string; `false`, or no key,
    is a job that gates.
    """
    doc = load_yaml(workflow_yaml) or {}
    found = []
    for key, job in (doc.get("jobs") or {}).items():
        value = job.get("continue-on-error") if isinstance(job, dict) else None
        if value is True or (isinstance(value, str) and value.strip().lower() not in ("", "false")):
            found.append((job_pattern(key, job), "true" if value is True else value.strip()))
    return found


def current_workflow(repo: str, path: str, branch: str) -> str | None:
    """The workflow as the default branch has it now, or None if it is gone."""
    try:
        content = gh_json("api", f"repos/{repo}/contents/{path}?ref={branch}")
    except RuntimeError as e:
        if "404" in str(e) or "Not Found" in str(e):
            return None
        raise
    return base64.b64decode(content["content"]).decode()


def collect(repo: str, sha: str) -> tuple[list[str], list[str]]:
    required: set[str] = set()
    excluded: list[str] = []
    branch = gh_json("api", f"repos/{repo}")["default_branch"]

    for run in pr_runs(repo, sha):
        # A run GitHub refused before resolving the workflow has no jobs at all, so it would
        # otherwise read as "nothing ran" and not as the account or quota block it is.
        if run.get("conclusion") == "startup_failure":
            raise SystemExit(
                f"{run.get('name') or run['path']} on {sha[:7]} never started (startup_failure): "
                "a billing, spending-limit or workflow-syntax block, not a failing test. "
                "Fix that, let a pull request run green, then pick it with --pr."
            )
        path = run["path"].split("@")[0]
        jobs = gh_json("api", run["jobs_url"] + "?per_page=100")

        # Judged against the default branch as it is now, not as it was at the evidence
        # commit: a filter added since would otherwise make a required check that
        # never reports on the pull requests it filters out.
        source = current_workflow(repo, path, branch)
        path_filter = None if source is None else pull_request_filter(source)
        patterns = [] if source is None else job_names(source)
        may_fail = [] if source is None else allowed_to_fail(source)
        for job in jobs["jobs"]:
            label = f"{run['name']} / {job['name']}"
            if source is None:
                excluded.append(f"REMOVED        {label}  ({path} is no longer on {branch})")
            elif not any(p.fullmatch(job["name"]) for p in patterns):
                excluded.append(f"REMOVED        {label}  (no job in {path} on {branch} renders this name)")
            elif path_filter:
                excluded.append(f"PATH-FILTERED  {label}  ({path} has `{path_filter}`)")
            elif job["conclusion"] == "skipped":
                excluded.append(f"SKIPPED        {label}")
            elif value := next((v for p, v in may_fail if p.fullmatch(job["name"])), None):
                excluded.append(f"ALLOWED-TO-FAIL  {label}  (continue-on-error: {value} in {path})")
            elif job["conclusion"] != "success":
                if "steps" in job and not job["steps"]:
                    raise SystemExit(
                        f"{label} never started (concluded {job['conclusion']} with no steps run): "
                        "a billing, spending-limit or runner block, not a failing test. "
                        "Fix that, let a pull request run green, then pick it with --pr."
                    )
                raise SystemExit(f"{label} concluded {job['conclusion']}; pick a pull request that merged green.")
            else:
                required.add(job["name"])

    return sorted(required), excluded


def pull_request_triggered(workflow_yaml: str) -> bool:
    """Whether the workflow runs on pull requests at all."""
    doc = load_yaml(workflow_yaml) or {}
    triggers = doc.get("on", doc.get(True))
    if isinstance(triggers, dict):
        return "pull_request" in triggers
    if isinstance(triggers, list):
        return "pull_request" in triggers
    return triggers == "pull_request"


def workflows_on(repo: str, branch: str) -> list[tuple[str, str]]:
    """Every workflow file on the default branch, as (path, text)."""
    try:
        listing = gh_json("api", f"repos/{repo}/contents/.github/workflows?ref={branch}")
    except RuntimeError as e:
        if "404" in str(e) or "Not Found" in str(e):
            return []
        raise
    found = []
    for item in listing:
        if item.get("type") == "file" and str(item["name"]).endswith((".yml", ".yaml")):
            source = current_workflow(repo, item["path"], branch)
            if source is not None:
                found.append((item["path"], source))
    return sorted(found)


def named(repo: str, names: list[str]) -> tuple[list[str], list[str], str, int]:
    """Check each hand-named check against what the default branch's workflows can render."""
    branch = gh_json("api", f"repos/{repo}")["default_branch"]
    sources = workflows_on(repo, branch)
    if not sources:
        raise SystemExit(f"{repo}: no workflows on {branch}; nothing could report the checks you named.")

    notes: list[str] = []
    for name in names:
        owner = next(((path, source) for path, source in sources if any(p.fullmatch(name) for p in job_names(source))), None)
        if owner is None:
            raise SystemExit(
                f"{repo}: no job on {branch} renders {name!r}. Read {len(sources)} workflow(s): "
                + ", ".join(path for path, _ in sources) + ". Give the name as GitHub shows it on a pull request."
            )
        path, source = owner
        if not pull_request_triggered(source):
            raise SystemExit(f"{name!r} is in {path}, which does not run on pull requests, so it would never report.")
        if filtered := pull_request_filter(source):
            raise SystemExit(f"{name!r} is in {path}, which has a path filter (`{filtered}`) on pull_request, so it would not report on every pull request.")
        value = next((v for p, v in allowed_to_fail(source) if p.fullmatch(name)), None)
        if value == "true":
            raise SystemExit(f"{name!r} is in {path} with continue-on-error: true, so its check run concludes failure by design.")
        if value:
            notes.append(f"NOT CHECKED    {name}  (continue-on-error is an expression ({value}) in {path}; you named the leg, so it is taken to gate)")
    return sorted(set(names)), notes, branch, len(sources)


def payload(contexts: list[str]) -> dict:
    return {
        "name": NAME,
        "target": "branch",
        "enforcement": "active",
        "conditions": {"ref_name": {"include": ["~DEFAULT_BRANCH"], "exclude": []}},
        "bypass_actors": [
            {"actor_id": REPOSITORY_ADMIN_ROLE, "actor_type": "RepositoryRole", "bypass_mode": "pull_request"},
        ],
        "rules": [
            {"type": "deletion"},
            {"type": "non_fast_forward"},
            {"type": "pull_request", "parameters": {
                "required_approving_review_count": 0,
                "dismiss_stale_reviews_on_push": False,
                "require_code_owner_review": False,
                "require_last_push_approval": False,
                "required_review_thread_resolution": True,
            }},
            {"type": "required_status_checks", "parameters": {
                "strict_required_status_checks_policy": False,
                "do_not_enforce_on_create": False,
                "required_status_checks": [
                    {"context": c, "integration_id": GITHUB_ACTIONS_APP} for c in contexts
                ],
            }},
        ],
    }


def main(argv: list[str]) -> int:
    args = argv[1:]
    apply = "--apply" in args
    number = None
    checks: list[str] = []
    taken: set[int] = set()
    for at, arg in enumerate(args):
        if arg == "--pr":
            number = args[at + 1] if at + 1 < len(args) else None
            taken.add(at + 1)
            # gh reads any other word as a branch name, and answers with an unrelated error.
            if number is None or not number.isdigit():
                print(f"--pr takes a pull request number, got {number!r}.", file=sys.stderr)
                return 2
        elif arg == "--checks":
            value = args[at + 1] if at + 1 < len(args) else ""
            taken.add(at + 1)
            if not value or value.startswith("--"):
                print(f"--checks takes a check name, got {value!r}.", file=sys.stderr)
                return 2
            checks.append(value)
    if checks and number is not None:
        print("--checks and --pr are alternatives: one names the checks, the other reads them from a pull request.", file=sys.stderr)
        return 2
    positional = [a for at, a in enumerate(args) if not a.startswith("--") and at not in taken]
    if len(positional) != 1 or "/" not in positional[0]:
        print(__doc__.split("Usage:")[1].strip(), file=sys.stderr)
        return 2
    repo = positional[0]

    if checks:
        contexts, excluded, branch, read = named(repo, checks)
        source = f"named by hand, each found on {branch}; read {read} workflow(s) on {branch}"
    else:
        pr, sha = evidence_pr(repo, number)
        contexts, excluded = collect(repo, sha)
        source = f"from #{pr} ({sha[:7]})"

    # A required set built from nothing passes everything. Refuse it, and say why: every
    # job excluded looks exactly like no job run unless the exclusions are printed.
    if not contexts:
        print(f"{repo}: nothing to require from {source}.", file=sys.stderr)
        for e in excluded:
            print(f"  {e}", file=sys.stderr)
        return 1

    print(f"{repo}: {len(contexts)} required check(s) {source}")
    for c in contexts:
        print(f"  require        {c}")
    for e in excluded:
        print(f"  {e}")

    body = json.dumps(payload(contexts))
    if not apply:
        print("\nDry run. Payload:\n" + json.dumps(payload(contexts), indent=2))
        return 0

    try:
        existing = gh_json("api", f"repos/{repo}/rulesets?includes_parents=false")
    except RuntimeError as e:
        if "403" in str(e) or "Upgrade to GitHub Pro" in str(e):
            print(f"{repo}: rulesets unavailable (private repository on the free plan).", file=sys.stderr)
            return 3
        raise

    match = next((r for r in existing if r["name"] in KNOWN_NAMES and r["target"] == "branch"), None)
    if match:
        result = json.loads(gh("api", "-X", "PUT", f"repos/{repo}/rulesets/{match['id']}", "--input", "-", stdin=body))
        print(f"Updated ruleset {result['id']} in place.")
    else:
        result = json.loads(gh("api", "-X", "POST", f"repos/{repo}/rulesets", "--input", "-", stdin=body))
        print(f"Created ruleset {result['id']}.")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv))
    except RuntimeError as error:
        # A failed `gh` call: say what GitHub said, once, without a traceback.
        print(f"error: {error}", file=sys.stderr)
        sys.exit(1)
