#!/usr/bin/bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"
# The web server has to be able to read what is written here, whatever the umask of root is.
umask 022

# As root Composer asks whether to go on every time it starts, and with the site closed that keeps it closed.
export COMPOSER_ALLOW_SUPERUSER=1

usage(){
    cat << "EOF"
Usage:
./update.sh --> Upgrade to the latest release
./update.sh release $release_version --> Upgrade to this release
./update.sh master --> Upgrade to the latest master version
./update.sh rollback --> Go back to the version and the database from before the last upgrade
./update.sh release-nogit --> Upgrade to the current release version without git(You will need to manually download the latest release version)
The site answers 503 until the upgrade is done. The database, .config.php and appprofile.php are backed up to
storage/backups first and put back if the upgrade fails; add --no-backup to do without that. If update.sh itself was
killed, run it again: it goes on if it can, otherwise it goes back to what was there before, then upgrade again. Or go
back with ./update.sh rollback.
EOF
}

maintenance=storage/maintenance
last_update=storage/backups/last-update

step=''
started=0
old_rev=''
config_merged=0
answered=0
closed=0
# no, code: only the code and the dependencies, yes: the database and the configuration as well
changed=no
tmp_dir=''
composer=()
skip_backup=0
backup_file=''
code_goes_back=0
run_again=./update.sh

on_exit(){
    local status=$?
    trap '' INT TERM
    set +e
    [[ -n $tmp_dir ]] && rm -rf "$tmp_dir"

    if [[ $status -ne 0 ]]; then
        failed "$status"
    elif [[ $closed -eq 1 ]]; then
        open_site
    fi
    give_back
    exit "$status"
}
trap on_exit EXIT

# Before the checkout changes nothing needs undoing. After it the code, vendor and, once they may have changed, the
# configuration and the database go back to what they were.
failed(){
    local failed_at=$step
    echo
    echo "Error: update failed at step: $step (exit code $1)."

    if [[ $started -eq 0 ]]; then
        if [[ $code_goes_back -eq 1 && -n $old_rev ]]; then
            # The other update.sh does it again and then finds nothing to write, so that no file is left to root.
            find_composer && put_code "$old_rev"
        fi
        [[ $closed -eq 1 ]] && open_site
        if [[ $command == from-xcat ]]; then
            echo "Nothing has been changed in the database. Fix the problem above and run the same command again."
            [[ $failed_at == backup ]] && echo "Or, without a backup: $run_again --no-backup"
        else
            echo "Nothing has been changed. Fix the problem above and run update.sh again."
            [[ $step == backup ]] && echo "To update without a backup, add --no-backup."
        fi
    elif [[ $step == 'going back' ]]; then
        echo "Fix the problem above and run ./update.sh rollback again. The site answers 503 until then."
    elif [[ -z $old_rev ]]; then
        open_site
        echo "The files were replaced by hand, so update.sh cannot roll them back."
        if [[ -n $backup_file ]]; then
            echo "Restore the database and the configuration first, and answer y, then N: php xcat Restore $backup_file"
        fi
        echo "Put the previous release back, delete $maintenance if it is there, then run:"
        echo "${composer[*]} install --no-dev --optimize-autoloader"
    else
        undo
    fi
}

undo(){
    echo
    echo "Going back to $(git describe --tags --always "$old_rev") ..."

    if ! go_back failed; then
        echo "That did not work. Fix the problem above and run: $run_again rollback"
        echo "The site answers 503 until then."
        return
    fi

    if [[ $changed == yes && -z $backup_file ]]; then
        if [[ $config_merged -eq 1 ]]; then
            cp config/.config.php.bak config/.config.php
        fi
        echo "Code and dependencies are what they were. There is no backup to restore, so what the migration did"
        echo "stays in the database. Fix the cause and run update.sh again: it goes on with the migration that"
        echo "failed, which starts again from its first statement."
    else
        echo "Code, dependencies, configuration and database are what they were before the update."
        echo "Fix the problem above and run the same command again. If the update had been cut off before, just run it again."
    fi
    open_site
}

# The code, the dependencies and, if they may have changed, the configuration and the database. With "failed" what is
# saved of the present state is deleted some day, see src/Services/UpgradeBackups.php.
go_back(){
    if [[ $changed != yes || -z $backup_file ]]; then
        put_code "$old_rev"
    elif can_back_up "$old_rev"; then
        put_code "$old_rev" && php xcat Restore "$backup_file" "$@" <<< y
    else
        php xcat Restore "$backup_file" "$@" <<< y && changed=code && note && put_code "$old_rev"
    fi
}

put_code(){
    local kept=''
    if is_old "$1"; then
        kept=$(mktemp -d)
        cp public/index.php xcat update.sh "$kept"
    fi
    git reset --hard "$1" || return
    if [[ -n $kept ]]; then
        # Until open_site, so that the site stays closed and ./update.sh rollback can be run again.
        cat "$kept/index.php" > public/index.php
        cat "$kept/xcat" > xcat
        cat "$kept/update.sh" > update.sh
        rm -rf "$kept"
    fi
    rm -rf storage/framework/smarty/compile/* &&
        "${composer[@]}" install --no-dev --optimize-autoloader
}

# Releases up to 26.3 do not, and have neither Backup nor Restore.
looks_at_maintenance(){
    git cat-file -e "$1:src/Command/Restore.php" 2> /dev/null
}

is_old(){
    ! looks_at_maintenance "$1"
}

# The revision that was here last and that this holds for
last_rev(){
    local rev
    for rev in $(git reflog -n 50 --format=%H); do
        if "$1" "$rev"; then
            echo "$rev"
            return
        fi
    done
}

can_back_up(){
    looks_at_maintenance "$1" || return
    # shellcheck disable=SC2016
    [[ $(php -r 'require "config/.config.php"; echo $_ENV["db_driver"] ?? "";') != sqlsrv ]] ||
        git cat-file -e "$1:src/Services/SqlServerBackup.php" 2> /dev/null
}

# What root has written goes to the owner of the directory that it is in. An upgrade does not write what is left out.
give_back(){
    [[ $(id -u) -eq 0 ]] || return 0
    # shellcheck disable=SC2016
    php -r '
        $left_out = ["./config/.config.php", "./config/appprofile.php", "./config/surge.conf", "./config/surfboard.conf",
            "./local", "./public/local"];
        $walk = function (string $directory, int $user, int $group) use (&$walk, $left_out): void {
            foreach (array_diff(scandir($directory) ?: [], [".", ".."]) as $name) {
                $path = $directory . "/" . $name;
                if (in_array($path, $left_out) || ! $file = lstat($path)) {
                    continue;
                }
                if ($file["uid"] === 0 && $user !== 0) {
                    lchown($path, $file["uid"] = $user);
                    lchgrp($path, $file["gid"] = $group);
                }
                if (is_dir($path) && ! is_link($path)) {
                    $walk($path, $file["uid"], $file["gid"]);
                }
            }
        };
        $walk(".", fileowner("."), filegroup("."));
    '
    if [[ -d .git ]]; then
        # Or git writes all of these files again, as root, the next time.
        git update-index -q --refresh > /dev/null
        chown --reference=.git .git/index
    fi
}

# Composer evaluates the target's own composer.json and composer.lock against the
# running PHP, so a PHP or extension the target needs stops the update before the
# checkout changes.
check_platform(){
    step='checking PHP and extensions'
    if [[ -n ${1:-} ]]; then
        tmp_dir=$(mktemp -d)
        git show "$1:composer.json" > "$tmp_dir/composer.json"
        git show "$1:composer.lock" > "$tmp_dir/composer.lock"
    fi
    if ! "${composer[@]}" check-platform-reqs --lock --no-dev --working-dir="${tmp_dir:-.}"; then
        echo "PHP $(php -r 'echo PHP_VERSION;') does not meet the requirements listed above, or this Composer"
        echo "is too old to check them. Upgrade PHP, install the listed extensions or update Composer first,"
        echo "then run update.sh again."
        return 1
    fi
}

lock(){
    step='checking for another update'
    exec 9> storage/update.lock
    if ! flock -n 9; then
        echo "Another update is running."
        return 1
    fi
}

find_composer(){
    step='checking composer'
    # Cron starts with a shorter PATH.
    PATH=$PATH:/usr/local/bin
    if [[ -f composer.phar ]]; then
        composer=(php composer.phar)
    elif command -v composer > /dev/null; then
        composer=(composer)
    else
        echo "Neither composer.phar in this directory nor composer on PATH was found."
        echo "Install Composer as described in the installation guide."
        return 1
    fi
}

preflight(){
    find_composer
    check_platform "${1:-}"
    step='checking permissions'
    local path
    for path in . config config/.config.php storage vendor; do
        if [[ ! -w $path ]]; then
            echo "$(id -un) cannot write to $path. Run update.sh as the user who owns the files."
            return 1
        fi
    done
    if [[ -n ${1:-} ]]; then
        step='downloading the dependencies'
        "${composer[@]}" install --download-only --no-dev --working-dir="$tmp_dir"
    fi
}

# What the site says to a request with the key. Asked on this host, so that no CDN is in between.
ask(){
    local url host port=443 path=$1
    shift
    # shellcheck disable=SC2016
    url=$(php -r 'require "config/.config.php"; echo $_ENV["baseUrl"];')
    host=${url#*://}
    host=${host%%/*}
    if [[ $host == *:* ]]; then
        port=${host##*:}
        host=${host%:*}
    fi
    curl -ks --max-time 20 --resolve "$host:$port:127.0.0.1" -H "X-Maintenance: ${SSPANEL_MAINTENANCE:-}" "$@" "$url$path"
}

answers(){
    [[ $(ask /healthz) == '{"status":'* ]]
}

# 000 if nothing can be asked here
status_of(){
    ask "$1" -o /dev/null -w '%{http_code}' || true
}

reload_php(){
    [[ $(id -u) -eq 0 ]] || return
    local process reloaded=1
    for process in /proc/[0-9]*; do
        if grep -aqs '^php-fpm: master process' "$process/cmdline"; then
            kill -USR2 "${process#/proc/}" && reloaded=0
        fi
    done
    return $reloaded
}

open_site(){
    if [[ -d .git ]] && is_old HEAD; then
        git checkout -q -- public/index.php xcat update.sh
    fi
    # Asked with the key, index.php also empties the opcache of PHP-FPM.
    if [[ $(status_of /healthz) == 000 ]]; then
        reload_php || true
    fi
    rm -f "$maintenance"
}

# The file keeps what is needed to go on or to go back if update.sh is killed: the key that public/index.php and xcat
# let through, whether anything has been changed yet, the revision and the backup from before the upgrade.
note(){
    printf '%s\n' "$SSPANEL_MAINTENANCE" "$changed" "$old_rev" "$backup_file" \
        "$(date '+%F %T') update.sh closed the site. If it is not running any more, run ./update.sh again:" \
        "it goes on if it can, otherwise it goes back to what was there before, then upgrade again. Or go back with: ./update.sh rollback" > "$maintenance"
}

read_note(){
    { read -r SSPANEL_MAINTENANCE; read -r changed; read -r old_rev; read -r backup_file; } < "$maintenance"
    # php xcat V2board import or Restore has closed the site.
    if [[ $changed == import || $changed == restore ]] || ! flock -n "$maintenance" true; then
        tail -n +5 "$maintenance"
        exit 1
    fi
    export SSPANEL_MAINTENANCE
}

lock_site(){
    step='closing the site'
    SSPANEL_MAINTENANCE=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
    export SSPANEL_MAINTENANCE
    closed=1
    note
    if [[ -n ${1:-} ]] && is_old HEAD && looks_at_maintenance "$1"; then
        git show "$1:public/index.php" > public/index.php
        git show "$1:xcat" > xcat
    fi
    if [[ -z $old_rev ]] || is_old "$old_rev"; then
        wait_until_closed
    fi
}

# With opcache.validate_timestamps=0 PHP-FPM goes on with the index.php of before, which does not look at $maintenance.
wait_until_closed(){
    local status try
    for try in 1 2 3 4 5 6 7 8; do
        status=$(SSPANEL_MAINTENANCE='' status_of /auth/login)
        [[ $status == 503 ]] && return
        if [[ $status == 000 || $try -eq 4 ]]; then
            reload_php || break
        fi
        [[ $status == 000 ]] && break
        sleep 1
    done
    [[ $status == 000 ]] && return
    if [[ $(id -u) -eq 0 ]]; then
        echo "The site is still open, because PHP goes on with the files it has in memory. Restart it, then run this again."
    else
        echo "The site is still open, because PHP-FPM goes on with the files it has in memory (opcache.validate_timestamps=0)."
        echo "Only root can have it take the new ones. Run this again as root; the files stay those of their owner."
    fi
    return 1
}

close_site(){
    if [[ -s $maintenance ]]; then
        read_note
        if [[ $changed == no && ( ! -f $backup_file || $old_rev != $(git rev-parse HEAD) ) ]]; then
            backup_file=''
            open_site
        fi
    fi
    if [[ $changed != no ]]; then
        echo "Going on with an update that was cut off."
        started=1
    else
        old_rev=''
        if [[ -d .git ]]; then
            old_rev=$(git rev-parse HEAD)
        fi
        if answers || { [[ -n $old_rev ]] && is_old HEAD && [[ $(status_of /auth/login) == 200 ]]; }; then
            answered=1
        fi
    fi
    lock_site "${1:-}"
}

backup(){
    [[ $skip_backup -eq 1 || -n $backup_file || $changed == yes ]] && return
    step='backup'
    local output
    output=$(php xcat Backup upgrade) || { echo "$output"; return 1; }
    echo "$output"
    backup_file=$(sed -n 's/^备份完成：//p' <<< "$output")
    [[ -n $backup_file ]]
    note
}

# Before anything is changed: the code that can make the backup only comes with the new version.
check_backup_tool(){
    step='looking for mariadb-dump'
    if [[ $skip_backup -eq 0 ]] && is_old HEAD && ! command -v mariadb-dump mysqldump > /dev/null; then
        echo "Neither mariadb-dump nor mysqldump was found, and without them there is no backup. Install mariadb-client on"
        echo "Debian or Ubuntu, mariadb on CentOS, RHEL or Fedora. To update without a backup, add --no-backup."
        return 1
    fi
}

checkout(){
    started=1
    if [[ $changed == no ]]; then
        changed=code
    fi
    note
    step='checkout'
    git reset --hard "$1"
}

upgrade(){
    started=1
    step='clearing template cache'
    rm -rf storage/framework/smarty/compile/*
    step='composer install'
    "${composer[@]}" install --no-dev --optimize-autoloader
    backup
    step='updating .config.php'
    changed=yes
    note
    php xcat Update
    config_merged=1
    step='migration'
    php xcat Migration "$1"
    step='importing settings'
    php xcat Tool importSetting
}

check(){
    if [[ $answered -eq 0 ]]; then
        echo "The site could not be asked for /healthz from this host before the update, so it was not checked after it."
        [[ $(id -u) -eq 0 ]] || echo "If your php.ini has opcache.validate_timestamps=0, restart PHP-FPM."
        return
    fi
    step='checking the site'
    # The request that empties the opcache can still be answered from it.
    answers || true
    for _ in 1 2 3 4 5; do
        # opcache looks for changed files every two seconds
        sleep 3
        if answers; then
            return
        fi
    done
    echo "The site does not answer any more."
    return 1
}

update(){
    check_backup_tool
    preflight "$1"
    close_site "$1"
    if [[ $changed == no ]] && can_back_up HEAD; then
        backup
    fi
    checkout "$1"
    upgrade "$2"
    check
    if [[ $old_rev == "$1" ]]; then
        echo "Update completed."
    elif [[ -n $backup_file ]]; then
        echo "$old_rev $backup_file" > "$last_update"
        php xcat Backup finish "$backup_file" || true
        echo "Update completed. To go back: ./update.sh rollback"
    else
        rm -f "$last_update"
        echo "Update completed."
    fi
}

rollback(){
    step='looking for the last upgrade'
    local answer newer=HEAD cut_off=0
    if [[ -s $maintenance ]]; then
        read_note
        cut_off=1
        if [[ $changed == no ]]; then
            open_site
            echo "The update that was cut off had not changed anything yet. The site is open again."
            exit 0
        fi
    elif [[ -s $last_update ]]; then
        read -r old_rev backup_file < "$last_update"
        changed=yes
    fi
    if [[ -z $old_rev ]]; then
        echo "There is no upgrade to go back from, or it was done without a backup or without git."
        return 1
    fi
    if [[ $changed != yes ]]; then
        backup_file=''
    fi
    if [[ -n $backup_file && ! -f $backup_file ]]; then
        echo "$backup_file is gone."
        return 1
    fi
    if is_old HEAD; then
        newer=$(last_rev can_back_up)
    fi
    if [[ -z $newer ]]; then
        echo "The files here are those of an earlier release, which cannot go back. Run ./update.sh first."
        return 1
    fi
    echo "Going back to $(git describe --tags --always "$old_rev")."
    if [[ -n $backup_file ]]; then
        echo "The database becomes that of $(date -r "$backup_file" '+%F %T'): orders, users and settings since then are lost."
    fi
    read -r -p 'Continue? (y/N) ' answer
    [[ $answer == y ]] || exit 0
    preflight "$old_rev"
    lock_site "$newer"
    started=1
    step='going back'
    if [[ $cut_off -eq 1 && -n $backup_file ]] && ! can_back_up "$old_rev"; then
        # What was cut off may have left other code or half of the dependencies.
        put_code "$newer"
    fi
    # Here, because the code of before may not know how.
    if [[ -n $backup_file && -f src/Services/UpgradeBackups.php ]]; then
        php xcat Backup undone "$backup_file" || true
    fi
    go_back
    rm -f "$last_update"
    echo "Rollback completed."
}

# What xcat Update and xcat Migration need when the update.sh of a release up to 26.3 runs them, or somebody by hand.
from_xcat(){
    # The update.sh that runs xcat puts the old files back, itself included.
    run_again="git checkout $(git describe --tags --always HEAD) -- update.sh && ./update.sh"
    if [[ -s $maintenance ]]; then
        read_note
    fi
    case $1 in
        close)
            if [[ $changed == yes ]]; then
                return
            fi
            if [[ -z $old_rev ]]; then
                old_rev=$(last_rev is_old)
            fi
            if [[ ${2:-} == undo ]]; then
                code_goes_back=1
            fi
            lock_site
            backup
            changed=yes
            note
            closed=0
            ;;
        done)
            closed=1
            started=1
            if [[ -n $old_rev && -n $backup_file ]]; then
                echo "$old_rev $backup_file" > "$last_update"
                php xcat Backup finish "$backup_file" || true
                echo "To go back: ./update.sh rollback"
            else
                rm -f "$last_update"
                echo "Which release was here before is not known, so ./update.sh rollback cannot go back to it."
            fi
            ;;
        undo | restore)
            if [[ $1 == undo && -n $old_rev ]]; then
                find_composer
                undo
            elif php xcat Restore "$backup_file" failed <<< y; then
                open_site
                echo "Configuration and database are what they were before."
            else
                echo "Fix the problem above, run: php xcat Restore $backup_file"
                echo "and then delete $maintenance. The site answers 503 until then."
            fi
            ;;
    esac
}

args=()
for arg in "$@"; do
    if [[ $arg == --no-backup ]]; then
        skip_backup=1
    else
        args+=("$arg")
    fi
done
set -- ${args[@]+"${args[@]}"}

command=${1:-latest}

if [[ ! $command =~ ^(latest|master|release|rollback|release-nogit|from-xcat)$ ]]; then
    usage
    exit 1
fi

if [[ $command == from-xcat && ${2:-} == give-back ]]; then
    # The update.sh of 26.4.0 has the lock. It writes this file after that, which leaves the owner as it is.
    [[ ! -d storage/backups || ! -d .git ]] || touch "$last_update"
    exit
fi

lock

case $command in
    latest)
        step='looking for the latest release'
        git fetch --tags origin
        version=$(git ls-remote --tags --refs origin | sed -nE 's|.*refs/tags/([0-9]{2}\.[0-9]+\.[0-9]+)$|\1|p' | sort -V | tail -n 1)
        if [[ -z $version ]]; then
            echo "No release tag like 26.4.0 was found on origin."
            exit 1
        fi
        target=$(git rev-parse --verify "refs/tags/$version^{commit}")
        if [[ ! -s $maintenance ]] && git merge-base --is-ancestor "$target" HEAD; then
            echo "The latest release is $version, which is installed already."
            exit 0
        fi
        echo "Upgrading to $version"
        update "$target" latest
        ;;
    master)
        step='git fetch'
        git fetch --prune --prune-tags origin
        step='resolving the target revision'
        update "$(git rev-parse --verify 'origin/master^{commit}')" latest
        ;;
    release)
        if [[ -z ${2:-} ]]; then
            echo "Error: The release version cannot be empty!"
            exit 1
        fi
        if [[ ! ${3:-0} =~ ^[0-9]+$ ]]; then
            echo "Error: The database version must be a number!"
            exit 1
        fi
        step='git fetch'
        git fetch --tags origin
        step='resolving the target revision'
        update "$(git rev-parse --verify "refs/tags/$2^{commit}")" "${3:-latest}"
        ;;
    rollback)
        rollback
        ;;
    release-nogit)
        preflight
        close_site
        changed=code
        note
        upgrade latest
        check
        echo "Update completed."
        ;;
    from-xcat)
        from_xcat "$2" "${3:-}"
        ;;
esac
