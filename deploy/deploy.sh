#!/usr/bin/env bash
# Pull latest backend + rebuild the stack. Run as the `deploy` user.
# Migrations run automatically inside the container at boot (docker/start.sh).
set -euo pipefail

REPO=/opt/portfelim
cd "$REPO"

echo "==> fetch + hard-reset to origin/main"
git fetch --all --prune
git reset --hard origin/main

cd "$REPO/deploy"
echo "==> build + up"
docker compose -f docker-compose.prod.yml up -d --build

echo "==> prune dangling images"
docker image prune -f

echo "==> status"
docker compose -f docker-compose.prod.yml ps
