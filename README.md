# OBI Intelligence MCP

Puente de inteligencia empresarial multiempresa, independiente del CRM y de los asistentes de IA. ChatGPT/Claude generan SQL y elaboran las respuestas; OBI proporciona contexto de negocio y ejecuta exclusivamente consultas de lectura autorizadas.

**OBI Harness 1.0.0**: perfil headless, derivado de los mecanismos de continuidad del Harness Híbrido 3.1.0, sin su infraestructura de frontend. No contiene todavía código de producto.

## Empezar
1. Abre la carpeta de desarrollo permanente en el cPanel, con OpenCode.
2. Lee [START-HERE.md](START-HERE.md), luego escribe OK en OpenCode.
3. La primera acción es un diagnóstico sin modificaciones. No instalar paquetes ni conectar datos reales hasta la autorización específica.

`python3 tools/obi.py status` muestra la siguiente acción; `python3 tools/obi.py doctor` diagnostica el entorno sin leer secretos. El harness se prueba con `python3 -m unittest discover -s tests/harness -v`.

- [Producto](docs/specs/PRODUCT.md)
- [Arquitectura](docs/specs/ARCHITECTURE.md)
- [Contratos](docs/specs/CONTRACTS.md)
- [Seguridad](docs/specs/SECURITY.md)
- [Validación](docs/specs/ACCEPTANCE.md)
- [Operación remota](docs/specs/OPERATIONS.md)
- [Flujo OK](docs/harness/WORKFLOW.md)
- [Decisiones](docs/specs/DECISIONS.md)
