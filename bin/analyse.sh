#!/usr/bin/env bash

# Run through composer analyse so nested checks use the same PHP and Composer.
set -eu

status=0

echo 'Analyzing framework sources'
vendor/bin/phpstan analyse "$@" || status=1

# Source paths passed to Composer must not replace the configured types/ fixtures.
echo 'Checking type assertions'
vendor/bin/phpstan analyse -c phpstan.types.neon.dist || status=1

echo 'Analyzing tests'
"$PHP_BINARY" "$COMPOSER_BINARY" analyse:tests || status=1

echo 'Analyzing the application skeleton'
"$PHP_BINARY" "$COMPOSER_BINARY" analyse:skeletons || status=1

exit "$status"
