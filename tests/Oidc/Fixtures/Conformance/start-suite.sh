#!/usr/bin/env bash
set -euo pipefail

fixture=$(cd "$(dirname "$0")" && pwd)
suite=${OIDC_CONFORMANCE_SUITE:?Set OIDC_CONFORMANCE_SUITE to an empty directory}
git -C "$suite" init --quiet
git -C "$suite" fetch --depth=1 https://gitlab.com/openid/conformance-suite.git 845ce4562d1c483edd7c5cc2390f5e910c5f94da
git -C "$suite" -c advice.detachedHead=false checkout --detach FETCH_HEAD

docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -e MAVEN_CONFIG=/tmp/.m2 \
  -v "$suite:/suite" -w /suite maven:3-eclipse-temurin-21 \
  mvn -B -Duser.home=/tmp -Dmaven.repo.local=/tmp/.m2/repository -Dmaven.test.skip -Dpmd.skip clean package
docker build -t hypervel-oidc-conformance-runner "$suite/test"
mkdir -p "$suite/tmp/hypervel-results"
docker compose -p oidc-conformance -f "$suite/docker-compose-prebuilt.yml" -f "$fixture/compose.yaml" up --build -d
