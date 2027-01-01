# Arquitectura OBI
Status: stack elegido en OBI-000; dependencias exactas y web pendientes de validación OBI-010/020.

## Principios
Modular monolito headless. Dos herramientas de negocio, un servicio de políticas y consultas. Agnóstico de cliente IA y del CRM. Un adaptador por motor y por transporte, no abstracción universal SQL: se anuncia dialecto, versión/capacidades, y cada driver interpreta y valida su propio dialecto. Sin dependencia de Vue, SDK de modelos, API LLM, cron de análisis, contenedores obligatorios, daemon permanente o Redis salvo necesidad demostrada.

## Runtime
PHP 8.3.38 CLI, Composer 2.8.10 observados por OWNER. Laravel 13.x y laravel/mcp seleccionados; fijar versiones resueltas con composer.lock. App bajo service/, document root futuro service/public; sin Node ni frontend. OAuth/Passport se valida en el tramo de identidad, no en scaffold. Python/Node solo si el hosting soporta ejecución web, dependencias y procesos sin artificios; no instalar ni seleccionar definitivamente por memoria de otro proyecto. Confirmar document root, TLS, routing, acceso saliente MariaDB, tiempo máximo, upload/request caps, extensiones, proxy/SSE/streamable HTTP. Preferir respuestas HTTP JSON sin streaming prolongado si protocolo y cliente lo soportan; comprobar handshake, OAuth discovery y llamadas reales. Usar el protocolo MCP mantenido. Para el dialecto analítico validar una gramática positiva con ámbitos anidados y reconstruir únicamente operaciones autorizadas. Registrar versiones exactas, lockfile y gates tras preflight. El harness usa Python 3.11+ fuera del runtime del producto.
## Capas
- Transportes: MCP remoto (Streamable HTTP) y REST HTTPS de respaldo, interfaces versionadas. Adaptador Sites del cliente opcional, llama REST; no contiene negocio, ni DB credentials, ni acceso directo a MariaDB.
- Auth y tenant resolver: identidad verificada, membresía, fuentes permitidas y capacidades. El cliente nunca elige libremente la identidad/tenant.
- Application: get_business_context y execute_query invocan autorización, catálogo y política SQL; DTO/errores consistentes. Única implementación de reglas.
- Data sources: interfaz enumerar metadatos autorizados, dialecto, validar capacidad, ejecutar solo lectura con timeout y límites, devolver tipos/filas. MariaDB primero, MySQL/PostgreSQL/SQL Server post-MVP; no escribir adaptadores vacíos ni prometer compatibilidad.
- Control plane: registro de tenants, membresías, fuentes, contexto versionado, referencias a secretos, límites y auditoría; independiente de las tablas empresariales. Selección de almacenamiento interno (persistente, mínimo privilegio) pendiente. Config. privada fuera de public_html y de Git. Cifrado con clave separada. No almacenar resultados de consultas.
## Límites de producto
Mantener el core agnóstico a clientes; dialectos explícitos, autenticación estándar y formatos transportables. Una consulta = una fuente. Para cruces entre fuentes el asistente combina resultados agregados, sin federación SQL MVP. Se puede separar infraestructura más adelante, no ahora.
## Referencias
- Laravel MCP: https://laravel.com/docs/13.x/mcp
- Laravel 13 requisitos y soporte: https://laravel.com/docs/13.x/deployment y https://laravel.com/docs/13.x/releases
- OpenAI: https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt
- OpenAI Sites bridge: https://learn.chatgpt.com/docs/extend/mcp
- Claude remote MCP: https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp
- MCP: https://modelcontextprotocol.io/specification
- MariaDB GRANT: https://mariadb.com/docs/server/reference/sql-statements/account-management-sql-statements/grant
Versiones, dependencias, formatos y comandos reales se cierran en setup y quedan anotados acá.

## Portabilidad de instalación y fuentes (D12)
OBI se instala en cualquier hosting que satisfaga el runtime PHP/Laravel, HTTPS y conectividad requeridos; cPanel es un destino inicial, no una dependencia del núcleo. OBI y CRM pueden estar en un mismo host, hosts diferentes, redes privadas o en infraestructura del cliente. El driver admite destino local por socket/loopback cuando la fuente registrada lo autoriza, y destino remoto TCP/TLS (o red privada/túnel administrado externamente) cuando el operador verifica conectividad y restricciones. No asumir localhost, prefijos cPanel, rutas, dominio, IP ni credencial fija. La localización física y el proveedor del CRM son transparentes al asistente; la selección de fuente depende del tenant autenticado. No se obliga a instalar un agente dentro del CRM. Si la fuente no es accesible de forma segura, bloquear y configurar red autorizada; nunca abrir MariaDB globalmente ni hacer el host elegible mediante chat. Un despliegue puede servir varias empresas y cada empresa puede registrar varias fuentes en diversos servidores. Configuración de infraestructura por instancia/fuente, fuera de código y versionado; guía de instalación portable y preflight por ambiente.

## Frontera de instalación
Cada instalación es autónoma incluso si el distribuidor deja de estar disponible. El registro, OAuth, las claves, las reglas semánticas, las fuentes y la auditoría son locales a esa instalación. No se replican en un servicio central ni se envía telemetría empresarial. Solo el cliente de IA elegido recibe contexto y resultados autorizados. El identificador interno de organización permite una segunda empresa sin obligar a crearla. Nunca se comparte un token entre instalaciones. La sede del servicio es independiente del destino de la fuente.

## D20 · Fuente y catálogo

Una fuente puede abarcar tablas base y vistas de múltiples esquemas de un servidor en la misma conexión. Usar nombres calificados y comprobar los permisos por objeto y columna. Para servidores distintos se seleccionan las fuentes autorizadas por separado y el cliente combina resultados compatibles. No inventar un JOIN remoto. El catálogo privado recoge tipos físicos, dominios, cardinalidad, grano, temporalidad, unidades, sinónimos, procedimientos y ejemplos versionados. Distinguir observaciones, inferencias y referencias pendientes. No replicar el CRM ni crear vistas o índices por defecto.
