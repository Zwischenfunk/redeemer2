# Shared definitions of the release scripts; source it, do not run it.
# shellcheck shell=bash

# Release VERSION: x.y.z with an optional -suffix (e.g. 1.2.3-rc.1), without a leading v.
# shellcheck disable=SC2034 # used by the scripts that source this file
RELEASE_VERSION_RE='[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?'
