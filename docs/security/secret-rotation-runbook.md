# Secret rotation runbook (OWASP F5)

Production secrets are committed to this repository. A code change cannot make them safe again: anyone who has cloned the repo or seen its history already has them. **Rotate them first.** Cleaning the repository is the second step.

> This runbook changes nothing in the running app by itself. Every step is manual and done by the operator.

## 1. What is exposed

| File (tracked in git) | Secret it holds |
|---|---|
| `Config/Config.php` | DB credentials, `SECRET_KEY`, `SECRET_IV` |
| `Config/Config.production.php` | Production DB user/password, `SECRET_KEY`, `SECRET_IV` |
| `Config/Config.example.php` | A demo DB password (treat it as burned if it was ever real) |
| `deploy/update_router_password.php` | DB password, MikroTik router password |
| `migrate_database.php` | Hardcoded password that guards the migration script |
| `cookies_new.txt` | A live `PHPSESSID` session cookie |
| `Assets/backups/*.zip` | A full SQL dump of the database (customer data) |

Untracked, but in the working copy of the developer machine: `.mcp.json` (MikroTik credentials).

## 2. Rotate (in this order)

1. **MySQL user** of the app: `ALTER USER 'spaceconect_user'@'localhost' IDENTIFIED BY '<new>';`, then set the new value in the server's `Config/Config.php`. Do not commit the new value.
2. **MikroTik router passwords** (the API user the app uses, and the one in `.mcp.json`). Update the `network_routers` rows through the app's UI.
3. **`SECRET_KEY` / `SECRET_IV`**: be careful here. User passwords are stored with `encrypt()` using these values, and several links and ids are encrypted with them. Changing them without migration **locks every user out**. Plan this together with the password-hash migration (finding F10). Until then, keep the old values but treat them as public: do not rely on `encrypt()` ids as an access control.
4. **Sessions**: delete the PHP session files on the server (or restart PHP-FPM with a fresh `session.save_path`) to invalidate the leaked `PHPSESSID`.
5. **`migrate_database.php` password**: delete the script from the server (step 3 of the next section).

## 3. Remove from the web server

These files must not be reachable over HTTP. Delete them from the deployed webroot, or deny them in nginx:

- `installer.php`, `migrate_database.php`, `rollback_changes.php`, `debug_content_filter.php`, `cookies_new.txt`
- `Assets/backups/` (move backups outside the webroot)
- `deploy/`, `tests/`, `docs/`, `sql/`, `router/`, `*.md`, `*.log`

```nginx
location ~ ^/(installer|migrate_database|rollback_changes|debug_content_filter)\.php$ { deny all; }
location ~ ^/(deploy|tests|docs|sql|router|Assets/backups)/ { deny all; }
location ~ \.(md|log|txt|sql|zip|yaml)$ { deny all; }
location ~* ^/Uploads/.*\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh)$ { deny all; }
```

## 4. Clean the repository (after rotating)

- Stop tracking the real config without deleting it on the server. **Do not** `git rm` `Config/Config.php` and then `git pull` on the server, because that deletes the file there. Instead, on the server, back the file up first, then `git rm --cached` it in the repo, add it to `.gitignore` and restore the backup after the pull.
- Remove `cookies_new.txt`, `Assets/backups/*.zip` and the hardcoded password in `migrate_database.php` / `deploy/update_router_password.php`.
- Purging the history (`git filter-repo`) rewrites history and needs a force push. Coordinate it with every clone. It is optional once the secrets are rotated.

## 5. Cron token (finding F3)

`/cronjob/run` and `/tasks/*` now require a token. Before deploying that change:

1. Generate a token: `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`
2. Add `const CRON_TOKEN = '<token>';` to the server's `Config/Config.php`, or set the env var `SPACECONECT_CRON_TOKEN` in the PHP-FPM pool.
3. Update the crontab: `* * * * * wget -q -O - --header="X-Cron-Token: <token>" https://<dominio>/cronjob/run >/dev/null 2>&1`

Without the token, the cron is rejected with HTTP 403. This fails closed on purpose.
