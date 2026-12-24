#!/usr/bin/env bash
# The panel accepts openspout advisory PKSA-fzw3-cjhk-3239 (ignored in
# admin/composer.json) only while no Filament release can be installed with a
# fixed openspout (>= 5.16.1): Filament's import/export needs openspout ^4.
# This asks Composer's resolver whether some stable Filament release now
# accepts the fix, and fails once one does, so the acceptance cannot outlive
# its reason. Exit codes: 0 still blocked, 1 upgrade now (or the check broke).
set -u
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

resolve() {
    # The question is which releases exist, so Composer must not hide the
    # versions affected by the advisory (Composer 2.9 and 2.10 key names).
    printf '{"require": {"filament/filament": ">=4.0", "openspout/openspout": "%s"}, "minimum-stability": "stable", "config": {"audit": {"block-insecure": false}, "policy": {"advisories": {"block": false}}}}\n' "$1" \
        > "$work/composer.json"
    rm -f "$work/composer.lock"
    composer update --working-dir="$work" --dry-run --no-install --no-plugins --no-scripts \
        --ignore-platform-reqs --no-interaction --quiet
}

# Control: Filament with the openspout it supports today must resolve, or the
# check itself is broken (network, Packagist, Composer) and proves nothing.
resolve '^4.23'
control=$?
if [ "$control" -ne 0 ]; then
    echo "Could not resolve Filament with openspout ^4.23 (composer exit $control); the openspout check did not run."
    exit 1
fi

resolve '>=5.16.1'
case $? in
    2)
        echo "No Filament release accepts openspout >= 5.16.1 yet; PKSA-fzw3-cjhk-3239 stays accepted."
        exit 0 ;;
    0)
        echo "A Filament release now accepts openspout >= 5.16.1: upgrade the panel's Filament and openspout,"
        echo "then remove PKSA-fzw3-cjhk-3239 from admin/composer.json's audit ignore list."
        exit 1 ;;
    *)
        echo "Composer failed while resolving openspout >= 5.16.1; the openspout check did not run."
        exit 1 ;;
esac
