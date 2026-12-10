#!/usr/bin/env bash
# Type-check gate with a recorded baseline.
#
# Runs `tsc --noEmit` and counts the errors. Fails when the count is above the
# number recorded in tsc-baseline.txt, so no change can add type errors.
# When the count drops, lower the number in tsc-baseline.txt in the same PR.
# The goal is 0; once it is reached, CI can call `npm run typecheck` directly.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BASELINE_FILE="$ROOT/tsc-baseline.txt"

cd "$ROOT"

if [ ! -f "$BASELINE_FILE" ]; then
  echo "Missing $BASELINE_FILE" >&2
  exit 2
fi

baseline="$(tr -dc '0-9' < "$BASELINE_FILE")"
if [ -z "$baseline" ]; then
  echo "$BASELINE_FILE must contain a single number" >&2
  exit 2
fi

output="$(npx tsc --noEmit -p . 2>&1)"
status=$?
count="$(printf '%s\n' "$output" | grep -c 'error TS' || true)"

# tsc exits non-zero on type errors; anything else (bad config, crash) with no
# counted errors is a real failure.
if [ "$status" -ne 0 ] && [ "$count" -eq 0 ]; then
  printf '%s\n' "$output" >&2
  echo "tsc failed without reporting type errors (config or tool problem)." >&2
  exit 1
fi

echo "tsc errors: $count (baseline: $baseline)"

if [ "$count" -gt "$baseline" ]; then
  printf '%s\n' "$output" | grep 'error TS'
  echo "" >&2
  echo "Type errors rose from $baseline to $count. Fix the new errors above." >&2
  exit 1
fi

if [ "$count" -lt "$baseline" ]; then
  echo "Nice: errors dropped below the baseline. Set tsc-baseline.txt to $count in this PR."
fi

exit 0
