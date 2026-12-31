# Catálogo privado v1 · solo pruebas aisladas

El ejemplo completo es [workshop.json](../tests/Fixtures/workshop.json). No trasladar esquemas empresariales al repositorio. No hay introspección, consultas, conexión a fuentes ni nuevos transportes. Desde service/, ejecutar `vendor/bin/phpunit --filter ContextTest` para repetir el flujo con SQLite efímera, claves y tokens de prueba. No usar una instalación real.

## Formato

JSON UTF-8 de hasta 131072 bytes, profundidad de decodificación 16. Todos los campos mostrados en el ejemplo son obligatorios. Sin claves adicionales o duplicadas, muestras, registros, rutas, destinos, contraseñas, consultas ni fórmulas ejecutables.

- schema entero 1, dialect mariadb, language de dos letras minúsculas y región opcional en mayúsculas (es-CL), currency de tres mayúsculas y timezone de la lista PHP.
- tables contiene de 1 a 32 objetos. name debe figurar en la allowlist de la fuente. kind es table o view. label y definition indican nombre y significado. key identifica una columna no nula. columns contiene de 1 a 64 columnas con name, label, nullable booleano y type entre integer, decimal, string, boolean, date y datetime. Solo se autorizan para descripción las columnas explícitas revisadas por el operador. El registro actual no incluye una lista de permisos por columna independiente. No inferir columnas del texto.
- relationships enlaza from y to como tabla.columna, de igual tipo, hacia una clave declarada. Una relación por origen, many-to-one u one-to-one. Una relación inversa se interpreta desde el otro extremo.
- metrics contiene name único, definition, formula descriptiva y columns con 1 a 32 referencias distintas. states usa column, code y definition sin repetir el par columna y código. dates describe una vez cada column temporal con su definition. Hasta 64 entradas por colección en estos dos apartados.
- include, exclude, limitations y unverified son listas de hasta 32 textos únicos cada una. Dejar listas vacías cuando corresponda. Indicar incertidumbres en unverified. Lo omitido queda sin verificar. Los textos nunca otorgan acceso.
- Identificadores simples de hasta 64 caracteres, inicial alfabética minúscula, resto minúsculas ASCII, dígitos o guion bajo. Descripciones de hasta 512 bytes, letras, marcas, cifras, espacios, comas y porcentajes. Se rechazan términos sensibles y verbos SQL. Estos filtros pueden excluir texto legítimo y no detectan todo dato confidencial disfrazado de descripción. Se requiere revisión humana antes de importar y aprobar.

## Receta del operador en una copia desechable

1. Preparar OAuth de prueba según el relevo OBI-030. Aplicar allí las migraciones con `php artisan obi:control-migrate`. Usar la receta de registro de OBI-030 con una fuente ficticia activa cuya allowlist sea ["jobs","parts"]. Conservar su UUID. No usar staging.
2. Configurar OBI_CONTEXT_DIRECTORY como ruta absoluta canónica de un directorio 0700 de acceso exclusivo, fuera del repositorio y toda raíz web. Declarar todas las raíces web adicionales con OBI_CONTEXT_WEB_ROOTS separadas por el separador de rutas del sistema. No usar enlaces. Copiar allí el fixture como input.json con permisos 0600. No conceder escritura a terceros.
3. Ejecutar `php artisan obi:context import UUID_FUENTE`. En el prompt oculto ingresar solo input.json. Conservar el UUID de versión devuelto. El nombre admite letras ASCII, cifras, guion y guion bajo, hasta 80 caracteres antes de .json.
4. Revisar el archivo localmente y comparar su SHA-256 con `php artisan obi:context review UUID_VERSION`. Verificar fuente, columnas y definiciones antes de `php artisan obi:context approve UUID_VERSION`. Publicar con `php artisan obi:context activate UUID_VERSION`. Una activación reemplaza el contexto anterior de la fuente en la misma transacción. Cada versión dura 90 días desde la activación, en segundos UTC.
5. Ejecutar `php artisan obi:context revoke UUID_VERSION` para retirar borrador, aprobación o versión activa. No se restaura automáticamente una anterior. Importar de nuevo para corregir o renovar. Conservar los UUID en privado.

BusinessContext::read usa Section::All, Structure o Semantics. Sin ID solo admite All sin versión y lista fuentes visibles. Siempre conserva condiciones y advertencias al devolver un contexto. Límite de respuesta JSON de 128 KiB, sin truncamiento (CONTEXT_TOO_LARGE). assertCurrent requiere fuente y versión y vuelve a autorizar. FORBIDDEN precede a CONTEXT_STALE. No reutilizar el resultado como autorización futura para ejecutar SQL. Cualquier adaptador posterior deberá comprobar política, permisos, identidad y vigencia en el momento de uso.
