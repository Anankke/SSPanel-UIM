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
migrating=0
migrated=0
answered=0
closed=0
changed=no
tmp_dir=''
composer=()
skip_backup=0
backup_file=''

# Runs on every exit. Before the checkout changes nothing needs undoing. After it the code, vendor, the configuration
# and, once the migration has begun, the database go back to what they were. Only an import of the settings that fails
# is finished forward: the new version works without it.
on_exit(){
    local status=$?
    trap '' INT TERM
    set +e
    [[ -n $tmp_dir ]] && rm -rf "$tmp_dir"

    if [[ $status -eq 0 ]]; then
        [[ $closed -eq 1 ]] && open_site
        return
    fi

    echo
    echo "Error: update failed at step: $step (exit code $status)."

    if [[ $started -eq 0 ]]; then
        [[ $closed -eq 1 ]] && rm -f "$maintenance"
        echo "Nothing has been changed. Fix the problem above and run update.sh again."
        [[ $step == backup ]] && echo "To update without a backup, add --no-backup."
    elif [[ $step == 'going back' ]]; then
        echo "Fix the problem above and run ./update.sh rollback again. The site answers 503 until then."
    elif [[ $step == 'importing settings' ]]; then
        open_site
        echo "Code, dependencies, .config.php and the database are already on the new version."
        echo "Fix the problem above, then finish the update with: php xcat Tool importSetting"
    elif [[ -z $old_rev ]]; then
        rm -f "$maintenance"
        echo "The files were replaced by hand, so update.sh cannot roll them back. Put the previous"
        echo "release back, then run: ${composer[*]} install --no-dev --optimize-autoloader"
        [[ -n $backup_file ]] && echo "and restore the database and the configuration with: php xcat Restore $backup_file"
    else
        undo "$status"
    fi
    exit "$status"
}
trap on_exit EXIT

undo(){
    echo
    echo "Going back to $(git describe --tags --always "$old_rev") ..."

    if ! put_code "$old_rev"; then
        echo "That did not work. Fix the problem above and run: ./update.sh rollback"
        echo "The site answers 503 until then."
        return
    fi

    # Migration exits with 2 or 3 if it has not changed anything.
    if [[ $migrating -eq 0 || ( $migrated -eq 0 && ( $1 -eq 2 || $1 -eq 3 ) ) ]]; then
        if [[ $config_merged -eq 1 ]]; then
            cp config/.config.php.bak config/.config.php
        fi
        open_site
        echo "Code, dependencies and .config.php are what they were. The database has not been changed."
    elif [[ -z $backup_file ]]; then
        if [[ $config_merged -eq 1 ]]; then
            cp config/.config.php.bak config/.config.php
        fi
        open_site
        echo "Code and dependencies are what they were. There is no backup to restore, so what the migration did"
        echo "stays in the database. Fix the cause and run update.sh again: it goes on with the migration that"
        echo "failed, which starts again from its first statement."
    elif php xcat Restore "$backup_file" <<< y; then
        open_site
        echo "Code, dependencies, configuration and database are what they were before the update."
    else
        echo "The database could not be restored. Fix the problem above and run: ./update.sh rollback"
        echo "The site answers 503 until then."
    fi
}

put_code(){
    git reset --hard "$1" &&
        rm -rf storage/framework/smarty/compile/* &&
        "${composer[@]}" install --no-dev --optimize-autoloader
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

preflight(){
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

# Whether the panel answers at the address of the site. Asked on this host, so that no CDN is in between.
answers(){
    local url host port=443
    # shellcheck disable=SC2016
    url=$(php -r 'require "config/.config.php"; echo $_ENV["baseUrl"];')
    host=${url#*://}
    host=${host%%/*}
    if [[ $host == *:* ]]; then
        port=${host##*:}
        host=${host%:*}
    fi
    [[ $(curl -ks --max-time 20 --resolve "$host:$port:127.0.0.1" -H "X-Maintenance: ${SSPANEL_MAINTENANCE:-}" "$url/healthz") == '{"status":'* ]]
}

# Asked with the key, index.php also empties the opcache of PHP-FPM.
open_site(){
    answers || true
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
    { read -r; read -r changed; read -r old_rev; read -r backup_file; } < "$maintenance"
}

lock_site(){
    step='closing the site'
    SSPANEL_MAINTENANCE=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
    export SSPANEL_MAINTENANCE
    closed=1
    note
}

close_site(){
    if [[ -s $maintenance ]]; then
        read_note
    fi
    if [[ $changed == yes ]]; then
        echo "Going on with an update that was cut off."
        started=1
        migrating=1
        migrated=1
    else
        backup_file=''
        if [[ -d .git ]]; then
            old_rev=$(git rev-parse HEAD)
        fi
        if answers; then
            answered=1
        fi
    fi
    lock_site
}

backup(){
    [[ $skip_backup -eq 1 || -n $backup_file ]] && return
    step='backup'
    local output
    output=$(php xcat Backup) || { echo "$output"; return 1; }
    echo "$output"
    backup_file=$(sed -n 's/^备份完成：//p' <<< "$output")
    [[ -n $backup_file ]]
    note
}

checkout(){
    started=1
    changed=yes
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
    step='updating .config.php'
    php xcat Update
    config_merged=1
    step='migration'
    migrating=1
    # Exit codes of Migration (0 done, 1 failed, 2 and 3 nothing changed) are in its help (php xcat).
    php xcat Migration "$1"
    migrated=1
    step='importing settings'
    php xcat Tool importSetting
}

check(){
    if [[ $answered -eq 0 ]]; then
        echo "The site could not be asked for /healthz from this host before the update, so it was not checked after it."
        echo "If your php.ini has opcache.validate_timestamps=0, restart PHP-FPM."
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
    preflight "$1"
    close_site
    backup
    checkout "$1"
    upgrade "$2"
    check
    if [[ -n $backup_file ]]; then
        echo "$old_rev $backup_file" > "$last_update"
        echo "Update completed. To go back: ./update.sh rollback"
    else
        rm -f "$last_update"
        echo "Update completed."
    fi
}

rollback(){
    step='looking for the last upgrade'
    local answer
    if [[ -s $maintenance ]]; then
        read_note
        if [[ $changed == no ]]; then
            rm -f "$maintenance"
            echo "The update that was cut off had not changed anything yet. The site is open again."
            exit 0
        fi
    elif [[ -s $last_update ]]; then
        read -r old_rev backup_file < "$last_update"
    fi
    if [[ -z $old_rev ]]; then
        echo "There is no upgrade to go back from, or it was done without a backup or without git."
        return 1
    fi
    if [[ -n $backup_file && ! -f $backup_file ]]; then
        echo "$backup_file is gone."
        return 1
    fi
    echo "Going back to $(git describe --tags --always "$old_rev")."
    if [[ -n $backup_file ]]; then
        echo "The database becomes that of $(date -r "$backup_file" '+%F %T'): orders, users and settings since then are lost."
    fi
    read -r -p 'Continue? (y/N) ' answer
    [[ $answer == y ]] || exit 0
    preflight "$old_rev"
    changed=yes
    lock_site
    started=1
    step='going back'
    # Up to 26.3 there was no xcat Restore, so there the backup goes in before the code changes.
    if [[ -n $backup_file ]] && ! git cat-file -e "$old_rev:src/Command/Restore.php" 2> /dev/null; then
        php xcat Restore "$backup_file" <<< y
        put_code "$old_rev"
    else
        put_code "$old_rev"
        [[ -z $backup_file ]] || php xcat Restore "$backup_file" <<< y
    fi
    rm -f "$last_update"
    echo "Rollback completed."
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

if [[ ! ${1:-latest} =~ ^(latest|master|release|rollback|release-nogit)$ ]]; then
    usage
    exit 1
fi

lock

case ${1:-latest} in
    latest)
        step='looking for the latest release'
        git fetch --tags origin
        version=$(git ls-remote --tags --refs origin | sed -nE 's|.*refs/tags/([0-9]+\.[0-9]+\.[0-9]+)$|\1|p' | sort -V | tail -n 1)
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
        backup
        changed=yes
        note
        upgrade latest
        check
        echo "Update completed."
        ;;
esac
