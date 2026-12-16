#!/bin/sh
# Stand-in for git used by tests: echoes the auth header and the argv
# (including the clone URL) to stdout and stderr, then fails like git does.
echo "fake-git stdout: header=${GIT_CONFIG_VALUE_0} args=$*"
echo "fatal: unable to access '$*' with header '${GIT_CONFIG_VALUE_0}'" >&2
exit 128
