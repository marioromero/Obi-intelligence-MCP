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

## Actualizar el staging existente · D17

Usar únicamente obi-mcp.trarocrm.cl con el front controller actual. No crear un sitio ni mantener el demo en paralelo. El propietario autorizó c443d81b1b40348b82b041f5ba51b4d57cb72aec y revisiones compatibles tras revisión del diff, alcance, pruebas y CI. Estas dos empresas son fixtures para comprobar aislamiento lógico. La instalación ordinaria de una organización puede tener una sola fuente.

1. Conservar la versión activa y registrar el destino de current. Respaldar en directorio privado 0700 la configuración, las reglas web y el controlador. Usar la API de respaldo SQLite y verificar integrity_check. Comprobar que el enlace de retorno resuelve al destino anterior. No publicar rutas privadas, llaves, identificadores de cliente, tokens ni contraseñas.
2. Preparar el release fuera de las raíces públicas con Composer desde el lock sin dependencias de desarrollo. Mantener staging, debug desactivado, sesiones cifradas en archivos privados, cookie Secure y HttpOnly de host con SameSite Lax, caché local y OAuth activo. Conservar emisor HTTPS, cliente PKCE, claves y control privado de OBI. Desactivar demo y autenticación heredada. Perfil retail-memory-v1 sin socket, lectores ni endpoints empresariales. Configurar directorio privado de contexto y todas las raíces públicas. Evitar logs de cuerpos y cabeceras sensibles.
3. Ensayar obi:control-migrate sobre copia antes de aplicarlo al control activo. Ejecutar obi:retail-init solo sobre el registro sintético vacío con las dos identidades esperadas. Para esta actualización se importaron del registro inicializado las dos fuentes, empresas, contextos y membresías en una transacción. Insertar las identidades con nuevos identificadores, resolver cada sujeto por correo exacto y usar el emisor actual. No reemplazar usuarios, clientes, sesiones o tokens. Comprobar integridad y claves foráneas. No repetir las altas ni la importación sobre el registro poblado.
4. Verificar HTTPS y archivos sensibles. Sustituir current atómicamente y comprobar salud, descubrimiento, S256, rechazo anónimo MCP y REST. Ante fallo de salud, autenticación o exposición, revertir de inmediato. Usar la cuenta vinculada por OAuth con consentimiento y alcance mcp:use. Actualizar herramientas en ChatGPT y ejecutar la matriz del relevo sin SQL sugerido. En pruebas de aislamiento automatizadas separar sesiones. Verificar límites, acceso cruzado, auditoría y revocación. Reservar la indisponibilidad y revocación para el entorno de prueba controlado.

## D18 · Conexión OAuth ya vinculada

Se conserva la misma aplicación y URL. No deducir el sujeto de Primary o Test1 ni reasignar tokens. Verificar el usuario original activo contra el respaldo privado anterior al piloto, el cliente y el emisor de OBI. Si la coincidencia no es única, detener la asignación. No imprimir identidades ni secretos.

En el registro privado crear un principal para ese sujeto y emisor y una única membresía reader para el tenant de Bruma. Usar obi:registry con entrada oculta o una transacción privada equivalente, sin reactivar registros revocados. Comprobar que hay una sola fuente activa en ese tenant y que es Bruma en memoria con contexto vigente. Activar la membresía y el principal. Guardar exclusivamente en la configuración privada del release el UUID del principal como OBI_RETAIL_BRUMA_PRINCIPAL y recargar la configuración. El UUID solo restringe la autorización. No es una credencial. Nunca aceptar la identidad en la solicitud. Si se revoca el enlace, desactivar la membresía del piloto y retirar la variable, sin revocar la cuenta original.

Comprobar tools/list del release y contrastar con las herramientas disponibles en ChatGPT. Probar con una conexión existente. La segunda empresa queda cubierta por la matriz automatizada. Solo renovar la sesión si la autenticación falla. Un catálogo antiguo requiere actualizar las herramientas del mismo conector.

## Reversión y retirada

En la carpeta privada de versiones de OBI, verificar que current sigue siendo el candidato y que .obi070-restore coincide con el destino respaldado. Ejecutar `mv -Tf .obi070-restore current` desde esa carpeta. Conservar HTTPS. Si las reglas web fallan, reponer la copia verificada de .htaccess y comprobar el transporte antes de aceptar tráfico. Verificar salud, descubrimiento, rechazo anónimo y funcionamiento del cliente anterior. La versión previa ignora las tablas añadidas. No sobrescribir el control vivo con una instantánea antigua que pueda restaurar permisos revocados. Para una recuperación excepcional detener escrituras, preservar el estado reciente y reconciliar revocaciones antes de restaurar.

Al retirar el perfil, revocar solo las dos identidades sintéticas mediante obi:oauth-revoke, cerrar sus sesiones, desactivar el perfil y comprobar la desaparición de las herramientas empresariales. Preservar el cliente OAuth compartido, su configuración y los datos históricos de control. No borrar el release activo ni sus dependencias privadas.
