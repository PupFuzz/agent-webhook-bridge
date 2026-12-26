#!/usr/bin/env bash
#
# The way CI runs the PHPUnit suite: ParaTest gives each test file to one of several
# PHPUnit processes, one per CPU, fewer when the machine has less than 1 GiB of available
# memory for each. Extra arguments are passed through to ParaTest.
#
# The floor of one is load-bearing: with zero processes ParaTest runs no test at all.
# `tests/bootstrap.php` gives each process a database of its own.
set -euo pipefail

cd "$(dirname "$0")/.."
fit=$(awk '/^MemAvailable:/ { print int($2 / 1048576) }' /proc/meminfo)
[ "$fit" -ge 1 ] || fit=1
exec vendor/bin/paratest --max-processes="$fit" --fail-on-empty-test-suite "$@"
