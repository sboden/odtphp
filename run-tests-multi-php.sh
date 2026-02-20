#!/usr/bin/env bash
#
# Run PHPUnit tests against multiple PHP versions using Docker.
#
# Usage:
#   ./run-tests-multi-php.sh                     # test all supported versions
#   ./run-tests-multi-php.sh 8.2 8.4             # test specific versions
#   ./run-tests-multi-php.sh --rebuild            # force rebuild of test images
#   ./run-tests-multi-php.sh -- --testdox         # pass extra args to PHPUnit
#   ./run-tests-multi-php.sh 8.3 -- --testdox     # combine both
#
# Docker images are built once and cached locally as odtphp-test:phpX.Y.
# A named Docker volume (odtphp_composer_cache) speeds up repeated Composer installs.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEFAULT_VERSIONS=("8.1" "8.2" "8.3" "8.4")

REBUILD=false
VERSIONS=()
PHPUNIT_ARGS=()

# ── Argument parsing ─────────────────────────────────────────────────────────

while [[ $# -gt 0 ]]; do
  case "$1" in
    --rebuild) REBUILD=true; shift ;;
    --)        shift; PHPUNIT_ARGS=("$@"); break ;;
    8.*)       VERSIONS+=("$1"); shift ;;
    -h|--help)
      sed -n '2,15p' "$0" | sed 's/^#//'
      exit 0
      ;;
    *) echo "Unknown option: $1  (try --help)" >&2; exit 1 ;;
  esac
done

[[ ${#VERSIONS[@]} -eq 0 ]] && VERSIONS=("${DEFAULT_VERSIONS[@]}")

# ── Colour helpers ────────────────────────────────────────────────────────────

if [[ -t 1 ]]; then
  RED='\033[0;31m' GREEN='\033[0;32m' YELLOW='\033[1;33m'
  BOLD='\033[1m'   RESET='\033[0m'
else
  RED='' GREEN='' YELLOW='' BOLD='' RESET=''
fi

header() { echo -e "\n${BOLD}$*${RESET}"; }
pass()   { echo -e "${GREEN}$*${RESET}"; }
fail()   { echo -e "${RED}$*${RESET}"; }
warn()   { echo -e "${YELLOW}$*${RESET}"; }

# ── Pre-flight checks ─────────────────────────────────────────────────────────

if ! command -v docker &>/dev/null; then
  echo "Error: Docker not found. Install Docker and try again." >&2
  exit 1
fi

if ! docker info &>/dev/null; then
  echo "Error: Docker daemon is not running." >&2
  exit 1
fi

# Shared Composer cache volume — avoids re-downloading packages on every run.
CACHE_VOL="odtphp_composer_cache"
docker volume create "$CACHE_VOL" &>/dev/null

# ── Build PHPUnit command string (safe for simple flag args) ──────────────────

PHPUNIT_CMD="vendor/bin/phpunit --configuration=phpunit.xml"
for arg in "${PHPUNIT_ARGS[@]+"${PHPUNIT_ARGS[@]}"}"; do
  PHPUNIT_CMD+=" $(printf '%q' "$arg")"
done

# ── Run tests per version ─────────────────────────────────────────────────────

PASS_VERSIONS=()
FAIL_VERSIONS=()

for version in "${VERSIONS[@]}"; do
  image_tag="odtphp-test:php${version}"

  header "══════════════════════════════════════════════"
  header "  PHP ${version}"
  header "══════════════════════════════════════════════"

  # Build (or reuse) the test image for this PHP version.
  if $REBUILD || ! docker image inspect "$image_tag" &>/dev/null; then
    echo "Building image ${image_tag} ..."
    docker build \
      --build-arg PHP_VERSION="$version" \
      --tag "$image_tag" \
      --file "$SCRIPT_DIR/Dockerfile.test" \
      "$SCRIPT_DIR" \
      --quiet
  else
    warn "  Reusing cached image ${image_tag}  (use --rebuild to refresh)"
  fi

  # Run the tests.
  # The project is mounted read-only at /src; we copy it to /app inside the
  # container so Composer and PHPUnit can write freely (vendor/, output files).
  exit_code=0
  docker run --rm \
    --volume "$SCRIPT_DIR:/src:ro" \
    --volume "$CACHE_VOL:/root/.composer/cache" \
    "$image_tag" \
    bash -c "
      set -e
      cp -r /src/. /app
      COMPOSER_ALLOW_SUPERUSER=1 composer update \
        --no-interaction --no-progress 2>&1
      $PHPUNIT_CMD
    " || exit_code=$?

  if [[ $exit_code -eq 0 ]]; then
    PASS_VERSIONS+=("$version")
  else
    FAIL_VERSIONS+=("$version")
  fi
done

# ── Summary ───────────────────────────────────────────────────────────────────

header "══════════════════════════════════════════════"
header "  Summary"
header "══════════════════════════════════════════════"

for v in "${PASS_VERSIONS[@]+"${PASS_VERSIONS[@]}"}"; do
  pass "  PHP ${v}  ✓ PASS"
done
for v in "${FAIL_VERSIONS[@]+"${FAIL_VERSIONS[@]}"}"; do
  fail "  PHP ${v}  ✗ FAIL"
done

echo ""
[[ ${#FAIL_VERSIONS[@]} -eq 0 ]] && exit 0 || exit 1
