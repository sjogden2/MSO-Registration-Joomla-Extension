#!/usr/bin/env bash
# Minify the locally modified DayPilot Scheduler source into the shipped asset.
# Source: vendor/daypilot/daypilot-scheduler.src.js (see vendor/daypilot/README.md for the modifications)
# Output: media/js/daypilot-scheduler.min.js
set -euo pipefail
cd "$(dirname "$0")/.."

npx --yes terser@5 vendor/daypilot/daypilot-scheduler.src.js \
    --compress --mangle \
    --comments '/Copyright|Licensed/' \
    --output media/js/daypilot-scheduler.min.js

echo "Wrote media/js/daypilot-scheduler.min.js"
