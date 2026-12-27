#!/bin/sh
# Exit 2 on stale or absent daily updates, same as a scanner error.
set -eu
fresh=$(find /var/lib/clamav -maxdepth 1 -type f \( -name daily.cld -o -name daily.cvd \) -size +0c -mmin -4320 -print -quit)
[ -n "$fresh" ] || exit 2
exec /usr/bin/clamscan "$@"
