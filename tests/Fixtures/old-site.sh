#!/usr/bin/env bash
# old-site.sh <directory>: makes a site on 26.3.2 of the git repository there, which has the update.sh to test, and 26.4.1
# to go to. It is a few files: the database is the file db, and storage/log has what ran, what a visitor got meanwhile and
# the dependencies at that time. The commands it finds are in <directory>.bin.
set -euo pipefail
cd "$1"
bin=$1.bin
mkdir "$bin"
ln -s /usr/bin/* "$bin/"
ln -sf "$(command -v php)" "$(command -v git)" "$bin/"
rm -f "$bin"/{curl,composer,mariadb-dump,mysqldump}
printf '#!/bin/sh\n' > "$bin/mariadb-dump"
cat > "$bin/curl" << 'EOF'
#!/usr/bin/env bash
key=$(printf '%s\n' "$@" | sed -n 's/^X-Maintenance: //p')
if ! grep -q maintenance public/index.php || [[ -e storage/stays-open ]]; then
    body='<html>' status=200
elif [[ -e storage/maintenance && $(head -n 1 storage/maintenance) != "$key" ]]; then
    body='' status=503
else
    body='{"status":"ok"}' status=200
fi
[[ " $* " == *http_code* ]] && printf %s "$status" || printf %s "$body"
EOF
cat > "$bin/composer" << 'EOF'
#!/usr/bin/env bash
if [[ $1 == install && $* != *--working-dir* ]]; then
    cp composer.lock vendor/lock
    echo "composer $(cat vendor/lock)" >> storage/log
fi
EOF
chmod +x "$bin"/{curl,composer,mariadb-dump}

git config user.name t
git config user.email t@example.com
mkdir -p config public src/Command vendor storage/framework/smarty/compile
printf '%s\n' '/config/.config.php*' /db /vendor /storage > .gitignore
mv update.sh "$bin/new-update.sh"
echo '{}' > composer.json
for file in update.sh composer.lock; do echo old > $file; done
for file in public/index.php xcat; do echo '<?php // old' > $file; done
git add -A
git commit -qm old
git tag 26.3.2

mv "$bin/new-update.sh" update.sh
chmod +x update.sh
echo new > composer.lock
echo '<?php // maintenance' > public/index.php
touch src/Command/Restore.php
cat > xcat << 'EOF'
<?php
$command = trim($argv[1] . ' ' . ($argv[2] ?? ''));
file_put_contents('storage/log', $command . ' ' . shell_exec('curl http_code') . ' ' . file_get_contents('vendor/lock'), FILE_APPEND);
$files = ['db', 'config/.config.php'];
switch ($argv[1]) {
    case 'Backup':
        if (in_array($argv[2] ?? '', ['finish', 'undone'])) {
            break;
        }
        is_dir('storage/backups') || mkdir('storage/backups');
        $path = 'storage/backups/' . count(glob('storage/backups/*.zip')) . '.zip';
        file_put_contents($path, json_encode(array_map(file_get_contents(...), $files)));
        echo "备份完成：{$path}\n";
        break;
    case 'Restore':
        array_map(file_put_contents(...), $files, json_decode(file_get_contents($argv[2])));
        break;
    case 'Update':
        file_put_contents('db', 'half');
        file_put_contents('config/.config.php', '<?php $_ENV["baseUrl"] = "https://example.com"; // new');
        break;
    case 'Migration':
        file_put_contents('db', 'new');
}
exit((int) (@file_get_contents('storage/fail') === $argv[1]));
EOF
git add -A
git commit -qm new
git tag 26.4.1
git reset -q --hard 26.3.2
echo '<?php $_ENV["baseUrl"] = "https://example.com"; // old' > config/.config.php
echo old > db
echo old > vendor/lock
