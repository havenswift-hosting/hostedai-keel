#!/bin/sh
set -eu

keel="${1:?Usage: tests/run-in-keel.sh <Keel source tree with its vendor folder installed>}"
here="$(cd "$(dirname "$0")/.." && pwd)"
into="$keel/tests/HostedAi"

rm -rf "$into"
mkdir -p "$into/tests"
cp -R "$here/extensions" "$here/addons" "$into/"
cp "$here"/tests/*.php "$into/tests/"

cd "$keel"
shift
php vendor/bin/phpunit "$@" tests/HostedAi/tests
