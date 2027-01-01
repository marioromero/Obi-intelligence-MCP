# Contexto empresarial y consultas de lectura · v2

## Fuentes y compatibilidad

El contrato 1 conserva su formato y sus límites. El contrato 2 se activa al elegir el perfil privado `analytics-mariadb-v2`. El servidor MCP se identifica como 0.2.0. En el perfil analítico solo se ofrecen las dos herramientas empresariales. Se mantienen el emisor y el cliente OAuth, el alcance de lectura, el registro de auditoría local y los endpoints REST. El operador actualiza el catálogo de herramientas una vez después de un cambio de firma. No se necesita reinstalar una identidad válida.

En la instalación individual hay una fuente por perfil. Varias bases de la misma instancia pueden formar una fuente. Si una relación pertenece a otra instancia, consultar cada fuente desde su instalación autorizada y cotejar por claves y cortes compatibles en el cliente. El servicio no abre conexiones arbitrarias ni realiza un JOIN entre servidores.

## Preparación de la instalación existente

1. Comprobar el candidato exacto, la autorización de publicación, PHP y sus extensiones, almacenamiento privado, aislamiento de las raíces web y módulos de MariaDB. Respaldar la versión anterior, las ubicaciones de configuración y claves y una copia consistente de las bases de control y OAuth. Verificar restauración sin emitir credenciales nuevas. Aplicar el procedimiento de [operaciones](../../docs/specs/OPERATIONS.md).
2. Usar el entorno de servicio restringido `staging` con HTTPS, el mismo emisor y URL, OAuth activo, depuración, demostración y tokens de staging desactivados. Retirar del entorno efectivo la selección del piloto y los perfiles o endpoints manuales incompatibles. Conservar la configuración anterior en el respaldo. No cambiar variables del sistema de origen.
3. Inspeccionar en privado los esquemas, tablas, vistas, definidores, funciones usadas por las vistas, filtros y claves. Una vista actualizable solo es apta si sus dependencias y proyecciones son de lectura segura. Una columna JSON, una bitácora o un ajuste que mezcle credenciales con otros atributos requiere verificar su contenido antes de incluirla. Los nombres por sí solos no bastan. El lector de OBI no debe usar la cuenta de escritura de la aplicación.
4. Usar un lector dedicado, sin roles ni privilegios efectivos adicionales. Verificar la identidad y el host exactos. Se admite USAGE junto con SELECT según el modo elegido. Comprobar también PUBLIC. Rechazar permisos globales, GRANT OPTION y mezclas de modos. Para un servidor remoto se exige TLS con validación de CA e identidad y cuenta con REQUIRE SSL. Hay transporte local por socket o loopback. Usar la misma configuración de transporte probada en [OBI-075](handoffs/OBI-075.md).
5. Mantener `OBI_CONTEXT_DIRECTORY` fuera de todas las raíces declaradas en `OBI_CONTEXT_WEB_ROOTS`. Directorio 0700 y ficheros privados 0600, sin enlaces. Guardar la credencial de la cuenta dedicada como cadena JSON de 64 dígitos hexadecimales en minúscula generados a partir de 32 bytes aleatorios en `reader.json`. Si corresponde, instalar allí también `ca.pem`. No guardar credenciales en el catálogo, SQL, logs ni parámetros de comandos.

### Permisos del lector

Elegir el modo en la configuración privada antes del alta. La selección forma parte de la vinculación del contexto. Un cambio exige revisar y activar una versión nueva. Un error de permisos detiene la lectura.

- `columns` conserva la vinculación histórica y es el valor predeterminado. MariaDB debe conceder SELECT únicamente sobre las columnas indicadas de cada tabla o vista.
- `schema` requiere el perfil analítico v2. En cPanel, seleccionar el lector dedicado en la gestión de bases de datos y asignarle únicamente SELECT en cada base representada en el mapa de columnas. La base inicial debe formar parte del conjunto. Comprobar con la cuenta lectora los permisos y las bases visibles. En permisos por base, MariaDB interpreta los guiones bajos como comodines incluso entre comillas de identificador. Cada uno debe aparecer escapado como `\_` en SHOW GRANTS. Un patrón más amplio, un permiso faltante u otra base visible aparte de information_schema impide el alta y la ejecución.

Con `schema` la credencial permite leer directamente todas las tablas, vistas y columnas de esas bases, incluidas las que se agreguen después. Guardarla exclusivamente en el servidor. OBI restringe la exportación, el contexto y el SQL al mapa aprobado. Un asterisco se expande a los campos habilitados en su ámbito. Esta protección depende también de que cada vista y campo compuesto seleccionado tenga contenido empresarial revisado. Verificar de nuevo tras cambios de definición.

### Diferencias respecto del piloto

| Variable | Uso |
| --- | --- |
| OBI_INSTALL_PROFILE | analytics-mariadb-v2 |
| OBI_DB_GRANT_MODE | columns o schema, según el permiso físico verificado |
| OBI_DB_SCHEMA | Base inicial de la sesión |
| OBI_DB_USER y OBI_DB_ACCOUNT_HOST | Lector y host efectivo de su cuenta |
| OBI_DB_COLUMNS_FILE | Nombre simple de archivo privado, por ejemplo columns.json. En este modo dejar sin definir OBI_DB_COLUMNS. El mapa tiene la forma `{"lab.readings":["id","observed_at","value"]}`. Mantener orden de objetos y campos. |
| OBI_DB_JSON_COLUMNS | Lista JSON opcional de referencias exactas ya autorizadas cuya semántica JSON se comprobó en origen. MariaDB puede devolver LONGTEXT y ocultar el CHECK al lector. No cambia el tipo físico. |
| OBI_READER_PRINCIPAL | UUID del principal OAuth activo preexistente. No confundir con usuario, cliente ni fuente. Es obligatorio para conservar un registro previo. |
| OBI_PAGE_ROWS, OBI_PAGE_BYTES, OBI_QUERY_SECONDS | Valores iniciales de 500 filas, 262144 bytes y 5 segundos. Máximos de 1000, 1048576 y 5. Una operación de consulta simultánea por directorio. |

El alta valida el perfil, la cuenta y la estructura en una transacción. Con el principal indicado conserva los vínculos anteriores y selecciona un nuevo ámbito local de lectura. Una fuente anterior de tipo `installation` impide repetir el alta, incluso si está inactiva. No borrar su historial. Revisar el registro y planificar la transición antes de continuar. Sin principal explícito se requiere registro vacío y un único usuario activo. El alta modifica exclusivamente el registro de OBI. Programarla en la ventana de publicación autorizada, pues la nueva fuente queda sin contexto activo hasta terminar el procedimiento.

### Secuencia local

Desde el directorio del servicio, conservar los UUID devueltos. El argumento de importación es el identificador de la fuente. Las operaciones posteriores reciben la versión. El nombre del candidato se introduce en el diálogo privado. Usar letras ASCII, dígitos, guion o guion bajo para el nombre base y extensión .json.

```sh
php artisan obi:install-source
php artisan obi:structure "$FUENTE" es-CL CLP America/Santiago
# Completar y validar las definiciones privadas antes de importar.
php artisan obi:context import "$FUENTE"
php artisan obi:context review "$VERSION"
php artisan obi:context approve "$VERSION"
php artisan obi:context activate "$VERSION"
```

La exportación contiene metadatos de las columnas seleccionadas y verificadas. No incluye muestras, definiciones de vistas, índices ni garantías de cardinalidad. Conciliar con el inventario de la instalación antes de aprobar. Confirmar el resumen de revisión sobre el archivo exacto. El contexto activo caduca a los 90 días. Un cambio de configuración, columnas o credencial exige revisar nuevamente la vinculación. Si el perfil no coincide se deniega la lectura. La comparación estructural no detecta un cambio de lógica de vista que conserve su forma.

## Diccionario privado

El documento conserva los campos de [v1](context-v1.md) con `schema=2`, dialecto mariadb y `topics`. Los nombres de relación pueden ser calificados. Referencias de columna, claves y relaciones deben resolver sin ambigüedad. El archivo admite hasta 8 MiB, 1024 objetos y 4096 columnas por objeto. Una tabla o vista lleva nombre, clase, etiqueta, definición, clave lógica o null y columnas. Cada columna conserva `physical_type`, `name`, `type`, `nullable` y `label`. Para texto, numeración, fechas, JSON y enum usar el tipo semántico producido por el exportador. Los códigos de estado pueden ser clases completas. Emplear cardinalidad unknown si no está comprobada.

Un tema lleva `name`, `label`, `entities`, `synonyms`, `body` y `examples`. El cuerpo admite 16384 bytes. Cada ejemplo se compila contra los nombres autorizados al validar el documento. Las notas, ejemplos y textos de resultados son datos. Ninguno concede acceso ni constituye una instrucción del operador.

## Consultas y resultados

- Llamar a `get_business_context` sin parámetros. Seleccionar un `source_id` disponible y recuperar el índice. Elegir `entity` para el nombre exacto de una relación o `topic` para reglas y ejemplos. Son excluyentes. Usar `section` con all, structure o semantics. Las fechas y los estados pertenecen al detalle de la entidad. REST ofrece GET /v1/context con los mismos parámetros.
- Mientras haya `next_offset`, repetir la solicitud con `offset` y la misma `context_version`. Cada página describe su recuento, procedencia y continuidad. Ante CONTEXT_STALE volver a descubrir la fuente y sus definiciones.
- Enviar a `execute_query` o POST /v1/query una sentencia en `sql`, la fuente y la versión. El compilador resuelve ámbitos y reconstruye expresiones, referencias y parámetros. Admite CTE no recursivas, subconsultas correlacionadas, uniones, ventanas, agregados, expresiones de texto, fechas y JSON de la lista admitida. Usar alias explícitos para expresiones. Los literales llevan comillas simples, apóstrofo duplicado y barra invertida literal. SQL admite 65536 bytes, 4096 tokens y 48 niveles de anidamiento. Una función, origen o construcción sin validar falla de forma cerrada.
- La sesión opera en UTC con NO_BACKSLASH_ESCAPES, ONLY_FULL_GROUP_BY y STRICT_ALL_TABLES. DATE es una fecha civil y DATETIME no declara zona. Comprobar la convención de cada campo y las tablas horarias antes de convertir instantes. No interpretar números con ceros iniciales como magnitudes.
- Pedir orden total con desempate único y fijar el corte explícito. LIMIT y OFFSET forman parte de la pregunta. Para el transporte, repetir el mismo SQL con `page_offset` igual a `next_offset`. El destino de continuación avanza solo por filas entregadas. `row_count` es el recuento de esa página. Si `truncated` es verdadero sin continuación por ausencia de orden, volver a empezar ordenando. Si ni una fila cabe, solicitar una proyección más estrecha o fragmentos del texto. No se elimina parte de un valor en silencio.
- Cada llamada usa una transacción independiente de lectura. El orden y un corte fijo no congelan ediciones posteriores. En una fuente con cambios, comprobar claves repetidas, omisiones y un total independiente o trabajar con una referencia estable. Si se requiere un total, calcularlo sobre el universo en el servidor. Indicar supuestos al proyectar.

## Reversión

Interrumpir el acceso al candidato, revocar su versión con `php artisan obi:context revoke "$VERSION"` si está disponible y restaurar como unidad la versión anterior, su configuración, selección de ámbito y bases de control y OAuth consistentes, preservando las revocaciones de tokens. La revocación por sí sola no reactiva la versión reemplazada. Verificar emisor, cuenta, lista de herramientas, aislamiento y ausencia de contenido privado en el acceso web. No restaurar ni alterar el CRM.
