#!/usr/bin/env bash
# Import CDRs from the shared Asterisk and every tenant instance.
# Each import-cdr.php run keeps its own offset file keyed by the CSV path.
set -uo pipefail
APP_ROOT="${APP_ROOT:-$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)}"
PHP_BIN="${PHP_BIN:-/usr/bin/php}"
status=0
shopt -s nullglob
for csv in /var/log/asterisk/cdr-csv/Master.csv /var/spool/asterisk/tenants/*/cdr-csv/Master.csv; do
    [[ -r "$csv" ]] || continue
    if ! CDR_CSV_PATH="$csv" "$PHP_BIN" "$APP_ROOT/scripts/import-cdr.php"; then
        echo "CDR import failed for $csv" >&2
        status=1
    fi
done
exit $status
