#!/usr/bin/env bash
set -euo pipefail

image=${1:?Provide the locally built QA image tag}
work=$(mktemp -d)
source_container=
volume=
cleanup() {
    local status=$?
    if ((status != 0)); then
        for log in "$work"/check.* "$work"/findings.* "$reports"/*.log; do
            if [[ -f $log ]]; then
                printf '\n%s\n' "$log" >&2
                tail -c 4000 "$log" >&2
            fi
        done
    fi
    if [[ -n $source_container ]]; then docker rm -f "$source_container" >/dev/null; fi
    if [[ -n $volume ]]; then docker volume rm "$volume" >/dev/null; fi
    rm -rf "$work"
}
trap cleanup EXIT

project="$work/project\\identity"
reports="$project/var/qa"
mkdir -p "$project/src" "$reports" "$work/framework/core"
cat >"$work/framework/core/FrameworkCounter.php" <<'PHP'
<?php

declare(strict_types=1);

file_put_contents('/project/var/qa/external-was-executed.txt', 'Executed');

final class FrameworkCounter
{
    public function value(): int
    {
        return 'external code would fail analysis';
    }
}
PHP
printf 'Do not import this fixture.\n' >"$work/framework/core/not-source.txt"
cat >"$project/src/ExternalConsumer.php" <<'PHP'
<?php

declare(strict_types=1);

final class ExternalConsumer
{
    public function read(FrameworkCounter $counter, GenuinelyMissingReader $missing): int
    {
        return $counter->value() + $missing->value();
    }
}
PHP

source_container=$(docker create --entrypoint /bin/true "$image")
docker cp "$work/framework/core" "$source_container:/core"
volume=$(docker volume create)
safe_run=(docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges)
source_hash=$(
    docker cp "$source_container:/core" - |
        "${safe_run[@]}" -i --user 0:0 --mount "type=volume,source=$volume,target=/framework" \
            --entrypoint python3 "$image" -I /opt/qa/runtime/docker-source.py /framework/core
)
[[ $source_hash =~ ^[0-9a-f]{64}$ ]]
"${safe_run[@]}" --mount "type=volume,source=$volume,target=/framework,readonly" \
    --entrypoint python3 "$image" -I -c \
    'from pathlib import Path; assert {p.name for p in Path("/framework/core").iterdir()} == {"FrameworkCounter.php"}'

qa=(
    "${safe_run[@]}" --user "$(id -u):$(id -g)" --tmpfs /tmp
    --mount "type=bind,source=$project,target=/project,readonly"
    --mount "type=bind,source=$reports,target=/project/var/qa"
    --mount "type=volume,source=$volume,target=/framework,readonly"
    --env "QA_PROJECT_IDENTITY=$project"
    --env "QA_SOURCE_CONTEXT_HASH=$source_hash"
    "$image"
)
status=0
"${qa[@]}" check --agent --format=json --external-source /framework/core \
    >"$work/check.json" 2>"$work/check.stderr" || status=$?
[[ $status -eq 1 ]]
report_hash=$(sha256sum "$reports/report.json")
status=0
"${qa[@]}" findings --tool=phpstan --file=src/ExternalConsumer.php --format=json \
    >"$work/findings.json" 2>"$work/findings.stderr" || status=$?
[[ $status -eq 1 && $(sha256sum "$reports/report.json") == "$report_hash" ]]

python3 - "$project" "$source_hash" <<'PY'
import json
from pathlib import Path
import sys

project = Path(sys.argv[1])
reports = project / "var/qa"
report = json.loads((reports / "report.json").read_text())
assert report["project"] == str(project)
assert report["executionProject"] == "/project"
assert report["sourceContextHash"] == sys.argv[2]
assert report["status"] == "failed"
assert not (reports / "external-was-executed.txt").exists()
checks = {check["name"]: check for check in report["checks"]}
for check in ("PHPStan and ShipMonk rules and dead code", "Psalm"):
    assert checks[check]["status"] == "failed", checks[check]
findings = json.loads((reports / "findings.json").read_text())["rows"]
for tool in ("phpstan", "psalm"):
    errors = [row for row in findings if row["tool"] == tool]
    assert any("GenuinelyMissingReader" in row["message"] and row["file"] == "src/ExternalConsumer.php" for row in errors), errors
    assert all("FrameworkCounter" not in row["message"] and not row["file"].startswith("/framework/") for row in errors), errors
view = json.loads((project.parent / "findings.json").read_text())
assert view["exit"] == 1
assert any("GenuinelyMissingReader" in issue["message"] for issue in view["issues"]), view
PY
