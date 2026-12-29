#!/bin/sh
# Install CAD Repo footer update hooks without replacing unrelated Git hooks.
set -eu
root=$(git rev-parse --show-toplevel)
cd "$root"
hooks=$(git rev-parse --git-path hooks)
case "$hooks" in
  /*) ;;
  *) hooks="$root/$hooks" ;;
esac
mkdir -p "$hooks"

list="post-commit post-merge post-rewrite post-checkout reference-transaction"
marker="# CAD Repo build-info hook"
for h in $list; do
  if [ -e "$hooks/$h" ] && ! grep -q "$marker" "$hooks/$h"; then
    echo "Existing hook $hooks/$h is not managed by CAD Repo; leaving all hooks unchanged." >&2
    exit 1
  fi
done

for h in $list; do
  cat > "$hooks/$h" <<'HOOK'
#!/bin/sh
# CAD Repo build-info hook
name=${0##*/}
if [ "$name" = reference-transaction ]; then
  # Never prevent a Git reference update.
  if [ "$1" != committed ]; then
    cat >/dev/null
    exit 0
  fi
  relevant=0
  while read -r old new ref; do
    case "$ref" in
      HEAD|refs/heads/*) relevant=1 ;;
    esac
  done
  [ "$relevant" = 1 ] || exit 0
fi
root=$(git rev-parse --show-toplevel 2>/dev/null) || exit 0
if [ -r "$root/deploy/update-build-info.sh" ]; then
  sh "$root/deploy/update-build-info.sh" </dev/null || echo "CAD Repo: could not update build information." >&2
fi
exit 0
HOOK
  chmod 755 "$hooks/$h"
done

sh deploy/update-build-info.sh
echo "CAD Repo build-info hooks installed."
