#!/usr/bin/env bash

# Runs the complete SQLite installation on a host that only offers php-cgi.
# Needs Docker and the built installer file.
#
# Usage: tests/php-cgi/run.sh [installer file]

set -euo pipefail

cd "$(dirname "$0")/../.."
installer="${1:-test-installer-root/public/typo3-installer.php}"
name="typo3-installer-php-cgi"
playwright_version="$(sed -n 's/.*"@playwright\/test": "[^0-9]*\([0-9.]*\)".*/\1/p' tests/e2e/package.json)"
results="tests/e2e/test-results/php-cgi"

if [ ! -f "$installer" ]; then
    echo "$installer not found, build it first: ddev composer run build" >&2
    exit 1
fi

cleanup() {
    docker rm --force "$name" > /dev/null 2>&1 || true
    docker volume rm --force "$name" > /dev/null 2>&1 || true
}
trap cleanup EXIT
cleanup

docker build --quiet --tag "$name" tests/php-cgi
docker run --detach --name "$name" --volume "$name:/site" "$name" > /dev/null
docker exec --interactive --user www-data "$name" sh -c 'cat > /site/public/typo3-installer.php' < "$installer"

mkdir -p "$results"
status=0
# Shares the network of the server, so that the site is available as localhost.
# The tests are copied, so that the dependencies of another platform stay untouched.
docker run --rm --ipc host --network "container:$name" \
    --volume "$name:/site" \
    --volume "$PWD/tests/e2e:/source:ro" \
    --volume "$PWD/$results:/results" \
    --env BASE_URL=http://localhost \
    --env INSTALL_DIR=/site \
    --env EXPECT_PHP_CGI=1 \
    --env PLAYWRIGHT_JUNIT_OUTPUT_NAME=/results/junit.xml \
    --env PLAYWRIGHT_HTML_OUTPUT_DIR=/results/report \
    --env RESULTS_OWNER="$(id -u):$(id -g)" \
    "mcr.microsoft.com/playwright:v${playwright_version}-noble" bash -c '
        mkdir /tests && cd /source && cp -R *.js package*.json tests /tests && cd /tests || exit 1
        npm ci --no-audit --no-fund || exit 1
        npx playwright test --project=sqlite --output=/results/output
        status=$?
        chown -R "$RESULTS_OWNER" /results
        exit $status
    ' || status=$?

if [ "$status" -ne 0 ]; then
    echo "--- Log of the web server"
    docker logs "$name" 2>&1 | tail -50
fi
exit "$status"
