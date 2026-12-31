#!/usr/bin/env bash
# Ariya cPanel — update to the latest version.   Run as the panel user:
#   bash server/update.sh            # pull, root step if needed, deploy
#   bash server/update.sh --no-pull  # files already updated (rsync, tarball): skip git
#   bash server/update.sh --auto     # from the panel (Update button / nightly): never asks,
#                                    # a root step it cannot do itself is reported
#
# 1. git pull --ff-only (refuses if the checkout has local changes)
# 2. if the root helper changed, the installed helper updates itself from GitHub; only
#    if that fails or setup-root.sh changed, runs `sudo bash server/setup-root.sh`
#    (asks for the sudo password; without a terminal it prints the command instead)
# 3. bash server/deploy.sh (composer, migrations, Nuxt build, pm2 reload)
set -euo pipefail
# The whole body is one block: bash reads it completely before running it, so the
# `git pull` below may replace this very file safely.
{
HERE=$(cd "$(dirname "$0")" && pwd)
DIR=$(dirname "$HERE")
cd "$DIR"
PULL=1
AUTO=0
for arg in "$@"; do
  case "$arg" in
    --no-pull) PULL=0 ;;
    --auto) AUTO=1 ;;
  esac
done
[ "$(id -u)" = 0 ] && { echo "Run as the panel user, not root (the script asks for sudo when it needs it)."; exit 1; }

version() { cat "$DIR/VERSION" 2>/dev/null || echo "?"; }
OLD=$(version)
echo "▶ Ariya cPanel $OLD"

# ---- 1. new code ------------------------------------------------------------------
if [ $PULL = 1 ]; then
  if [ ! -d .git ]; then
    echo "  Not a git checkout: copy the new files here, then run: bash server/update.sh --no-pull"
    exit 1
  fi
  # deploy.sh chmods storage/; permission bits must not count as local changes.
  git config core.fileMode false
  if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "✘ Local changes in $DIR — commit or stash them first:"
    git status --short --untracked-files=no
    exit 1
  fi
  BEFORE=$(git rev-parse HEAD)
  git pull --ff-only --quiet
  if [ "$BEFORE" = "$(git rev-parse HEAD)" ]; then
    echo "  Already up to date ($(git describe --tags --always))."
  else
    echo "  $(git log --oneline "$BEFORE"..HEAD | wc -l) new commit(s):"
    git log --format='    %h %s' "$BEFORE"..HEAD | head -20
  fi
fi

# ---- 2. root helper ---------------------------------------------------------------
# The installed helper must match the repo's; the panel's newer screens call commands
# an old helper does not know. Since helper v20 it updates itself: it downloads the
# new helper from the GitHub repository (release tag or main) and installs it only if
# it is this exact file. Root never takes the file from this folder.
ROOT_NEEDED=0
if ! cmp -s "$HERE/cpanel-helper" /usr/local/sbin/cpanel-helper; then
  echo "▶ The root helper changed — updating it."
  SUM=$(sha256sum "$HERE/cpanel-helper" | cut -d' ' -f1)
  if R=$(sudo -n /usr/local/sbin/cpanel-helper helper-update "$SUM" "v$(version)" 2>&1) && echo "$R" | grep -q '"ok": true'; then
    echo "  ✔ $R"
  else
    echo "  The installed helper could not update itself: ${R:-no answer}" | head -c 1500; echo
    ROOT_NEEDED=1
  fi
else
  echo "▶ Root helper is current."
fi
# setup-root.sh does more than the helper (sudoers, PHP-FPM sandbox, the panel's vhosts):
# when it changed, it has to run again as root.
if [ $PULL = 1 ] && [ "${BEFORE:-}" ] && ! git diff --quiet "$BEFORE" HEAD -- server/setup-root.sh; then
  echo "▶ setup-root.sh changed."
  ROOT_NEEDED=1
fi
if [ $ROOT_NEEDED = 1 ]; then
  if [ $AUTO = 1 ]; then
    echo "  ⚠ Updating everything else now. Run the root setup afterwards, on the server:"
    echo "      sudo bash $HERE/setup-root.sh"
    echo "    Until then the panel shows a warning, and actions that need the new helper say so."
  elif [ -t 0 ]; then
    sudo bash "$HERE/setup-root.sh"
  else
    echo "  No terminal to ask for the sudo password. Run this, then update again:"
    echo "    sudo bash $HERE/setup-root.sh"
    exit 1
  fi
fi

# ---- 3. build + restart -----------------------------------------------------------
echo "▶ Deploying…"
bash "$HERE/deploy.sh"
echo "✔ Ariya cPanel $(version) (was $OLD)"
exit 0
}
