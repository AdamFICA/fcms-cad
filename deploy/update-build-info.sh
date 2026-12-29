#!/bin/sh
# Refresh the CAD Repo app version and commit shown in the web footer.
set -eu

root=$(git rev-parse --show-toplevel 2>/dev/null) || exit 0
cd "$root"

# Linked worktrees share hooks; only the main checkout is served by Docker.
git_dir=$(git rev-parse --absolute-git-dir)
common_dir=$(git rev-parse --git-common-dir)
case "$common_dir" in
  /*) ;;
  *) common_dir="$root/$common_dir" ;;
esac
[ "$(cd "$git_dir" && pwd -P)" = "$(cd "$common_dir" && pwd -P)" ] || exit 0

commit=$(git rev-parse --verify --short=7 HEAD 2>/dev/null) || exit 0
mkdir -p "$root/build-info"

write_file() {
  dest="$root/build-info/$1"
  value="$2"
  if [ -f "$dest" ] && [ "$(cat "$dest")" = "$value" ]; then
    return 0
  fi
  tmp=$(mktemp "$root/build-info/.tmp.XXXXXX")
  if ! printf '%s\n' "$value" > "$tmp"; then
    rm -f "$tmp"
    return 1
  fi
  chmod 644 "$tmp"
  mv -f "$tmp" "$dest"
}

if [ -r "$root/VERSION" ]; then
  write_file VERSION "$(cat "$root/VERSION")"
fi
write_file VERSION_COMMIT "$commit"
