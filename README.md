# CAD Repo for FCMS

Standalone add-on, same pattern as Tism-steps. Team URL, after Caddy is wired: `https://fcms.tplinkdns.com/cad/`.

Version 0.1.0. SolidCraft 0.77.0 CLI and browser editor are installed in the `cad-web` image.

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

Build flags used by the portal, verified against SolidCraft CLI 0.77.0:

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

## Design revisions

Every project page has a **Revisions** section, just below Project Info. A revision is a named snapshot of the project (Rev A, Rev B, ...) with a short summary and multi-line change notes, so earlier versions can be found again and the reasons for changes stay with the design.

**Where it is stored.** The designs repo keeps the record in two places:

- `designs/<slug>/project.json` has a `revisions` array. Each entry holds `label`, `commit` (the full designs-repo commit that contains that revision's files), `date` (UTC, shown in local time), `author`, `summary`, `notes`, optional `print_status` (printed/tested notes), and `auto` when the revision was created automatically.
- An annotated Git tag `<slug>/rev-<label>`, for example `milwaukee-2235-20-gridfinity/rev-A`, points at that commit. `git show <slug>/rev-A:<slug>/project.json` returns the project info as it was at Rev A.

The `commit` always names the snapshot itself. Recording the revision, or editing its notes later, adds a metadata commit after the snapshot and never changes which commit the revision points to.

**Using it.**

- Revisions are listed newest first, and the newest one is marked *Current*. Each shows its local date, author, summary, commit link (to the History row) and expandable change notes.
- **Files at this revision** lists the STL, .3mf print files, .json/.sc sources, photos, scripts and documents stored in that commit. They are served with `git show <commit>:<path>` through `/cad/download?kind=revision&project=<slug>&rev=<label>&path=<file>`. STL exports are not stored in the designs repo, so a revision's STL is exported on demand from that revision's source with solidcraft-cli and cached under `exports/.revisions/`.
- **Compare** shows two revisions side by side: thumbnails, changed files, and changed project info or generator parameters.
- **New revision** (owner or admin only) suggests the next label (A, B, C, ...; editable), and takes a summary, change notes and an optional print/test status. Uncommitted changes inside the project folder are committed first, so the snapshot is the current state.
- **Edit notes** (owner or admin only) updates the summary, notes or print/test status of an existing revision. The edit is committed as a metadata change.
- New projects created with New design, Upload, or the Bit Holder, Shipping Brackets and Gridfinity Bin generators start as Rev A automatically. When the automatic thumbnail is committed right after creation, Rev A moves forward to that commit so it includes the thumbnail.
- Visibility rules apply unchanged: revisions, revision pages and revision downloads of a private project return 404 to anyone who is not the owner or an admin. Revision labels and file paths are validated strictly, and only files inside that project at that revision's commit can be read.

## Drill Bit Index Generator

/cad/drill-index builds a compact Gridfinity index with stepped rows of angled drill bit holes, crush ribs and size labels. It selects the smallest fitting grid from the requested row split and lean. Default bit lengths follow DIN 338. Saved projects include generate_drill_index.php, size_labels.php and generator-params.json.

## Tool Holder Generator

/cad/tool-holder builds parametric Gridfinity holders for pliers, combination wrenches, or a mix of both. It loads presets, sizes slots for each tool, checks the drawer height, and reports end and side overhang. The optional edge trim shifts the slots to fit more tools. Saved projects include generate_tool_holder.php and generator-params.json.
