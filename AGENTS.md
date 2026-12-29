# OBI Harness 1.0 — instrucciones permanentes
Proyecto headless independiente del CRM. No UI, chatbot, analítica propia ni dependencia obligatoria de un proveedor de IA. Lee START-HERE.md, .obi/state.json, .obi/roadmap.json y solo los contratos que correspondan a la tarea.

## OK
- OK significa ejecutar lo ya autorizado hasta un resultado verificable, un bloqueo real o una decisión material del OWNER; no repetir preguntas resueltas, no pedir otro OK para trabajo interno. Una pausa explícita prevalece.
- ARCH define y autoriza alcance, prueba, revisa candidato exacto y actualiza estado. OC ejecuta y entrega. OWNER valida decisiones de negocio, accesos sensibles, gasto y publicación real. No fingir independencia de identidades; ARCH revisa evidencia separadamente.
- Antes de implementar, validar identidad/repositorio/raíz de desarrollo, estado, alcance, base y gates. ONBOARDING permite diagnóstico y setup explícito, no trabajo funcional. Sin tarea aprobada no hay código de producto.
- Si existe entrega/PR pendiente, reconciliar ese candidato antes de nuevo trabajo; preservar cambios locales, no reset/clean/stash silencioso/force push. No auto-merge ni despliegue. Una sola acción siguiente si se requiere OWNER.
- Consultar docs/harness/WORKFLOW.md para publicación, recuperación y evidencias. No editar archivos del harness durante un paquete de producto. No introducir dependencias, módulos ni agentes innecesarios.
- Nunca leer, imprimir o enviar secretos a modelos, issues, Git, logs o chat. No acceder a BD de producción ni del cliente antes de autorización explícita y verificación de identidad/grants. Solo fixtures sintéticos en pruebas.
- Seguridad: identidad autenticada determina tenant y fuentes; solo lectura, AST fail-closed, allowlist incluidas subconsultas y funciones; límites y auditoría sin datos sensibles. No ejecutar SQL arbitrario en nombre de una IA.
