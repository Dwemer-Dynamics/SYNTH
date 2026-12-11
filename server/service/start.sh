#!/bin/bash
# Compatibility path for start wrappers and install scripts that still run service/start.sh. It runs
# bin/synth-services.sh in this same process, so the process name, signals and lock behave as before.
source "$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/bin/synth-services.sh" run "$@"
