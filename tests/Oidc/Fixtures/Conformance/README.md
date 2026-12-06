# OpenID provider conformance workbench

This Testbench application exercises the real Passport and OIDC endpoints with the [OpenID Foundation suite](https://gitlab.com/openid/conformance-suite). It uses a separate SQLite database, file sessions, generated signing keys and a fixed test account. It is a local test application, not a deployment example. Keep its listeners private.

The commands below use Linux Docker Engine and Docker Compose with `!override` support. Run them from the components repository root after installing Composer dependencies. Keep the exported variables in the terminals used for the workbench and suite.

The [OIDC conformance workflow](../../../../.github/workflows/oidc-conformance.yml) runs the automated profiles weekly and on manual dispatch. Download the reports from the workflow run. The signing-key rotation scenario below is interactive.

## Prepare isolated state

```sh
export OIDC_WORKBENCH_STATE="$(mktemp -d /tmp/hypervel-oidc-conformance.XXXXXX)"
export TESTBENCH_WORKING_PATH=tests/Oidc/Fixtures/Conformance
export OIDC_WORKBENCH_FIXTURE="$PWD/$TESTBENCH_WORKING_PATH"
"$OIDC_WORKBENCH_FIXTURE/prepare-state.sh"
./src/testbench/bin/testbench migrate --force
./src/testbench/bin/testbench conformance:seed
```

The suite certificate is trusted only by this workbench's outbound HTTP client. The suite's development browser accepts the workbench's self-signed certificate. Application destination validation remains enabled, with loopback permitted only in this fixture. Its Passport rate limit is raised to accommodate many sequential test clients from one address; protocol and credential validation are unchanged.

The fixture user supplies deterministic standard profile claims and implements email verification. Successful password login and confirmation record the fixture's fixed `acr=1` and `amr=["pwd"]` policy; requested assurance values do not determine the recorded result.

## Start the suite and workbench

The setup script uses `curl` and `jq` to look up the latest published OpenID Foundation release. It pulls the official server and nginx images for that tag and checks out the matching Python runner. The release tag is printed in the run log. Start with an empty suite checkout directory.

```sh
export OIDC_CONFORMANCE_SUITE="$(mktemp -d /tmp/oidc-conformance-suite.XXXXXX)"
"$OIDC_WORKBENCH_FIXTURE/start-suite.sh"
export OIDC_WORKBENCH_HOST="$(docker network inspect bridge --format '{{(index .IPAM.Config 0).Gateway}}')"
./src/testbench/bin/testbench serve --host="$OIDC_WORKBENCH_HOST" --port=9443
```

Binding the workbench to Docker's host gateway lets the suite reach `https://host.docker.internal:9443` without listening on the host's external interfaces. The suite UI is at `https://localhost.emobix.co.uk:8443`; it uses development authentication and is published on loopback only. Wait for the suite to become ready before running tests.

## Run profiles

In another terminal with the same exported paths:

```sh
"$OIDC_WORKBENCH_FIXTURE/run-profiles.sh"
```

Run these profiles together with the expectation files: the runner rejects unused entries. To isolate a failure, use `--rerun plan-number:module-number` with the same plan list. For an isolated module, invoke the upstream runner without expectation files and append `:module-name` after the plan variants. See the [current OP instructions](https://openid.net/certification/connect_op_testing/) and [logout instructions](https://openid.net/certification/connect_op_logout_testing/). This provider implements the authorization-code profile, not JAR, JWE or implicit/hybrid identity responses.

The expectation files do not stop tests from running. They identify exact conditions, variants and blocks for the accepted diagnostic `hint` warnings, optional body-token transport, and the verified Form Post suite defect. Optional unsigned ID tokens and unsupported request objects retain the suite's own skips. Unexpected conditions and expectations that no longer occur fail the run; retain the exported reports rather than treating expected failures as passes.

@TODO Remove the Form Post request-object failure entries when [suite issue #2042](https://gitlab.com/openid/conformance-suite/-/issues/2042) is fixed. Those tests put `response_mode` only inside an unsupported request object, then incorrectly require its error to arrive by POST. Keep our default query error response and the suite source unchanged.

The browser configuration signs in, confirms fresh authentication, approves consent and waits for the suite callback to finish. Per-module overrides capture the actual local error when a test intentionally sends an invalid callback. Reauthentication tests capture the actual confirmation page using the suite's evidence command. `REVIEW` results require inspecting that evidence; they are not unconditional passes. Exported ZIPs contain detailed conditions and evidence. Keep them outside the repository, along with generated credentials. Successful local runs do not constitute certification.

### Dynamic-profile compatibility

Passport requires the issuer as the sole `private_key_jwt` audience, following the security correction in [draft-ietf-oauth-rfc7523bis §4](https://datatracker.ietf.org/doc/html/draft-ietf-oauth-rfc7523bis-11#section-4). The suite's Dynamic profile instead signs assertions for the token endpoint. Those exchanges are rejected, so their later checks do not run. This prevents completing that Dynamic certification profile; it is not an expected passing result.

Use the noncertification `oidcc-test-plan` (Comprehensive) to exercise authentication-independent Dynamic modules with explicit `client_secret_basic`, `dynamic_client` and `code` variants. Its `oidcc-ensure-client-assertion-with-iss-aud-succeeds` module uses the issuer audience and can run with `private_key_jwt`. The workbench uses its existing database cache for assertion replay protection. The JWKS-URI registration and RP key-rotation modules require private-key authentication and remain blocked by the suite's audience choice; framework tests cover key fetching and refresh, but do not replace those conformance results. Do not weaken Passport's audience policy or hide these interrupted modules in the expectation files.

The Comprehensive discovery module also requires implicit identity responses. Use Config OP for this code-only provider's discovery checks. These supported registration checks can be passed as additional plan/config pairs to `run-profiles.sh`:

```sh
'oidcc-test-plan[response_type=code][response_mode=default][client_auth_type=client_secret_basic][client_registration=dynamic_client]:oidcc-idtoken-rs256,oidcc-ensure-redirect-uri-in-authorization-request,oidcc-redirect-uri-query-OK,oidcc-redirect-uri-query-mismatch,oidcc-redirect-uri-query-added,oidcc-redirect-uri-regfrag,oidcc-server,oidcc-registration-sector-uri,oidcc-registration-sector-bad,oidcc-ensure-request-object-with-redirect-uri,oidcc-refresh-token' /workbench/config.json
'oidcc-dynamic-certification-test-plan[response_type=code]:oidcc-ensure-client-assertion-with-iss-aud-succeeds' /workbench/config.json
```

### OP signing-key rotation

Stop the workbench, export `PASSPORT_KEY_STORE=database`, run `./src/testbench/bin/testbench passport:keys --length=2048`, then restart it with that environment. Keep the same isolated state. In the suite UI, create a Comprehensive plan and configure `oidcc-server-rotate-keys`, which records the current public keys and waits before starting. Run `./src/testbench/bin/testbench passport:keys:rotate --length=2048` with the same environment, wait at least the configured `passport.key_refresh_interval` (60 seconds by default), then press Start. The test checks publication of the new key and retention of the old one; it does not check activation or subsequent token signatures. Export this result alongside the automated profiles.

## Stop and clean up

Stop `testbench serve` with Ctrl-C, then stop the suite:

```sh
docker compose -p oidc-conformance -f "$OIDC_CONFORMANCE_SUITE/docker-compose-prebuilt.yml" -f "$OIDC_WORKBENCH_FIXTURE/compose.yaml" down
```

Delete the generated state and suite checkout after retaining any needed result archives. The suite stores its MongoDB data under that checkout. No normal application database, session files or signing keys are used.
