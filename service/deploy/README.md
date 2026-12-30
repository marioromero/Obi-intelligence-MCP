# Despliegue sintético de staging (receta no ejecutada)

Esta receta no fue ejecutada por OBI-020. No cambia cPanel, dominios, `.htaccess`, PHP, TLS ni el checkout de desarrollo.
Solo describe un despliegue portable y su rollback para cuando ARCH/OWNER autoricen la publicación sintética.

## Límites de esta etapa

- El candidato prepara una prueba sintética opt-in (`APP_ENV=staging`) con `APP_DEBUG=false`, sin base empresarial, sin herramientas SQL y sin OAuth casero.
- El Bearer de prueba **no equivale a OAuth 2.1** ni garantiza que ChatGPT Pro 100 pueda conectarse directo. Si el plan exige OAuth, se reporta y no se desactiva la autenticación.
- `GET /health` es el único endpoint público y devuelve solo `{"status":"ok"}`.
- `POST /mcp` (initialize, tools/list, tools/call y métodos aplicables) y `GET /v1/demo` exigen el Bearer sintético en staging.
- Producción sigue bloqueada aunque existan flags o credenciales de staging.
- No usar datos reales, credenciales de cliente ni conexiones a MariaDB en esta prueba.

## Diseño portable (sin rutas cPanel en código de producto)

Ejemplo de raíz privada propuesta por OWNER: `~/apps/obi-mcp`. El document root confirmado es `~/obi-mcp.trarocrm.cl`,
que ya contiene `.htaccess`, `php.ini`, `.user.ini`, `.well-known` y `cgi-bin`. No reemplazar ni eliminar esos elementos ni tocar
otros sitios o el checkout permanente.

```text
$PRIVATE_ROOT/                         # p. ej. ~/apps/obi-mcp (fuera del web root)
├── releases/<release-id>/service/     # código de la app desplegada
├── shared/.env                        # permisos 600, fuera de Git y del web root
├── shared/storage/                    # storage persistente entre releases
└── current -> releases/<release-id>/service

$DOCROOT/                              # p. ej. ~/obi-mcp.trarocrm.cl
├── index.php                          # front controller generado desde deploy/cpanel/index.php.template
├── .htaccess                          # existente + bloque OBI fusionado, no reemplazado
├── php.ini / .user.ini                # preservados
├── .well-known/                       # preservado (ACME)
└── cgi-bin/                           # preservado
```

El front controller de `$DOCROOT/index.php` solo contiene la ruta privada concreta al renderizarse en el servidor.
El código versionado en `service/` no incluye `~/apps/obi-mcp` ni rutas hardcodeadas.

## 1. Construir un release privado

Usar un SHA candidato revisado, no `main` móvil. Ejemplo desde el checkout de desarrollo (solo copia el árbol versionado):

```bash
DOCROOT="${DOCROOT:-$HOME/obi-mcp.trarocrm.cl}"
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
CANDIDATE_SHA="<sha-exacto-revisado>"
RELEASE_ID="$(date -u +%Y%m%dT%H%M%SZ)"
RELEASE_APP="$PRIVATE_ROOT/releases/$RELEASE_ID/service"

install -d -m 700 "$PRIVATE_ROOT/releases/$RELEASE_ID" "$PRIVATE_ROOT/shared"
git archive --format=tar "$CANDIDATE_SHA" service | tar -x -C "$PRIVATE_ROOT/releases/$RELEASE_ID"

# Dependencias fijadas por composer.lock; sin dependencias de desarrollo.
composer --working-dir="$RELEASE_APP" install \
  --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader

# Storage persistente fuera de public y enlazado al release.
install -d -m 700 \
  "$PRIVATE_ROOT/shared/storage/app" \
  "$PRIVATE_ROOT/shared/storage/framework/cache/data" \
  "$PRIVATE_ROOT/shared/storage/framework/sessions" \
  "$PRIVATE_ROOT/shared/storage/framework/views" \
  "$PRIVATE_ROOT/shared/storage/logs"
rm -rf "$RELEASE_APP/storage"
ln -s "$PRIVATE_ROOT/shared/storage" "$RELEASE_APP/storage"
ln -s "$PRIVATE_ROOT/shared/.env" "$RELEASE_APP/.env"
```

## 2. Configuración privada `.env`

Crear `$PRIVATE_ROOT/shared/.env` con permisos `600` (nunca dentro del web root ni en Git). Debe fijar al menos:

```dotenv
APP_NAME="OBI Intelligence MCP"
APP_ENV=staging
APP_DEBUG=false
APP_KEY=<base64:<32-bytes-aleatorios-generados-en-terminal-privada>>
APP_URL=https://obi-mcp.trarocrm.cl
LOG_CHANNEL=single
LOG_LEVEL=warning
CACHE_STORE=file
SESSION_DRIVER=array
OBI_DEMO_ENABLED=true
OBI_STAGING_ENABLED=true
OBI_STAGING_TOKEN_HASHES=<sha256-hex-64-de-la-credencial-sintetica>
# No configurar DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD empresariales en staging.
```

En la primera instalación, generar `APP_KEY`, el token sintético y su hash sin imprimir secretos ni pasarlos por argv, guardándolos en archivos privados `600` con `umask 077`:

```bash
umask 077
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
SHARED_DIR="$PRIVATE_ROOT/shared"
ENV_FILE="$SHARED_DIR/.env"
TOKEN_FILE="$SHARED_DIR/staging-bearer.token"
install -d -m 700 "$SHARED_DIR"

if [ -e "$ENV_FILE" ] || [ -e "$TOKEN_FILE" ]; then
  echo "Bloqueado: ya existen .env o token; usar la rotación para cambios." >&2
  exit 1
fi

ENV_FILE="$ENV_FILE" TOKEN_FILE="$TOKEN_FILE" php <<'PHP'
<?php
$envFile = getenv('ENV_FILE');
$tokenFile = getenv('TOKEN_FILE');
if ($envFile === false || $tokenFile === false) {
    fwrite(STDERR, "Faltan rutas privadas para generar la configuración\n");
    exit(1);
}
$appKey = "base64:".base64_encode(random_bytes(32));
$token = bin2hex(random_bytes(32));
$hash = hash("sha256", $token);
$env = <<<ENV
APP_NAME="OBI Intelligence MCP"
APP_ENV=staging
APP_DEBUG=false
APP_KEY={$appKey}
APP_URL=https://obi-mcp.trarocrm.cl
LOG_CHANNEL=single
LOG_LEVEL=warning
CACHE_STORE=file
SESSION_DRIVER=array
OBI_DEMO_ENABLED=true
OBI_STAGING_ENABLED=true
OBI_STAGING_TOKEN_HASHES={$hash}
ENV;
$env .= PHP_EOL;
foreach ([[$envFile, $env], [$tokenFile, $token.PHP_EOL]] as [$path, $contents]) {
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        fwrite(STDERR, "No se pudo escribir archivo privado\n");
        exit(1);
    }
    chmod($path, 0600);
}
fwrite(STDOUT, "Configuración privada y token sintético creados con permisos 600; valores no impresos.\n");
PHP
chmod 600 "$ENV_FILE" "$TOKEN_FILE"
```

El token queda únicamente en `$PRIVATE_ROOT/shared/staging-bearer.token` (600) y en el servidor solo se configura su hash en `OBI_STAGING_TOKEN_HASHES`. No pegar el token ni `APP_KEY` en chat, issues, Git ni logs.

`OBI_STAGING_TOKEN_HASHES` admite hashes separados por coma para rotación. Un hash malformado o ausente falla cerrado (401).
La comparación usa `hash_equals` sobre SHA-256.

## 3. Configuración cacheada de Laravel

`config/obi.php` y el middleware leen solo el repositorio de configuración; la suite prueba que la configuración es serializable
para `config:cache`. En el servidor, después de fijar `.env`:

```bash
cd "$RELEASE_APP"
php artisan config:cache
```

Después de cambiar `.env` (rotación, revocación) repetir `php artisan config:cache` o `php artisan config:clear` antes de validar.
No usar `route:cache` sin verificar antes en staging.

## 4. Preflight, activación de release y front controller

Antes de tocar el document root, comprobar que el `.env` privado es de staging con debug apagado y autenticación configurada.
Si falta algo, la receta se detiene y no activa el front controller:

```bash
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
ENV_FILE="$PRIVATE_ROOT/shared/.env"

if ! grep -qx 'APP_ENV=staging' "$ENV_FILE" \
  || ! grep -qx 'APP_DEBUG=false' "$ENV_FILE" \
  || ! grep -qx 'OBI_STAGING_ENABLED=true' "$ENV_FILE" \
  || ! grep -Eq '^OBI_STAGING_TOKEN_HASHES=[0-9a-f]{64}(,[0-9a-f]{64})*$' "$ENV_FILE"; then
  echo "Bloqueado: .env debe fijar APP_ENV=staging, APP_DEBUG=false, OBI_STAGING_ENABLED=true y hashes SHA-256 válidos." >&2
  exit 1
fi
```

Activar release:

```bash
ln -sfn "$RELEASE_APP" "$PRIVATE_ROOT/current.new"
mv -Tf "$PRIVATE_ROOT/current.new" "$PRIVATE_ROOT/current"
```

Registrar hashes de los archivos de hosting que no deben cambiar y comprobar que existen `.well-known` y `cgi-bin` (ACME/PHP de cPanel):

```bash
for preserved in "$DOCROOT/php.ini" "$DOCROOT/.user.ini"; do
  [ -e "$preserved" ] && sha256sum "$preserved"
done > "$PRIVATE_ROOT/shared/cpanel-preserved-before.sha256"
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

Para el front controller, renderizar la plantilla con la ruta privada concreta (el repositorio mantiene el placeholder) y
verificar que quedó renderizada:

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
Hacer backup previo de `.htaccess` y revisar que las reglas existentes no intercepten `/health`, `/mcp` o `/v1/demo` antes
del bloque OBI. Agregar el bloque al final sin reemplazar el archivo completo:

```bash
if [ ! -f "$DOCROOT/.htaccess" ] || grep -q 'OBI staging front controller' "$DOCROOT/.htaccess"; then
  echo "Bloqueado: falta .htaccess o ya contiene el bloque OBI; revisar manualmente." >&2
  exit 1
fi
HTACCESS_BACKUP="$PRIVATE_ROOT/shared/htaccess.$(date -u +%Y%m%dT%H%M%SZ).bak"
cp -p "$DOCROOT/.htaccess" "$HTACCESS_BACKUP"
cat "$RELEASE_APP/deploy/cpanel/htaccess-obi.conf" >> "$DOCROOT/.htaccess"
if ! head -c "$(wc -c < "$HTACCESS_BACKUP")" "$DOCROOT/.htaccess" | cmp -s - "$HTACCESS_BACKUP"; then
  echo "Error: el contenido original de .htaccess cambió; restaurar desde $HTACCESS_BACKUP" >&2
  exit 1
fi
```

Verificar que los archivos preservados del hosting siguen intactos:

```bash
if [ -s "$PRIVATE_ROOT/shared/cpanel-preserved-before.sha256" ]; then
  sha256sum -c "$PRIVATE_ROOT/shared/cpanel-preserved-before.sha256"
fi
```

El bloque OBI reenvía `Authorization` a PHP (`HTTP_AUTHORIZATION`) y excluye `/.well-known` y `/cgi-bin` del
enrutamiento a `index.php`. No reemplazar el archivo `.htaccess` completo ni tocar `php.ini`, `.user.ini`, `.well-known` o `cgi-bin`.

## 5. Verificación sanitizada posterior al deploy autorizado

No incluir el token en comandos, historial, issues, logs ni capturas. Cargarlo sin eco desde el archivo privado (o con
`read -rsp` si se ingresa manualmente), validarlo como hexadecimal de 64 caracteres y limpiarlo al terminar. El header se
pasa por stdin con `curl --config -`; nunca en argv ni en la URL:

```bash
STAGING_HOST="${STAGING_HOST:-obi-mcp.trarocrm.cl}"
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"

read -r OBI_TEST_TOKEN < "$PRIVATE_ROOT/shared/staging-bearer.token" || {
  echo "No se pudo leer el token sintético privado." >&2
  exit 1
}
case "$OBI_TEST_TOKEN" in
  ''|*[!0-9a-fA-F]*) echo "Token sintético inválido: se espera hexadecimal." >&2; unset OBI_TEST_TOKEN; exit 1 ;;
esac
if [ "${#OBI_TEST_TOKEN}" -ne 64 ]; then
  echo "Token sintético inválido: longitud inesperada." >&2
  unset OBI_TEST_TOKEN
  exit 1
fi

# printf es interno del shell; el token no aparece en argv ni en archivos de historial.
obi_curl_bearer() {
  printf 'header = "Authorization: Bearer %s"\n' "$OBI_TEST_TOKEN" |
    curl --config - --silent --show-error --fail "$@"
}
```

Health público y TLS (sin `-k`; `ssl_verify_result=0` verifica la cadena):

```bash
curl --silent --show-error --output /dev/null \
  --write-out 'health=%{http_code} tls=%{ssl_verify_result}\n' \
  "https://$STAGING_HOST/health"
# esperado: health=200 tls=0

curl --silent --show-error --output /dev/null \
  --write-out 'unauth_rest=%{http_code}\n' \
  "https://$STAGING_HOST/v1/demo"
# esperado: unauth_rest=401

curl --silent --show-error --output /dev/null \
  --write-out 'unauth_mcp=%{http_code}\n' \
  -X POST -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}' \
  "https://$STAGING_HOST/mcp"
# esperado: unauth_mcp=401
```

Bearer válido en REST y MCP (el token no se imprime ni se pasa por argv; `obi_curl_bearer` lee el header desde stdin.
Comprobar que 401 con token válido no aparece: indicaría header `Authorization` perdido o hash/config cache incorrecto):

```bash
obi_curl_bearer "https://$STAGING_HOST/v1/demo"
# esperado: 200 con fixture sintético {"demo":true,...}

obi_curl_bearer \
  -X POST \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"staging-check","version":"1.0.0"}}}' \
  "https://$STAGING_HOST/mcp"
# esperado: 200 JSON-RPC initialize

obi_curl_bearer \
  -X POST \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' \
  "https://$STAGING_HOST/mcp"
# esperado: 200 con demo_snapshot

obi_curl_bearer \
  -X POST \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"demo_snapshot","arguments":{}}}' \
  "https://$STAGING_HOST/mcp"
# esperado: 200; structuredContent y content[0].text equivalentes al JSON de /v1/demo

curl --silent --show-error --output /dev/null \
  --write-out 'invalid_bearer=%{http_code}\n' \
  -H 'Authorization: Bearer synthetic-invalid' \
  "https://$STAGING_HOST/v1/demo"
# esperado: invalid_bearer=401

unset OBI_TEST_TOKEN
unset -f obi_curl_bearer
```

Comprobar además que un error no expone trazas ni `APP_DEBUG`:

```bash
curl --silent --show-error --output /dev/null \
  --write-out 'missing_route=%{http_code}\n' \
  "https://$STAGING_HOST/ruta-inexistente"
# esperado: 404 sin stack trace, rutas privadas ni phpinfo
```

No ejecutar `phpinfo()`, no volcar `php -i`, `.env` ni logs completos. Si `Authorization` no llega a PHP, corregir la fusión de
`.htaccess`/proxy del hosting antes de seguir; no desactivar la autenticación.

## 6. Rotación y revocación del token sintético

Rotación sin ventana de corte:

1. Generar token nuevo y su SHA-256 en archivos privados `600` con `umask 077`, sin imprimir valores:

```bash
PRIVATE_ROOT="${PRIVATE_ROOT:-$HOME/apps/obi-mcp}"
NEXT_TOKEN_FILE="$PRIVATE_ROOT/shared/staging-bearer.next.token"
NEXT_HASH_FILE="$PRIVATE_ROOT/shared/staging-bearer.next.sha256"
(
  umask 077
  NEXT_TOKEN_FILE="$NEXT_TOKEN_FILE" NEXT_HASH_FILE="$NEXT_HASH_FILE" php <<'PHP'
<?php
$tokenFile = getenv('NEXT_TOKEN_FILE');
$hashFile = getenv('NEXT_HASH_FILE');
if ($tokenFile === false || $hashFile === false) {
    fwrite(STDERR, "Faltan rutas privadas para la rotación\n");
    exit(1);
}
$token = bin2hex(random_bytes(32));
$hash = hash("sha256", $token);
foreach ([[$tokenFile, $token.PHP_EOL], [$hashFile, $hash.PHP_EOL]] as [$path, $contents]) {
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        fwrite(STDERR, "No se pudo escribir archivo privado\n");
        exit(1);
    }
    chmod($path, 0600);
}
fwrite(STDOUT, "Token nuevo y hash guardados en archivos privados 600; valores no impresos.\n");
PHP
)
```

2. En `shared/.env`, añadir el hash nuevo desde `$NEXT_HASH_FILE` a `OBI_STAGING_TOKEN_HASHES` separado por coma del anterior, sin imprimir secretos.
3. `cd "$PRIVATE_ROOT/current" && php artisan config:cache` y validar que el token nuevo responde 200 y el anterior sigue 200.
4. Quitar el hash anterior de `OBI_STAGING_TOKEN_HASHES`, repetir `config:cache` y validar que el anterior responde 401 y el nuevo 200 usando `obi_curl_bearer` (validando `OBI_TEST_TOKEN` como hexadecimal de 64 caracteres, sin argv).
5. Retirar el token anterior del almacén privado; al confirmar, sustituir `$PRIVATE_ROOT/shared/staging-bearer.token` por `$NEXT_TOKEN_FILE` y borrar `$NEXT_HASH_FILE`.

Revocación inmediata: eliminar todos los hashes de `OBI_STAGING_TOKEN_HASHES` o poner `OBI_STAGING_ENABLED=false`,
ejecutar `php artisan config:cache` (o `config:clear`) y verificar 401 en `/v1/demo` y `/mcp`; `/health` debe seguir 200.

## 7. Rollback

El front controller apunta a `$PRIVATE_ROOT/current`, así que el rollback no edita código de producto:

```bash
PREVIOUS="$(readlink -f "$PRIVATE_ROOT/current")"
ln -sfn "$PRIVATE_ROOT/releases/<release-anterior>/service" "$PRIVATE_ROOT/current.new"
mv -Tf "$PRIVATE_ROOT/current.new" "$PRIVATE_ROOT/current"
cd "$PRIVATE_ROOT/current"
php artisan config:clear
# Opcional: php artisan config:cache
```

Verificar de nuevo `/health` (200, TLS 0), `/v1/demo` sin auth (401), token válido (200) y MCP initialize/list/call.
Si el problema viene del document root, restaurar el backup del `.htaccess` y, solo si fue creado por este despliegue,
retirar `$DOCROOT/index.php`; si existía previamente, restaurar su backup. No tocar otros sitios, el checkout permanente ni
los archivos de cPanel `.well-known`, `cgi-bin`, `php.ini` o `.user.ini`.

## 8. Ruta OAuth 2.1 / puente REST privado

- Este staging usa un Bearer sintético rotatorio/revocable como control de acceso de prueba. No implementa OAuth ni emite
  tokens de usuario/tenant; no debe presentarse como conexión ChatGPT validada.
- Si la cuenta ChatGPT Pro 100 exige OAuth 2.1 para MCP directo, ARCH debe abrir el tramo de identidad/OAuth con el soporte
  estándar de Laravel MCP/Laravel Passport (descubrimiento, PKCE, issuer/audience/expiry, revocación), sin servidor OAuth
  casero y sin quitar autenticación.
- La alternativa de puente privado (Sites → REST) usará el mismo núcleo de aplicación y REST `/v1/...` con credencial
  rotatoria vinculada a tenant en el tramo de identidad; esta prueba sintética no define todavía ese vínculo.
- La prueba real desde una cuenta Pro 100/Claude requiere autorización y cuenta del cliente; hasta entonces OBI-020 no se
  marca completo y la compatibilidad sigue documentada como no verificada.
