#!/usr/bin/env bash
# Grep recent FCM / Firebase / incoming_call lines from Laravel log.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
LOG="${ROOT}/storage/logs/laravel.log"

if [[ ! -f "$LOG" ]]; then
  echo "Log not found: $LOG" >&2
  exit 1
fi

echo "=== Last 20 FCM / Firebase / incoming_call lines ==="
grep -E 'FCM|Firebase|incoming_call' "$LOG" | tail -n 20 || true
