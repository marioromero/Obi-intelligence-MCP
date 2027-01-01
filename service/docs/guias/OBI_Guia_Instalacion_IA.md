# OBI Intelligence MCP — guía de integración asistida por IA

**Edición 1.0 · 2027-01-01 · Instalación individual por organización.** Referencia funcional: [OBI-080 aceptado](../handoffs/OBI-080.md), decisión D21 y producto analítico v2. SHA de producto validado en operación: `37ba52694f882996de208725bf3ef6822c17e743`. Antes de instalar, comprobar si existe una versión aprobada posterior y fijar el SHA exacto con su evidencia (no desplegar un main móvil). [Guía de usuario PDF](OBI_Guia_Usuario.pdf).

## 0. Instrucción para la IA instaladora

Actúa como responsable técnico integral de **una nueva instalación** de OBI. Lee este archivo, [context-v2.md](../context-v2.md), [seguridad](../../../docs/specs/SECURITY.md) y solo los fragmentos necesarios de [despliegue](../../deploy/README.md). El resultado es ChatGPT (u otro cliente MCP compatible) conectado a la fuente real, capaz de formular SELECT dinámicos y responder preguntas de negocio con tablas, gráficos, análisis y proyecciones; el asistente realiza la interpretación y la presentación. No crear un chatbot, front, reportes fijos, SaaS central, ni una API de IA adicional.

- Trabaja con los accesos que autorice el propietario (Git, terminal/SSH, acceso cPanel y lectura de metadatos). Si dispones de ellos, ejecuta los pasos; no conviertas la guía en una lista de comandos que el usuario deba copiar sin necesidad. Si no hay acceso operativo, entrega **una sola acción concreta** a la vez, y comprueba su resultado. No supongas acceso remoto por tener GitHub o MCP.
- Solicita en un único bloque, solo lo que falte: organización y dominio HTTPS de OBI; servidor/ruta pública y acceso operativo; repositorios/ramas del sistema de negocio o documentación equivalente; instancia y esquemas autorizados, transporte local/remoto; cuenta de IA que se usará; persona que valida las reglas de negocio. Acordar la autorización del entorno, lectura de datos reales, alcance de negocio y activación del SHA antes de operar. Los secretos se ingresan únicamente en el entorno privado por su titular (no adjuntar .env al chat, no copiar contraseñas a Git).
- Recupera el estado real: nueva instalación, actualización, o alta de un contexto ya existente. No repitas un alta ni desconectes cuentas funcionales. Este archivo no despacha tareas del harness ni pide modificar el producto. Si falta una capacidad real, comprueba el código/versiones antes de proponer cambios; escala solo si es imprescindible. El flujo de desarrollo de producto está en [AGENTS.md](../../../AGENTS.md).
- Defaults: cPanel compartido compatible, una organización, una identidad OAuth, una fuente MariaDB (varios esquemas de la misma instancia), dos herramientas MCP. El sistema de negocio puede alojarse aquí o en otro servidor. El precedente probado es ChatGPT Pro 100; otros clientes/planes se comprueban por disponibilidad de MCP remoto y OAuth público PKCE estático. No asumir PostgreSQL, SQL Server u otros motores implantados.
- **No repetir:** piloto sintético, dos empresas de prueba, usuario de prueba extra, Podman/Docker, servidor nuevo, Node/npm, instalaciones de OpenCode, soporte con permisos administrativos por columna, auditorías del harness/CI en el cPanel, ni creación de vistas por rutina. Estos solo tienen sentido ante una necesidad técnica demostrada. La instalación reutiliza el producto ya probado.

## 1. Preparar el servidor y el release

1. Contar con subdominio/dominio dedicado (reutilizar el existente de OBI si corresponde), HTTPS válido y raíz pública exclusiva de OBI. No cambiar el CRM ni sus dominios. Confirmar rutas, PHP CLI **y web** 8.3 compatible con Composer lock, PDO MySQL/mysqlnd, PDO SQLite/sqlite3, OpenSSL, mbstring, ctype, fileinfo, JSON, y requisitos restantes del lock. Composer 2, Git o un artefacto del SHA. Python 3 facilita las operaciones locales, no es requisito del runtime. Comprobar espacio, permisos, conexión MariaDB y raíz web privada. No exigir aislamiento de UID nuevo: en hosting compartido, aplicaciones del mismo titular pueden acceder a archivos de ese titular.
2. Usar el procedimiento de release de [deploy/README.md](../../deploy/README.md#1-construir-un-release-nuevo-separado) **solo como receta de directorios, Composer, storage y front controller**. No copiar su modo demo/piloto. Ejemplo de layout: `~/apps/obi-mcp/releases/<sha>/service`, `~/apps/obi-mcp/shared` (config, SQLite, claves, storage), `~/apps/obi-mcp/current` (symlink), `~/apps/obi-mcp/reader` (credencial y catálogo, real y privado), y raíz web separada. Usar rutas absolutas reales, no nombres del caso Traro. No alojar el proyecto completo dentro del document root.
3. Desde checkout autorizado, verificar origen, SHA y evidencia CI; provisionar un directorio vacío. Ejemplo, adaptando variables a rutas validadas y sin sobrescribir nada:

   ```sh
   umask 077
   # Desde el checkout; SHA fijado y aprobado previamente.
   ROOT="$HOME/apps/obi-mcp"
   SHA="<sha-aprobado>"
   RELEASE="$ROOT/releases/$SHA"
   install -d -m 700 "$ROOT/releases"
   mkdir -m 700 "$RELEASE"
   git archive "$SHA" service | tar -x -C "$RELEASE"
   composer --working-dir="$RELEASE/service" install --no-dev --prefer-dist --no-interaction --optimize-autoloader
   composer --working-dir="$RELEASE/service" check-platform-reqs --no-dev
   ```

   Preparar los directorios de storage requeridos por Laravel, persistentes y privados, y vincular .env y storage según la receta. Mantener `bootstrap/cache` escribible y privado. Generar una APP_KEY aleatoria solo en instalación nueva (32 bytes, formato base64:), nunca imprimirla. Guardar .env, SQLite, claves y archivos privados con 0600; directorios privados 0700. No regenerar claves ni bases de control existentes.

## 2. Preparar OAuth propio y la configuración

**Importante:** aunque esté prestando servicio real, esta versión requiere `APP_ENV=staging`, `APP_DEBUG=false`. Usar `production` desactiva OAuth y el perfil. Esto no constituye el modo piloto: desactivar demo, bearer de staging y retail. A continuación, plantilla mínima de variables no secretas para el perfil final (sustituir todas las rutas, esquemas y nombres; añadir APP_KEY localmente, no copiar claves):

```dotenv
APP_NAME="OBI Intelligence"
APP_ENV=staging
APP_DEBUG=false
APP_URL=https://obi.empresa.example
LOG_CHANNEL=single
LOG_LEVEL=warning
CACHE_STORE=file
SESSION_DRIVER=file
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
FILESYSTEM_DISK=local
BCRYPT_ROUNDS=12
OBI_OAUTH_ENABLED=true
OBI_OAUTH_ISSUER=https://obi.empresa.example
OBI_OAUTH_CLIENT_NAME="OBI Intelligence"
OBI_OAUTH_KEYS_PATH=/ruta/privada/shared/oauth
OBI_CONTROL_DATABASE=/ruta/privada/shared/control.sqlite
OBI_DEMO_ENABLED=false
OBI_STAGING_ENABLED=false
OBI_INSTALL_PROFILE=analytics-mariadb-v2
OBI_DB_GRANT_MODE=schema
OBI_CONTEXT_DIRECTORY=/ruta/privada/reader
OBI_CONTEXT_WEB_ROOTS=/ruta/publica1:/ruta/publica2
OBI_DB_MODE=socket
OBI_DB_SOCKET=/ruta/real/mysql.sock
OBI_DB_ACCOUNT_HOST=localhost
OBI_DB_SCHEMA=esquema_inicial
OBI_DB_USER=lector_dedicado
OBI_DB_COLUMNS_FILE=columns.json
OBI_PAGE_ROWS=500
OBI_PAGE_BYTES=262144
OBI_QUERY_SECONDS=5
```

Todas las raíces web reales deben existir y estar declaradas, sin solaparse con el directorio de contexto; este último no puede ser enlace. Quitar variables `OBI_RETAIL_*`, hashes de staging, perfiles/endpoints manuales incompatibles, `OBI_DB_COLUMNS` cuando se usa archivo y `OBI_READER_PRINCIPAL` si es alta nueva. No configurar DB_* genéricas con credenciales empresariales. Para JSON físicos LONGTEXT verificado, usar `OBI_DB_JSON_COLUMNS` con lista JSON de referencias calificadas exactas, solo si aplica.

1. Crear SQLite de control privada y directorio de claves fuera de web. En service, una vez listo el .env y storage:

   ```sh
   php artisan config:clear
   php artisan passport:keys --length=4096
   # Aplicar 0600 a las dos claves y comprobar propietario y ruta.
   php artisan obi:control-migrate
   php artisan obi:oauth-user --email="<correo-autorizado>" --name="OBI Intelligence"
   # Contraseña >=16 caracteres y confirmación en prompts ocultos.
   ```

   El nombre interno del comando/salida dice «pilot», pero es también el mecanismo de identidad de la versión actual. Crear **un único usuario activo**. No ejecutar `php artisan migrate` genérico ni migraciones sobre el CRM. No ejecutar `obi:retail-init`.

2. Obtener el callback OAuth exacto de la interfaz de creación de complemento del cliente de IA. Cuando requiera detección web previa, activar primero el release autorizado con OAuth listo, **sin fuente real activa**, y comprobar los endpoints de §5. No desactivar autenticación. Registrar el cliente público:

   ```sh
   php artisan obi:oauth-client --redirect-uri="<callback HTTPS exacto>"
   ```

   Registrar en el cliente el Client ID devuelto; no hay client secret. Opcionalmente conservar el callback en `OBI_OAUTH_REDIRECT_URI` del .env privado. Si ya existe cliente para ese callback, reutilizarlo. No crear otro por rutina. El proceso puede completarse después del alta de la fuente; no es necesario autenticar en ChatGPT antes de instalarla.

## 3. Descubrir datos y preparar el lector (solo lectura autorizada)

**Usar la cuenta de lectura dedicada, nunca las credenciales de escritura del CRM.** La IA debe estudiar el sistema de negocio completo en el alcance acordado: código, modelos, controladores, migraciones, documentación, consultas de pantallas/reportes y metadata física. No asumir que todas las empresas tienen ventas ni que un conjunto de vistas es todo el modelo.

1. Con acceso autorizado, reconocer instancia, esquema(s), versión y transporte, inventariar tablas y vistas físicas (columnas, tipos, índices, PK/FK, dependencias, definiciones y lógica de vistas, granularidad, relaciones). Priorizar las vistas existentes cuando sean fiables, sin excluir tablas base, catálogos, historiales y demás módulos relevantes. Usar metadatos y, solo cuando sea necesario y autorizado, agregados de conciliación. Si falta acceso a definiciones, solicitar una exportación privada de estructura o el fragmento de código correspondiente, no una copia de producción ni soporte de infraestructura por defecto.
2. Determinar alcance de datos con el responsable de negocio. Construir en privado `columns.json` en el orden físico verificado, ejemplo **ficticio**: `{"empresa.expedientes":["id","fecha","estado"],"empresa.v_historial":["id","expediente_id","fecha"]}`. Incluir campos empresariales autorizados; no anonimizar ni agregar por sistema. Excluir contraseñas/hashes, tokens, claves, secretos administrativos y revisar campos compuestos y vistas. La autorización es por fuente y mapa físico; un texto del catálogo no otorga permisos. No subir catálogo, nombres físicos privados, filas ni credenciales al repositorio de OBI.
3. Crear **un lector nuevo** en las herramientas de bases de datos del cPanel y agregarlo a cada esquema representado en el mapa, marcando únicamente **SELECT**. D21 admite SELECT por esquema (`OBI_DB_GRANT_MODE=schema`) para evitar solicitar SQL administrativo al proveedor. Contraseña aleatoria de 32 bytes en 64 hex minúsculos; colocar el mismo valor en la cuenta MariaDB y en `reader.json` como cadena JSON de 64 caracteres entre comillas, modo 0600, sin imprimirla. Que el titular la ingrese en privado o que el instalador opere mediante mecanismo seguro. No usar `columns` salvo que exista necesidad real de permisos granulares; es el modo predeterminado si no se configura schema.
4. Verificar identidad efectiva `CURRENT_USER()`, grants exactos, roles, PUBLIC, bases accesibles y origen de la cuenta. Solo USAGE y SELECT sobre **todos y solo** los esquemas del mapa (los guiones bajos de esquemas deben aparecer escapados como `\_` en SHOW GRANTS, no como patrones amplios). No grant option ni permisos de escritura/globales. En modo schema la cuenta físicamente puede leer todas las columnas del esquema, incluso futuras; OBI limita las consultas y el contexto al mapa aprobado. Si cPanel no concede permisos exactos o la política exige permisos granulares, recién allí buscar intervención del administrador. No cambiar grants de la cuenta del CRM.
5. Transporte: local por socket real, o `OBI_DB_MODE=loopback`, `OBI_DB_HOST=127.0.0.1`, `OBI_DB_PORT=3306` (ajustar al servidor). Remoto: `OBI_DB_MODE=tls_verify_identity`, DNS del certificado, puerto, CA verificada `ca.pem` privada 0600 en el directorio de contexto, cuenta REQUIRE SSL, mysqlnd, red autorizada desde el MCP. `OBI_DB_ACCOUNT_HOST` es el host efectivo de la cuenta, no el destino. No reducir TLS ni abrir MariaDB al mundo por comodidad. Si hay varios servidores, configurar instalaciones independientes según necesidad y combinar resultados compatibles en la IA, no JOIN a través de servidores.

## 4. Registrar fuente y convertir estructura en conocimiento de negocio

En instalación nueva debe existir un único usuario OAuth activo y registro de fuentes/tenants/principales/membresías vacío. Si ya existe un principal del piloto previamente autorizado, resolver su UUID en el registro privado y usar `OBI_READER_PRINCIPAL` solo al migrar la instalación (no confundir con correo, Client ID, user ID o source ID). Si existe ya una fuente installation, no repetir el alta ni borrar historial; revisar actualización de contexto.

```sh
php artisan config:clear
php artisan obi:install-source               # conservar UUID FUENTE devuelto
php artisan obi:structure "$FUENTE" es-CL CLP America/Santiago
# Adaptar idioma, moneda y zona al cliente; devuelve nombre candidate-<UUID>.json.
```

- El candidato estructural está en el directorio privado, no contiene filas. El exportador verifica lo seleccionado. Completar **ese formato**, respetando [context-v2.md](../context-v2.md) y campos de [context-v1.md](../context-v1.md#formato); el v2 amplía tipos, tamaños y temas. No inventar tabla/columna ni cambiar physical_type. Conservar las claves cuando estén demostradas (null si no); relaciones y cardinalidades reales/unknown, estados (códigos almacenados, no etiquetas supuestas), fechas y zonas, métricas y universos, filtros de bajas/test/cierre solo según semántica, moneda/unidades, duplicación por joins, fuentes históricas, limitaciones. Añadir topics con entities, synonyms, body, ejemplos SQL válidos y reglas que permitan responder preguntas libres, no una lista de informes rígidos. Marcar lo no comprobado; preguntar al propietario únicamente ambigüedades que cambien el resultado.
- Comparar con código, metadata, definiciones de vistas y valores agregados cuando autorizado. El exportador **no demuestra** índices, cardinalidad, contenido ni lógica de vistas. Conciliar ejemplos y totales con una referencia independiente. No fabricar tablas ni vistas para satisfacer al modelo; solo proponer una vista/índice adicional si falta capacidad o rendimiento y OWNER autoriza el cambio.
- Guardar el candidato revisado con nombre simple .json, permisos 0600 y mantener huella SHA-256 privada. Aplicar:

```sh
php artisan obi:context import "$FUENTE"     # ingresar nombre de archivo en prompt oculto; guardar VERSION
php artisan obi:context review "$VERSION"    # comparar resumen/huella exacta
php artisan obi:context approve "$VERSION"
php artisan obi:context activate "$VERSION"
php artisan config:cache
```

Aprobar solo tras revisar alcance y reglas reales. El contexto activo dura 90 días. Un cambio de mapa, credencial, CA o perfil requiere revisar y activar nueva versión. No guardar el catálogo de la empresa en Git. El código de producto es reusado sin adaptaciones por empresa.

## 5. Publicar y conectar

- Con autorización de entorno/SHA, realizar copia privada de configuración, control SQLite consistente, claves, contexto y estado actual (si existe), y prever rollback. Preparar `current` hacia el release, apuntar la raíz del dominio únicamente a public; en cPanel de raíz fija, renderizar [index.php.template](../../deploy/cpanel/index.php.template) con la ruta privada `current`, fusionar [htaccess-obi.conf](../../deploy/cpanel/htaccess-obi.conf) conservando handlers, ACME y reglas válidas. No copiar toda la app a web, ni sobrescribir archivos ajenos. Ver receta §5 de [deploy/README.md](../../deploy/README.md). Para nuevo root vacío, preservar lo que realmente exista; no fabricar cgi-bin ni .well-known como requisito.
- Comprobar HTTPS válido sin `-k`, enrutamiento y respuesta de PHP web:

```sh
BASE="https://obi.empresa.example"
curl -fsS "$BASE/health"
curl -fsS "$BASE/.well-known/oauth-protected-resource/mcp"
curl -fsS "$BASE/.well-known/oauth-authorization-server"
curl -sS -o /dev/null -w 'mcp=%{http_code}\n' -X POST \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}' "$BASE/mcp"
```

Esperar health ok, metadata con resource `$BASE/mcp`, issuer `$BASE`, mcp:use, code + S256, token auth none, y 401 sin sesión. Revisar challenge WWW-Authenticate; rutas privadas (p. ej. /.env, /composer.json, /storage/logs/laravel.log) nunca devuelven su contenido, comprobar solo estado/tamaño sin descargar secretos. No activar demo ni exponer phpinfo para diagnosticar.

- En cuenta IA del empresario que admita MCP remoto personalizado: Configuración → Complementos/Apps → crear servidor MCP personalizado (los nombres pueden variar; habilitar modo de desarrollador si la cuenta lo exige). Nombre «OBI Intelligence», descripción de análisis empresarial, URL `$BASE/mcp`, autenticación OAuth. Revisar configuración avanzada y copiar callback exacto al instalador (§2). Cliente OAuth definido por el usuario, ID registrado, sin secreto, método de token `none`, PKCE S256, scope `mcp:use` (predeterminado; base si lo exige el cliente). Usar detección automática; si no detecta, issuer `$BASE`, autorización `$BASE/oauth/authorize`, token `$BASE/oauth/token`, recurso `$BASE/mcp`. Registro dinámico no soportado: dejar registro vacío; no OIDC, CIMD ni secreto de cliente. Si el cliente exige capacidades no soportadas, informar bloqueo específico, no quitar OAuth.
- Crear complemento, iniciar sesión **en la página de OBI** con el usuario y contraseña creados en §2 (no contraseña de ChatGPT) y autorizar. En instalación preexistente, conservar la identidad y el complemento; actualizar herramientas una sola vez tras cambio de firma y abrir chat nuevo. No desconectar ni crear cuentas extra por defecto.
- Confirmar que el catálogo real contiene `get_business_context` y `execute_query`, no solo `demo_snapshot`. Si no aparece, verificar perfil y contexto, refrescar una vez y probar en chat nuevo. No declarar listo hasta observar consultas reales autorizadas.

## 6. Aceptación útil, no ritual

Pedir al propietario 3–5 preguntas reales representativas del negocio, sin SQL precargado. Por ejemplo: total de expedientes del mes por estado (si esa entidad existe); distribución de tiempos entre etapas; serie mensual y gráfico; detalle de una categoría y contraste de total (adaptar a la empresa). Una pregunta con relación uno-a-muchos o historial, una que combine datos y otra de tendencia. Comparar con una fuente de referencia del mismo universo/fecha; comprobar una negativa de SQL no permitido sin modificar el CRM. No usar muestras como totales. La IA descubre fuente y versión, lee entidades/temas relevantes, arma SQL, y presenta resultados.

- `get_business_context` sin parámetros lista fuentes; solicitar índices y detalle con source_id, context_version, entity o topic y section. Seguir offset/next_offset con la misma versión. Ante CONTEXT_STALE redescubrir.
- `execute_query` recibe source_id, context_version y sql. SELECT/CTE no recursivas, joins, agregados, ventanas y funciones admitidas por parser. No es SQL ilimitado: conservar nombres y tipos verificados; una sola operación concurrente por directorio, 5 s por sentencia, página inicial 500 filas/256 KiB (máx. 1000 filas/1 MiB). Seguir next_offset con page_offset, mismo SQL y versión, orden total con desempate único; resultados de llamadas independientes no congelan cambios posteriores. Contrastar recuento independiente, acotar/proyectar cuando sea necesario. No imponer límites globales artificiales, pero nunca saltar los guardas. Si SOURCE_UNAVAILABLE transitorio, ejecutar secuencial y reintentar de forma acotada. No prometer exactitud para reglas no registradas o proyecciones futuras.
- Registrar evidencia privada: versión de producto y catálogo, fecha, identidad autorizada, salud, resultado agregado de las pruebas y pendientes. Solo evidencia sanitizada si se registra en repositorio. Entregar «OPERATIVO» únicamente cuando acceso OAuth y preguntas reales tengan respuesta verificada. Si hay un bloqueo, identificar el primero y cómo resolverlo; no repetir todo el proceso.

## 7. Operación y cambios posteriores

| Situación | Acción mínima |
| --- | --- |
| Cambian reglas o columnas del CRM | Actualizar mapa/configuración si procede, exportar, completar, importar/revisar/aprobar/activar otra versión. Comprobar grants, vista y vínculos. No repetir instalación de fuente. |
| Pasan 90 días | Antes del vencimiento revisar vigencia, importar y activar versión nueva. Programar aviso previo. No rotar OAuth por esto. |
| Nueva versión OBI aprobada | Instalar lock en release separado, preservar .env/storage/SQLite/claves, revisar migraciones de control, respaldar, cambiar current con autorización, validar salud y pregunta real. Refresh solo si cambia catálogo de herramientas. |
| Token revocado / sesión vencida | Reconectar el mismo complemento si corresponde. Para retirar acceso `php artisan obi:oauth-revoke --email="<correo>"`; para retirar contexto `php artisan obi:context revoke "$VERSION"`. |
| Error de permisos, contexto obsoleto o discrepancia | Diagnosticar grants, perfil, transporte, estructura y fecha; corregir en privado; si cambió contexto, activar otra versión. No relajar seguridad. |
| Rollback | Cerrar acceso al candidato; restaurar release, configuración y DB de control/OAuth consistentes sin reactivar tokens revocados; verificar endpoints y acceso. La revocación de contexto no reactiva automáticamente versiones antiguas. No restaurar ni modificar el CRM. |

**Listo =** servicio independiente, fuente de lectura autorizada, catálogo privado vigente, OAuth conectado, dos herramientas visibles, preguntas naturales contrastadas, y mantenimiento acordado. Sin infraestructura nueva salvo limitación real; sin centralizar datos. La instalación no convierte la cuenta IA en un administrador del CRM. Los resultados enviados a la IA se procesan por su proveedor; el cliente debe autorizar ese tratamiento y revisar sus ajustes de privacidad.

Referencias: [configuración de instalación](../../config/installation.php), [contexto v2](../context-v2.md), [procedimiento web](../../deploy/README.md), [operaciones](../../../docs/specs/OPERATIONS.md), [seguridad D20/D21](../../../docs/specs/SECURITY.md), [guía de usuario](OBI_Guia_Usuario.pdf). Esta guía documenta el producto aceptado, no acredita que otra instalación ya se haya probado.
