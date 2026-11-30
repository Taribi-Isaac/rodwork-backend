#!/usr/bin/env bash
# M26c push notification diagnostics. Safe: never sends a notification.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
cd "${BACKEND_ROOT}"

ENV_FILE="${ENV_FILE:-${BACKEND_ROOT}/.env}"
LOG_FILE="${LOG_FILE:-${BACKEND_ROOT}/storage/logs/laravel.log}"

echo "========================================"
echo " Rodwork FCM diagnostic (M26c)"
echo " Backend: ${BACKEND_ROOT}"
echo " Env:     ${ENV_FILE}"
echo "========================================"
echo

# --- 1a) Firebase credentials in .env ---
echo "=== 1) Firebase credentials in env ==="
if [[ ! -f "${ENV_FILE}" ]]; then
  echo "FAIL: env file not found: ${ENV_FILE}"
  echo "Set ENV_FILE=/path/to/.env and re-run."
  exit 1
fi

get_env() {
  local key="$1"
  # shellcheck disable=SC2002
  grep -E "^${key}=" "${ENV_FILE}" 2>/dev/null | tail -n1 | cut -d= -f2- | sed 's/^"//;s/"$//' || true
}

PROJECT_ID="$(get_env FIREBASE_PROJECT_ID)"
PRIVATE_KEY="$(get_env FIREBASE_PRIVATE_KEY)"
CLIENT_EMAIL="$(get_env FIREBASE_CLIENT_EMAIL)"

cred_ok=1
for pair in "FIREBASE_PROJECT_ID:${PROJECT_ID}" "FIREBASE_PRIVATE_KEY:${PRIVATE_KEY}" "FIREBASE_CLIENT_EMAIL:${CLIENT_EMAIL}"; do
  name="${pair%%:*}"
  val="${pair#*:}"
  if [[ -z "${val}" ]]; then
    echo "FAIL: ${name} is empty"
    cred_ok=0
  else
    echo "OK:   ${name} is set"
  fi
done
echo

# --- 1b) Firebase SDK init ---
echo "=== 2) Firebase SDK connection (no send) ==="
php_ok=0
if [[ -f "${BACKEND_ROOT}/vendor/autoload.php" ]]; then
  if php "${SCRIPT_DIR}/diagnose-fcm-firebase.php"; then
    php_ok=1
  else
    echo "FAIL: PHP Firebase diagnostic exited non-zero"
  fi
else
  echo "FAIL: vendor/ missing — run composer install first"
fi
echo

# --- 1c) covered inside PHP helper; tips use token count from a quick query ---
TOKEN_COUNT=0
if [[ -f "${BACKEND_ROOT}/vendor/autoload.php" ]]; then
  TOKEN_COUNT="$(
    php -r '
      require "vendor/autoload.php";
      $app = require "bootstrap/app.php";
      $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
      echo App\Models\User::query()->whereNotNull("fcm_token")->where("fcm_token", "!=", "")->count();
    ' 2>/dev/null || echo 0
  )"
fi

# --- 1d) Recent log lines ---
echo "=== 3) Recent notification log lines ==="
if [[ -f "${LOG_FILE}" ]]; then
  MATCHES="$(grep -E 'FCM|incoming_call|FirebaseNotificationService|SendPushNotificationJob' "${LOG_FILE}" 2>/dev/null | tail -n 20 || true)"
  if [[ -z "${MATCHES}" ]]; then
    echo "(no matching lines in ${LOG_FILE})"
    LOG_HAS_MATCHES=0
  else
    echo "${MATCHES}"
    LOG_HAS_MATCHES=1
  fi
else
  echo "WARN: log file not found: ${LOG_FILE}"
  LOG_HAS_MATCHES=0
fi
echo

# --- 1e) Troubleshooting tips ---
echo "=== 4) Troubleshooting tips ==="
TOKEN_COUNT="${TOKEN_COUNT:-0}"
if [[ "${TOKEN_COUNT}" -eq 0 ]]; then
  echo "• If no tokens: Provider never registered FCM token — check PushBootstrap in mobile app."
fi
if [[ "${TOKEN_COUNT}" -gt 0 && "${LOG_HAS_MATCHES}" -eq 0 ]]; then
  echo "• If tokens exist but no logs: Notification never fired — check CallAuthorisationService dispatches SendPushNotificationJob."
fi
if [[ "${LOG_HAS_MATCHES}" -eq 1 ]]; then
  if grep -Eiq 'FCM send failed|Firebase is not configured|SendPushNotificationJob failed' "${LOG_FILE}" 2>/dev/null; then
    echo "• If logs show errors: Firebase send failed — credentials or network issue."
  fi
fi
if [[ "${cred_ok}" -eq 0 || "${php_ok}" -eq 0 ]]; then
  echo "• Fix credentials / SDK init above before device UAT."
fi
echo
echo "Done. Re-run safely any time; this script never sends notifications."

if [[ "${cred_ok}" -eq 1 && "${php_ok}" -eq 1 ]]; then
  exit 0
fi
exit 1
