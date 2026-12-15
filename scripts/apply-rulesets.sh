#!/usr/bin/env bash
# Apply both repository rulesets to any GitHub repository: the default-branch ruleset
# (pull request + passing checks, no force-push or deletion) and the release-tag ruleset
# (v* and src/v* cannot be moved or deleted). It also turns on GitHub's
# delete_branch_on_merge, so a branch is deleted once its pull request merges.
#
# Usage:
#   apply-rulesets.sh OWNER/REPO [--pr NUMBER | --checks NAME ...] [--keep-branches] [--apply]
#
# --checks NAME names a required check by hand when no pull request can run green (see
# apply-branch-ruleset.py); repeat it per check. --pr takes the digits of a pull request, for example --pr 123; any other word is refused
# before anything is written. Dry run by default. Runs from any directory. Re-running with --apply updates both
# rulesets in place, which is how the required checks are refreshed after a workflow
# is added or renamed. --keep-branches sets delete_branch_on_merge to false instead.
# A pull request can only merge once its required checks pass, so a branch is deleted
# only after a merge that passed validation and tests. Needs the personal `gh` login
# (the app token cannot manage rulesets). The branch script needs PyYAML; it is
# installed once into its own environment ($APPLY_RULESETS_VENV, default
# ~/.local/share/py-ruleset), never into the system Python.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
venv="${APPLY_RULESETS_VENV:-$HOME/.local/share/py-ruleset}"

if [ "$#" -lt 1 ] || [[ "$1" != */* ]]; then
  sed -n '7,8p' "$0" | sed 's/^# //' >&2
  exit 2
fi

repo="$1"
apply=0
delete_on_merge=true
branch_args=()
expect_pr=0
for arg in "$@"; do
  if [ "$expect_pr" -eq 1 ]; then
    # Checked here, before any write: gh reads any other word as a branch name, and the
    # repository setting below would already have been changed by the time that failed.
    case "$arg" in
      ''|*[!0-9]*) echo "--pr takes a pull request number, got '${arg}'." >&2; exit 2 ;;
    esac
    expect_pr=0
  fi
  case "$arg" in
    --pr) expect_pr=1; branch_args+=("$arg") ;;
    --keep-branches) delete_on_merge=false ;;
    --apply) apply=1; branch_args+=("$arg") ;;
    *) branch_args+=("$arg") ;;
  esac
done
if [ "$expect_pr" -eq 1 ]; then
  echo "--pr takes a pull request number, got nothing." >&2
  exit 2
fi

# The repository setting first: it is not a ruleset, so it also works on a free-plan
# private repository, where the ruleset scripts stop with exit 3.
if [ "$apply" -eq 1 ]; then
  # Read the value back out of the API's own response rather than echoing the one we asked for.
  # A PATCH that is accepted and does not take effect is indistinguishable from one that works if
  # the script reports its own intent: laranail/password printed delete_branch_on_merge=true here
  # on 2026-12-15 while the setting read back false, and nothing failed.
  got=$(gh api -X PATCH "repos/${repo}" -F "delete_branch_on_merge=${delete_on_merge}" --jq '.delete_branch_on_merge')
  if [ "$got" != "${delete_on_merge}" ]; then
    echo "${repo}: asked for delete_branch_on_merge=${delete_on_merge}, the API reports ${got:-no value}" >&2
    exit 1
  fi
  echo "${repo}: delete_branch_on_merge=${got} (read back from the API)"
else
  echo "${repo}: would set delete_branch_on_merge=${delete_on_merge} (dry run)"
fi

if ! [ -x "$venv/bin/python" ]; then
  python3 -m venv "$venv"
fi
if ! "$venv/bin/python" -c 'import yaml' 2>/dev/null; then
  "$venv/bin/pip" install --quiet --disable-pip-version-check pyyaml
fi

# The two rulesets are independent: the branch one needs a pull request that ran green, the tag
# one needs nothing. A failure of the first must not skip the second, so each exit status is kept
# and the first failure becomes this script's own.
branch_rc=0
"$venv/bin/python" "$here/apply-branch-ruleset.py" "${branch_args[@]}" || branch_rc=$?

# The tag script takes no --pr; pass only the repository and --apply.
tag_args=("$repo")
[ "$apply" -eq 1 ] && tag_args+=("--apply")
tag_rc=0
"$venv/bin/python" "$here/apply-tag-ruleset.py" "${tag_args[@]}" || tag_rc=$?

if [ "$branch_rc" -ne 0 ] || [ "$tag_rc" -ne 0 ]; then
  echo "${repo}: branch ruleset exit ${branch_rc}, tag ruleset exit ${tag_rc}." >&2
  exit $(( branch_rc != 0 ? branch_rc : tag_rc ))
fi
