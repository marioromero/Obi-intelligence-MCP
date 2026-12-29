# Decisiones y límites
- D01 — Confirmado por OWNER en conversación: asistente de IA del cliente como interfaz, sin componente dentro del CRM.
- D02 — Confirmado: MCP multiempresa agnóstico a proveedor IA y motor en la medida útil; MariaDB primera implementación, extensiones futuras.
- D03 — Confirmado: ChatGPT genera SQL; dos herramientas genéricas; servidor media, valida, audita y devuelve datos. Sin escrituras empresariales.
- D04 — Confirmado: repositorio OBI separado, desarrollo remoto en sesión cPanel con OpenCode y guía de una acción por vez.
- D05 — Confirmado: harness ligero especializado headless, no copiar todo Harness Híbrido 3.1.0; preservar continuidad de OK, Git/PR, specs, pruebas, seguridad. Fuente de diseño: marioromero/harness-h-brido-1, main 5ea7ceecf077d9d1a4a8c6e75568d268208e6646 (3.1.0). Sin modificación de ese repositorio.
- D06 — Propuesta de ARCH: interfaz REST paralela para puente Sites y MCP directo; ambos mismo núcleo. Compatibilidad real Pro 100 no certificada. Probar temprano con cuenta del cliente, fixtures; no pedir cambio de plan por adelantado.
- D07 — Pendiente: runtime/framework y versiones, raíz canónica y configuración OpenCode verificadas en cPanel; preferencia PHP. No instalar todavía.
- D08 — Pendiente: métodos de autenticación/registro, almacenamiento de control, política exacta de límites/retención, permisos y esquema del piloto. La definición de negocio y autorización para datos reales requieren OWNER. No bloquear diagnóstico por esos temas.

- D09 — OBI-000: OWNER reportó SSH cPanel, clone limpio main 74eaf1163b9ebd20ecb88fc8ba0783e3a6f5bb33, origin/root correctos, gh autenticado y lectura repo verificada, PHP 8.3.38, Composer 2.8.10, PDO MySQL y módulos relevantes, Python 3.11.18, OpenCode 2.6.3 confirmado directamente. Evidencia propietaria, no inspección remota directa.
- D10 — ARCH decide PHP 8.3 + Laravel 13.x + Laravel MCP, sujeto a instalación y validación reales de los requisitos/extensiones en OBI-010. Laravel 13 soporta PHP 8.3 y tiene soporte de seguridad hasta marzo de 2028. App separada en service/, sin frontend ni API de modelos. No desplegar ni conectar datos reales. Si Composer detecta incompatibilidad, reportar, no forzar ni cambiar stack sin ARCH.
