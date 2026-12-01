#!/bin/bash

# Bumps the version of a plugin bundled within the monorepo (plugins/{plugin}).
# Works like bin/bump-version.sh: the plugin's Package::VERSION (extra.shiptastic-plugin.package-file within the
# plugin's composer.json) and, in case the plugin ships a main plugin file (extra.shiptastic-plugin.main-file),
# the Version header are updated. For plugins available on wordpress.org (extra.shiptastic-plugin.wporg-slug) the
# "Stable tag" within the plugin's readme.txt is updated too.
#
# Usage: bin/bump-plugin-version.sh -p plugin [-s] [-c] [-v version]
#   -p  the plugin (directory name within plugins/), e.g. ups
#   -s  smooth bump: do not bump in case the passed version is not newer than the current version
#   -c  update the version within plugins/{plugin}/composer.json too (used on release branches only)
#   -v  the version to bump to, defaults to the next patch version

SMOOTH_BUMP=false
UPDATE_COMPOSER_VERSION=false
VERSION=''

PLUGIN=''

print_usage() {
  printf "./bump-plugin-version.sh -p plugin -s -c [-v version_string]"
}

while getopts 'p:scv:' flag; do
  case "${flag}" in
    p) PLUGIN="${OPTARG}" ;;
    s) SMOOTH_BUMP=true ;;
    c) UPDATE_COMPOSER_VERSION=true ;;
    v) VERSION="${OPTARG}" ;;
    *) print_usage
       exit 1 ;;
  esac
done

if [ -z "$PLUGIN" ]; then
  print_usage >&2
  exit 1
fi

PLUGIN_DIR="plugins/$PLUGIN"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

if ! PACKAGE_FILE_REL=$(php "$SCRIPT_DIR/plugin-info.php" "$PLUGIN" package-file 2>/dev/null); then
  echo "Unknown plugin $PLUGIN (missing extra.shiptastic-plugin in $PLUGIN_DIR/composer.json)." >&2
  exit 1
fi

MAIN_FILE_REL=$(php "$SCRIPT_DIR/plugin-info.php" "$PLUGIN" main-file)
PACKAGE_FILE="$PLUGIN_DIR/$PACKAGE_FILE_REL"
MAIN_FILE=""
COMPOSER_FILE="$PLUGIN_DIR/composer.json"

if [ -n "$MAIN_FILE_REL" ]; then
  MAIN_FILE="$PLUGIN_DIR/$MAIN_FILE_REL"
fi

if ! test -f "$PACKAGE_FILE"; then
  echo "Plugin package file $PACKAGE_FILE not found." >&2
  exit 1
fi

LATEST=$(perl -ne 'print $1 while /^\s*const\sVERSION\s=\s'\''(\d+\.\d+\.\d+)/sg' "$PACKAGE_FILE")

if [ -n "$MAIN_FILE" ] && test -f "$MAIN_FILE"; then
  LAST_MAIN_FILE=$(perl -ne 'print $1 while /^\s*\*\sVersion:\s(\d+\.\d+\.\d+)/sg' "$MAIN_FILE")
  LATEST=$(printf "$LATEST\n$LAST_MAIN_FILE" | sort -V -r | head -1)
fi
NEXT_VERSION=$(echo ${LATEST} | awk -F. -v OFS=. '{$NF += 1 ; print}')

# Set the version to next version in case no version has been passed
if [ "$VERSION" == "" ]; then
  VERSION=$NEXT_VERSION
else
  TMP_LAST=$(printf "$LATEST\n$VERSION" | sort -V -r | head -1)
  # Do not bump the version in smooth mode in case the version has already been bumped.
  if [ "$SMOOTH_BUMP" == "true" ] && [ "$TMP_LAST" == "$LATEST" ]; then
    NEXT_VERSION=$LATEST
  fi
fi

# Use the latest version: Either detected in files or from custom argument
NEW_VERSION=$(printf "$NEXT_VERSION\n$VERSION" | sort -V -r | head -1)

export NEW_VERSION

perl -pe '/^\s*const\sVERSION\s=\s/ and s/(\d+\.\d+\.\d+)/$2 . ("$ENV{'NEW_VERSION'}")/e' -i "$PACKAGE_FILE"

if [ -n "$MAIN_FILE" ] && test -f "$MAIN_FILE"; then
  perl -pe '/^\s*\*\sVersion:/ and s/(\d+\.\d+\.\d+)/$2 . ("$ENV{'NEW_VERSION'}")/e' -i "$MAIN_FILE"
fi

WPORG_SLUG=$(php "$SCRIPT_DIR/plugin-info.php" "$PLUGIN" wporg-slug)

if [ -n "$WPORG_SLUG" ] && test -f "$PLUGIN_DIR/readme.txt"; then
  perl -pe '/^Stable tag:/i and s/(\d+\.\d+\.\d+|trunk)/$2 . ("$ENV{'NEW_VERSION'}")/e' -i "$PLUGIN_DIR/readme.txt"
fi

if [ "$UPDATE_COMPOSER_VERSION" == "true" ]; then
  perl -pe '/^\s*"version":/ and s/(".+")/$2 . ("\"version\": \"$ENV{'NEW_VERSION'}\"")/e' -i "$COMPOSER_FILE"
fi

# Output the current version
echo $(perl -ne 'print $1 while /^\s*const\sVERSION\s=\s'\''(\d+\.\d+\.\d+(-(beta|alpha|dev))?)/sg' "$PACKAGE_FILE")
