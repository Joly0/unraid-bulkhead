#!/bin/bash
# build.sh [version] - build the package with the shared plugin kit (kit/). Workstation only, never on a server.
# The killer (src/usr/local/sbin/bulkhead-oomd) is built separately, in a container: tools/oomd/build.sh VERSION.
exec "$(dirname "$0")/kit/bin/build.sh" "$@"
