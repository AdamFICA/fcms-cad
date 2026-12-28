# SolidCraft CAD for FCMS

Standalone add-on, same pattern as Tism-steps. Team URL, after Caddy is wired: `https://fcms.tplinkdns.com/cad/`.

Version 0.1.0. SolidCraft 0.76.0 CLI and browser editor are installed in the `cad-web` image.

## What runs

- Container `cad-web`, loopback `127.0.0.1:8083`, network `fcms_backend`.
- PHP portal: projects, Git history, new parametric JSON, upload, Build & Export, downloads.
- Self-hosted SolidCraft web editor at `/editor/` (image path `/opt/solidcraft-editor`, served by PHP to signed-in users so the `public/` mount cannot hide it).
- Design history is a Git repo in `designs/`. Starter design: `designs/examples/bracket.json`.

## Not wired yet

Live Caddy and the FCMS dashboard are unchanged. See `deploy/caddy/cad.snippet` and `deploy/fcms-patch/`.

## Local checks

```bash
docker compose ps
docker exec cad-web solidcraft-cli --version
curl -sI http://127.0.0.1:8083/
curl -sI http://127.0.0.1:8083/editor/
```

Build flags used by the portal, verified against SolidCraft CLI 0.76.0:

```bash
solidcraft-cli run <file> --out <file>.step --out <file>.stl --save <file>.sc
solidcraft-cli eval <file> --json-out <file>.measure.json
```

## Runtime image

The Dockerfile pins `php:8.5.13-apache`, the same pin as tism-steps. PHP 8.2 reaches end of life on 31 Dec 2026.
