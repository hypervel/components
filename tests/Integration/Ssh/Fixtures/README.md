# SSH integration tests

From the components repository root, run:

```sh
export COMPOSE_FILE=tests/Integration/Ssh/Fixtures/compose.yaml
docker compose build ssh-server-a tests
docker compose up -d --wait ssh-server-a ssh-server-b ssh-server-c redis
docker compose run --rm tests
docker compose down --volumes
```

Set `PHP_VERSION=8.5` to run the other CI matrix entry. The default is PHP 8.4.

The three OpenSSH servers share one Alpine image and use different host keys. On the Compose network, the one-hop route goes from A to B and the two-hop route goes from A through B to C. Each server provides SFTP, rsync and a TCP echo service on port 9000. One test user can run commands with sudo and another exercises credential isolation. Redis holds the per-worker connection limits.

The keys and passwords in this directory are public test fixtures for these disposable services. Only client public keys are copied into the server image. The services are reachable on the Compose network and publish no host ports.
