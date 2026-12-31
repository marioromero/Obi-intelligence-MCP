# OBI Harness 1.0 — instrucciones permanentes
Proyecto headless independiente del CRM. No UI, chatbot, analítica propia ni dependencia obligatoria de un proveedor de IA. Lee START-HERE.md, .obi/state.json, .obi/roadmap.json y solo los contratos que correspondan a la tarea.

## OK
- OK significa ejecutar lo ya autorizado hasta un resultado verificable, un bloqueo real o una decisión material del OWNER; no repetir preguntas resueltas, no pedir otro OK para trabajo interno. Una pausa explícita prevalece.
- ARCH define y autoriza alcance, prueba, revisa candidato exacto y actualiza estado. OC es un rol de ejecución agnóstico a herramienta (GPT Pro/Codex/OpenCode en cuenta y entorno autorizados); ejecuta y entrega. OWNER valida decisiones de negocio, accesos sensibles, gasto y publicación real. No fingir independencia de identidades; ARCH revisa evidencia separadamente.
- Antes de implementar, validar identidad/repositorio/raíz de desarrollo, estado, alcance, base y gates. ONBOARDING permite diagnóstico y setup explícito, no trabajo funcional. Sin tarea aprobada no hay código de producto.
- Si existe entrega/PR pendiente, reconciliar ese candidato antes de nuevo trabajo; preservar cambios locales, no reset/clean/stash silencioso/force push. OC nunca hace auto-merge ni despliegue por un OK rutinario; solo ejecuta deploy con orden explícita ARCH/OWNER para SHA exacto y rollback. Una sola acción siguiente si se requiere OWNER.
- Consultar docs/harness/WORKFLOW.md para publicación, recuperación y evidencias. Entrega versionada en service/docs/handoffs/<ID>.md (dentro del alcance service/), PR referencia ese archivo; por chat solo una línea ENTREGADO/BLOQUEADO. Si no hay acceso o gates verificables, entregar relevo descargable y bloqueo, nunca simular resultados. No editar archivos del harness durante un paquete de producto. No introducir dependencias, módulos ni agentes innecesarios.
- Nunca leer, imprimir o enviar secretos a modelos, issues, Git, logs o chat. No acceder a BD de producción ni del cliente antes de autorización explícita y verificación de identidad/grants. Solo fixtures sintéticos en pruebas.
- Seguridad: identidad autenticada determina tenant y fuentes; solo lectura, AST fail-closed, allowlist incluidas subconsultas y funciones; límites y auditoría sin datos sensibles. No ejecutar SQL arbitrario en nombre de una IA.

## Mandato permanente del OWNER · OBI-060
GPT Pro asume ARCH y OC como fases separadas del mismo ejecutor. La dirección funcional valida objetivos. ARCH puede despachar, corregir y fusionar PR verificados sin otro OK, bajo docs/harness/WORKFLOW.md. No simular aprobación externa. El cambio de control va siempre separado del producto. El OWNER conserva decisiones de negocio, datos reales y autorización de despliegue por entorno y SHA.

## Instalación propia por cliente · D16
Cada organización opera OBI en su alojamiento, preferentemente cPanel. Una fuente basta. No centralizar identidades, configuración, contextos, auditoría ni resultados. Ámbitos internos adicionales opcionales con controles obligatorios. No convertir la topología de CI en requisito del cliente. Aplicar docs/specs/SECURITY.md y el procedimiento vigente. Un usuario Linux por dominio no es un gate del producto.
