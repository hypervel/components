# SSH integration tests

## Run the full suite in Docker

From the Components repository root, run the same suite as CI:

```sh
bin/run-ssh-tests.sh
```

Append ParaTest options to target a test, e.g. `bin/run-ssh-tests.sh --filter=TenantIsolationTest`.

Each run creates a separate Compose project and removes it on exit. The container mounts installed dependencies read-only or installs them inside the container if absent. Set `PHP_VERSION` or `SWOOLE_IMAGE_TAG` to override the default `php8.5-swoole6.3.3` CI image.

The three OpenSSH servers share one Alpine image and use different host keys. Tests reach B and C through A, including the two-hop route from A through B to C. Each server provides SFTP, rsync and a TCP echo service on port 9000. One user can run commands with sudo and a second user exercises credential isolation. The test container uses its own Redis service and needs no local `.env` settings.

The keys and passwords are public test fixtures for these disposable services. Only client public keys are copied into the server image. The default Compose file publishes no host ports.

## Run PHPUnit from the host

If the fixture is already running with server A on `127.0.0.1:2222`, use it directly. To start the three servers from this checkout and publish A on that loopback address:

```sh
export COMPOSE_PROJECT_NAME=hypervel-ssh-$$
export COMPOSE_FILE=tests/Integration/Ssh/Fixtures/compose.yaml:tests/Integration/Ssh/Fixtures/compose.host.yaml
docker compose build ssh-server-a
docker compose up -d --wait --wait-timeout 90 ssh-server-a ssh-server-b ssh-server-c
```

Install the repository's Composer dependencies and use PHP with Swoole's native SSH2 support. The full suite also uses `ssh`, `ssh-agent`, `ssh-add` and `rsync`. Set `SSH_TEST_HOST=127.0.0.1` and `SSH_TEST_PORT=2222` in the repository's `.env`. Leave the username and credential overrides unset to use the accounts and keys from this checkout.

Configure a host-accessible Redis using the Redis block in `.env.example`. The tests flush their selected database during setup and teardown. Reserve `REDIS_DB` for serial PHPUnit, or use a disposable Redis instance. For ParaTest, reserve a worker range using `REDIS_TEST_DB_MIN` and `REDIS_TEST_DB_MAX`.

```sh
vendor/bin/phpunit --fail-on-skipped tests/Integration/Ssh
```

Set `SSH_TEST_PORT` before startup to use another port. Remove the servers with `docker compose down --volumes --rmi local` in the same shell.

## Use a custom SSH test server

Set `SSH_TEST_HOST` and `SSH_TEST_USERNAME` for an account on a disposable test server. The port defaults to 22. For authentication, the tests use `SSH_TEST_PRIVATE_KEY_PATH` first (with `SSH_TEST_PRIVATE_KEY_PASSPHRASE` for an encrypted key), then `SSH_TEST_PASSWORD`, then the agent at `SSH_AUTH_SOCK`. Set `SSH_TEST_SUDO_PASSWORD` to exercise sudo. The account needs a writable `/tmp`.

Run `vendor/bin/phpunit tests/Integration/Ssh` for this setup. Cases that depend on the bundled servers, host keys, echo service or second account skip automatically. To include the agent tests, supply an unencrypted test key or select agent authentication by leaving the key path and password unset.
