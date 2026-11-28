#!/usr/bin/env bash
# Checks the installed PHP against installer/php-security.conf. Sourced by
# setup.sh; kept free of anything newer than bash 3.2 so it can be tested on a Mac.

# php_version_ge A B: succeeds when version A is the same as or newer than B.
# Versions are numbers separated by dots (8.5.12); anything after the numbers
# (such as -dev or RC1) is ignored. Numbers are compared as numbers, so 8.5.9 is
# older than 8.5.12.
php_version_ge() {
    local a=${1%%[!0-9.]*} b=${2%%[!0-9.]*}
    local IFS=.
    # shellcheck disable=SC2206
    local -a x=($a) y=($b)
    local i n=${#x[@]} xi yi
    if [ "${#y[@]}" -gt "$n" ]; then n=${#y[@]}; fi
    for ((i = 0; i < n; i++)); do
        xi=$((10#${x[i]:-0}))
        yi=$((10#${y[i]:-0}))
        if [ "$xi" -gt "$yi" ]; then return 0; fi
        if [ "$xi" -lt "$yi" ]; then return 1; fi
    done
    return 0
}

# php_package_version PACKAGE: the installed version of a Debian package, or nothing.
php_package_version() {
    dpkg-query -W -f='${Version}' "$1" 2>/dev/null || true
}

# php_package_fixed SPECS: succeeds when any "deb:PACKAGE=VERSION" in SPECS is
# installed at that version or newer (compared the way dpkg compares versions).
# This is how Ubuntu's fixed builds are recognised: their upstream version stays
# 8.5.4, and only the package revision (8.5.4-0ubuntu1.5) tells.
php_package_fixed() {
    local spec package required installed
    for spec in $1; do
        spec=${spec#deb:}
        package=${spec%%=*}
        required=${spec#*=}
        installed="$(php_package_version "$package")"
        if [ -n "$installed" ] && dpkg --compare-versions "$installed" ge "$required" 2>/dev/null; then
            return 0
        fi
    done
    return 1
}

# php_changelog_text FILE: the text of a changelog, plain or gzipped.
php_changelog_text() {
    case "$1" in
        *.gz) gzip -dc "$1" 2>/dev/null ;;
        *) cat "$1" 2>/dev/null ;;
    esac
}

# php_security_gaps CONF VERSION CHANGELOG: prints, one per line, the flaws in
# CONF that this PHP is not known to have fixed. VERSION is the full PHP
# version (8.5.4); CHANGELOG is the package changelog, which may not exist.
# A flaw counts as fixed by the upstream version, by the CVE in the changelog,
# or by a distribution package build that is at least as new as the fixed one.
php_security_gaps() {
    local conf=$1 version=${2%%[!0-9.]*} changelog=$3
    local branch="${version%.*}" cve rest pair minimum debs

    if [ ! -r "$conf" ]; then return 0; fi

    while read -r cve rest; do
        case "$cve" in ''|'#'*) continue ;; esac

        minimum="" debs=""
        for pair in $rest; do
            case "$pair" in
                "$branch="*) minimum="${pair#*=}" ;;
                # Only the package of the PHP branch that is running: a fixed php8.3 says nothing about php8.5.
                "deb:php$branch-"*=*) debs="$debs $pair" ;;
            esac
        done
        if [ -z "$minimum" ]; then continue; fi

        if php_version_ge "$version" "$minimum"; then continue; fi
        # The whole id, not part of a longer one: CVE-2026-1096180 is not CVE-2026-109618.
        if [ -r "$changelog" ] && php_changelog_text "$changelog" | grep -Eq "(^|[^0-9A-Za-z-])${cve}([^0-9]|\$)"; then continue; fi

        if php_package_fixed "$debs"; then continue; fi

        printf '%s\n' "$cve"
    done < "$conf"
}

# ----------------------------------------------------------------- nginx and updates
# The same idea for nginx (installer/nginx-security.conf), and a look at which updates of nginx,
# PHP and Docker are waiting. Both only inform: nothing is installed or restarted here.

# host_os_key: "debian-13" or "ubuntu-24.04", the name a fixed package build is listed under in
# nginx-security.conf (builds of different distributions cannot be compared with each other).
# OS_RELEASE_FILE is for tests.
host_os_key() {
    local file="${OS_RELEASE_FILE:-/etc/os-release}" id version
    [ -r "$file" ] || return 0
    id="$(sed -n 's/^ID=//p' "$file" | head -n 1 | tr -d '"' | tr 'A-Z' 'a-z')"
    version="$(sed -n 's/^VERSION_ID=//p' "$file" | head -n 1 | tr -d '"')"
    if [ -n "$id" ] && [ -n "$version" ]; then printf '%s-%s\n' "$id" "$version"; fi
}

# nginx_package_fixed SPECS OSKEY: succeeds when a "OSKEY:PACKAGE=VERSION" in SPECS is installed at
# that version or newer. Only the entries of this distribution count.
nginx_package_fixed() {
    local spec package required installed
    for spec in $1; do
        case "$spec" in
            "$2:"*)
                spec=${spec#*:}
                package=${spec%%=*}
                required=${spec#*=}
                installed="$(php_package_version "$package")"
                if [ -n "$installed" ] && dpkg --compare-versions "$installed" ge "$required" 2>/dev/null; then
                    return 0
                fi
                ;;
        esac
    done
    return 1
}

# nginx_security_gaps CONF VERSION CHANGELOG OSKEY: prints, one per line, the flaws in CONF that
# this nginx is not known to have fixed. A flaw counts as fixed by the upstream version (when its
# branch is listed: 1.30=1.30.7), by the CVE in the package changelog, or by a distribution build
# at least as new as the fixed one. Unlike PHP, a branch that is not listed IS judged, by the
# changelog and the distribution build only: Debian's 1.26.3 gets its fixes as backports.
nginx_security_gaps() {
    local conf=$1 version=${2%%[!0-9.]*} changelog=$3 oskey=$4
    local branch="${version%.*}" cve rest pair minimum debs

    if [ ! -r "$conf" ]; then return 0; fi

    while read -r cve rest; do
        case "$cve" in ''|'#'*) continue ;; esac

        minimum="" debs=""
        for pair in $rest; do
            case "$pair" in
                "$branch="*) minimum="${pair#*=}" ;;
                *:*=*) debs="$debs $pair" ;;
            esac
        done

        if [ -n "$minimum" ] && php_version_ge "$version" "$minimum"; then continue; fi
        if [ -r "$changelog" ] && php_changelog_text "$changelog" | grep -Eq "(^|[^0-9A-Za-z-])${cve}([^0-9]|\$)"; then continue; fi
        if nginx_package_fixed "$debs" "$oskey"; then continue; fi

        printf '%s\n' "$cve"
    done < "$conf"
}

# pending_host_updates: reads the output of `apt-get -s dist-upgrade` and prints, one per line,
# "KIND NAME INSTALLED AVAILABLE" for each pending upgrade of nginx, PHP or Docker. KIND is
# security (from the distribution's security archive), vendor (another repository, such as
# Docker's) or update (the distribution's ordinary updates). Everything else is ignored.
pending_host_updates() {
    awk '
        /^Inst / && $3 ~ /^\[/ {
            name = $2
            if (name !~ /^(nginx(-[a-z0-9.+-]+)?|libnginx-mod-[a-z0-9.+-]+|php([0-9]+\.[0-9]+)?(-[a-z0-9.+-]+)?|docker-ce|docker-ce-cli|docker-ce-rootless-extras|docker\.io|containerd|containerd\.io|runc)$/) next
            installed = $3; gsub(/[\[\]]/, "", installed)
            available = substr($4, 2)
            origins = $0
            sub(/^[^(]*\([^ ]+ /, "", origins)
            sub(/\).*$/, "", origins)
            kind = "update"
            if (tolower(origins) ~ /security/) kind = "security"
            else if (origins !~ /^(Debian|Ubuntu):/) kind = "vendor"
            print kind, name, installed, available
        }
    '
}
