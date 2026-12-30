# Despliegue sintético de staging (receta reversible no ejecutada)

Esta receta **no fue ejecutada** por OBI-015. No cambia cPanel, dominios, `.htaccess`, PHP, TLS, el document root ni el checkout de desarrollo.
Solo describe un **release nuevo separado** y su rollback para cuando ARCH/OWNER autoricen publicar el piloto sintético OAuth 2.1.

## Límites de esta etapa

- Staging sintético opt-in (`APP_ENV=staging`, `APP_DEBUG=false`), sin base empresarial, sin herramientas SQL y sin datos reales.
- `OBI_OAUTH_ENABLED` es opt-in explícito y solo funciona en `staging`/`testing`; `production` y la configuración por defecto fallan cerrado (404 en login/OAuth, sin fixture ni endpoints de autenticación).
- `GET /health` es el único endpoint público y devuelve solo `{"status":"ok"}`.
- `/mcp` usa OAuth 2.1 (Laravel Passport + Laravel MCP) cuando el modo OAuth está activo. El Bearer sintético anterior queda **rechazado en `/mcp`** en ese modo, sin fallback anónimo; `GET /v1/demo` puede conservar su Bearer sintético aislado y el mismo fixture.
- Si `OBI_OAUTH_ENABLED=true` está solicitado pero la configuración no está lista (issuer, sesión segura, claves privadas canónicas o DB de control aislada inválidas), `/mcp` responde 401 para todas las operaciones y **no cae** al Bearer anterior.
- Solo si OAuth está explícitamente desactivado (`OBI_OAUTH_ENABLED=false`) se conserva el modo anterior de Bearer sintético de staging. En producción ambos quedan bloqueados y no se expone fixture.
- No usar datos reales, credenciales de cliente ni conexiones a MariaDB/CRM en esta prueba.
- No publicar credenciales: `APP_KEY`, token sintético, contraseña del piloto, claves OAuth y DB de control se quedan en archivos privados `600` fuera de Git y del web root. El Client ID público y el redirect URI no son secretos, pero la contraseña nunca se pasa por argv ni se imprime.

## Soporte real y límites conocidos de la librería

- Se usan mecanismos oficiales de Laravel MCP 1.4 y Laravel Passport 13.15 (authorization code + PKCE S256, refresh tokens, revocación, expiración, metadata MCP `/.well-known/oauth-protected-resource` y `/.well-known/oauth-authorization-server`).
- **Registro dinámico de clientes (DCR) queda deshabilitado** (`Mcp::oauthRoutes(registration: false)`); no se anuncia `registration_endpoint`.
- **CIMD no está soportado** por laravel/mcp 1.4/Passport 13.15 y no se anuncia `client_id_metadata_document_supported`.
- Tampoco se anuncia `authorization_response_iss_parameter_supported` ni cumplimiento RFC 8707 completo: Passport emite JWT con `aud` igual al `client_id` (no al recurso OAuth) y sin claim `iss` en el token. El servidor valida firma, expiración, revocación, cliente activo, usuario activo y scope `mcp:use`, y si el cliente envía `resource` se exige que sea el recurso OBI permitido; no se afirma compliance audience/resource no comprobada. Las capacidades no anunciadas no deben presentarse como soportadas.
- El cliente primario es un cliente público PKCE registrado estáticamente con el redirect URI exacto obtenido en la UI del cliente (por ejemplo el callback específico de ChatGPT), sin wildcard ni redirect abierto. La metadata anuncia solo `token_endpoint_auth_methods_supported: ["none"]`, coherente con ese cliente público sin secreto. Si la UI exigiera cliente confidencial, DCR o CIMD, se reporta bloqueo a ARCH antes de inventar stubs o fallbacks inseguros.
- El issuer, las claves de firma OAuth y la DB `obi_control` son exclusivos de este recurso sintético OBI; no reutilizar con otros recursos o tipos de cliente.
- El control OAuth es SQLite privado (`PDO SQLite` en PHP web pendiente de verificación real) y está abstraído en una conexión `obi_control` separada de futuras conexiones empresariales. Las migraciones se ejecutan solo con el comando explícito `obi:control-migrate`, que rechaza producción, valida la ruta canónica (archivo existente o padre existente) contra aliases/traversal hacia el web root o la DB por defecto, propaga fallos de migración y crea el archivo ausente solo en un padre privado canónico (modo `600`); nunca usar `php artisan migrate` genérico con una DB empresarial.
- El runtime valida rutas canónicas y readiness de los directorios privados de claves/sesiones y de la DB de control fuera del web root; los bits exactos `600`/`700` quedan a cargo del aprovisionamiento (receta con `umask 077`/`install`/`chmod`), no se imponen retroactivamente en runtime.

## Diseño portable (sin rutas cPanel en código de producto)

Ejemplo de raíz privada propuesta por OWNER: `~/apps/obi-mcp`. El document root confirmado es `~/obi-mcp.trarocrm.cl`,
que ya contiene `.htaccess`, `php.ini`, `.user.ini`, `.well-known` y `cgi-bin`. No reemplazar ni eliminar esos elementos ni tocar
otros sitios o el checkout permanente.

```text
$PRIVATE_ROOT/                           # p. ej. ~/apps/obi-mcp (fuera del web root)
├── releases/<release-id>/service/       # código del release nuevo (separado del actual)
├── shared-oauth/                        # privado NUEVO para el release OAuth; no altera shared/ anterior
│   ├── .env                             # 600
│   ├── control.sqlite                   # 600, DB de control aislada
│   ├── oauth/                           # 700, claves privadas 600
│   ├── storage/                         # 700, storage persistente del release
│   └── staging-bearer.token             # 600, opcional para REST demo aislado
├── shared/                              # instalación anterior: se preserva sin cambios para rollback
└── current -> releases/<release-id>/service

$DOCROOT/                                # p. ej. ~/obi-mcp.trarocrm.cl
├── index.php                            # front controller generado desde deploy/cpanel/index.php.template
├── .htaccess                            # existente + bloque OBI fusionado, no reemplazado
├── php.ini / .user.ini                  # preservados
├── .well-known/                         # preservado (ACME y otras rutas); solo OAuth discovery llega a Laravel
└── cgi-bin/                             # preservado
```

El front controller de `$DOCROOT/index.php` solo contiene la ruta privada concreta al renderizarse en el servidor.
El código versionado en `service/` no incluye `~/apps/obi-mcp` ni rutas hardcodeadas.

> Nota cPanel observada: el wrapper PHP CLI de cPanel ignora stdin/`-r` multilínea. Para secretos usar Python (como abajo)
> y para la aplicación usar comandos Artisan reales o un archivo PHP privado/ejecutable; no usar scripts PHP recibidos por stdin.

## 1. Construir un release nuevo separado

Usar un SHA candidato revisado, no `main` móvil. No editar ni reemplazar el release que esté en `current`.

```bash
DOCROOT="${DOCROOT:-$HOME/obi-mcp.trarocrm.cl}"
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
PILOT_SHARED="$PRIVATE_ROOT/shared-oauth"
CANDIDATE_SHA="<sha-exacto-revisado>"
RELEASE_ID="$(date -u +%Y%m%dT%H%M%SZ)"
RELEASE_APP="$PRIVATE_ROOT/releases/$RELEASE_ID/service"

install -d -m 700 "$PRIVATE_ROOT/releases/$RELEASE_ID" "$PILOT_SHARED" "$PILOT_SHARED/oauth"
git archive --format=tar "$CANDIDATE_SHA" service | tar -x -C "$PRIVATE_ROOT/releases/$RELEASE_ID"

# Dependencias fijadas por composer.lock; sin dependencias de desarrollo.
composer --working-dir="$RELEASE_APP" install \
  --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader

# Storage persistente nuevo fuera de public y enlazado al release.
install -d -m 700 \
  "$PILOT_SHARED/storage/app/private" \
  "$PILOT_SHARED/storage/framework/cache/data" \
  "$PILOT_SHARED/storage/framework/cache/locks" \
  "$PILOT_SHARED/storage/framework/sessions" \
  "$PILOT_SHARED/storage/framework/views" \
  "$PILOT_SHARED/storage/logs"
rm -rf "$RELEASE_APP/storage"
ln -s "$PILOT_SHARED/storage" "$RELEASE_APP/storage"
ln -s "$PILOT_SHARED/.env" "$RELEASE_APP/.env"
```

Preflight de extensiones PHP web: el hosting debe exponer `pdo_sqlite`, `sqlite3`, `openssl`, `mbstring`, `json`, `ctype`, `fileinfo`. CLI ya reportó módulos; **PHP web sigue pendiente de verificación autorizada** en el tramo posterior. No ejecutar `phpinfo()` ni volcar `.env`/logs.

## 2. Configuración privada `.env` y secretos

Crear `$PILOT_SHARED/control.sqlite` vacío con permisos `600` y generar `$PILOT_SHARED/.env`, `APP_KEY` y el token REST opcional sin imprimir secretos ni pasarlos por argv:

```bash
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
PILOT_SHARED="$PRIVATE_ROOT/shared-oauth"
ENV_FILE="$PILOT_SHARED/.env"
TOKEN_FILE="$PILOT_SHARED/staging-bearer.token"
CONTROL_DB="$PILOT_SHARED/control.sqlite"
OAUTH_KEYS_DIR="$PILOT_SHARED/oauth"
STAGING_HOST="${STAGING_HOST:?definir hostname HTTPS exacto ya autorizado}"
OAUTH_REDIRECT_URI="${OAUTH_REDIRECT_URI:?copiar el redirect URI HTTPS exacto mostrado en la UI; sin wildcard}"

umask 077
install -d -m 700 "$PILOT_SHARED" "$OAUTH_KEYS_DIR" "$PILOT_SHARED/storage/framework/sessions"
if [ -e "$ENV_FILE" ] || [ -e "$CONTROL_DB" ] || [ -e "$TOKEN_FILE" ] || [ -e "$OAUTH_KEYS_DIR/oauth-private.key" ]; then
  echo "Bloqueado: ya existen .env/DB/token/claves; revisar rotación o un PILOT_SHARED nuevo." >&2
  exit 1
fi
install -m 600 /dev/null "$CONTROL_DB"

ENV_FILE="$ENV_FILE" TOKEN_FILE="$TOKEN_FILE" STAGING_HOST="$STAGING_HOST" \
OAUTH_REDIRECT_URI="$OAUTH_REDIRECT_URI" CONTROL_DB="$CONTROL_DB" OAUTH_KEYS_DIR="$OAUTH_KEYS_DIR" \
python3 - <<'PY'
import base64, hashlib, os, secrets

env_file = os.environ["ENV_FILE"]
token_file = os.environ["TOKEN_FILE"]
host = os.environ["STAGING_HOST"]
redirect = os.environ["OAUTH_REDIRECT_URI"]
control_db = os.environ["CONTROL_DB"]
keys_dir = os.environ["OAUTH_KEYS_DIR"]

if not redirect.startswith("https://"):
    raise SystemExit("OBI_OAUTH_REDIRECT_URI debe ser HTTPS exacto sin wildcard")

app_key = "base64:" + base64.b64encode(secrets.token_bytes(32)).decode("ascii")
legacy_token = secrets.token_hex(32)
legacy_hash = hashlib.sha256(legacy_token.encode("ascii")).hexdigest()

env = f'''APP_NAME="OBI Intelligence MCP"
APP_ENV=staging
APP_DEBUG=false
APP_KEY={app_key}
APP_URL=https://{host}
LOG_CHANNEL=single
LOG_LEVEL=warning
CACHE_STORE=file
SESSION_DRIVER=file
SESSION_ENCRYPT=true
SESSION_LIFETIME=60
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
FILESYSTEM_DISK=local
OBI_DEMO_ENABLED=true
OBI_STAGING_ENABLED=true
OBI_STAGING_TOKEN_HASHES={legacy_hash}
OBI_CONTROL_DATABASE={control_db}
OBI_OAUTH_ENABLED=true
OBI_OAUTH_ISSUER=https://{host}
OBI_OAUTH_REDIRECT_URI={redirect}
OBI_OAUTH_CLIENT_NAME="OBI Intelligence MCP Pilot"
OBI_OAUTH_KEYS_PATH={keys_dir}
OBI_OAUTH_ACCESS_TOKEN_TTL_MINUTES=15
OBI_OAUTH_REFRESH_TOKEN_TTL_DAYS=30
# No configurar DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD empresariales.
'''

for path, contents, mode in (
    (env_file, env, 0o600),
    (token_file, legacy_token + "\n", 0o600),
):
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, mode)
    with os.fdopen(fd, "w", encoding="utf-8") as handle:
        handle.write(contents)
    os.chmod(path, mode)

print("Configuración privada y token REST opcional creados 600; valores no impresos.")
PY
chmod 600 "$ENV_FILE" "$TOKEN_FILE" "$CONTROL_DB"
chmod 700 "$OAUTH_KEYS_DIR"
```

Variables nuevas (solo nombres y valores no secretos; los paths pueden variar por instalación):

- `OBI_OAUTH_ENABLED=true` — opt-in explícito; sin él OAuth queda apagado.
- `OBI_OAUTH_ISSUER=https://<host-staging>` — issuer HTTPS idéntico a `APP_URL` y a la metadata.
- `OBI_OAUTH_REDIRECT_URI=<URL HTTPS exacta de la UI>` — sin comodines; el cliente se registra con este único valor.
- `OBI_OAUTH_CLIENT_NAME=<etiqueta no secreta>`.
- `OBI_OAUTH_KEYS_PATH=<ruta absoluta privada>` — directorio `700`, fuera del web root.
- `OBI_OAUTH_ACCESS_TOKEN_TTL_MINUTES=15` y `OBI_OAUTH_REFRESH_TOKEN_TTL_DAYS=30` (por defecto seguros); expiración/refresh reales.
- `OBI_CONTROL_DATABASE=<ruta absoluta privada SQLite>` — archivo `600`, nunca dentro del web root ni igual a la DB por defecto.
- `SESSION_DRIVER=file`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `CACHE_STORE=file` — sesiones persistentes privadas y cookies seguras; OAuth falla cerrado si faltan.
- `OBI_STAGING_ENABLED=true` + `OBI_STAGING_TOKEN_HASHES=<sha256>` — solo para el `/v1/demo` REST aislado; en modo OAuth ese Bearer no autentica `/mcp`.

## 3. Claves OAuth privadas (600) y migración de control

Generar claves con el comando oficial de Passport (usa `OBI_OAUTH_KEYS_PATH` del `.env`; no imprimir claves):

```bash
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
PILOT_SHARED="$PRIVATE_ROOT/shared-oauth"
RELEASE_APP="$PRIVATE_ROOT/releases/<release-id>/service"  # reemplazar por el release nuevo concreto
cd "$RELEASE_APP"

php artisan config:clear
php artisan passport:keys --length=4096
chmod 600 "$PILOT_SHARED/oauth/oauth-private.key" "$PILOT_SHARED/oauth/oauth-public.key"
chmod 700 "$PILOT_SHARED/oauth"

# Migraciones SOLO sobre la DB de control aislada, explícitamente configurada y comprobada.
php artisan obi:control-migrate
```

`obi:control-migrate` rechaza producción, configuración no opt-in y paths relativos, traversal o symlinks/aliases hacia el web root o la DB por defecto; canonicaliza archivo existente o padre existente, propaga el código de fallo y aplica las migraciones de Passport y `obi_pilot_users` únicamente en la conexión `obi_control`. No ejecutar `php artisan migrate` genérico ni configurar credenciales del CRM. Verificar además que `control.sqlite` y claves quedaron `600` y sus directorios `700` (aplicado por la receta; el runtime valida ruta canónica y readiness pero no fuerza esos bits).

## 4. Cliente OAuth estático y usuario sintético

Registrar el cliente público PKCE con el redirect URI exacto de la UI (sin DCR, sin wildcard, sin secreto):

```bash
cd "$RELEASE_APP"
php artisan obi:oauth-client
# Salida: Client ID público + redirect exacto + scope mcp:use. No imprime secretos.
```

Si la UI mostrara un callback específico, copiar ese valor exacto en `OBI_OAUTH_REDIRECT_URI` antes de ejecutar el comando. No reutilizar un cliente para otro redirect.

Crear el usuario sintético aislado solo por consola privada; la contraseña se ingresa oculta (no hay `--password`), longitud mínima 16 y hash fuerte (`bcrypt` con `BCRYPT_ROUNDS=12` por defecto). No hay seed con contraseña fija:

```bash
php artisan obi:oauth-user --email=<email-sintetico>
# Pide "Password (min 16 characters)" y confirmación sin eco; no imprime la contraseña.
```

Verificar BCRYPT_ROUNDS≥12 en el `.env` privado. No pegar la contraseña en chat, issues, Git ni argumentos de shell.

Cachear configuración y revisar que no queden secretos en el repositorio:

```bash
php artisan config:cache
```

## 5. Activación de release y front controller (solo con autorización posterior)

Antes de tocar el document root, comprobar que el `.env` es de staging con debug apagado, OAuth opt-in, sesión segura y paths privados absolutos. Si falta algo, detenerse:

```bash
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
PILOT_SHARED="$PRIVATE_ROOT/shared-oauth"
ENV_FILE="$PILOT_SHARED/.env"

if ! grep -qx 'APP_ENV=staging' "$ENV_FILE" \
  || ! grep -qx 'APP_DEBUG=false' "$ENV_FILE" \
  || ! grep -qx 'OBI_OAUTH_ENABLED=true' "$ENV_FILE" \
  || ! grep -qx 'SESSION_DRIVER=file' "$ENV_FILE" \
  || ! grep -qx 'SESSION_ENCRYPT=true' "$ENV_FILE" \
  || ! grep -qx 'SESSION_SECURE_COOKIE=true' "$ENV_FILE" \
  || ! grep -Eq '^OBI_OAUTH_REDIRECT_URI=https://[^[:space:]*]+$' "$ENV_FILE" \
  || ! grep -Eq '^OBI_CONTROL_DATABASE=/[^[:space:]]+\.sqlite$' "$ENV_FILE" \
  || ! grep -Eq '^OBI_OAUTH_KEYS_PATH=/[^[:space:]]+$' "$ENV_FILE"; then
  echo "Bloqueado: .env OAuth de staging incompleto o inseguro." >&2
  exit 1
fi
test -f "$PILOT_SHARED/control.sqlite" && test -f "$PILOT_SHARED/oauth/oauth-private.key" || {
  echo "Bloqueado: faltan DB de control o claves OAuth privadas." >&2
  exit 1
}
```

Activar release nuevo sin tocar el anterior:

```bash
ln -sfn "$RELEASE_APP" "$PRIVATE_ROOT/current.new"
mv -Tf "$PRIVATE_ROOT/current.new" "$PRIVATE_ROOT/current"
```

Registrar hashes de archivos de hosting que no deben cambiar y comprobar que existen `.well-known` y `cgi-bin` (ACME/PHP de cPanel):

```bash
for preserved in "$DOCROOT/php.ini" "$DOCROOT/.user.ini"; do
  [ -e "$preserved" ] && sha256sum "$preserved"
done > "$PILOT_SHARED/cpanel-preserved-before.sha256"
test -d "$DOCROOT/.well-known" && test -d "$DOCROOT/cgi-bin" || {
  echo "Bloqueado: faltan .well-known o cgi-bin en el document root." >&2
  exit 1
}
```

Antes de crear `$DOCROOT/index.php`, si ya existe detenerse y resolver el conflicto manualmente con backup (no sobrescribir
silenciosamente). No modificar `php.ini`, `.user.ini`, `.well-known` ni `cgi-bin`.

```bash
if [ -e "$DOCROOT/index.php" ]; then
  echo "Bloqueado: $DOCROOT/index.php ya existe; hacer backup/revisión manual antes de continuar." >&2
  exit 1
fi
```

Renderizar el front controller con la ruta privada concreta y comprobar que quedó renderizada:

```bash
sed "s|__OBI_APP_ROOT__|$PRIVATE_ROOT/current|g" \
  "$RELEASE_APP/deploy/cpanel/index.php.template" > "$DOCROOT/index.php"
chmod 644 "$DOCROOT/index.php"
if grep -q "__OBI_APP_ROOT__" "$DOCROOT/index.php"; then
  echo "Bloqueado: front controller sin renderizar." >&2
  rm -f "$DOCROOT/index.php"
  exit 1
fi
```

Fusionar `service/deploy/cpanel/htaccess-obi.conf` en el `.htaccess` existente, preservando handlers PHP y reglas de ACME.
El bloque permite llegar a Laravel solo a los discovery OAuth exactos `/.well-known/oauth-protected-resource` (y subruta `/mcp`),
`/.well-known/oauth-authorization-server`; conserva las demás rutas `/.well-known` fuera del enrutamiento a `index.php`.
No reemplazar el archivo completo. Hacer backup previo:

```bash
if [ ! -f "$DOCROOT/.htaccess" ] || grep -q 'OBI staging front controller' "$DOCROOT/.htaccess"; then
  echo "Bloqueado: falta .htaccess o ya contiene el bloque OBI; revisar manualmente." >&2
  exit 1
fi
HTACCESS_BACKUP="$PILOT_SHARED/htaccess.$(date -u +%Y%m%dT%H%M%SZ).bak"
cp -p "$DOCROOT/.htaccess" "$HTACCESS_BACKUP"
cat "$RELEASE_APP/deploy/cpanel/htaccess-obi.conf" >> "$DOCROOT/.htaccess"
if ! head -c "$(wc -c < "$HTACCESS_BACKUP")" "$DOCROOT/.htaccess" | cmp -s - "$HTACCESS_BACKUP"; then
  echo "Error: el contenido original de .htaccess cambió; restaurar desde $HTACCESS_BACKUP" >&2
  exit 1
fi
```

Verificar que los archivos preservados del hosting siguen intactos:

```bash
if [ -s "$PILOT_SHARED/cpanel-preserved-before.sha256" ]; then
  sha256sum -c "$PILOT_SHARED/cpanel-preserved-before.sha256"
fi
```

## 6. Verificación HTTPS posterior autorizada (sin ejecutar en OBI-015)

Comprobar TLS/cadena sin `-k`, health público, 401 con challenge `WWW-Authenticate` que incluya
`resource_metadata="https://<host>/.well-known/oauth-protected-resource/mcp"`, metadata root y `/mcp`, metadata del servidor de
autorización, y que el Bearer antiguo responde 401 en `/mcp` pero sigue disponible en `/v1/demo` si se configuró. No incluir
tokens en argv, historial, issues, logs ni capturas; usar `curl --config -` alimentado por stdin desde archivo privado o prueba
interactiva OAuth. No ejecutar `phpinfo()`, no volcar `.env` ni logs completos.

Puntos mínimos:

```bash
STAGING_HOST="${STAGING_HOST:-<host-autorizado>}"
curl --silent --show-error --output /dev/null \
  --write-out 'health=%{http_code} tls=%{ssl_verify_result}\n' \
  "https://$STAGING_HOST/health"

curl --silent --show-error --fail "https://$STAGING_HOST/.well-known/oauth-protected-resource/mcp"
curl --silent --show-error --fail "https://$STAGING_HOST/.well-known/oauth-authorization-server"

curl --silent --show-error --output /dev/null --dump-header - \
  -X POST -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' \
  "https://$STAGING_HOST/mcp"
# esperado: 401 y WWW-Authenticate con resource_metadata HTTPS del recurso /mcp

curl --silent --show-error --output /dev/null --write-out 'missing_route=%{http_code}\n' \
  "https://$STAGING_HOST/ruta-inexistente"
# esperado: 404 sin stack trace, rutas privadas ni phpinfo
```

La prueba real desde la cuenta ChatGPT Pro 100 sigue siendo OBI-020 y requiere autorización/cuenta del cliente; no se marca
completa por esta receta ni por tests locales.

## 7. Rotación, revocación y rollback

Revocación real de credenciales OAuth del piloto sintético:

```bash
cd "$PRIVATE_ROOT/current"
php artisan obi:oauth-revoke --email=<email-sintetico>
php artisan config:clear # opcional según caché
```

Esto revoca tokens de acceso, refresh tokens y códigos de autorización del usuario; las consultas `/mcp` con tokens previos
responden 401. Para rotar clave de cliente/redirect, crear un cliente nuevo con `obi:oauth-client` tras actualizar
`OBI_OAUTH_REDIRECT_URI`; para rotar claves OAuth, generar un `PILOT_SHARED`/release nuevo y cambiar el symlink, o retirar claves
antiguas solo tras confirmar rollback; nunca imprimir claves. La revocación inmediata de todo el piloto también se logra con
`OBI_OAUTH_ENABLED=false` + `config:cache` (conserva el modo Bearer anterior si sigue configurado) o apagando `OBI_STAGING_ENABLED`.

Rollback reversible (sin editar código de producto ni el docroot si no fue tocado):

```bash
PREVIOUS="$(readlink -f "$PRIVATE_ROOT/current")"
# elegir el release anterior concreto:
ln -sfn "$PRIVATE_ROOT/releases/<release-anterior>/service" "$PRIVATE_ROOT/current.new"
mv -Tf "$PRIVATE_ROOT/current.new" "$PRIVATE_ROOT/current"
cd "$PRIVATE_ROOT/current"
php artisan config:clear
```

El release anterior conserva su `shared/` propio y sigue apuntando a su `.env`/DB anteriores; no se modificó durante OBI-015.
Si el problema viniera del document root, restaurar el backup de `.htaccess` y, solo si fue creado por este despliegue, retirar
`$DOCROOT/index.php`; si existía previamente, restaurar su backup. No tocar otros sitios, el checkout permanente, `php.ini`,
`.user.ini`, `.well-known` (incluido ACME) ni `cgi-bin`. El nuevo `PILOT_SHARED` puede conservarse para rollback o eliminarse
solo con autorización explícita tras revocar tokens y confirmar que no está en uso.

## 8. Relación con OBI-020 y OBI-030

- OBI-015 solo habilita y prueba localmente el estándar OAuth 2.1 con cliente estático y datos sintéticos; no despliega, no hace
  merge, no crea credenciales reales ni intenta conectar la cuenta real.
- OBI-020 seguirá pendiente de la invocación real con la cuenta ChatGPT Pro 100 (y Claude cuando exista); la metadata/UI no
  sustituyen esa prueba.
- La identidad multiempresa completa, membresías, fuentes y permisos corresponde a OBI-030; esta DB `obi_control` sintética no
  es el esquema empresarial ni debe recibir datos del CRM.
