#!/usr/bin/env bash
set -euo pipefail

docker run --rm --network host --add-host localhost.emobix.co.uk:127.0.0.1 \
  -e CONFORMANCE_SERVER=https://localhost.emobix.co.uk:8443/ \
  -e CONFORMANCE_SERVER_MTLS=https://localhost.emobix.co.uk:8444/ \
  -e CONFORMANCE_DEV_MODE=1 \
  -v "$OIDC_CONFORMANCE_SUITE:/conformance-suite" \
  -v "$OIDC_WORKBENCH_FIXTURE:/workbench:ro" \
  -w /conformance-suite hypervel-oidc-conformance-runner \
  python scripts/run-test-plan.py --no-parallel \
  --export-dir /conformance-suite/tmp/hypervel-results \
  --expected-failures-file /workbench/expected-failures.json \
  --expected-skips-file /workbench/expected-skips.json \
  'oidcc-basic-certification-test-plan[server_metadata=discovery][client_registration=dynamic_client]' \
  /workbench/config.json \
  'oidcc-formpost-basic-certification-test-plan[server_metadata=discovery][client_registration=dynamic_client]' \
  /workbench/config.json \
  'oidcc-config-certification-test-plan' \
  /workbench/config.json \
  'oidcc-rp-initiated-logout-certification-test-plan[response_type=code][client_registration=dynamic_client]' \
  /workbench/config.json \
  'oidcc-backchannel-rp-initiated-logout-certification-test-plan[response_type=code][client_registration=dynamic_client]' \
  /workbench/config.json "$@"
