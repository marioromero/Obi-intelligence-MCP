# OBI Intelligence MCP service

Headless Laravel 13 scaffold for OBI. No frontend, Vite, npm, LLM SDK, SQL access, database, or OAuth yet.

## Endpoints

- `GET /health` — minimal JSON health response (`{"status":"ok"}`).
- `POST /mcp` — MCP Streamable HTTP endpoint. In `local` and `testing` it exposes `demo_snapshot`.
- `GET /v1/demo` — REST JSON fixture using the same deterministic demo service as MCP.

Synthetic demo endpoints/tools are disabled outside `local`/`testing` (and can be disabled with `OBI_DEMO_ENABLED=false`).

## Development

```bash
composer install
composer --working-dir=service test
```

Use `php artisan serve --host=127.0.0.1 --port=8000` locally only. Do not expose the demo to the internet.
