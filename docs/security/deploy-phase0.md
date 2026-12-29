# Fase 0: despliegue de los fixes críticos (registro y guía)

## Qué se hizo (2026-12-29, PR #19, commit `235ec0e`)

Producción: **LXC 101 `linode-migrado` (192.168.4.9)**, webroot `/var/www/html/spaceconnect`, nginx + **PHP 7.4-FPM**, vhost `digilab.digicom.com.gt` (detrás de `caddy-proxy`, CT 161).

Producción **no es un checkout de git** y está atrasada respecto de `master`: no tiene los cambios de muni dashboard de junio. Por eso **no** se hizo un deploy completo. Se aplicó un parche puntual de 11 archivos. Antes de copiarlos se comprobó que los 8 archivos que ya existían eran idénticos byte a byte a `master`.

| Paso | Resultado |
|---|---|
| Snapshot Proxmox | `pre_owasp_phase0` en CT 101 |
| Backup de los archivos reemplazados | `/root/spaceconect-backups/owasp-phase0-20261229-044805.tgz` |
| Lint con PHP 7.4 en el servidor | 10/10 sin errores; `UploadPolicy` y `CronAuth` probados con php7.4 |
| Archivos nuevos | `Libraries/Core/CronAuth.php`, `Libraries/Core/UploadPolicy.php`, `Uploads/.htaccess` |
| Cuarentena (fuera del webroot) | `installer.php` y `Assets/backups/backup_network srl_08-04-2025.zip` → `/root/spaceconect-quarantine/20261229-044805/` |
| `systemctl reload php7.4-fpm` | OK |

### Smoke test (dominio público, después del deploy)

| Chequeo | Antes | Después |
|---|---|---|
| `/login` | 200 | 200 |
| `/installer.php` | **200** (reinstalación sin auth) | 404 |
| Backup SQL `Assets/backups/*.zip` | **200** (descargable) | 404 |
| `POST /permissions/assign_permissions` sin sesión | ejecutaba | 401 |
| `/tasks/*`, `/cronjob/*` sin token | ejecutaban | 403 |
| Login con `admin' #` | bypass | "Usuario o contraseña es incorrecta." |

Los logs de PHP-FPM y nginx no mostraron errores.

## nginx (aplicado el mismo día)

- `deploy/security/nginx-security.conf` quedó instalado como `/etc/nginx/snippets/spaceconect-security.conf`, con `include` al principio del bloque `server`.
- Backup del sitio: `/root/spaceconect-backups/spaceconnect.conf.bak-20261229-045040`.
- `deploy/security/smoke.sh https://digilab.digicom.com.gt` da 13/13 PASS, y los 13 assets del login responden 200.
- `/Assets/backups/` ahora da 403, así que el botón de descarga de backups en Empresa deja de andar. Es a propósito: esos dumps eran públicos.
- Rollback: `cp /root/spaceconect-backups/spaceconnect.conf.bak-20261229-045040 /etc/nginx/sites-enabled/spaceconnect.conf && nginx -t && systemctl reload nginx`

## Lo que tenés que probar vos (con tu usuario)

1. Entrar con un usuario y contraseña reales, y que el "recordarme" siga funcionando.
2. Perfiles → Asignar permisos → Guardar.
3. AP Clientes → Ver archivos → subir un PDF o una imagen. Probar también que un `.php` sea rechazado ("Tipo de archivo no permitido").

## Cron

Producción **no tiene ningún cron** que llame a `/cronjob/run`: no hay líneas en el crontab de root ni de www-data, ni hits en el access log. Las tareas automáticas no corrían antes del deploy, así que el token no corta nada.

Cuando quieras activarlo:

```bash
# en el servidor (192.168.4.9)
TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')
cp /var/www/html/spaceconnect/Config/Config.php /root/spaceconect-backups/Config.php.bak-$(date +%s)
# inserta la constante antes de un "?>" final si existe, si no la agrega al final
CRON_TOKEN_VALUE="$TOKEN" php -r '$f="/var/www/html/spaceconnect/Config/Config.php"; $s=rtrim(file_get_contents($f)); $l="const CRON_TOKEN = \x27".getenv("CRON_TOKEN_VALUE")."\x27;\n"; $s=substr($s,-2)==="?>" ? substr($s,0,-2).$l."?>\n" : $s."\n".$l; file_put_contents($f,$s);'
( crontab -l 2>/dev/null; echo "* * * * * wget -q -O - --header=\"X-Cron-Token: $TOKEN\" https://digilab.digicom.com.gt/cronjob/run >/dev/null 2>&1" ) | crontab -
unset TOKEN
```

## Rotación de credenciales (la hacés vos)

El orden y las advertencias están en `secret-rotation-runbook.md` §2. En este servidor:

1. **MySQL del app.** Corré `ALTER USER '<usuario>'@'localhost' IDENTIFIED BY '<nueva>';` en el MySQL/MariaDB que use el app, y editá `DB_PASSWORD` en `/var/www/html/spaceconnect/Config/Config.php`. Después verificá que `/login` siga cargando.
2. **Routers MikroTik.** Cambiá la contraseña del usuario API en cada router y actualizala en la app: Red → Routers.
3. **Credenciales en `fastcgi_param` del sitio nginx** (`/etc/nginx/sites-enabled/spaceconnect.conf`): usuario y contraseña de la API MikroTik y la clave de cifrado. Rotá la contraseña de la API en los routers y pasá esos valores a un archivo de pool de PHP-FPM con `chmod 600`, fuera de nginx.
4. **No rotes `SECRET_KEY`/`SECRET_IV`.** Cifran las contraseñas de los usuarios; eso va con la migración a `password_hash` (F10).
5. **Archivos con secretos en `/var/www/html`** (fuera del vhost, no se sirven por HTTP pero están en disco): `opencode.json`, `cookies_new.txt`, `migrate_database.php`, `router/`, `reports/`, `tests/`, `openspec/`, `tmp/`. Movelos fuera de `/var/www`.

## Rollback

- **Solo este parche** (recomendado):
  ```bash
  ssh root@192.168.4.9 'cd /var/www/html/spaceconnect && tar xzf /root/spaceconect-backups/owasp-phase0-20261229-044805.tgz && rm -f Libraries/Core/CronAuth.php Libraries/Core/UploadPolicy.php Uploads/.htaccess && systemctl reload php7.4-fpm'
  ```
- **Contenedor completo:** hacé rollback del snapshot `pre_owasp_phase0` en CT 101. Ojo: también revierte las otras apps del contenedor (taller, constructoras, tren, noticias). Borrá el snapshot cuando confirmes que todo anda, porque ocupa espacio.
