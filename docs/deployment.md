# Deployment

j3a is a plain Node.js process: no build step, no required packages
(optional `mysql2` only if you use MySQL/MariaDB connections). Run it anywhere
Node ≥ 22.5 executes, keep it on TLS, and keep its secret files off the
document root.

## 1. Lay out the files

```
/opt/j3a/                      ← project checkout (bin/ src/ package.json …)
/opt/j3a/.assistant-config     ← 600, owned by the service user
/opt/j3a/storage/              ← runtime state (cache, logs, exports) — auto-created
/var/j3a-workspace/            ← workspace.root — keep OUTSIDE any web root
```

`workspace.root` may be relative to the config file's directory, but use
absolute paths in production. The storage and export directories must be
writable by the service user; `doctor` probes this for you.

## 2. TLS

The server itself is HTTP-only — terminate TLS in front of it.

**systemd + stunnel/nginx (typical):**

```nginx
# nginx reverse proxy
server {
    listen 443 ssl http2;
    server_name assistant.example.com;
    ssl_certificate     /etc/letsencrypt/live/assistant.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/assistant.example.com/privkey.pem;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Host $host;
        proxy_read_timeout 300s;
    }
}
```

With the proxy in place, set in `.assistant-config`:

```jsonc
"security": {
  "require_https": true,
  "trust_proxy_headers": true,
  "allowed_hosts": ["assistant.example.com"]
}
```

`trust_proxy_headers` makes the first `X-Forwarded-Proto` value decide the
HTTPS check. If you run the Node process **directly** (no proxy, e.g. behind a
load balancer that terminates TLS and strips the header), set
`trust_proxy_headers` and make sure your LB actually sends
`X-Forwarded-Proto: https` — otherwise the server refuses the request.

## 3. Run as a service

### systemd

```ini
# /etc/systemd/system/j3a.service
[Unit]
Description=j3a Node AI Assistant MCP
After=network.target

[Service]
User=j3a
WorkingDirectory=/opt/j3a
ExecStart=/usr/bin/env node /opt/j3a/bin/assistant.js serve --port=127.0.0.1:8080
Restart=on-failure
# Secrets for ${ENV:...} config interpolation:
EnvironmentFile=/etc/j3a/env        # e.g. DB_USER=… DB_PASSWORD=…
# Hardening
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
```

Notes:

- Bind to `127.0.0.1` when a proxy fronts it; expose the port directly only
  with your own TLS (not supported by the process itself).
- `EnvironmentFile` is the natural home for the variables your
  `${ENV:NAME}` config references — the config load fails closed when one is
  missing, so a broken unit file shows up as a startup crash, not a silent
  misconfiguration.
- Clean shutdown: SIGINT/SIGTERM are handled; the server drains and closes.

### Docker

```dockerfile
FROM node:22-slim
WORKDIR /app
COPY . .
# only if you use MySQL/MariaDB connections:
# RUN npm install mysql2 --no-audit
ENV NODE_ENV=production
EXPOSE 8080
CMD ["node", "bin/assistant.js", "serve", "--port=8080", "--host=0.0.0.0"]
```

Mount the config, storage and workspace as volumes:

```bash
docker run -d --name j3a \
  -v j3a-config:/app/.assistant-config \
  -v j3a-storage:/app/storage \
  -v /var/j3a-workspace:/var/j3a-workspace \
  -e DB_USER=... -e DB_PASSWORD=... \
  j3a
```

(Adjust `workspace.root` in the config to `/var/j3a-workspace` inside the
container.)

### PM2 / other supervisors

Any supervisor works: the process is single-file, stateless across restarts
(all state is file-backed under `storage/`). With PM2,
`pm2 start bin/assistant.js --name j3a -- serve --port=8080`.

## 4. Sub-path base

Serving under a path prefix? The endpoint and health paths come from the
config (`mcp.endpoint`, `diagnostics.health_endpoint`), and a base path can be
imposed with `ASSISTANT_BASE_PATH`:

```bash
ASSISTANT_BASE_PATH=/assistant node bin/assistant.js serve --port=8080
```

with `"mcp": {"endpoint": "/assistant/mcp"}` and
`"diagnostics": {"health_endpoint": "/assistant/health"}` in the config, so
clients point at `https://host/assistant/mcp`.

## 5. Operations

| Task | Command |
|---|---|
| Health probe | `GET /health` (public by default; JSON status + service metadata) |
| Installation check | `node bin/assistant.js doctor` (exit 0 = OK; `[FAIL]` = broken) |
| Log retention | `node bin/assistant.js logs:prune` in cron; rotation also prunes opportunistically |
| Token rotation | `token:generate` a new token, add its `config_entry`, remove the old entry — both work until removed (hash-only storage means no downtime) |
| Admin password change | in `/config-mcp`, or `password:hash` + paste into `admin.password_hash` |
| Monitor | watch `storage/logs/app.log` (JSON lines); auth failures and tool calls are in `audit.log` |

## 6. Production checklist

From [security.md](security.md#hardening-checklist-production):

- HTTPS + `trust_proxy_headers` behind your proxy, `allowed_hosts` set
- `admin.password_hash` set (no default `admin`/`admin`)
- `database.secret` set to a long random value
- Least-privilege tokens per agent; `db_drop` off unless truly needed
- Config and `storage/` mode 600, outside the document root
- Rate limiting on
- Workspace/export backups **outside** the server (delete tools are irreversible;
  no automatic backups by design)

## 7. Upgrading

1. Deploy the new code (no migrations: all state is plain JSON files under
   `storage/` and SQLite/MySQL data you control).
2. `node bin/assistant.js doctor` — it validates the config against the new
   schema (unknown keys fail closed; new keys are safe to add).
3. Restart the service (SIGTERM → clean shutdown).
4. `GET /health` and one `tools/list` from a real client.
