#!/usr/bin/env bash
##
## Tests for deploy/security/nginx-security.conf and deploy/security/smoke.sh.
## Run: bash tests/Deploy/run.sh
##
## Always: bash -n, shellcheck (if installed), `nginx -t` of the snippet in a scratch prefix
## (if nginx is installed), static assertions on the snippet.
## Opt-in (loopback only, 127.0.0.1, never leaves the machine):
##   DEPLOY_TEST_LOOPBACK=1 bash tests/Deploy/run.sh
## starts a throw-away nginx with the snippet and exercises the deny rules and smoke.sh.
##
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
SMOKE="$REPO/deploy/security/smoke.sh"
SNIPPET="$REPO/deploy/security/nginx-security.conf"

SCRATCH="$(mktemp -d)"
NGINX_PIDS=()
cleanup() {
  local p
  for p in "${NGINX_PIDS[@]:-}"; do [[ -n "$p" ]] && kill "$p" 2>/dev/null; done
  rm -rf "$SCRATCH"
}
trap cleanup EXIT

PASS=0; FAIL=0; SKIP=0
check() {
  local desc="$1"; shift
  if "$@" >/dev/null 2>&1; then PASS=$((PASS + 1)); printf '  \033[32mPASS\033[0m %s\n' "$desc"
  else FAIL=$((FAIL + 1)); printf '  \033[31mFAIL\033[0m %s\n' "$desc"; fi
}
skip() { SKIP=$((SKIP + 1)); printf '  \033[33mSKIP\033[0m %s\n' "$1"; }
section() { printf '\n== %s\n' "$1"; }

# ---------------------------------------------------------------- static checks
section "Static checks"
SCRIPTS=("$SMOKE" "$HERE/run.sh")
for s in "${SCRIPTS[@]}"; do check "bash -n $(basename "$s")" bash -n "$s"; done
if command -v shellcheck >/dev/null 2>&1; then
  for s in "${SCRIPTS[@]}"; do check "shellcheck $(basename "$s")" shellcheck -x "$s"; done
else
  skip "shellcheck is not installed"
fi
check "smoke.sh without arguments exits 2" bash -c "'$SMOKE' >/dev/null 2>&1; [ \$? -eq 2 ]"

section "Snippet content"
check "no Content-Security-Policy header is set" bash -c "! grep -v '^[[:space:]]*#' '$SNIPPET' | grep -qi 'add_header[[:space:]]*Content-Security-Policy'"
check "HSTS is max-age=31536000 without preload" bash -c "grep -q 'Strict-Transport-Security \"max-age=31536000\" always' '$SNIPPET' && ! grep -v '^[[:space:]]*#' '$SNIPPET' | sed 's/#.*//' | grep -qi preload"
check "every add_header uses always" bash -c "! grep -v '^[[:space:]]*#' '$SNIPPET' | grep add_header | grep -qv always"
check "server_tokens off is set" bash -c "grep -q '^server_tokens off;' '$SNIPPET'"
for h in X-Content-Type-Options X-Frame-Options Referrer-Policy Permissions-Policy; do
  check "header $h is set" bash -c "grep -q 'add_header $h ' '$SNIPPET'"
done

# ---------------------------------------------------------------- nginx -t
# write_conf <dir> <port> <variant: good|badlogin> [snippet-file]
write_conf() {
  local d="$1" port="$2" variant="$3" snippet="${4:-$SNIPPET}" login
  if [[ "$variant" == "badlogin" ]]; then login='{"status":"success"}'; else login='{"status":"warning"}'; fi
  mkdir -p "$d/root" "$d/logs"
  cat >"$d/nginx.conf" <<CONF
pid $d/nginx.pid;
daemon off;
error_log $d/error.log;
events {}
http {
  access_log off;
  client_body_temp_path $d/body; proxy_temp_path $d/proxy; fastcgi_temp_path $d/fcgi;
  uwsgi_temp_path $d/uwsgi; scgi_temp_path $d/scgi;
  default_type text/plain;
  server {
    listen 127.0.0.1:$port;
    root $d/root;
    index index.php;
    include $snippet;

    # --- stand-ins for the production site (PHP replaced by a fixed answer) ---
    location = /permissions/assign_permissions { return 401 '{"status":false}'; }
    location ^~ /tasks/    { return 403 '{"status":false}'; }
    location ^~ /cronjob/  { return 403 '{"status":false}'; }
    location = /login/validation { return 200 '$login'; }
    location ~ \.php\$ { return 200 'php-executed'; }
    location ~* \.(js|css|png|jpg|gif|ico|svg|woff|woff2|ttf|eot)\$ { add_header Cache-Control "public"; }
    location / { try_files \$uri \$uri/ @router; }
    location @router { return 200 'router'; }
  }
}
CONF
}

section "nginx snippet"
if command -v nginx >/dev/null 2>&1; then
  T1="$SCRATCH/t"; write_conf "$T1" 18099 good
  check "nginx -t accepts the snippet inside a server block ($(nginx -v 2>&1 | tr -d '\n'))" \
    nginx -t -e "$T1/error.log" -p "$T1" -c "$T1/nginx.conf"
else
  skip "nginx is not installed: snippet syntax not validated"
fi

# ---------------------------------------------------------------- loopback behaviour
code() { curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$@"; }

if [[ "${DEPLOY_TEST_LOOPBACK:-0}" == "1" ]]; then
  section "Loopback behaviour (throw-away nginx on 127.0.0.1)"
  if ! command -v nginx >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1; then
    skip "nginx or curl missing"
  else
    P1=$((20000 + RANDOM % 5000)); P2=$((P1 + 1)); P3=$((P1 + 2))
    L1="$SCRATCH/l1"; L2="$SCRATCH/l2"; L3="$SCRATCH/l3"
    : >"$SCRATCH/empty-snippet.conf"
    write_conf "$L1" "$P1" good; write_conf "$L2" "$P2" badlogin
    write_conf "$L3" "$P3" good "$SCRATCH/empty-snippet.conf"   # same site WITHOUT the hardening
    R="$L1/root"
    mkdir -p "$R/Assets/js/plugins/datatables" "$R/Assets/js" "$R/Assets/backups" "$R/Assets/uploads" \
             "$R/Uploads" "$R/sql" "$R/Config" "$R/.git" "$R/.well-known/acme-challenge" "$R/tests" "$R/odd"
    : >"$R/installer.php"; : >"$R/migrate_database.php"; : >"$R/cookies_new.txt"; : >"$R/index.php"
    : >"$R/Assets/js/plugins/datatables/Spanish.json"; : >"$R/Assets/js/app.js"
    : >"$R/Assets/backups/a.zip"; : >"$R/sql/x.sql"; : >"$R/Config/Config.php"; : >"$R/.git/config"
    : >"$R/.env"; : >"$R/.well-known/acme-challenge/tok"; : >"$R/Uploads/ok.pdf"; : >"$R/Uploads/shell.php"
    : >"$R/Uploads/shell.PHTML"; : >"$R/Assets/uploads/pic.png"; : >"$R/Assets/uploads/shell.php5"
    : >"$R/notes.log"; : >"$R/README.md"; : >"$R/tests/a.php"; : >"$R/odd/a.txt"
    cp -r "$R/." "$L2/root/"; cp -r "$R/." "$L3/root/"

    nginx -p "$L1" -c "$L1/nginx.conf" -e "$L1/error.log" & NGINX_PIDS+=($!)
    nginx -p "$L2" -c "$L2/nginx.conf" -e "$L2/error.log" & NGINX_PIDS+=($!)
    nginx -p "$L3" -c "$L3/nginx.conf" -e "$L3/error.log" & NGINX_PIDS+=($!)
    for _ in $(seq 1 30); do
      [[ "$(code "http://127.0.0.1:$P1/")" != 000 && "$(code "http://127.0.0.1:$P2/")" != 000 && "$(code "http://127.0.0.1:$P3/")" != 000 ]] && break
      sleep 0.2
    done
    B="http://127.0.0.1:$P1"
    expect() { # expect <path> <code>
      check "GET $1 -> $2" test "$(code "$B$1")" = "$2"
    }
    expect /installer.php 403
    expect /migrate_database.php 403
    expect /cookies_new.txt 403
    expect /Assets/backups/ 403
    expect /Assets/backups/a.zip 403
    expect /sql/x.sql 403
    expect /tests/a.php 403
    expect /odd/a.txt 403
    expect /Config/Config.php 403
    expect /.git/config 403
    expect /.env 403
    expect /notes.log 403
    expect /README.md 403
    expect /Uploads/shell.php 403
    expect /Uploads/shell.php/x 403
    expect /Uploads/shell.PHTML 403
    expect /Assets/uploads/shell.php5 403
    expect /Uploads/ok.pdf 200
    expect /Assets/uploads/pic.png 200
    expect /Assets/js/app.js 200
    expect /Assets/js/plugins/datatables/Spanish.json 200
    expect /.well-known/acme-challenge/tok 200
    expect /index.php 200
    expect /customers/list 200
    check "php location still executes /index.php" test "$(curl -s --max-time 10 "$B/index.php")" = "php-executed"
    check "router fallback still works" test "$(curl -s --max-time 10 "$B/customers/list")" = "router"
    HDR="$(curl -s -D - -o /dev/null --max-time 10 "$B/customers/list")"
    for h in Strict-Transport-Security X-Content-Type-Options X-Frame-Options Referrer-Policy Permissions-Policy; do
      check "response carries $h" grep -qi "^$h:" <<<"$HDR"
    done
    check "403 responses carry the headers too (always)" bash -c "curl -s -D - -o /dev/null '$B/installer.php' | grep -qi '^X-Content-Type-Options:'"
    check "Server header hides the nginx version" bash -c "! curl -sI '$B/' | grep -i '^Server:' | grep -q '/'"

    check "smoke.sh passes against the hardened stand-in" env NO_COLOR=1 "$SMOKE" "$B"
    check "smoke.sh FAILs (exit 1) when login returns status success" bash -c "NO_COLOR=1 '$SMOKE' 'http://127.0.0.1:$P2' >/dev/null 2>&1; [ \$? -eq 1 ]"
    check "smoke.sh FAILs (exit 1) against the same site without the snippet" bash -c "NO_COLOR=1 '$SMOKE' 'http://127.0.0.1:$P3' >/dev/null 2>&1; [ \$? -eq 1 ]"
    check "smoke.sh FAILs when nothing listens" bash -c "NO_COLOR=1 '$SMOKE' 'http://127.0.0.1:1' >/dev/null 2>&1; [ \$? -eq 1 ]"
    check "smoke.sh removes its cookie jar/temp dir" bash -c "d=\$(mktemp -d); TMPDIR=\$d NO_COLOR=1 '$SMOKE' '$B' >/dev/null 2>&1; [ -z \"\$(ls -A \$d)\" ]; r=\$?; rmdir \$d; exit \$r"
  fi
else
  skip "loopback behaviour tests (set DEPLOY_TEST_LOOPBACK=1 to run them)"
fi

echo
printf 'Result: %d passed, %d failed, %d skipped\n' "$PASS" "$FAIL" "$SKIP"
[[ $FAIL -eq 0 ]]
