#!/usr/bin/env bash
set -euo pipefail

fixture=$(cd "$(dirname "$0")" && pwd)
suite=${OIDC_CONFORMANCE_SUITE:?Set OIDC_CONFORMANCE_SUITE to an empty directory}
release=$(curl -fsSL https://gitlab.com/api/v4/projects/4175605/releases/permalink/latest | jq -er '.tag_name | select(startswith("release-v"))')
echo "Using OpenID Foundation conformance suite $release"
git clone --quiet --depth 1 --branch "$release" https://gitlab.com/openid/conformance-suite.git "$suite"

docker build -t hypervel-oidc-conformance-runner "$suite/test"
mkdir -p "$suite/tmp/hypervel-results"
IMAGE_TAG="$release" docker compose -p oidc-conformance -f "$suite/docker-compose-prebuilt.yml" -f "$fixture/compose.yaml" up -d
