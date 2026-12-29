# Empezar con OK
Estado inicial: ONBOARDING. ARCH ya ha preparado el proyecto y la especificación preliminar; el runtime se elige tras observar el cPanel. No se ha creado la aplicación.

En el checkout permanente (propuesto ~/projects/obi-intelligence-mcp) abre OpenCode y escribe OK. La primera tarea OBI-000 es diagnóstico de solo lectura: confirma ruta, origin, rama, HEAD, estado limpio, versiones de Git/gh/Python/OpenCode, PHP/Composer y extensiones PDO, alternativas Node/npm, y autenticación gh sin mostrar credenciales. Ejecuta `python3 tools/obi.py doctor` y `python3 tools/obi.py status`. Si falta Python, informa el bloqueo; no instales nada. Si la raíz no coincide, preserva todo y detente. No uses datos reales ni pruebes accesos privados.

Reporta al ARCH únicamente valores sanitizados, limitaciones del hosting y recomendación PHP vs alternativa fundamentada. El diagnóstico no es habilitación automática de producto. ARCH revisa la evidencia, cierra decisiones y emite el primer paquete de setup.

En sesiones futuras, OK retoma la tarea viva indicada en .obi/state.json y el issue del paquete si existe. Si hay PR abierto, reconciliarlo antes de avanzar; no reinventar el plan. Respeta pausa explícita. Toda interacción debe terminar en una entrega verificable o una sola siguiente acción.
