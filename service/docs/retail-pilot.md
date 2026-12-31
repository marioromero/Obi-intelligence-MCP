# OBI-070 · Diagnóstico de cPanel

## Diagnóstico CLI completado · conservar para reproducibilidad

El propietario ya entregó el resultado. No repetir para esta revisión. El bloque se ejecutó desde la terminal de cPanel según el reporte recibido. Compartir únicamente la línea JSON resultante. Si falla, indicar la etapa sin enviar rutas, credenciales, archivos de configuración ni mensajes completos. No hace checkout, instala paquetes, inicia servicios ni publica nada. Solo actualiza referencias Git, verifica y ejecuta el diagnóstico fijado por identificador de objeto.

```bash
(
  set -eo pipefail
  git fetch --quiet origin main
  probe=c10e925ae4c8213e5125ab941a81363f3f5c577d
  test "$(git rev-parse FETCH_HEAD:service/pilot/cpanel-check.php)" = "$probe"
  git cat-file blob "$probe" | php
)
```

El diagnóstico usa una base efímera de dos números, prueba la denegación de ATTACH y crea un directorio aleatorio 0700 en HOME para probar un bloqueo exclusivo. Lo retira al terminar. Solo si está disponible consulta mysql_version mediante [Variables/get_server_information de cPanel](https://api.docs.cpanel.net/specifications/cpanel.openapi/cpanel-server-information). El valor numérico es informativo. Null indica que no se obtuvo. Nunca lee archivos del demo o del CRM ni inicia sesión en MariaDB. Un resultado cli_ready positivo acredita únicamente requisitos CLI. web_isolation queda UNVERIFIED y deployment queda NOT_RUN.

## Decisión técnica

Para las dos librerías ficticias se usa retail-memory-v1. Cada consulta abre SQLite en memoria solo con la empresa autorizada, sin DSN, cuentas de base de datos, ficheros de ventas ni conexiones compartidas. Los datos de control OAuth, permisos y auditoría permanecen en otro SQLite privado. El guard común compila un subconjunto compatible, con restricciones adicionales de agrupación, máximo un JOIN, SUM de net_clp y COUNT. Hasta 24 × 24 pares, seis filas devueltas y 8192 bytes por objeto de consulta. Se comprueba el tiempo al terminar, sin atribuir a SQLite la cancelación del motor MariaDB. El autorizador de SQLite solo permite lectura de las columnas previstas y funciones permitidas. La base se cierra por solicitud. No usar este adaptador con datos reales.

Dos bases MariaDB con dos lectores independientes son una alternativa para el futuro. Exigen versión efectiva, comprobación de permisos y separación del resto de bases. El cliente 11.4.14 no acredita la versión del servidor. El perfil antiguo retail-v1 exige una instancia dedicada y queda limitado al laboratorio anterior. Conservar MariaDB 11.8 en la CI existente permite contrastar resultados sin instalar nada en cPanel. Antes de conectar MariaDB verificar VERSION() desde una sesión exclusiva sintética, permisos efectivos, roles heredados, acceso cruzado denegado, cancelación y conexión segura según OBI-075. No reutilizar usuarios del CRM. No se ha demostrado necesidad de contratar infraestructura.

## Controles del operador antes de publicar

El propietario autorizó el piloto temporal retail-memory-v1 en cPanel compartido para c443d81b1b40348b82b041f5ba51b4d57cb72aec. Mantener cerrado el ingreso externo hasta completar los controles privados. La aprobación no acredita acceso operativo ni aislamiento. No utilizar APP_ENV=testing en web.

1. Confirmar PHP web compatible, extensiones, 64 bits y SQLite3 con setAuthorizer. Ejecutar validación de plataforma sobre el lock y copia privada sin dependencias de desarrollo. Comprobar estado de salud y rechazo anónimo del demo antes y después. No alterar su raíz, configuración, identidad, DNS ni cliente OAuth.
2. Verificar solo el perímetro de la instalación OBI. Compartir cuenta puede dar a otras aplicaciones del titular acceso a archivos privados si alguna es comprometida. No afirmar aislamiento de procesos. Confirmar origen y raíz propios, sin sobreescribir sitios ni compartir llaves o sesiones. Comprobar que configuración, control SQLite, repositorio y logs quedan fuera del document root. Usar sondas HTTPS sin cuerpo de respuesta para rutas sensibles y negar índices de directorio. Confirmar debug desactivado, redirección segura y ausencia de secretos en errores. Ante exposición, detener, cerrar acceso y corregir antes de reintentar. No se exige otro usuario de sistema ni una consulta al proveedor por defecto.
3. Tras autorización, instalar el SHA aprobado fuera de las raíces web, con ingreso aún cerrado. Publicar únicamente el front controller y recursos públicos mediante HTTPS exclusivo. Excluir tests, pilot, docs y herramientas administrativas. Usar APP_ENV=staging, APP_DEBUG=false, APP_KEY independiente, APP_URL igual a OBI_OAUTH_ISSUER, OBI_OAUTH_ENABLED=true y OBI_STAGING_ENABLED=false. Sin hashes legados. Sesiones cifradas Secure, HttpOnly, SameSite Lax, cookie solo para el host, caché y sesiones en archivos privados. No registrar cuerpos ni cabeceras sensibles. Limitar peticiones y frecuencia.
4. OBI_CONTROL_DATABASE nuevo 0600, OBI_OAUTH_KEYS_PATH y OBI_CONTEXT_DIRECTORY exclusivos 0700 fuera del proyecto y toda raíz pública, OBI_CONTEXT_WEB_ROOTS con todas las raíces. Dejar sin definir OBI_RETAIL_SOCKET, OBI_READER_PROFILES y OBI_ENDPOINTS_JSON. No ejecutar seed.php ni usar archivos de lectores. Ejecutar en service los comandos Artisan obi:control-migrate, passport:keys, obi:oauth-user para bruma@example.test y junco@example.test por separado con contraseñas ocultas y obi:oauth-client con redirección HTTPS exacta. Fijar OBI_RETAIL_PILOT=retail-memory-v1 y ejecutar obi:retail-init una vez. Exigir Retail pilot verified.
5. Comprobar con acceso restringido TLS, OAuth PKCE S256, consentimiento, scope, revocación, rechazo anónimo y de tokens del demo. Comprobar ambos transportes y cada identidad sin mezclar sesiones. Exigir fuente única, rechazo cruzado, escritura denegada, límites y auditoría. Solo después habilitar temporalmente el ingreso aprobado. Probar en ChatGPT Pro las preguntas del [relevo](handoffs/OBI-070.md) sin SQL ni respuestas sugeridas. Registrar solo evidencia sanitizada. Para indisponibilidad mantener ocupado el bloqueo privado de la instancia sintética, y al final revocar el contexto de prueba.

## Retirada

Al primer fallo o al concluir cerrar el ingreso, retirar OBI_RETAIL_PILOT, recargar configuración y verificar 404 y ausencia de herramientas empresariales. Revocar ambas identidades por obi:oauth-revoke, cerrar sesiones, retirar el cliente y comprobar rechazo de tokens. Desconectar el perfil temporal. Conservar solo evidencia sanitizada y retirar exclusivamente los archivos, control SQLite, llaves y configuración del piloto. Confirmar que el demo conserva su estado inicial. Sin cambios en CRM ni MariaDB.
