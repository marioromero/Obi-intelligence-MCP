# OBI Intelligence MCP

Puente de inteligencia empresarial multiempresa, independiente del CRM y de los asistentes de IA. ChatGPT/Claude generan SQL y elaboran las respuestas; OBI proporciona contexto de negocio y ejecuta exclusivamente consultas de lectura autorizadas.

**OBI Harness 1.0.0**: perfil headless, derivado de los mecanismos de continuidad del Harness Híbrido 3.1.0, sin su infraestructura de frontend. El servicio Laravel MCP está en `service/`; ver el estado actual del harness antes de operar.

## Empezar
1. Usa un checkout de desarrollo autorizado (cPanel o workspace Git aislado) y el ejecutor elegido: GPT Pro/Codex/OpenCode.
2. Lee [START-HERE.md](START-HERE.md) y la orden de ARCH; continúa con OK según estado.
3. Publica el relevo de producto en `service/docs/handoffs/<ID>.md` y el PR para revisión ARCH. No conectar datos reales ni desplegar hasta autorización específica.

`python3 tools/obi.py status` muestra la siguiente acción; `python3 tools/obi.py doctor` diagnostica el entorno sin leer secretos. El harness se prueba con `python3 -m unittest discover -s tests/harness -v`.

- [Producto](docs/specs/PRODUCT.md)
- [Arquitectura](docs/specs/ARCHITECTURE.md)
- [Contratos](docs/specs/CONTRACTS.md)
- [Seguridad](docs/specs/SECURITY.md)
- [Validación](docs/specs/ACCEPTANCE.md)
- [Operación remota](docs/specs/OPERATIONS.md)
- [Flujo OK](docs/harness/WORKFLOW.md)
- [Decisiones](docs/specs/DECISIONS.md)
