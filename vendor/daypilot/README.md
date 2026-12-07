# DayPilot Lite (vendored)

DayPilot Lite 2026.2.813-lite, Apache License 2.0 — https://www.daypilot.org/

| File | Shipped as | Notes |
|---|---|---|
| `daypilot-common.src.js` | `media/js/daypilot-common.min.js` | Shipped file is the distribution's minified build. |
| `daypilot-scheduler.src.js` | `media/js/daypilot-scheduler.min.js` | **Locally modified** (see below). Minified with `scripts/build-daypilot.sh`. |

## Local modification

`daypilot-scheduler.src.js` is patched so `showNonBusiness: false` together with
`businessBeginsHour` / `businessEndsHour` fully hides non-business hours in the timeline.
The SCHEDULE field relies on this.

When upgrading DayPilot: re-apply the patch to the new scheduler source, run
`scripts/build-daypilot.sh`, and test a SCHEDULE form with hidden non-business hours.
