#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version="${1:?PHP version required}"
image="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:$version}"
docker build --build-arg "PHP_VERSION=$version" -t "$image" -f ci/Dockerfile ci
# A fresh checkout is required. Do not reuse vendor from another build.
test ! -e vendor
cache="$(mktemp -d)"
trap 'rm -rf "$cache"' EXIT
docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/composer -v "$cache:/composer" -v "$PWD:/app" -w /app --entrypoint sh "$image" -ec '
 composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-plugins
 composer check-platform-reqs
 composer dump-autoload --optimize --strict-psr --no-interaction --no-scripts --no-plugins
 php vendor/bin/phpunit --do-not-cache-result --fail-on-warning --fail-on-deprecation --fail-on-phpunit-deprecation
 # Execute the README examples with both supported languages and threshold branches.
 test "$(php examples/eligibility.php 17 en)" = "Not eligible"
 test "$(php examples/eligibility.php 18 en)" = "Eligible"
 test "$(php examples/eligibility.php 21 en)" = "Eligible"
 test "$(php examples/eligibility.php 17 es)" = "No elegible"
 test "$(php examples/eligibility.php 18 es)" = "Elegible"
 test "$(php examples/eligibility.php 21 es)" = "Elegible"
 echo "README eligibility examples EN/ES PASS"
'
git diff --exit-code -- composer.lock
