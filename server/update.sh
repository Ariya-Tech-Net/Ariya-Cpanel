#!/usr/bin/env bash
# Ariya cPanel — update to the latest version.   Run as the panel user:
#   bash server/update.sh            # pull, root step if needed, deploy
#   bash server/update.sh --no-pull  # files already updated (rsync, tarball): skip git
#
# 1. git pull --ff-only (refuses if the checkout has local changes)
# 2. if the root helper or setup-root.sh changed, runs `sudo bash server/setup-root.sh`
#    (asks for the sudo password; without a terminal it prints the command instead)
# 3. bash server/deploy.sh (composer, migrations, Nuxt build, pm2 reload)
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
DIR=$(dirname "$HERE")
cd "$DIR"
PULL=1
[ "${1:-}" = "--no-pull" ] && PULL=0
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
# an old helper does not know.
if ! cmp -s "$HERE/cpanel-helper" /usr/local/sbin/cpanel-helper; then
  echo "▶ The root helper changed — the root setup has to run again."
  if [ -t 0 ]; then
    sudo bash "$HERE/setup-root.sh"
  else
    echo "  No terminal to ask for the sudo password. Run this, then update again:"
    echo "    sudo bash $HERE/setup-root.sh"
    exit 1
  fi
else
  echo "▶ Root helper is current."
fi

# ---- 3. build + restart -----------------------------------------------------------
echo "▶ Deploying…"
bash "$HERE/deploy.sh"
echo "✔ Ariya cPanel $(version) (was $OLD)"
