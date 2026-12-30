# OBI Intelligence MCP service

Headless Laravel 13 scaffold for OBI. No frontend, Vite, npm, LLM SDK, SQL access, database, or OAuth yet.

## Endpoints

- `GET /health` — public minimal JSON health response (`{"status":"ok"}`), no staging data.
- `POST /mcp` — MCP Streamable HTTP endpoint. In `local` and `testing` it exposes `demo_snapshot`; in `staging` it requires the synthetic Bearer credential below.
- `GET /v1/demo` — REST JSON fixture using the same deterministic demo service as MCP; protected in `staging`.

Synthetic demo endpoints/tools are disabled in `production` even if flags are set. In `staging`, `OBI_STAGING_ENABLED=true`
and a valid SHA-256 token digest in `OBI_STAGING_TOKEN_HASHES` are required for `/mcp` and `/v1/demo`; missing/malformed
config fails closed (401). The test Bearer is not OAuth and does not certify a ChatGPT/Claude connection.

Staging deployment and rollback recipe (not executed by OBI-020): [`deploy/README.md`](deploy/README.md).

## Development

```bash
composer install
composer --working-dir=service test
```

Use `php artisan serve --host=127.0.0.1 --port=8000` locally only. Do not expose the demo to the internet.
For staging, use `APP_ENV=staging`, `APP_DEBUG=false`, no business database credentials, and follow the deployment recipe.
