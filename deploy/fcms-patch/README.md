# FCMS patch for SolidCraft CAD (not applied)

These files are ready to copy into live FCMS after Howie approves. This scaffold does not change `~/dev/fcms` or `/etc/caddy/Caddyfile`.

1. Copy `cad-open.php` to `~/dev/fcms/public/cad-open.php`.
2. Copy `config/cad_sso.php` to `~/dev/fcms/public/config/cad_sso.php`.
3. Add the dashboard section from `dashboard-section.snippet.php` after section 6 (Tism-steps).
4. Give the FCMS container the same `FCMS_CAD_SSO_SECRET` that is in `~/dev/fcms-cad/.env`. FCMS loads secrets from its own `.env` via `env_file`. Do not print the value.
5. Insert `deploy/caddy/cad.snippet` into `/etc/caddy/Caddyfile` beside the `/ts` handlers, validate, and reload Caddy.

Until that wiring is done, the app is reachable only on the server at `http://127.0.0.1:8083/`. The local login is `CAD_BOOTSTRAP_ADMIN`. The generated password is stored only in `~/dev/fcms-cad/.bootstrap_password` (mode 600).
