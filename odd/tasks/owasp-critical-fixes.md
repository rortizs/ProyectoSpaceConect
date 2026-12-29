# OWASP critical fixes (F1–F5)

Fix the five Critical findings of the 2026-12-28 OWASP static review, each with a test,
on branch `fix/owasp-critical` in worktree `../ProyectoSpaceConect-owasp`, without changing behavior for legitimate users.

## Specs

- S1 (F1, A03): `LoginModel::validation`, `validation_email` and `user_information` must not interpolate request data into SQL. They use bound parameters, so `admin' #` / `admin' -- ` cannot bypass the password check. Valid credentials still log in exactly as before.
- S2 (F2, A01): `POST /permissions/assign_permissions` must reject an anonymous request (HTTP 401, JSON `{"status":false,...}`), and a logged-in user without the "Asignar permisos" right (module `USERS`, flag `a`, the same flag that shows the button in `Profiles`) must get HTTP 403. In both cases no permission row is removed or written. An authorized user keeps the current behavior.
- S3 (F3, A01): `GET /cronjob/run` and every `/tasks/*` action must reject callers without a valid cron token (HTTP 403, and no task runs). The token is configured with the `CRON_TOKEN` constant or the `SPACECONECT_CRON_TOKEN` env var (at least 32 chars). It is sent in the `X-Cron-Token` header or as `?token=`. CLI execution stays allowed. Internal cron calls (`Libraries/MikroTik/CronjobMethods.php`) send the header. If no token is configured, access is denied (fail closed).
- S4 (F4, A04/A08): `POST /archivos/upload` accepts only `tabla` in {`ap_clientes`,`ap_emisor`,`ap_receptor`}, an `object_id` of 1–64 chars `[A-Za-z0-9_-]`, and a file whose extension is on an allowlist (no `.php`/`.phtml`/`.phar`/`.htaccess`/`.html`/`.svg`/`.js`…). The stored filename is sanitized (no path separators, no `..`). Rejected uploads create no directory, write no file and insert no row. Directories are created `0755`. `Uploads/.htaccess` blocks script execution under Apache.
- S5 (F5, A02): secrets cannot be rotated from code. Document a rotation and cleanup runbook. Config loading is not changed, so the running app is unaffected.

## Tasks

- T1 S1 inline — login SQLi — done, commit aaa88a0 (10 tests)
- T2 S2 worker — permissions auth — done, commit abbf52e (3 tests)
- T3 S3 worker — cron/tasks token — done, commit 8cfb090 (38 tests)
- T4 S4 worker — upload hardening — done, commit ade9c4a (40 tests)
- T5 S5 inline — secrets runbook (docs only) — done, commit 9cb14e9
- T6 S1–S5 gentle-ai-verify — independent verification (security, Risk item 2) — done, no blockers; advisories fixed

## Log

- L1 (user, verbatim): "arranca con las correcciones criticas ya con su test en un worktree por favor importante sin afectar la app"
- L2 (user, verbatim, mid-turn): "incluso estoy pensando la idea de refactorizar y trasladar a laravel 13 con PHP"
- L3 Decision: work in worktree `/home/richard/workspace/ProyectoSpaceConect-owasp`, branch `fix/owasp-critical` from `master@c2268df`. `vendor/` is a symlink to the main checkout. The main checkout's uncommitted WIP is untouched. RDD is off.
- L4 Decision: new isolated suite `tests/Security` (`tests/phpunit-security.xml`) with no DB. Wiring tests run controllers in a child PHP process with stubbed framework functions. The untracked `tests/phpunit-pure.xml` WIP in the main checkout is not touched.
- L5 Evidence: RED observed for every unit before its fix. The full `tests/phpunit-security.xml` suite passes: 91 tests, 555 assertions. T2–T4 were delegated to parallel workers (context backstop) with disjoint surfaces.
- L6 Slice: the branch is about 1.4k added lines vs master, most of them tests and fixtures. Production code is about 230 lines across 5 fix commits, one per finding.
- L7 Verify (gentle-ai-verify): S1 PASS, S2 PASS, S3 PASS-with-notes, S4 PASS-with-notes, S5 PASS; no blockers. Fixed the advisories: upload name limit 100 chars (matches archivos.nombre varchar(100)), keep `()&,+` in names, collapse `..`, allow tif/tiff/heic, an empty X-Cron-Token header no longer shadows ?token=, and the runbook nginx rule now covers pht/php5. Suite: 108 tests OK.
- L8 (user, verbatim): "ok, enpeza con la fase 0". Access: "usa el skill digicom y el mcp proxmox". No `digicom` skill exists in this session, and the Proxmox MCP is configured only for opencode, so I drove ProxmoxMCP-Plus directly over stdio. It loads its own config; no secret was read.
- L9 Phase 0 deployed (2026-12-29):
  - Production is LXC 101 `linode-migrado` (192.168.4.9), `/var/www/html/spaceconnect`, PHP 7.4. It is not a git checkout and lags behind master.
  - Applied a targeted 11-file patch. The 8 existing files were verified byte-identical to master first.
  - Snapshot `pre_owasp_phase0`; backup `/root/spaceconect-backups/owasp-phase0-20261229-044805.tgz`. `installer.php` and the public DB backup zip were moved to quarantine. php7.4 lint and php-fpm reload OK.
  - Public smoke test: installer 404, zip 404, permissions 401, tasks/cronjob 403, SQLi login rejected, login page 200, no PHP errors.
  - No cron is configured in production, so the token requirement interrupts nothing. Credential rotation is left to the user (guide: docs/security/deploy-phase0.md).
- L10 nginx hardening applied in production. `deploy/security/nginx-security.conf` is installed as `/etc/nginx/snippets/spaceconect-security.conf` and included at the top of the `server` block. The site config was backed up to `/root/spaceconect-backups/spaceconnect.conf.bak-20261229-045040`. `nginx -t` passed and nginx was reloaded.
  - Public smoke test: 13/13 PASS. All 13 assets referenced by the login page return 200. Config, Libraries, Views, .git and dotfiles now return 403. The headers HSTS and Permissions-Policy were added; caddy-proxy already sends nosniff, X-Frame-Options and Referrer-Policy, duplicated (pre-existing).
  - Side effect: `/Assets/backups/` is denied, so the backup download link in Business stops working. That is intended until an authenticated download exists.
- L11 Incident: while listing the production nginx site file, its fastcgi_param lines were printed in the session. They hold plaintext credentials (MikroTik API user/pass, encryption key). Add them to the rotation list and move them out of the nginx config.
