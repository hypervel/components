#!/usr/bin/env bash
set -euo pipefail

umask 077
mkdir "$OIDC_WORKBENCH_STATE/sessions" "$OIDC_WORKBENCH_STATE/cache"
touch "$OIDC_WORKBENCH_STATE/database.sqlite"
php -r 'file_put_contents(getenv("OIDC_WORKBENCH_STATE")."/app.key", "base64:".base64_encode(random_bytes(32))); file_put_contents(getenv("OIDC_WORKBENCH_STATE")."/pairwise.key", base64_encode(random_bytes(32)));'
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$OIDC_WORKBENCH_STATE/signing.key"
openssl pkey -in "$OIDC_WORKBENCH_STATE/signing.key" -pubout -out "$OIDC_WORKBENCH_STATE/signing.pub"
openssl req -x509 -newkey rsa:2048 -noenc -days 7 -subj '/CN=host.docker.internal' -addext 'subjectAltName=DNS:host.docker.internal,DNS:localhost,IP:127.0.0.1' -keyout "$OIDC_WORKBENCH_STATE/tls.key" -out "$OIDC_WORKBENCH_STATE/tls.crt"
openssl req -x509 -newkey rsa:2048 -noenc -days 7 -subj '/CN=localhost.emobix.co.uk' -addext 'subjectAltName=DNS:localhost.emobix.co.uk,DNS:localhost' -keyout "$OIDC_WORKBENCH_STATE/suite-tls.key" -out "$OIDC_WORKBENCH_STATE/suite-ca.crt"
