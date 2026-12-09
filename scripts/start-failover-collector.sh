#!/bin/sh
set -eu
# Both supervisors set the working directory to the pinned release.
case "${COLLECTOR_RELEASE:-}" in ''|*[!0-9a-f]*) exit 78;; esac
[ "${#COLLECTOR_RELEASE}" = 64 ]
printf '%s  collector.sha256\n' "$COLLECTOR_RELEASE" | sha256sum -c - >/dev/null
sha256sum -c collector.sha256 >/dev/null
[ -f "${APP_CONFIG_CACHE:?missing isolated config cache}" ] && [ -r "$APP_CONFIG_CACHE" ] || exit 78
exec php -d display_errors=0 -d memory_limit=144M artisan machines:collect-failover-sources
