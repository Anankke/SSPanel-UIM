#!/usr/bin/bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"
# The web server has to be able to read what is written here, whatever the umask of root is.
umask 022

# As root Composer asks whether to go on every time it starts, and with the site closed that keeps it closed.
export COMPOSER_ALLOW_SUPERUSER=1
# Cron starts with a shorter one.
PATH=$PATH:/usr/local/bin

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
finished=0
# The site was open after the upgrade had been cut off, so the backup is older than what users have done since.
reopened=0
before=''
after=''
since=0
moved=0
on_top=0
ours=0

on_exit(){
    local status=$?
    trap '' INT TERM PIPE
    set +e
    [[ -n $tmp_dir ]] && rm -rf "$tmp_dir"

    if [[ $finished -eq 1 ]]; then
        status=0
        [[ $closed -eq 1 ]] && open_site
    else
        # Bash runs this with a status of 0 when a signal without a trap ends it.
        [[ $status -ne 0 ]] || status=1
        if [[ $status -eq 129 ]]; then
            trap '' HUP
            exec > /dev/null 2>&1
        else
            trap - HUP
        fi
        if [[ $status -ne 129 || $started -eq 0 ]]; then
            failed "$status"
        fi
    fi
    give_back
    exit "$status"
}
trap on_exit EXIT

stop(){
    # Closing a terminal sends HUP twice, and the second would end on_exit.
    trap '' HUP INT TERM PIPE
    exit "$1"
}
trap 'stop 129' HUP
trap 'stop 130' INT
trap 'stop 143' TERM

# Before the checkout changes nothing needs undoing. After it the code, vendor and, once they may have changed, the
# configuration and the database go back to what they were.
failed(){
    local failed_at=$step
    # Git and PHP stop when nobody reads what they write.
    { echo; } 2> /dev/null || exec > /dev/null 2>&1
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
        elif [[ $command == rollback ]]; then
            echo "Nothing has been changed. Fix the problem above and run ./update.sh rollback again."
        else
            echo "Nothing has been changed. Fix the problem above and run update.sh again."
            [[ $step == backup ]] && echo "To update without a backup, add --no-backup."
        fi
    elif [[ $command == rollback ]]; then
        echo "Fix the problem above and run ./update.sh rollback again. The site answers 503 until then."
    elif [[ $changed == yes && ( $reopened -eq 1 || -z $old_rev ) ]]; then
        halfway
    elif [[ -z $old_rev ]]; then
        open_site
        if [[ $failed_at == 'waiting for the tables' ]]; then
            echo "The new files stay, and the database has not been touched. End that connection, then run the same command again."
            return
        fi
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

halfway(){
    echo "The database is between two releases, so the site answers 503 until the upgrade is done."
    echo "Fix the problem above and run the same command again."
    if [[ -z $backup_file ]]; then
        echo "There is no backup from before the upgrade."
        return
    fi
    if [[ -n $old_rev ]]; then
        echo "Or go back to $(git describe --tags --always "$old_rev"): $run_again rollback"
    else
        echo "Or go back: run php xcat Restore $backup_file and answer y, put the previous release back,"
        echo "run ${composer[*]} install --no-dev --optimize-autoloader and delete $maintenance."
    fi
    echo "That brings back the database of $(date -r "$backup_file" '+%F %T') from $backup_file. Orders, users and settings since then are lost."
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
    local kept='' status=0
    if is_old "$1"; then
        kept=$(mktemp -d)
        cp public/index.php xcat update.sh "$kept"
    fi
    (
        # In between the site would be open, with an update.sh that cannot go back.
        trap '' HUP INT TERM
        git reset --hard "$1" || status=1
        if [[ -n $kept ]]; then
            # Until open_site, so that the site stays closed and ./update.sh rollback can be run again.
            cat "$kept/index.php" > public/index.php
            cat "$kept/xcat" > xcat
            cat "$kept/update.sh" > update.sh
            rm -rf "$kept"
        fi
        exit "$status"
    ) || return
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

make_backup_directory(){
    step='making storage/backups'
    [[ -d storage/backups ]] || mkdir -m 0700 storage/backups
    if [[ ! -w storage/backups || ( $command != release-nogit && -e $last_update && ! -w $last_update ) ]]; then
        echo "$(id -un) cannot write to $last_update. Run update.sh as the user who owns the files."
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
    [[ $command == release-nogit && $skip_backup -eq 1 ]] || make_backup_directory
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
    local state=$changed again=./update.sh
    local then='it goes on if it can, otherwise it goes back to what was there before, then upgrade again. Or go back with: ./update.sh rollback'
    if [[ $changed == yes && $reopened -eq 1 ]]; then
        state=reopened
    fi
    if [[ ! -d .git ]]; then
        again='./update.sh release-nogit'
    fi
    if [[ -z $old_rev ]]; then
        then='it goes on where it stopped.'
        if [[ -n $backup_file ]]; then
            then+=" Or go back: run php xcat Restore $backup_file, put the previous release back,"
            then+=" run ${composer[*]:-composer} install --no-dev --optimize-autoloader and delete $maintenance."
        fi
    fi
    printf '%s\n' "$SSPANEL_MAINTENANCE" "$state" "$old_rev" "$backup_file" \
        "$(date '+%F %T') update.sh closed the site. If it is not running any more, run $again again:" "$then" > "$maintenance"
}

read_note(){
    { read -r SSPANEL_MAINTENANCE; read -r changed; read -r old_rev; read -r backup_file; } < "$maintenance"
    # php xcat V2board import or Restore has closed the site.
    if [[ $changed == import || $changed == restore ]] || ! flock -n "$maintenance" true; then
        tail -n +5 "$maintenance"
        exit 1
    fi
    if [[ $changed == reopened ]]; then
        changed=yes
        reopened=1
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

has_dependencies(){
    # shellcheck disable=SC2016
    php -r '
        $installed = (@include "vendor/composer/installed.php")["versions"] ?? [];
        foreach (json_decode((string) file_get_contents("composer.lock"), true)["packages"] ?? [] as $package) {
            if (($installed[$package["name"]]["pretty_version"] ?? null) !== $package["version"]) {
                exit(1);
            }
        }
        exit((int) ! is_file("vendor/autoload.php"));
    ' > /dev/null 2>&1
}

is_complete(){
    has_dependencies || return 1
    # shellcheck disable=SC2016
    php -r '
        require "app/predefine.php";
        require "vendor/autoload.php";
        require "config/.config.php";
        try {
            App\Services\DB::init();
            $migrations = new App\Services\Migrations();
            $settings = array_column(json_decode((string) file_get_contents("config/settings.json"), true), "item");
            exit((int) ($migrations->pending($migrations->files()) !== []
                || array_diff($settings, App\Services\DB::table("config")->pluck("item")->all()) !== []));
        } catch (PDOException) {
            exit(2);
        }
    ' > /dev/null 2>&1
}

is_incomplete(){
    local status=0
    is_complete || status=$?
    [[ $status -ne 0 && $status -ne 2 ]]
}

last_upgrade(){
    local rev when what top=1
    before=''
    after=''
    ours=0
    [[ -d .git ]] || return
    while read -r rev when what; do
        if [[ -n $before && $rev != "$before" ]]; then
            break
        elif [[ -n $after && $rev != "$after" ]]; then
            before=$rev
            since=${when//[^0-9]/}
        elif [[ $what =~ ^reset:\ moving\ to\ [0-9a-f]{40}$ ]]; then
            [[ -n $after ]] || on_top=$top
            after=$rev
            moved=${when//[^0-9]/}
            ours=1
        else
            ours=0
            [[ -n $after ]] || top=0
        fi
    done < <(git reflog --date=unix --format='%H %gd %gs')
    [[ -n $before && $ours -eq 1 ]] && is_newer "$after" "$before"
}

is_newer(){
    local one two
    one=$(git describe --tags --abbrev=0 --match '[0-9][0-9].*' "$1" 2> /dev/null) || true
    two=$(git describe --tags --abbrev=0 --match '[0-9][0-9].*' "$2" 2> /dev/null) || true
    if [[ $one == "$two" ]]; then
        [[ $(git rev-list --count "$2..$1") -gt $(git rev-list --count "$1..$2") ]]
    else
        [[ $(printf '%s\n' "$one" "$two" | sort -V | tail -n 1) == "$one" ]]
    fi
}

# The update.sh of 26.4.0 to 26.5.0 opens the site and deletes $maintenance when Ctrl-C ends it.
is_unrecorded(){
    last_upgrade && [[ ! -s $last_update || $(stat -c %Y "$last_update") -lt $moved ]]
}

record_upgrade(){
    if is_unrecorded && ! is_old HEAD && is_complete; then
        find_note
        { [[ -d storage/backups ]] || mkdir -m 0700 storage/backups; } && echo "$old_rev $backup_file" > "$last_update" || true
        if [[ -n $backup_file && -f src/Services/UpgradeBackups.php ]]; then
            php xcat Backup finish "$backup_file" || true
        fi
        old_rev=''
        backup_file=''
        changed=no
        reopened=0
    fi
}

was_cut_off(){
    is_unrecorded && [[ $on_top -eq 1 ]] && ! is_old HEAD && is_incomplete
}

find_note(){
    local file made updated
    old_rev=$before
    backup_file=''
    changed=code
    if [[ $on_top -eq 1 ]] && ! has_dependencies; then
        return
    fi
    # xcat Update writes it before anything else changes.
    updated=$(stat -c %Y config/.config.php.bak 2> /dev/null || date +%s)
    if [[ $updated -lt $moved ]]; then
        return
    fi
    changed=yes
    reopened=1
    for file in storage/backups/*.zip; do
        [[ -f $file && $file != */failed-* ]] || continue
        ! grep -qsxF "${file##*/}" storage/backups/upgraded || continue
        made=$(stat -c %Y "$file")
        if [[ $file != */upgrade-* ]] && git cat-file -e "$old_rev:src/Services/UpgradeBackups.php" 2> /dev/null; then
            continue
        fi
        if can_back_up "$old_rev"; then
            [[ $made -gt $since && $made -le $moved && $made -ge $((moved - 120)) && ( -z $backup_file || $file -nt $backup_file ) ]] || continue
        else
            [[ $made -ge $moved && $made -le $updated && ( -z $backup_file || $file -ot $backup_file ) ]] || continue
        fi
        backup_file=$file
    done
    if [[ -z $backup_file && ! -e config/.config.php.bak ]] && ! can_back_up "$old_rev"; then
        changed=code
        reopened=0
    fi
}

close_site(){
    if [[ -s $maintenance ]]; then
        read_note
        if [[ $changed == no && ( ! -f $backup_file || $old_rev != $(git rev-parse HEAD) ) ]]; then
            backup_file=''
            open_site
        fi
    fi
    if [[ $changed == no && -n ${1:-} ]]; then
        record_upgrade
        if was_cut_off; then
            find_note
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

wait_for_tables(){
    step='waiting for the tables'
    if grep -qs "'wait'" src/Command/Migration.php; then
        php xcat Migration wait
    fi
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
    wait_for_tables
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

keep_going(){
    trap '' HUP INT TERM PIPE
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
        wait_for_tables
        backup
    fi
    checkout "$1"
    upgrade "$2"
    check
    keep_going
    if [[ $old_rev == "$1" ]]; then
        last_upgrade || true
        if [[ $after != "$1" || $ours -eq 0 ]]; then
            echo "$old_rev " > "$last_update"
        fi
        finished=1
        echo "Update completed."
        return
    fi
    echo "$old_rev $backup_file" > "$last_update"
    finished=1
    if [[ -n $backup_file ]]; then
        php xcat Backup finish "$backup_file" || true
        echo "Update completed. To go back: ./update.sh rollback"
    else
        echo "Update completed."
    fi
}

rollback(){
    step='looking for the last upgrade'
    local answer newer=HEAD cut_off=0
    [[ -s $maintenance ]] || record_upgrade
    if [[ -s $maintenance ]]; then
        read_note
        cut_off=1
        if [[ $changed == no ]]; then
            open_site
            finished=1
            echo "The update that was cut off had not changed anything yet. The site is open again."
            exit 0
        fi
    elif is_unrecorded; then
        find_note
        if is_incomplete; then
            cut_off=1
        else
            changed=yes
        fi
    elif [[ -s $last_update ]]; then
        read -r old_rev backup_file < "$last_update"
        changed=yes
        if [[ -z $backup_file && $old_rev == $(git rev-parse HEAD 2> /dev/null) ]]; then
            old_rev=''
        fi
    fi
    if [[ -z $old_rev ]]; then
        echo "There is no upgrade to go back from, or it was done without a backup or without git."
        return 1
    fi
    if [[ $changed != yes ]]; then
        backup_file=''
    elif [[ -z $backup_file ]]; then
        echo "The database has been changed, and there is no backup from before the upgrade. The code alone cannot go back."
        return 1
    fi
    if [[ -n $backup_file && ! -f $backup_file ]]; then
        echo "$backup_file is gone."
        return 1
    fi
    if is_old HEAD || { [[ -n $backup_file ]] && ! can_back_up HEAD; }; then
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
    if [[ $answer != y ]]; then
        finished=1
        exit 0
    fi
    preflight "$old_rev"
    # The update.sh of before, which may have to go on with this, does not know it.
    reopened=0
    started=$cut_off
    lock_site "$newer"
    if [[ $cut_off -eq 0 ]]; then
        wait_for_tables
    fi
    started=1
    step='going back'
    if [[ -n $backup_file ]] && { [[ $newer != HEAD ]] || { [[ $cut_off -eq 1 ]] && ! can_back_up "$old_rev"; }; }; then
        # What was cut off may have left other code or half of the dependencies.
        put_code "$newer"
    fi
    # Here, because the code of before may not know how.
    if [[ -n $backup_file && -f src/Services/UpgradeBackups.php ]]; then
        php xcat Backup undone "$backup_file" || true
    fi
    go_back
    keep_going
    rm -f "$last_update"
    finished=1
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
            make_backup_directory
            lock_site
            wait_for_tables
            backup
            keep_going
            changed=yes
            note
            closed=0
            finished=1
            ;;
        done)
            keep_going
            closed=1
            started=1
            if [[ -n $old_rev ]]; then
                echo "$old_rev $backup_file" > "$last_update"
                finished=1
                if [[ -n $backup_file ]]; then
                    php xcat Backup finish "$backup_file" || true
                    echo "To go back: ./update.sh rollback"
                fi
            else
                rm -f "$last_update"
                finished=1
                echo "Which release was here before is not known, so ./update.sh rollback cannot go back to it."
            fi
            ;;
        undo | restore)
            trap '' INT TERM PIPE
            started=1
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
    # Not one that is there already: its time says which upgrade it is of.
    [[ ! -d storage/backups || ! -d .git || -e $last_update ]] || touch "$last_update"
    finished=1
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
            record_upgrade
            if ! was_cut_off; then
                finished=1
                echo "The latest release is $version, which is installed already."
                exit 0
            fi
            target=$(git rev-parse HEAD)
            version=$(git describe --tags --always)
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
        if [[ $changed == no ]]; then
            changed=code
        fi
        note
        upgrade latest
        check
        keep_going
        finished=1
        echo "Update completed."
        ;;
    from-xcat)
        from_xcat "$2" "${3:-}"
        ;;
esac
finished=1
