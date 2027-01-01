# Producto OBI Intelligence MCP
Status: baseline de alcance; detalles técnicos pendientes de preflight/validación.

## Distribución
Cada cliente instala el servicio en su servidor o alojamiento. El cliente controla su origen HTTPS, identidades, llaves, catálogo y auditoría. No hay operador SaaS global. El flujo básico requiere una sola empresa y una fuente. Las empresas adicionales son ámbitos privados de esa misma organización.

## Objetivo
El empresario usa su asistente habitual para consultar su información empresarial vigente y pedir gráficos, informes, proyecciones y estrategias. OBI no genera SQL ni respuestas: ChatGPT/Claude entiende contexto, crea SQL, solicita resultados, interpreta y presenta. No se modifica el CRM ni se consume obligatoriamente una API de IA desde OBI. El primer contexto utiliza una aplicación Laravel y Alpine con una API modular y MariaDB. No se subirán esquemas ni datos específicos del cliente a este repo público.

## Requisitos
| ID | Requisito | Resultado verificable |
|---|---|---|
| R01 | Servicio headless autónomo, sin frontend, portable a cPanel compartido | Preflight y despliegue aislado verifican un endpoint de prueba, configuración y runtime reales. |
| R02 | Dos herramientas genéricas, transportes MCP y REST, mismo núcleo | Un asistente obtiene contexto y ejecuta SQL de prueba por ambos transportes, resultados equivalentes. |
| R03 | Identidad y membresía local. Multiempresa opcional | Dos tenants con mismos identificadores de fuente no pueden leer datos del otro; revocar bloquea nuevas consultas. |
| R04 | Fuentes remotas extensibles, primera implementación MariaDB | Configurar una conexión y poder añadir otra sin duplicar núcleo; cada SQL opera sobre una fuente autorizada en su dialecto. |
| R05 | Contexto semántico versionado | Catálogo autorizado devuelve significado, relaciones, métricas, unidades, fechas y advertencias, con versión. Importación de estructura asistida; aprobación humana de reglas críticas. |
| R06 | Ejecución SQL dinámica de solo lectura | Consultas de negocio variadas, joins/CTE/agregaciones admitidas dentro de política; prohibiciones, cuotas y límites probados. |
| R07 | Seguridad, privacidad y auditoría | Secretos separados y cifrados, autorización antes de conexión, logs sanitizados, límites y rechazos verificables. |
| R08 | Interoperabilidad con asistentes | Prueba real de ChatGPT Pro 100 (directa o Sites), Claude Free/Pro; capacidades documentadas vs probadas diferenciadas. |
| R09 | Operación sostenible | Reproducibilidad, health sin secretos, rollback, revocación, guía de onboarding y release explícito. |

## Usuario y operación
OWNER del servicio registra empresas, usuarios y fuentes autorizadas por CLI/config privada inicial (sin panel). Gerente se autentica desde su asistente, pide análisis, recibe resultados con origen, fecha de corte y límites; puede hacer preguntas sucesivas. Cada petición valida identidad, permisos y fuente. Si falta contexto retorna explicación; sin filas, informar vacío; si error/consulta inválida, código no sensible para reformular; nunca inventar datos.
MVP: una empresa con una fuente MariaDB y ampliación opcional a varios ámbitos aislados; no joins federados entre fuentes, no escritura sobre CRM, no copiar tablas completas, no panel, no informes preprogramados, no motor estadístico propio, no fine-tuning/RAG/LLM propio. Amplía drivers y proveedores solo con demanda real.
La interpretación estadística/estratégica y gráficos pertenecen al asistente; debe distinguir hechos, hipótesis y proyecciones. No pedir un reporte fijo por cada pregunta. La exactitud requiere contexto y validación de cifras piloto.

## Topologías soportadas (D12)
El servicio es independiente de la ubicación e infraestructura del CRM: misma máquina, servidor remoto del cliente u otro hosting, incluidas varias fuentes heterogéneas por empresa. El primer driver MariaDB soportará destinos locales y remotos autorizados. El dominio de OBI es configuración de despliegue, no dato de negocio ni requisito del núcleo. La fase piloto no equivale a una implementación exclusiva para TraroCRM.


## D20 · Analítica empresarial general

El empresario puede consultar cualquier entidad de negocio habilitada, pedir una ficha identificable, relacionar módulos, obtener listados completos por páginas o solicitar estadísticas. El asistente elige la unidad, genera el SQL y presenta resultados y estimaciones. El servicio entrega contexto y ejecuta consultas de lectura. Las tarjetas existentes sirven de contraste. Ninguna fija el universo del producto. La documentación y los ejemplos del piloto no imponen reglas al negocio real.
