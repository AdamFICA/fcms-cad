# CAD Repo for FCMS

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

## Versioning

On every push, update `VERSION`: bump the minor version for new features (for example, 0.3.0 to 0.4.0) and the patch version for fixes (for example, 0.4.0 to 0.4.1). The footer shows the version plus the app's short commit hash, linked to that commit on GitHub. If the commit information is missing, it shows only the version.

Install the automatic update hooks once per deployment checkout:

```bash
sh deploy/install-git-hooks.sh
```

The hooks write the current commit and a copy of `VERSION` to the Git-ignored `build-info/` directory after commits, pulls, merges, rebases, and other checkout changes. That directory is mounted read-only into `cad-web`. Keep using a directory mount so atomic file replacements remain visible to the container.
