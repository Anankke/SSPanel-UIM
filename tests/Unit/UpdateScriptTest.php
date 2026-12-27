<?php

declare(strict_types=1);

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/sspanel-update-' . bin2hex(random_bytes(4));
    mkdir($this->root . '/storage', 0700, true);
    copy(BASE_PATH . '/update.sh', $this->root . '/update.sh');
    $this->run = function (string $command): array {
        exec('cd ' . escapeshellarg($this->root) . ' && { ' . $command . '; } 2>&1', $output, $code);

        return [$code, implode("\n", $output)];
    };
    ($this->run)('git init -q . && git remote add origin . && git -c user.name=t -c user.email=t@example.com commit -q --allow-empty -m x');
});

afterEach(function () {
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('takes no old tag named after a year for the latest release', function (string $tags, int $code, string $message) {
    ($this->run)("for tag in {$tags}; do git tag \$tag; done");

    expect(($this->run)('bash update.sh'))->sequence(
        fn ($status) => $status->toBe($code),
        fn ($output) => $output->toContain($message)
    );
})->with([
    'next to current ones' => ['uim 2022.12.1 2024.1 26.3.2 26.4.0', 0, 'The latest release is 26.4.0, which is installed already.'],
    'next year' => ['2022.12.1 26.4.0 27.0.0', 0, 'The latest release is 27.0.0, which is installed already.'],
    'alone' => ['uim 2022.12.1 2024.1', 1, 'No release tag like 26.4.0 was found on origin.'],
]);

describe('a site on a release without xcat Backup', function () {
    beforeEach(function () {
        exec('bash ' . escapeshellarg(dirname(__DIR__) . '/Fixtures/old-site.sh') . ' ' . escapeshellarg($this->root) . ' 2>&1', $output, $code);
        expect($code)->toBe(0, implode("\n", $output));

        $this->bash = fn (string $command): array => ($this->run)('PATH=' . escapeshellarg($this->root . '.bin') . ' bash -c ' . escapeshellarg($command));
        $this->state = fn (): array => [
            ($this->run)('git describe --tags; git status --short')[1],
            ...array_map(
                fn (string $file): string => trim((string) file_get_contents($this->root . '/' . $file)),
                ['db', 'vendor/lock', 'config/.config.php']
            ),
            is_file($this->root . '/storage/maintenance'),
        ];
        $this->old = ['26.3.2', 'old', 'old', '<?php $_ENV["baseUrl"] = "https://example.com"; // old', false];
        $this->new = ['26.4.1', 'new', 'new', '<?php $_ENV["baseUrl"] = "https://example.com"; // new', false];
        $this->upgrade = 'git fetch --tags origin && git checkout 26.4.1 -- update.sh && ./update.sh';
    });

    afterEach(function () {
        exec('rm -rf ' . escapeshellarg($this->root . '.bin'));
    });

    it('goes to the new release and back, closed all the while', function () {
        expect(($this->state)())->toBe($this->old);
        [$code, $output] = ($this->bash)($this->upgrade);

        expect($output)->toContain('To go back: ./update.sh rollback')->and($code)->toBe(0)
            ->and(($this->state)())->toBe($this->new)
            ->and(file_get_contents($this->root . '/storage/log'))->toBe(implode("\n", [
                'composer new', 'Backup upgrade 503 new', 'Update 503 new', 'Migration latest 503 new',
                'Tool importSetting 503 new', 'Backup finish 503 new', '',
            ]));

        expect(($this->bash)('./update.sh release 26.4.1')[0])->toBe(0);
        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

        expect($output)->toContain('Rollback completed.')->and($code)->toBe(0)
            ->and(($this->state)())->toBe($this->old)
            ->and(($this->bash)($this->upgrade)[0])->toBe(0);
    });

    it('is what it was after a step that fails', function (string $step) {
        file_put_contents($this->root . '/storage/fail', $step);
        [$code, $output] = ($this->bash)($this->upgrade);

        expect($output)->toContain('configuration and database are what they were')->and($code)->toBe(1)
            ->and(($this->state)())->toBe($this->old);
    })->with(['Backup', 'Update', 'Migration', 'Tool']);

    it('makes one backup for an upgrade that was cut off after it', function () {
        ($this->bash)($this->upgrade);
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
        $kept = implode("\n", ['key', 'no', ($this->run)('git rev-parse HEAD')[1], 'storage/backups/0.zip', '']);
        file_put_contents($this->root . '/storage/maintenance', $kept);

        expect(($this->bash)('./update.sh')[0])->toBe(0)
            ->and(glob($this->root . '/storage/backups/*.zip'))->toHaveCount(1);
    });

    it('gives files back while the update.sh of 26.4.0 has the lock', function () {
        ($this->bash)($this->upgrade);

        expect(($this->bash)('exec 9> storage/update.lock && flock -n 9 && ./update.sh from-xcat give-back'))->toBe([0, ''])
            ->and(($this->state)())->toBe($this->new);
    });

    it('is left alone when there can be no backup, or when it does not close', function (string $prepare, string $message) {
        [$code, $output] = ($this->bash)($prepare . '; ' . $this->upgrade);
        ($this->run)('git reset -q --hard');

        expect($output)->toContain($message)->and($code)->toBe(1)
            ->and(($this->state)())->toBe($this->old)
            ->and(is_file($this->root . '/storage/log'))->toBeFalse();
    })->with([
        ['rm "$PWD.bin/mariadb-dump"', 'Neither mariadb-dump nor mysqldump was found'],
        ['touch storage/stays-open', 'The site is still open'],
    ]);

    it('can go back after its own update.sh has replaced the code', function (string $command) {
        [$code, $output] = ($this->bash)('git reset -q --hard 26.4.1 && composer install && ./update.sh from-xcat close');
        $note = file($this->root . '/storage/maintenance', FILE_IGNORE_NEW_LINES);

        expect($output)->toContain('备份完成')->and($code)->toBe(0)
            ->and(array_slice($note, 1, 3))->toBe(['yes', ($this->run)('git rev-parse 26.3.2')[1], 'storage/backups/0.zip'])
            ->and(($this->bash)('php xcat Update && ' . $command)[0])->toBe(0)
            ->and(($this->state)())->toBe($this->old);
    })->with([
        'because the migration failed' => ['./update.sh from-xcat undo'],
        'with rollback' => ['php xcat Migration latest && ./update.sh from-xcat done && ./update.sh rollback <<< y'],
    ]);
});
