#!/usr/bin/env bash
# Upgrade the CAD Repo's SolidCraft CLI and web editor on this server.
#
#   scripts/upgrade-solidcraft.sh [latest|X.Y.Z] [--force] [--no-push] [--dry-run]
#
#   latest     newest stable release of github.com/tangency-labs/solidcraft (default)
#   X.Y.Z      a specific release (also used to go back to an older one)
#   --force    rebuild and re-test even when the pinned version is already the target
#   --no-push  commit the Dockerfile pin locally but do not push to GitHub
#   --dry-run  only report the pinned, running and target versions
#
# When the target differs from the pinned version it:
#   1. reads the release assets' SHA-256 digests from the GitHub releases API and pins
#      SOLIDCRAFT_VERSION, SOLIDCRAFT_CLI_SHA256 and SOLIDCRAFT_WEB_SHA256 in docker/Dockerfile
#   2. builds the image, tags the running image fcms-cad-web:rollback, recreates cad-web
#   3. smoke test: CLI version, editor build.json version, two small designs built with
#      run/eval into a temp dir compared with their committed .measure.json (body count,
#      volume, bounding box), and the main pages answer 200/303 with X-Forwarded-Prefix: /cad
#   4. on any failure: restores the previous image and Dockerfile (rollback)
#   5. on success: commits docker/Dockerfile and pushes to origin. No app version bump:
#      an upstream SolidCraft release is neither a CAD Repo feature nor a fix, and the
#      footer already shows the new commit hash.
# Projects are NOT rebuilt here. Each project records the SolidCraft version its files
# were built with, and its page offers "Update files to SolidCraft X" on demand.
#
# Safe unattended: lock file, overall timeout, no prompts. Status for the web app is
# written to exports/.solidcraft-upgrade/status.json; the log is upgrade.log beside it.
set -Eeuo pipefail

ROOT=/home/howie/dev/fcms-cad
DOCKERFILE="$ROOT/docker/Dockerfile"
STATE="$ROOT/exports/.solidcraft-upgrade"
LOG="$STATE/upgrade.log"
STATUS="$STATE/status.json"
LOCK="$STATE/upgrade.lock"
IMAGE=fcms-cad-web:latest
ROLLBACK_IMAGE=fcms-cad-web:rollback
REPO_API=https://api.github.com/repos/tangency-labs/solidcraft
CONTAINER=cad-web
OVERALL_TIMEOUT=${SC_UPGRADE_TIMEOUT:-3600}

TARGET_ARG=latest
FORCE=0
PUSH=1
DRY=0
for a in "$@"; do
  case "$a" in
    --force) FORCE=1 ;;
    --no-push) PUSH=0 ;;
    --dry-run) DRY=1 ;;
    -h|--help) sed -n '2,28p' "$0"; exit 0 ;;
    *) TARGET_ARG="$a" ;;
  esac
done

mkdir -p "$STATE"
chmod 2775 "$STATE" 2>/dev/null || true

# Overall timeout: re-exec under timeout(1) once.
if [ -z "${SC_UPGRADE_TIMED:-}" ]; then
  export SC_UPGRADE_TIMED=1
  exec timeout --kill-after=60 "$OVERALL_TIMEOUT" bash "$0" "$@"
fi

exec 9>"$LOCK"
if ! flock -n 9; then
  echo "$(date -u +%FT%TZ) another upgrade is running; exiting" >>"$LOG"
  exit 0
fi

log() { echo "$(date -u +%FT%TZ) $*" | tee -a "$LOG" >&2; }
json_str() { python3 -c 'import json,sys; print(json.dumps(sys.argv[1]))' "$1"; }
pinned_version() { sed -nE 's/^ARG SOLIDCRAFT_VERSION=([^[:space:]]+).*/\1/p' "$DOCKERFILE" | head -1; }
running_cli_version() { docker exec "$CONTAINER" solidcraft-cli --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1 || true; }

write_status() {
  local result="$1" message="$2" target="${3:-}"
  local running editor tmp
  running=$(running_cli_version)
  editor=$(docker exec "$CONTAINER" sh -c 'cat /opt/solidcraft-editor/build.json' 2>/dev/null | grep -oE '"version":"[0-9]+\.[0-9]+\.[0-9]+' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1 || true)
  tmp="$STATUS.tmp.$$"
  cat >"$tmp" <<JSON
{
  "checked_at": "$(date -u +%FT%TZ)",
  "result": $(json_str "$result"),
  "message": $(json_str "$message"),
  "pinned_version": $(json_str "$(pinned_version)"),
  "running_version": $(json_str "$running"),
  "editor_version": $(json_str "$editor"),
  "target_version": $(json_str "$target"),
  "app_version": $(json_str "$(cat "$ROOT/VERSION" 2>/dev/null || true)")
}
JSON
  chmod 664 "$tmp" 2>/dev/null || true
  mv -f "$tmp" "$STATUS"
}

TARGET=""
RELEASE_JSON=""
resolve_target() {
  if [ "$TARGET_ARG" = latest ]; then
    RELEASE_JSON=$(curl -fsSL --max-time 60 -H 'Accept: application/vnd.github+json' "$REPO_API/releases/latest")
  else
    local v="${TARGET_ARG#v}"
    [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { log "invalid version '$TARGET_ARG'"; exit 2; }
    RELEASE_JSON=$(curl -fsSL --max-time 60 -H 'Accept: application/vnd.github+json' "$REPO_API/releases/tags/v$v")
  fi
  TARGET=$(printf '%s' "$RELEASE_JSON" | python3 -c '
import json, sys
r = json.load(sys.stdin)
if r.get("draft") or r.get("prerelease"):
    sys.exit("release is a draft or prerelease")
t = r["tag_name"]
print(t[1:] if t.startswith("v") else t)
')
  [[ "$TARGET" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { log "could not resolve target version"; exit 2; }
}

asset_digest() {
  local name="$1"
  printf '%s' "$RELEASE_JSON" | python3 -c '
import json, sys
name = sys.argv[1]
r = json.load(sys.stdin)
for a in r.get("assets", []):
    if a["name"] == name:
        d = a.get("digest") or ""
        if d.startswith("sha256:"):
            print(d[7:])
        break
' "$name"
}

SMOKE_DESIGNS="hsk-63f/hsk-63f-shipping-bracket cat40-shipping-bracket/cat40-shipping-bracket"
smoke() {
  local want="$1" out rc=0 cli editor d
  cli=$(running_cli_version)
  [ "$cli" = "$want" ] || { log "smoke: CLI version is '$cli', expected '$want'"; rc=1; }
  editor=$(docker exec "$CONTAINER" sh -c 'cat /opt/solidcraft-editor/build.json' 2>/dev/null | grep -oE '"version":"[^"]+"' | head -1 | sed -E 's/.*"version":"([^-\"]+).*/\1/' || true)
  [ "$editor" = "$want" ] || { log "smoke: editor version is '$editor', expected '$want'"; rc=1; }

  out=$(mktemp -d /tmp/sc-upgrade-smoke.XXXXXX)
  chmod 755 "$out"
  for d in $SMOKE_DESIGNS; do
    local slug="${d%%/*}" base="${d##*/}"
    local committed="$ROOT/exports/$slug/$base/$base.measure.json"
    if [ ! -f "$ROOT/designs/$slug/$base.json" ] || [ ! -f "$committed" ]; then
      log "smoke: $d or its committed measurement is missing"; rc=1; continue
    fi
    docker exec -u www-data "$CONTAINER" sh -c "rm -rf /tmp/sc-smoke && mkdir -p /tmp/sc-smoke" >/dev/null
    if ! docker exec -u www-data -w "/var/www/designs/$slug" "$CONTAINER" solidcraft-cli run "$base.json" --out /tmp/sc-smoke/out.step --out /tmp/sc-smoke/out.stl --save /tmp/sc-smoke/out.sc >"$out/$base.run.log" 2>&1; then
      log "smoke: run failed for $d"; rc=1; continue
    fi
    if ! docker exec -u www-data -w "/var/www/designs/$slug" "$CONTAINER" solidcraft-cli eval "$base.json" --json-out /tmp/sc-smoke/out.measure.json >"$out/$base.eval.log" 2>&1; then
      log "smoke: eval failed for $d"; rc=1; continue
    fi
    docker exec -u www-data "$CONTAINER" cat /tmp/sc-smoke/out.measure.json >"$out/$base.measure.json"
    if python3 - "$committed" "$out/$base.measure.json" <<'PY'
import json, sys
def summ(p):
    m = json.load(open(p))
    bs = m.get("bodies", [])
    vol = sum(float(b.get("volume_mm3", 0)) for b in bs)
    mn = [float("inf")] * 3; mx = [float("-inf")] * 3
    for b in bs:
        bb = b.get("bbox") or {}
        for k in range(3):
            mn[k] = min(mn[k], float(bb["min"][k])); mx[k] = max(mx[k], float(bb["max"][k]))
    return len(bs), vol, [mx[k] - mn[k] for k in range(3)]
a = summ(sys.argv[1]); b = summ(sys.argv[2])
ok = a[0] == b[0] and abs(a[1] - b[1]) <= max(0.01, 1e-5 * max(abs(a[1]), abs(b[1]))) and all(abs(x - y) <= 0.01 for x, y in zip(a[2], b[2]))
print(f"committed bodies={a[0]} vol={a[1]:.3f} bbox={[round(x,3) for x in a[2]]} | built bodies={b[0]} vol={b[1]:.3f} bbox={[round(x,3) for x in b[2]]} | {'match' if ok else 'MISMATCH'}")
sys.exit(0 if ok else 1)
PY
    then
      log "smoke: $d matches its committed measurement"
    else
      log "smoke: $d differs from its committed measurement"; rc=1
    fi
  done
  docker exec -u www-data "$CONTAINER" rm -rf /tmp/sc-smoke >/dev/null 2>&1 || true
  rm -rf "$out"

  local p code
  for p in /cad/ /cad/login /cad/projects; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 -H 'X-Forwarded-Prefix: /cad' "http://127.0.0.1:8083$p" || echo 000)
    case "$code" in
      200|303) log "smoke: $p -> $code" ;;
      *) log "smoke: $p -> $code (expected 200 or 303)"; rc=1 ;;
    esac
  done
  return $rc
}

wait_http() {
  local i code
  for i in $(seq 1 60); do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 -H 'X-Forwarded-Prefix: /cad' http://127.0.0.1:8083/cad/login || echo 000)
    case "$code" in 200|303) return 0 ;; esac
    sleep 2
  done
  return 1
}

SWAPPED=0
rollback() {
  local why="$1"
  trap - ERR
  SWAPPED=0
  log "ROLLBACK: $why"
  cp -p "$STATE/Dockerfile.before" "$DOCKERFILE"
  docker tag "$ROLLBACK_IMAGE" "$IMAGE"
  if docker compose up -d --no-build --force-recreate web >>"$LOG" 2>&1 && wait_http && [ "$(running_cli_version)" = "$PINNED" ]; then
    log "rollback complete: running SolidCraft $(running_cli_version)"
    write_status "rolled-back" "Upgrade to $TARGET failed ($why); rolled back to $PINNED." "$TARGET"
  else
    log "ROLLBACK FAILED: check docker compose and $ROLLBACK_IMAGE"
    write_status "rollback-failed" "Upgrade to $TARGET failed ($why) and the rollback did not come back cleanly." "$TARGET"
  fi
  exit 1
}

on_error() {
  local rc=$?
  trap - ERR
  log "unexpected error (exit $rc) near line ${BASH_LINENO[0]}"
  if [ "$SWAPPED" = 1 ]; then
    rollback "unexpected error"
  fi
  write_status "failed" "Upgrade script stopped with an unexpected error (exit $rc)." "${TARGET:-}"
  exit "$rc"
}
trap on_error ERR

cd "$ROOT"
PINNED=$(pinned_version)
resolve_target
RUNNING=$(running_cli_version)
if [ "$TARGET_ARG" = latest ] && [ "$(printf '%s\n%s\n' "$PINNED" "$TARGET" | sort -V | tail -1)" != "$TARGET" ]; then
  log "latest release $TARGET is older than the pinned $PINNED; leaving it unchanged"
  TARGET="$PINNED"
fi
log "check: pinned $PINNED, running ${RUNNING:-none}, target $TARGET ($TARGET_ARG)"

if [ "$DRY" = 1 ]; then
  exit 0
fi

if [ "$TARGET" = "$PINNED" ] && [ "$RUNNING" = "$PINNED" ] && [ "$FORCE" = 0 ]; then
  log "already at $PINNED"
  write_status "current" "Already at SolidCraft $PINNED." "$TARGET"
  exit 0
fi

if ! git diff --quiet -- docker/Dockerfile || ! git diff --cached --quiet -- docker/Dockerfile; then
  log "docker/Dockerfile has uncommitted changes; not upgrading"
  write_status "failed" "docker/Dockerfile has uncommitted changes; upgrade skipped." "$TARGET"
  exit 1
fi

CLI_SHA=$(asset_digest "solidcraft-cli-$TARGET-linux-x86_64.tar.gz" || true)
WEB_SHA=$(asset_digest "solidcraft-web-$TARGET.zip" || true)
if ! [[ "$CLI_SHA" =~ ^[0-9a-f]{64}$ ]] || ! [[ "$WEB_SHA" =~ ^[0-9a-f]{64}$ ]]; then
  SUMS=$(curl -fsSL --max-time 60 "https://github.com/tangency-labs/solidcraft/releases/download/v$TARGET/SHA256SUMS.txt" || true)
  [[ "$CLI_SHA" =~ ^[0-9a-f]{64}$ ]] || CLI_SHA=$(printf '%s\n' "$SUMS" | awk -v f="solidcraft-cli-$TARGET-linux-x86_64.tar.gz" '$2 == f || $2 == "*"f {print $1}' | head -1)
  [[ "$WEB_SHA" =~ ^[0-9a-f]{64}$ ]] || WEB_SHA=$(printf '%s\n' "$SUMS" | awk -v f="solidcraft-web-$TARGET.zip" '$2 == f || $2 == "*"f {print $1}' | head -1)
fi
if ! [[ "$CLI_SHA" =~ ^[0-9a-f]{64}$ ]] || ! [[ "$WEB_SHA" =~ ^[0-9a-f]{64}$ ]]; then
  log "could not find SHA-256 digests for SolidCraft $TARGET assets"
  write_status "failed" "Could not find SHA-256 digests for the SolidCraft $TARGET release assets." "$TARGET"
  exit 1
fi

PREV_IMAGE_ID=$(docker inspect --format '{{.Image}}' "$CONTAINER")
docker tag "$PREV_IMAGE_ID" "$ROLLBACK_IMAGE"
cp -p "$DOCKERFILE" "$STATE/Dockerfile.before"
log "tagged running image ${PREV_IMAGE_ID#sha256:} as $ROLLBACK_IMAGE"

sed -i -E "s/^ARG SOLIDCRAFT_VERSION=.*/ARG SOLIDCRAFT_VERSION=$TARGET/; s/^ARG SOLIDCRAFT_CLI_SHA256=.*/ARG SOLIDCRAFT_CLI_SHA256=$CLI_SHA/; s/^ARG SOLIDCRAFT_WEB_SHA256=.*/ARG SOLIDCRAFT_WEB_SHA256=$WEB_SHA/" "$DOCKERFILE"
log "pinned Dockerfile to $TARGET (cli $CLI_SHA, web $WEB_SHA)"

if ! docker compose build web >>"$LOG" 2>&1; then
  rollback "image build failed"
fi
SWAPPED=1
if ! docker compose up -d --no-build --force-recreate web >>"$LOG" 2>&1; then
  rollback "container recreate failed"
fi
if ! wait_http; then
  rollback "CAD Repo did not answer after the swap"
fi
if ! smoke "$TARGET"; then
  rollback "smoke test failed"
fi
SWAPPED=0
log "smoke test passed on SolidCraft $TARGET"

git fetch -q origin || log "git fetch failed"
if ! git diff --quiet -- docker/Dockerfile; then
  git add -- docker/Dockerfile
  git -c user.name='SolidCraft CAD Bot' -c user.email='cad@fcms.local' commit -q -m "Upgrade SolidCraft CLI and web editor from $PINNED to $TARGET (automatic upgrade)" -- docker/Dockerfile
  log "committed Dockerfile pin: $(git rev-parse --short=7 HEAD)"
fi
if [ "$PUSH" = 1 ]; then
  if git pull -q --rebase --autostash origin master >>"$LOG" 2>&1 && GIT_TERMINAL_PROMPT=0 git push -q origin master >>"$LOG" 2>&1; then
    log "pushed to origin/master"
  else
    log "git push failed; the commit stays local"
    write_status "upgraded" "Upgraded SolidCraft $PINNED -> $TARGET, but pushing the Dockerfile commit failed." "$TARGET"
    exit 0
  fi
fi
write_status "upgraded" "Upgraded SolidCraft $PINNED -> $TARGET." "$TARGET"
log "done: SolidCraft $TARGET"
