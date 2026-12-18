#!/bin/bash
# build.sh [version] - build packages/<name>-<version>-x86_64-1.txz on a workstation (never on a server).
# Run from a plugin repository as kit/bin/build.sh, or through the repository's own build.sh.
# Reads plugin.conf. The version defaults to the .plg's &version; and must match it. The .plg's &md5; entity is
# updated from the built package and CHANGELOG.md is rebuilt from the .plg's <CHANGES>.
# Directory modes are forced (the build umask is not trusted) and the archive root is verified: a Slackware package
# extracts ./ over /, so a group-writable root entry would break the target system.
set -euo pipefail
KIT=$(cd "$(dirname "$0")/.." && pwd)
HERE=${PLUGIN_ROOT:-$(cd "$KIT/.." && pwd)}
# shellcheck disable=SC1091  # plugin.conf lives in the plugin repository
. "$HERE/plugin.conf"
: "${NAME:?plugin.conf: NAME}" "${TITLE:?plugin.conf: TITLE}" "${SUMMARY:?plugin.conf: SUMMARY}" "${PARENT:?plugin.conf: PARENT}"
: "${ABOUT_ORDER:?plugin.conf: ABOUT_ORDER}" "${REPO:?plugin.conf: REPO}"
: "${PURPOSE:?plugin.conf: PURPOSE, the one-line purpose installpkg shows (ex. PURPOSE=\"QNAP TL-D1600S enclosure support\")}"
EXEC=${EXEC:-}; SUPPORT=${SUPPORT:-$REPO/issues}; MENU_EXTRA=${MENU_EXTRA:-}
DRIVEMAP=${DRIVEMAP:-no}; DRIVEMAP_ORDER=${DRIVEMAP_ORDER:-}; ENCLOSURES=${ENCLOSURES:-no}; ENCLOSURES_ORDER=${ENCLOSURES_ORDER:-}; ENCLOSURE_BADGES=${ENCLOSURE_BADGES:-no}; ENCLOSURE_BADGE_PREFIX=${ENCLOSURE_BADGE_PREFIX:-}
AUTHOR=${AUTHOR:-the $TITLE project}
MORE=${MORE:-https://github.com/search?q=owner%3Aluuvasara+unraid&type=repositories}
MORE_LABEL=${MORE_LABEL:-our Unraid plugins on GitHub}
# plugin.conf values land in sed replacements and from there in pages, in PHP strings and in a shell string: one line each,
# and the characters sed, PHP and the shell read as their own are written so that the text arrives as it is in plugin.conf
for v in NAME TITLE SUMMARY PARENT ABOUT_ORDER REPO SUPPORT AUTHOR MORE MORE_LABEL MENU_EXTRA DRIVEMAP_ORDER ENCLOSURES_ORDER ENCLOSURE_BADGE_PREFIX; do
  case ${!v} in *$'\n'*) echo "FATAL: plugin.conf $v is more than one line"; exit 1 ;; esac
done
for v in NAME PARENT REPO SUPPORT MORE; do   # a name or an address: these go into PHP strings and into links as they are
  case ${!v} in *[\'\"\\\<\>\ ]*) echo "FATAL: plugin.conf $v holds a quote, a backslash, a space, < or >: ${!v}"; exit 1 ;; esac
done
sedval() { local v=$1; v=${v//\\/\\\\}; v=${v//&/\\&}; v=${v//|/\\|}; printf '%s' "$v"; }      # text for the right side of s|..|..|
phpval() { local v=$1; v=${v//\\/\\\\}; v=${v//\'/\\\'}; sedval "$v"; }                       # the same inside a PHP string '...'
shval() { local v=$1; v=${v//\'/\'\\\'\'}; sedval "$v"; }                                    # the same inside a shell string '...'
leftover() {   # a generated file that still holds a placeholder: a value brought one in, or the template has a new one
  local out rc=0
  out=$(grep -nE '@@[A-Z_]+@@' "$@") || rc=$?
  [ "$rc" = 1 ] && return 0
  [ "$rc" = 0 ] && echo "FATAL: a placeholder is left in a generated file (a plugin.conf value must not hold @@NAME@@ style text):" || echo "FATAL: the generated files could not be checked for placeholders (grep status $rc)"
  echo "$out"; exit 1
}
PLG=$HERE/$NAME.plg
PLGVER=$(sed -n 's/^ *<!ENTITY version *"\([^"]*\)">.*/\1/p' "$PLG")
VER=${1:-$PLGVER}
[ "$VER" = "$PLGVER" ] || { echo "FATAL: version $VER != $NAME.plg &version; $PLGVER (bump the .plg first)"; exit 1; }
[[ $VER =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?$ ]] || { echo "FATAL: version $VER is not YYYY.MM.DD[a-z]"; exit 1; }
OUT=$HERE/packages; mkdir -p "$OUT"
PKG=$OUT/$NAME-$VER-x86_64-1.txz
P=usr/local/emhttp/plugins/$NAME
ST=$(mktemp -d "$HERE/.build.XXXXXX"); trap 'rm -rf "$ST"' EXIT
chmod 755 "$ST"
# only what git tracks under src/: a merge or rename can leave empty or untracked directories in the work tree
UNTRACKED=$(git -C "$HERE" ls-files --others --exclude-standard -- src)
[ -z "$UNTRACKED" ] || { echo "FATAL: untracked files under src/ (git add or remove them):"; echo "$UNTRACKED"; exit 1; }
(cd "$HERE/src" && git ls-files -z --cached -- . | xargs -0 cp -a --parents -t "$ST/")
find "$ST" -type f \( -name '*.pyc' -o -name '__pycache__' \) -delete
# the shared runtime, by copy: nothing on a server depends on another plugin or on this kit
mkdir -p "$ST/$P/kit"
cp "$KIT/runtime/about.js" "$KIT/runtime/about.css" "$KIT/runtime/changes.php" "$KIT/runtime/install-notes.sh" "$ST/$P/kit/"
"$KIT/bin/changes-from-plg.sh" "$PLG" >"$ST/$P/kit/changes.txt"
# the licence travels with the package; a plugin without its own copy has the kit's, the same text
LIC=$HERE/LICENSE; [ -f "$LIC" ] || LIC=$KIT/LICENSE
cp "$LIC" "$ST/$P/LICENSE"
# install/slack-desc: installpkg shows it under "PACKAGE DESCRIPTION:" (empty without it) and keeps it in the package database
mkdir -p "$ST/install"
"$KIT/bin/slack-desc.sh" "$NAME" "$PURPOSE" "$SUMMARY" "$REPO" >"$ST/install/slack-desc"
TOPVER=$(sed -n '1s/^###//p' "$ST/$P/kit/changes.txt")
[ "$TOPVER" = "$VER" ] || { echo "FATAL: <CHANGES> starts with $TOPVER, not $VER (add this version's changes first)"; exit 1; }
# the About page and the install message read this text line by line: a line is a version, one change, or empty
if ODD=$(grep -nvE '^(###.*|- .*|)$' "$ST/$P/kit/changes.txt"); then
  echo "FATAL: <CHANGES> of $NAME.plg: each line is ###<version>, '- <one change>' or empty; a change is one line. Not so (line of the block: text):"; echo "$ODD"; exit 1
elif [ $? != 1 ]; then echo "FATAL: <CHANGES> of $NAME.plg could not be checked"; exit 1
fi
SUBST=(-e "s|@@NAME@@|$(sedval "$NAME")|g" -e "s|@@TITLE@@|$(sedval "$TITLE")|g" -e "s|@@TITLE_PHP@@|$(phpval "$TITLE")|g" -e "s|@@BADGE_PREFIX_PHP@@|$(phpval "$ENCLOSURE_BADGE_PREFIX")|g" -e "s|@@SUMMARY@@|$(sedval "$SUMMARY")|g" -e "s|@@PARENT@@|$(sedval "$PARENT")|g"
       -e "s|@@MENU@@|$(sedval "$PARENT:$ABOUT_ORDER${MENU_EXTRA:+ $MENU_EXTRA}")|g" -e "s|@@REPO@@|$(sedval "$REPO")|g" -e "s|@@SUPPORT@@|$(sedval "$SUPPORT")|g" -e "s|@@AUTHOR@@|$(sedval "$AUTHOR")|g" -e "s|@@MORE@@|$(sedval "$MORE")|g" -e "s|@@MORE_LABEL@@|$(phpval "$MORE_LABEL")|g")
sed "${SUBST[@]}" "$KIT/runtime/about.page.in" >"$ST/$P/${PARENT}About.page"
sed -i "s|@@TITLE@@|$(shval "$TITLE")|g" "$ST/$P/kit/install-notes.sh"
GEN=("$ST/$P/${PARENT}About.page" "$ST/$P/kit/install-notes.sh")   # what the build writes from templates
# the drive map and the enclosure profiles: the libraries always, for any script of the plugin; the endpoint and the Drives tab when asked
cp "$KIT/runtime/drivemap/DriveMap.php" "$KIT/runtime/drivemap/Enclosure.php" "$KIT/runtime/drivemap/DriveState.php" \
   "$KIT/runtime/drivemap/Locate.php" "$KIT/runtime/drivemap/EnclosureView.php" "$ST/$P/kit/"
mkdir -p "$ST/$P/kit/enclosures"; cp "$KIT"/runtime/drivemap/enclosures/*.json "$ST/$P/kit/enclosures/"
case $DRIVEMAP in
  yes) [ -n "$DRIVEMAP_ORDER" ] || { echo "FATAL: plugin.conf DRIVEMAP=yes needs DRIVEMAP_ORDER, the tab position"; exit 1; }
       cp "$KIT/runtime/drivemap/drivemap.php" "$KIT/runtime/drivemap/drivemap.js" "$KIT/runtime/drivemap/drivemap.css" "$ST/$P/kit/"
       sed "${SUBST[@]}" -e "s|@@DRIVEMAP_ORDER@@|$DRIVEMAP_ORDER|g" "$KIT/runtime/drivemap/drives.page.in" >"$ST/$P/${PARENT}Drives.page"; GEN+=("$ST/$P/${PARENT}Drives.page") ;;
  no) ;;
  *) echo "FATAL: plugin.conf DRIVEMAP is yes or no, not $DRIVEMAP"; exit 1 ;;
esac
# the Enclosures tab (front view, bay table, Locate, cabling, PCIe links); the bay labels on the Main page; both use the endpoint
case $ENCLOSURE_BADGES in yes|no) ;; *) echo "FATAL: plugin.conf ENCLOSURE_BADGES is yes or no, not $ENCLOSURE_BADGES"; exit 1 ;; esac
if [ "$ENCLOSURES" = yes ] || [ "$ENCLOSURE_BADGES" = yes ]; then
  cp "$KIT/runtime/drivemap/enclosures.php" "$KIT/runtime/drivemap/enclosures.js" "$KIT/runtime/drivemap/enclosures.css" "$ST/$P/kit/"
fi
if [ "$ENCLOSURE_BADGES" = yes ]; then
  cp "$KIT/runtime/drivemap/enclosure-badges.js" "$ST/$P/kit/"
  sed "${SUBST[@]}" "$KIT/runtime/drivemap/badges.page.in" >"$ST/$P/${PARENT}Badges.page"; GEN+=("$ST/$P/${PARENT}Badges.page")
fi
case $ENCLOSURES in
  yes) [ -n "$ENCLOSURES_ORDER" ] || { echo "FATAL: plugin.conf ENCLOSURES=yes needs ENCLOSURES_ORDER, the tab position"; exit 1; }
       sed "${SUBST[@]}" -e "s|@@ENCLOSURES_ORDER@@|$ENCLOSURES_ORDER|g" -e "s|@@ENCLOSURE_BADGES@@|$ENCLOSURE_BADGES|g" "$KIT/runtime/drivemap/enclosures.page.in" >"$ST/$P/${PARENT}Enclosures.page"; GEN+=("$ST/$P/${PARENT}Enclosures.page") ;;
  no) ;;
  *) echo "FATAL: plugin.conf ENCLOSURES is yes or no, not $ENCLOSURES"; exit 1 ;;
esac
leftover "${GEN[@]}"
find "$ST" -type d -exec chmod 755 {} +
find "$ST" -type f -exec chmod 644 {} +
chmod 755 "$ST/$P/kit/install-notes.sh"
for f in $EXEC; do
  [ -f "$ST/$f" ] || { echo "FATAL: plugin.conf EXEC names a missing file: $f"; exit 1; }
  chmod 755 "$ST/$f"
  case $(sed -n 1p "$ST/$f") in *bash*|*/sh*) bash -n "$ST/$f" ;; *php*) php -l "$ST/$f" >/dev/null ;; esac
done
while IFS= read -r -d '' f; do
  LINT=$(php -d short_open_tag=1 -l "$f" 2>&1) || { echo "FATAL: php -l failed: $LINT"; exit 1; }
done < <(find "$ST/$P" \( -name '*.page' -o -name '*.php' \) -print0)
# packages/ holds the current build and the one before it: right after a release, raw.githubusercontent.com can serve
# the previous .plg for some minutes, and that .plg must still find its package. Older ones are removed.
KEEP=$(for f in "$OUT/$NAME"-*-x86_64-1.txz; do
         [ -e "$f" ] && [ "$f" != "$PKG" ] || continue
         v=${f#"$OUT/$NAME"-}; printf '%s\t%s\n' "${v%-x86_64-1.txz}" "$f"
       done | sort -V -k1,1 | tail -n 1 | cut -f2)
for f in "$OUT/$NAME"-*-x86_64-1.txz; do
  [ -e "$f" ] || continue
  [ "$f" = "$KEEP" ] || rm -f "$f" "$f.md5"
done
# members named like makepkg's ("install/slack-desc", not "./install/slack-desc"): installpkg reads install/ by that name only
tar -C "$ST" --owner=root --group=root --numeric-owner --sort=name --mtime="$(tr . - <<<"${VER:0:10}") 00:00:00 UTC" \
    --transform='s,^\./\(.\),\1,' -cJf "$PKG" .
MEMBERS=$(tar -tJf "$PKG")   # listed first: grep -q on the pipe would end tar early, a SIGPIPE under pipefail
grep -qx 'install/slack-desc' <<<"$MEMBERS" || { echo "FATAL: install/slack-desc not at the archive's top"; rm -f "$PKG"; exit 1; }
ROOT=$(tar -tJvf "$PKG" | sed -n 1p)   # sed reads all input: head -1 + pipefail = SIGPIPE
echo "archive root entry: $ROOT"
case "$(awk '{print $1}' <<<"$ROOT")" in drwxr-xr-x) ;; *) echo "FATAL: archive root is not drwxr-xr-x"; rm -f "$PKG"; exit 1 ;; esac
tar -tJvf "$PKG" | awk '$1 ~ /^d/ && $1 != "drwxr-xr-x" {bad=1; print "FATAL dir mode: " $0} END{exit bad}'
tar -tJvf "$PKG" | awk '$2 != "0/0" {bad=1; print "FATAL owner: " $0} END{exit bad}'
(cd "$OUT" && md5sum "$(basename "$PKG")" >"$(basename "$PKG").md5")
MD5=$(cut -d' ' -f1 "$PKG.md5")
sed -i "s|^\( *<!ENTITY md5 *\)\"[^\"]*\">|\1\"$MD5\">|" "$PLG"
grep -q "<!ENTITY md5 *\"$MD5\">" "$PLG" || { echo "FATAL: could not write md5 into $PLG"; exit 1; }
php -r '$d=new DOMDocument(); exit(@$d->load($argv[1], LIBXML_NOENT) ? 0 : 1);' "$PLG" || { echo "FATAL: $PLG is not well-formed XML"; exit 1; }
{ echo "# Changelog"; echo
  echo "Copied by the build from the <CHANGES> block of $NAME.plg; edit the .plg, not this file."; echo
  "$KIT/bin/changes-from-plg.sh" "$PLG" | sed -e 's/^###/## /'
} >"$HERE/CHANGELOG.md"
echo "built $PKG"; cat "$PKG.md5"
