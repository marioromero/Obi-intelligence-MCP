# OBI Intelligence MCP service

Headless Laravel 13 service for OBI. No frontend, Vite, npm, LLM SDK, SQL access or business database in this stage.

## Endpoints

- `GET /health` — public minimal JSON health response (`{"status":"ok"}`), no tenant/staging data.
- `POST /mcp` — MCP Streamable HTTP endpoint. In prior `local`/`testing` demo mode it exposes `demo_snapshot`; in `staging`
  it uses the synthetic Bearer mode only while OAuth is explicitly off, and requires a valid Passport public-client access token
  with scope `mcp:use` authenticated on every request (initialize/list/call) when OAuth is requested. If
  `OBI_OAUTH_ENABLED=true` but readiness fails (issuer, secure file sessions, private canonical key directory or isolated
  control DB), `/mcp` denies with 401 and never downgrades to the legacy Bearer or anonymous access. Legacy Bearer is rejected
  on `/mcp` in OAuth mode.
- `GET /v1/demo` — REST JSON fixture using the same deterministic demo service as MCP; in `staging` it keeps the isolated
  synthetic Bearer protected mode and does not expand to real data.
- OAuth 2.1 pilot (staging/testing opt-in only; production/default fail closed):
  - `GET /.well-known/oauth-protected-resource` and `GET /.well-known/oauth-protected-resource/mcp`
  - `GET /.well-known/oauth-authorization-server`
  - `GET|POST|DELETE /oauth/authorize`, `POST /oauth/token`, `GET|POST /login` (CSRF-protected minimal Blade login/consent)
  - `401 WWW-Authenticate` on `/mcp` includes HTTPS `resource_metadata`.
  - DCR (`/oauth/register`), device flow, Passport JSON API/storage routes and `/storage/*` are not exposed.
- OAuth console commands: `obi:control-migrate`, `obi:oauth-client`, `obi:oauth-user`, `obi:oauth-revoke`.
- Private OAuth control uses the dedicated SQLite connection `obi_control`; tokens/keys/pilot users are isolated from any
  business data source.

Demo fixtures and OAuth endpoints are disabled in `production` even if flags are set. In prior `staging` mode,
`OBI_STAGING_ENABLED=true` and `OBI_STAGING_TOKEN_HASHES` are required for `/mcp` and `/v1/demo`; missing/malformed config fails
closed. In OAuth mode, the legacy Bearer no longer authenticates `/mcp`.

Known library limits (Laravel MCP 1.4 + Passport 13.15): static public PKCE client only (metadata advertises only
`token_endpoint_auth_methods_supported: ["none"]`), no DCR/CIMD, no advertised `authorization_response_iss_parameter_supported`,
and no full RFC 8707 resource/audience claim (Passport JWT `aud` is the client ID; `resource` is validated against this OBI
resource when sent). These capabilities must not be represented as supported. The issuer, OAuth signing keys and `obi_control`
database are dedicated solely to this OBI synthetic resource; do not reuse them for other resources or client types. If a
client UI requires confidential-client secrets, DCR or CIMD, report the blocking compatibility issue instead of adding an
insecure fallback.

Private OAuth key/session directories and the control DB are canonicalized and rejected if they resolve or alias into the
web root (or, for the control DB, the default/enterprise database). Exact file modes (0600 files, 0700 private directories)
remain enforced at provisioning as documented in [`deploy/README.md`](deploy/README.md).

Staging deployment and rollback recipe (not executed by OBI-015): [`deploy/README.md`](deploy/README.md).

## Development

```bash
composer install
composer --working-dir=service test
```

Use `php artisan serve --host=127.0.0.1 --port=8000` locally only. Do not expose the demo to the internet.
For staging, use `APP_ENV=staging`, `APP_DEBUG=false`, no business database credentials, secure file sessions and follow the
deployment recipe. Never commit `APP_KEY`, OAuth keys, SQLite control DB, tokens or pilot passwords.
