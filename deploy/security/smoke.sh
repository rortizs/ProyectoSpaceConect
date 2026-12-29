#!/usr/bin/env bash
##
## smoke.sh - non-mutating HTTP checks to run AFTER deploying the OWASP critical fixes.
##
## Usage: deploy/security/smoke.sh <base_url> [--insecure]
##   e.g. deploy/security/smoke.sh https://spaceconect.example.com
##
## Exit code 0 = every check passed, 1 = at least one FAIL, 2 = usage error.
##
## Safety notes (why this script cannot run any task or change data):
##  * It NEVER requests the real /cronjob/run or any real /tasks/<method>.
##  * /tasks/__security_probe and /cronjob/__security_probe use a method that does not exist.
##    Libraries/Core/Load.php instantiates the controller (`new $controller()`) BEFORE it
##    looks the method up (`method_exists`). Controllers/Tasks.php:9 and Controllers/Cronjob.php:9
##    call CronAuth::enforce() as the first statement of their constructors, which answers
##    403 + exit when the caller has no valid token. So with the F3 fix the probe gets 403
##    and no code path of any task can run. On the OLD code the probe hits method_exists()
##    == false and shows the error page (no task runs either), so the check FAILs before the
##    deploy, which is the intended signal.
##  * The login probe sends a classic SQL-injection payload (admin' #) with a wrong password.
##    With fix F1 (bound parameters) it just fails the login; nothing is written.
##
set -euo pipefail

BASE=""
CURL_EXTRA=()
for arg in "$@"; do
  case "$arg" in
    --insecure) CURL_EXTRA+=(--insecure) ;;
    -h|--help)  sed -n '3,9p' "${BASH_SOURCE[0]}" | sed 's/^## \{0,1\}//'; exit 0 ;;
    -*)         echo "Opción desconocida: $arg" >&2; exit 2 ;;
    *)          BASE="$arg" ;;
  esac
done
[[ -n "$BASE" ]] || { echo "Uso: $0 <base_url> [--insecure]" >&2; exit 2; }
BASE="${BASE%/}"

if [[ -z "${NO_COLOR:-}" ]]; then GREEN=$'\033[32m'; RED=$'\033[31m'; RESET=$'\033[0m'; else GREEN=""; RED=""; RESET=""; fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
JAR="$WORK/cookies.txt"          # cookie jar, removed with $WORK on exit
PASS=0
FAIL=0

pass() { PASS=$((PASS + 1)); printf '%sPASS%s %s\n' "$GREEN" "$RESET" "$1"; }
fail() { FAIL=$((FAIL + 1)); printf '%sFAIL%s %s\n' "$RED" "$RESET" "$1"; }

# http_code <curl args...> -> prints the status code (000 when there is no response)
http_code() {
  curl -s -o /dev/null -w '%{http_code}' --connect-timeout 10 --max-time 10 \
       "${CURL_EXTRA[@]}" "$@" || true
}

is_http() { [[ "$1" =~ ^[1-5][0-9][0-9]$ ]]; }

# expect_not_200 <path>
expect_not_200() {
  local code
  code="$(http_code "$BASE$1")"
  if ! is_http "$code"; then fail "GET $1 -> sin respuesta ($code)"
  elif [[ "$code" == "200" ]]; then fail "GET $1 -> 200 (debería estar bloqueado)"
  else pass "GET $1 -> $code (no es 200)"; fi
}

# expect_code <description> <expected> <curl args...>
expect_code() {
  local desc="$1" expected="$2" code
  shift 2
  code="$(http_code "$@")"
  if [[ "$code" == "$expected" ]]; then pass "$desc -> $code"
  else fail "$desc -> $code (se esperaba $expected)"; fi
}

echo "Smoke test contra $BASE"
echo

# 1. Sensitive files and directories must not be served.
for p in /installer.php /migrate_database.php /cookies_new.txt /Assets/backups/ /sql/ /tests/ /odd/; do
  expect_not_200 "$p"
done

# 2. F2: anonymous permission change -> 401.
expect_code "POST /permissions/assign_permissions sin sesión" 401 \
  -X POST --data '' "$BASE/permissions/assign_permissions"

# 3. F3: cron endpoints without token -> 403 (probe method, see header comment).
expect_code "GET /tasks/__security_probe sin token" 403 "$BASE/tasks/__security_probe"
expect_code "GET /cronjob/__security_probe sin token" 403 "$BASE/cronjob/__security_probe"

# 4. F1: SQL injection in login must not authenticate.
BODY="$WORK/login-body.txt"
LOGIN_CODE="$(curl -s -o "$BODY" -w '%{http_code}' --connect-timeout 10 --max-time 10 \
  "${CURL_EXTRA[@]}" -c "$JAR" -b "$JAR" -X POST \
  --data-urlencode "username=admin' #" --data-urlencode 'password=x' \
  "$BASE/login/validation" || true)"
if ! is_http "$LOGIN_CODE"; then
  fail "POST /login/validation con payload SQLi -> sin respuesta ($LOGIN_CODE)"
elif grep -Eq '"status"[[:space:]]*:[[:space:]]*"success"' "$BODY"; then
  fail "POST /login/validation con payload SQLi -> LOGIN EXITOSO (inyección SQL posible)"
else
  pass "POST /login/validation con payload SQLi -> $LOGIN_CODE, sin \"status\":\"success\""
fi

# 5. Security headers on the home page (no redirects followed: pass the https:// base).
HEADERS="$WORK/headers.txt"
H_CODE="$(curl -s -o /dev/null -D "$HEADERS" -w '%{http_code}' --connect-timeout 10 --max-time 10 \
  "${CURL_EXTRA[@]}" "$BASE/" || true)"
if ! is_http "$H_CODE"; then
  fail "GET / -> sin respuesta ($H_CODE)"
else
  for h in Strict-Transport-Security X-Content-Type-Options; do
    if grep -qi "^$h:" "$HEADERS"; then pass "cabecera $h presente (GET / -> $H_CODE)"
    else fail "cabecera $h ausente (GET / -> $H_CODE)"; fi
  done
fi

echo
printf 'Resultado: %d PASS, %d FAIL\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
