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
        $this->signal = function (string $command, string $step, int $signal, bool $whole_group = true): array {
            file_put_contents($this->root . '/storage/block', $step);
            $log = $this->root . '/storage/output';
            $process = proc_open(
                ['setsid', 'bash', '-c', $command],
                [['pipe', 'r'], ['file', $log, 'w'], ['file', $log, 'a']],
                $pipes,
                $this->root,
                ['PATH' => $this->root . '.bin', 'HOME' => $this->root]
            );
            fwrite($pipes[0], "y\n");

            for ($i = 0; $i < 400 && ! is_file($this->root . '/storage/blocked'); $i++) {
                usleep(50000);
                clearstatcache();
            }

            $pid = proc_get_status($process)['pid'];
            posix_kill($whole_group ? -$pid : $pid, $signal);
            $signal === SIGHUP && posix_kill(-$pid, $signal);
            usleep(200000);
            unlink($this->root . '/storage/block');
            unlink($this->root . '/storage/blocked');

            while (($status = proc_get_status($process))['running']) {
                usleep(20000);
            }

            return [$status['exitcode'], file_get_contents($log)];
        };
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
                'composer new', 'Migration wait 503 new', 'Backup upgrade 503 new', 'Update 503 new', 'Migration latest 503 new',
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
    })->with(['Migration wait', 'Backup', 'Update', 'Migration latest', 'Tool']);

    it('goes back when Ctrl-C or a TERM ends it', function (string $step, int $signal, bool $whole_group) {
        [$code, $output] = ($this->signal)($this->upgrade, $step, $signal, $whole_group);

        expect($output)->toContain('Going back to 26.3.2')->toContain('are what they were before the update')->and($code)->toBe(128 + $signal)
            ->and(($this->state)())->toBe($this->old)
            ->and(($this->bash)($this->upgrade)[0])->toBe(0)
            ->and(($this->state)())->toBe($this->new);
    })->with(['composer', 'Migration wait', 'Backup', 'Update', 'Migration latest', 'Tool', 'curl'])
        ->with(['Ctrl-C' => [SIGINT, true], 'TERM' => [SIGTERM, true], 'TERM for the script only' => [SIGTERM, false]]);

    it('goes back when Ctrl-C also ends what reads its output', function () {
        [$code] = ($this->signal)('set -o pipefail; { ' . $this->upgrade . '; } 2>&1 | cat', 'Migration latest', SIGINT);
        ($this->bash)('flock storage/update.lock true');

        expect($code)->toBe(130)->and(($this->state)())->toBe($this->old);
    });

    it('stays closed when the line is dropped, and goes on with the same command', function (string $step) {
        ($this->signal)($this->upgrade, $step, SIGHUP);
        $state = ($this->state)();

        expect($state[4])->toBeTrue()->and($state[0])->toStartWith('26.4.1')
            ->and(($this->bash)($this->upgrade)[0])->toBe(0)
            ->and(($this->state)())->toBe($this->new)
            ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
            ->and(($this->state)())->toBe($this->old);
    })->with(['composer', 'Backup', 'Update', 'Migration latest', 'Tool', 'curl']);

    it('opens the site at once when it is stopped before anything has changed', function (string $command, string $step, int $signal) {
        ($this->bash)($this->upgrade);
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
        [$code] = ($this->signal)($command, $step, $signal);

        expect($code)->toBe(128 + $signal)->and(($this->state)())->toBe($this->new)
            ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
            ->and(($this->state)())->toBe($this->old);
    })->with([['./update.sh', 'Migration wait'], ['./update.sh', 'Backup'], ['./update.sh rollback', 'Migration wait']])->with([SIGINT, SIGTERM, SIGHUP]);

    it('stays closed when a rollback is stopped halfway, and goes on with it', function (string $step, int $signal) {
        ($this->bash)($this->upgrade);
        ($this->signal)('./update.sh rollback', $step, $signal);

        expect(($this->state)()[4])->toBeTrue()
            ->and(file_get_contents($this->root . '/public/index.php'))->toContain('maintenance')
            ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
            ->and(($this->state)())->toBe($this->old);
    })->with(['Restore', 'composer'])->with([SIGINT, SIGTERM, SIGHUP]);

    it('changes nothing in a rollback while a table is in use', function () {
        ($this->bash)($this->upgrade);
        file_put_contents($this->root . '/storage/fail', 'Migration wait');
        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

        expect($output)->toContain('Nothing has been changed')->toContain('run ./update.sh rollback again')->and($code)->toBe(1)
            ->and(($this->state)())->toBe($this->new);

        unlink($this->root . '/storage/fail');

        expect(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
            ->and(($this->state)())->toBe($this->old);
    });

    describe('after Ctrl-C in the update.sh of 26.5.0, which opened the site halfway', function () {
        beforeEach(function () {
            ($this->bash)($this->upgrade);
            $this->before = file_get_contents($this->root . '/storage/backups/last-update');
            ($this->bash)('sleep 1; /usr/bin/sleep 1.1; php xcat Backup upgrade');
            ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next) && git reset -q --hard $(git rev-parse 26.4.2)');
            $this->half = function (string $db = 'half'): void {
                file_put_contents($this->root . '/db', $db);
                // Git's clock can be a second ahead of that of the files.
                touch($this->root . '/config/.config.php.bak', time() + 2);
            };
            $this->next = ['26.4.2', ...array_slice($this->new, 1)];
        });

        it('goes on, and back after that', function (string $command, bool $has_dependencies) {
            $has_dependencies ? ($this->half)() : unlink($this->root . '/vendor/autoload.php');
            [$code, $output] = ($this->bash)($command);

            expect($output)->toContain('Going on with an update that was cut off')->and($code)->toBe(0)
                ->and(($this->state)())->toBe($this->next)
                ->and(($this->bash)($command)[0])->toBe(0)
                ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        })->with(['./update.sh', './update.sh release 26.4.2'])->with([true, false]);

        it('says which backup goes back when it cannot go on', function (string $step) {
            ($this->half)();
            file_put_contents($this->root . '/storage/fail', $step);

            foreach ([1, 2] as $try) {
                [$code, $output] = ($this->bash)('./update.sh');
                expect($output)->toContain('Or go back to 26.4.1: ./update.sh rollback')->toContain('storage/backups/1.zip')
                    ->not->toContain('Going back to')->not->toContain('Nothing has been changed')->and($code)->toBe(1)
                    ->and(($this->state)()[1])->toBe($step === 'Migration wait' ? 'half' : 'new')
                    ->and(($this->state)()[4])->toBeTrue();
            }

            unlink($this->root . '/storage/fail');
            expect(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        })->with(['Migration wait', 'Migration latest']);

        it('goes back at once with rollback, not to what the upgrade before had noted', function () {
            ($this->half)();
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('Going back to 26.4.1')->and($code)->toBe(0)->and(($this->state)())->toBe($this->new);
        });

        it('goes back to the release before also when only the check of the site was left', function () {
            ($this->half)('new');
            file_put_contents($this->root . '/config/.config.php', '<?php // since');
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('Going back to 26.4.1')->toContain('The database becomes that of')->and($code)->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        });

        it('goes on to a release that has come out since, and back to where it began', function () {
            ($this->half)();
            ($this->run)('git tag 26.4.3 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
            [$code, $output] = ($this->bash)('./update.sh');

            expect($output)->toContain('Going on with an update that was cut off')->and($code)->toBe(0)
                ->and(($this->state)())->toBe(['26.4.3', ...array_slice($this->new, 1)])
                ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        });

        it('does not go back with the code alone', function (string $prepare, bool $goes_on) {
            ($this->half)();
            ($this->run)('touch -d "-10 minutes" storage/backups/0.zip; ' . $prepare);

            if ($goes_on) {
                file_put_contents($this->root . '/storage/fail', 'Migration latest');
                expect(($this->bash)('./update.sh')[1])->toContain('There is no backup from before the upgrade');
                unlink($this->root . '/storage/fail');
                file_put_contents($this->root . '/db', 'half');
            }

            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('there is no backup from before the upgrade')->and($code)->toBe(1)
                ->and(array_slice(($this->state)(), 0, 2))->toBe(['26.4.2', 'half'])
                ->and(($this->state)()[4])->toBe($goes_on);
        })->with([
            'none' => 'rm storage/backups/1.zip',
            'one that was made by hand long before' => 'touch -d "-10 minutes" storage/backups/1.zip',
        ])->with([false, true]);

        it('does not take a backup that is that of the upgrade before', function () {
            ($this->half)();
            unlink($this->root . '/storage/backups/0.zip');
            file_put_contents($this->root . '/storage/backups/upgraded', "1.zip\n");
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('there is no backup from before the upgrade')->and($code)->toBe(1)->and(($this->state)()[1])->toBe('half');
        });

        it('does not take a backup from before the release that it would go back to', function () {
            ($this->run)('/usr/bin/sleep 1.1; git tag 26.4.3 $(git commit-tree HEAD^{tree} -p HEAD -m next) && git reset -q --hard $(git rev-parse 26.4.3)');
            ($this->half)();
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('there is no backup from before the upgrade')->and($code)->toBe(1)->and(($this->state)()[1])->toBe('half');
        });

        it('leaves the next rollback the backup if this one is stopped', function () {
            ($this->half)();
            ($this->signal)('./update.sh rollback', 'composer', SIGINT);

            expect(array_slice(file($this->root . '/storage/maintenance', FILE_IGNORE_NEW_LINES), 1, 3))
                ->toBe(['yes', ($this->run)('git rev-parse 26.4.1')[1], 'storage/backups/1.zip'])
                ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        });

        it('takes no files that somebody got with Git for an upgrade that was cut off', function (string $git) {
            ($this->run)('git reset -q --hard $(git rev-parse 26.4.1) && touch storage/backups/last-update && /usr/bin/sleep 1.1 && ' . $git);
            ($this->half)();

            expect(($this->bash)('./update.sh'))->sequence(
                fn ($status) => $status->toBe(0),
                fn ($output) => $output->toContain('The latest release is 26.4.2, which is installed already.')
            )->and(($this->state)()[1])->toBe('half');
        })->with(['git merge -q --ff-only 26.4.2', 'git checkout -q 26.4.2', 'git reset -q --hard 26.4.2']);

        it('does not take the release before for the way back from files that only were put there again', function () {
            ($this->run)('git reset -q --hard $(git rev-parse 26.4.1) && git merge -q --ff-only 26.4.2 && git reset -q --hard $(git rev-parse 26.4.2) && rm storage/backups/last-update');
            ($this->half)('new');
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('There is no upgrade to go back from')->and($code)->toBe(1)->and(($this->state)())->toBe($this->next);
        });

        it('finds the backup without .config.php.bak', function (string $db, string $command) {
            ($this->half)($db);
            unlink($this->root . '/config/.config.php.bak');
            [$code, $output] = ($this->bash)($command);

            expect($output)->toContain('26.4.1')->toContain('storage/backups/1.zip')->and($code)->toBe(1);
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');
            expect($output)->toContain('Going back to 26.4.1')->toContain('The database becomes that of')->and($code)->toBe(0)->and(($this->state)())->toBe($this->new);
        })->with([
            'halfway' => ['half', 'echo -n "Migration latest" > storage/fail; ./update.sh; code=$?; rm storage/fail; exit $code'],
        ]);

        it('goes back to the release before without .config.php.bak', function (string $db) {
            ($this->half)($db);
            unlink($this->root . '/config/.config.php.bak');
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('Going back to 26.4.1')->toContain('The database becomes that of')->and($code)->toBe(0)
                ->and(($this->state)())->toBe($this->new);
        })->with(['half', 'new']);

        it('writes down what the upgrade had not come to', function (string $command, string $rev) {
            ($this->half)('new');
            expect(($this->bash)($command)[0])->toBe(0);
            $rev = ($this->run)('git rev-parse ' . $rev)[1];

            expect(file_get_contents($this->root . '/storage/backups/last-update'))->toBe("{$rev} storage/backups/1.zip\n");
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');
            expect($output)->toContain('Going back to 26.4.1')->and($code)->toBe(0)->and(($this->state)())->toBe($this->new);
        })->with([['./update.sh', '26.4.1'], ['./update.sh release 26.4.2', '26.4.1']]);

        it('does not take it for done while the database does not answer', function () {
            ($this->half)();
            touch($this->root . '/storage/no-database');

            expect(($this->bash)('./update.sh')[1])->toContain('installed already')
                ->and(file_get_contents($this->root . '/storage/backups/last-update'))->toBe($this->before);

            unlink($this->root . '/storage/no-database');

            expect(($this->bash)('./update.sh')[1])->toContain('Going on with an update that was cut off')->and(($this->state)())->toBe($this->next);
        });

        it('goes back with the database although somebody has got newer files with Git since', function () {
            ($this->half)('new');
            ($this->run)('git commit -q --allow-empty -m mine && rm vendor/autoload.php');
            [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

            expect($output)->toContain('Going back to 26.4.1')->toContain('The database becomes that of')->and($code)->toBe(0)->and(($this->state)())->toBe($this->new);
        });

        it('goes back over an upgrade that was not written down only to where that began', function () {
            ($this->half)('new');
            ($this->run)('git tag 26.4.3 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
            file_put_contents($this->root . '/storage/fail', 'Migration latest');
            expect(($this->bash)('./update.sh')[0])->toBe(1)->and(($this->state)())->toBe($this->next);
            unlink($this->root . '/storage/fail');

            expect(($this->bash)('./update.sh rollback <<< y')[1])->toContain('Going back to 26.4.1')->and(($this->state)())->toBe($this->new);
        });

        it('has nothing to do without last-update, also from cron', function () {
            unlink($this->root . '/storage/backups/last-update');
            unlink($this->root . '.bin/php');
            $log = file_get_contents($this->root . '/storage/log');

            expect(($this->bash)('./update.sh'))->sequence(
                fn ($status) => $status->toBe(0),
                fn ($output) => $output->toContain('The latest release is 26.4.2, which is installed already.')
            )->and(file_get_contents($this->root . '/storage/log'))->toBe($log);
        })->skip(! is_executable('/usr/local/bin/php'), 'needs a PHP that cron does not find');

        it('has nothing to do if that was done', function () {
            expect(($this->bash)('./update.sh'))->sequence(
                fn ($status) => $status->toBe(0),
                fn ($output) => $output->toContain('The latest release is 26.4.2, which is installed already.')
            )->and(($this->state)())->toBe($this->next);
        });
    });

    it('finds the backup that the update.sh of 26.5.0 has made after it replaced the files of 26.3', function (string $command, bool $is_back) {
        ($this->bash)('git reset -q --hard $(git rev-parse 26.4.1) && /usr/bin/sleep 1.1 && composer install && php xcat Backup upgrade && cp config/.config.php config/.config.php.bak');
        file_put_contents($this->root . '/db', 'half');
        [$code, $output] = ($this->bash)($command);

        expect($code)->toBe(0, $output)->and(($this->state)())->toBe($is_back ? $this->old : $this->new);
        $is_back || ($this->bash)('./update.sh rollback <<< y');
        expect(($this->state)())->toBe($this->old);
    })->with([['./update.sh rollback <<< y', true], ['./update.sh', false]]);

    it('goes to the new release without a backup on a site that never had one', function () {
        [$code] = ($this->bash)($this->upgrade . ' --no-backup');

        expect($code)->toBe(0)->and(($this->state)())->toBe($this->new)
            ->and(fileperms($this->root . '/storage/backups') & 0777)->toBe(0700)
            ->and(trim(file_get_contents($this->root . '/storage/backups/last-update')))->toBe(($this->run)('git rev-parse 26.3.2')[1])
            ->and(($this->bash)('./update.sh rollback <<< y')[1])->toContain('there is no backup from before the upgrade')
            ->and(($this->state)())->toBe($this->new);
    });

    it('changes nothing where it cannot write down how to go back', function () {
        touch($this->root . '/storage/backups');
        [$code, $output] = ($this->bash)($this->upgrade . ' --no-backup');
        ($this->run)('git reset -q --hard');

        expect($output)->toContain('making storage/backups')->toContain('Nothing has been changed')->and($code)->toBe(1)
            ->and(($this->state)())->toBe($this->old)
            ->and(is_file($this->root . '/storage/log'))->toBeFalse();
    });

    it('does not take the backup of the upgrade before for one that was made without', function () {
        ($this->bash)($this->upgrade);
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
        [$code] = ($this->bash)('./update.sh --no-backup');
        $new = ['26.4.2', ...array_slice($this->new, 1)];

        expect($code)->toBe(0)->and(($this->state)())->toBe($new)
            ->and(trim(file_get_contents($this->root . '/storage/backups/last-update')))->toBe(($this->run)('git rev-parse 26.4.1')[1]);

        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

        expect($output)->toContain('there is no backup from before the upgrade')->and($code)->toBe(1)->and(($this->state)())->toBe($new);
    });

    it('still does with more commits of its own than the next release has', function () {
        ($this->bash)($this->upgrade);
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next); for i in 1 2 3; do git commit -q --allow-empty -m mine; done; /usr/bin/sleep 1.1');
        file_put_contents($this->root . '/storage/fail', 'Migration latest');
        ($this->bash)('./update.sh');
        unlink($this->root . '/storage/fail');

        expect(($this->bash)('./update.sh rollback <<< y')[1])->toContain('Going back to 26.3.2')->and(($this->state)())->toBe($this->old);
    });

    it('does not take a release that was only put there again for a way back', function (string $git) {
        ($this->bash)($this->upgrade);
        ($this->run)('/usr/bin/sleep 1.1; git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next) && ' . $git);
        file_put_contents($this->root . '/db', 'old');
        $new = ['26.4.2', ...array_slice($this->new, 1)];

        expect(($this->bash)('./update.sh release 26.4.2')[0])->toBe(0)->and(($this->state)())->toBe($new);
        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');
        expect($output)->toContain('There is no upgrade to go back from')->and($code)->toBe(1)->and(($this->state)())->toBe($new);
    })->with(['git merge -q --ff-only 26.4.2', 'git checkout -q 26.4.2']);

    it('makes a backup when it goes on with an upgrade that had not come to xcat yet', function (string $done) {
        ($this->bash)('git reset -q --hard $(git rev-parse 26.4.1)' . $done);
        [$code, $output] = ($this->bash)('./update.sh');

        expect($output)->toContain('Going on with an update that was cut off')->and($code)->toBe(0)->and(($this->state)())->toBe($this->new)
            ->and(json_decode(file_get_contents($this->root . '/storage/backups/0.zip'))[0])->toBe("old\n")
            ->and(($this->bash)('./update.sh rollback <<< y')[0])->toBe(0)->and(($this->state)())->toBe($this->old);
    })->with(['composer' => '', 'the backup' => ' && composer install']);

    it('counts an upgrade that it writes down afterwards among those whose backups stay', function () {
        ($this->bash)($this->upgrade);
        ($this->run)('mkdir src/Services && touch src/Services/UpgradeBackups.php && git add -A && git commit -qm mine && /usr/bin/sleep 1.1');
        ($this->bash)('php xcat Backup upgrade && mv storage/backups/1.zip storage/backups/upgrade-1.zip');
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next) && git reset -q --hard $(git rev-parse 26.4.2)');
        touch($this->root . '/config/.config.php.bak', time() + 2);
        file_put_contents($this->root . '/storage/log', '');

        expect(($this->bash)('./update.sh')[1])->toContain('installed already')
            ->and(file_get_contents($this->root . '/storage/log'))->toBe("Backup finish 200 new\n")
            ->and(file_get_contents($this->root . '/storage/backups/last-update'))->toContain('storage/backups/upgrade-1.zip');
    });

    it('takes no backup that a rollback has saved for that of an upgrade', function (string $name, bool $is_it) {
        ($this->bash)($this->upgrade);
        ($this->run)('mkdir src/Services && touch src/Services/UpgradeBackups.php && git add -A && git commit -qm mine && /usr/bin/sleep 1.1');
        ($this->bash)('php xcat Backup upgrade && mv storage/backups/1.zip storage/backups/' . $name);
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next) && git reset -q --hard $(git rev-parse 26.4.2)');
        touch($this->root . '/config/.config.php.bak', time() + 2);
        file_put_contents($this->root . '/db', 'half');
        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

        expect($code)->toBe($is_it ? 0 : 1, $output)->and(($this->state)()[1])->toBe($is_it ? 'new' : 'half');
    })->with([['sspanel-20261229-120000.zip', false], ['upgrade-20261229-120000.zip', true]]);

    it('still goes back to the release before after an upgrade that was undone', function () {
        ($this->bash)($this->upgrade);
        ($this->bash)('/usr/bin/sleep 1.1');
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
        file_put_contents($this->root . '/storage/fail', 'Migration latest');

        expect(($this->bash)('./update.sh')[0])->toBe(1)->and(($this->state)())->toBe($this->new);

        unlink($this->root . '/storage/fail');

        expect(($this->bash)('./update.sh rollback <<< y')[1])->toContain('Going back to 26.3.2')
            ->and(($this->state)())->toBe($this->old);
    });

    it('also goes back when somebody has already put the old files back with Git', function () {
        ($this->bash)($this->upgrade);
        ($this->run)('git reset -q --hard 26.3.2 && git checkout 26.4.1 -- update.sh');
        [$code, $output] = ($this->bash)('./update.sh rollback <<< y');

        expect($output)->toContain('The database becomes that of')->and($code)->toBe(0)->and(($this->state)())->toBe($this->old);
    });

    it('makes one backup for an upgrade that was cut off after it', function () {
        ($this->bash)($this->upgrade);
        expect(file_get_contents($this->root . '/storage/slept'))->toBe("3\n");
        ($this->run)('git tag 26.4.2 $(git commit-tree HEAD^{tree} -p HEAD -m next)');
        $kept = implode("\n", ['key', 'no', ($this->run)('git rev-parse HEAD')[1], 'storage/backups/0.zip', '']);
        file_put_contents($this->root . '/storage/maintenance', $kept);

        expect(($this->bash)('./update.sh')[0])->toBe(0)
            ->and(glob($this->root . '/storage/backups/*.zip'))->toHaveCount(1);
    });

    it('gives files back while the update.sh of 26.4.0 has the lock', function () {
        ($this->bash)($this->upgrade);

        touch($this->root . '/storage/backups/last-update', 1700000000);

        expect(($this->bash)('exec 9> storage/update.lock && flock -n 9 && ./update.sh from-xcat give-back'))->toBe([0, ''])
            ->and(filemtime($this->root . '/storage/backups/last-update'))->toBe(1700000000)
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

    it('goes back at once if a table is in use after its own update.sh has replaced the code', function () {
        [$code, $output] = ($this->bash)('git reset -q --hard 26.4.1 && composer install && echo -n "Migration wait" > storage/fail && ./update.sh from-xcat close undo');

        expect($output)->toContain('Nothing has been changed in the database')->and($code)->toBe(1)
            ->and(($this->state)())->toBe($this->old);
    });

    it('only has to be run again without git if a table was in use', function () {
        ($this->bash)('git reset -q --hard 26.4.1 && rm -rf .git && echo -n "Migration wait" > storage/fail');
        [$code, $output] = ($this->bash)('./update.sh release-nogit');

        expect($output)->toContain('run the same command again')->not->toContain('Put the previous release back')
            ->and($code)->toBe(1)
            ->and(file_get_contents($this->root . '/db'))->toBe("old\n")
            ->and(is_file($this->root . '/storage/maintenance'))->toBeFalse();

        unlink($this->root . '/storage/fail');

        expect(($this->bash)('./update.sh release-nogit')[0])->toBe(0)
            ->and(file_get_contents($this->root . '/db'))->toBe('new');
    });

    it('keeps the backup from before the upgrade without git', function (string $step) {
        ($this->bash)('git reset -q --hard 26.4.1 && rm -rf .git && php xcat Backup upgrade');
        file_put_contents($this->root . '/storage/maintenance', implode("\n", ['key', 'yes', '', 'storage/backups/0.zip', '']));
        file_put_contents($this->root . '/db', 'half');
        file_put_contents($this->root . '/storage/fail', $step);
        [$code, $output] = ($this->bash)('./update.sh release-nogit');

        expect($output)->toContain('php xcat Restore storage/backups/0.zip')->toContain('run the same command again')
            ->not->toContain('has not been touched')->and($code)->toBe(1)
            ->and(array_slice(file($this->root . '/storage/maintenance', FILE_IGNORE_NEW_LINES), 1, 3))->toBe(['yes', '', 'storage/backups/0.zip'])
            ->and(file_get_contents($this->root . '/storage/maintenance'))->toContain('run ./update.sh release-nogit again')
            ->toContain('php xcat Restore storage/backups/0.zip')
            ->toContain('put the previous release back, run composer install --no-dev --optimize-autoloader and delete storage/maintenance')->not->toContain('./update.sh rollback');

        unlink($this->root . '/storage/fail');

        expect(($this->bash)('./update.sh release-nogit')[0])->toBe(0)
            ->and(file_get_contents($this->root . '/db'))->toBe('new')
            ->and(is_file($this->root . '/storage/maintenance'))->toBeFalse()
            ->and(glob($this->root . '/storage/backups/*.zip'))->toHaveCount(1);
    })->with(['Migration wait', 'Migration latest']);

    it('does not mind without git who last-update is of', function () {
        ($this->bash)('git reset -q --hard 26.4.1 && rm -rf .git && mkdir storage/backups && touch storage/backups/last-update && chmod 444 storage/backups/last-update');

        expect(($this->bash)('./update.sh release-nogit')[0])->toBe(0)->and(file_get_contents($this->root . '/db'))->toBe('new');
    })->skip(posix_geteuid() === 0, 'root can write to all files');

    it('needs no place for backups without git and without a backup', function () {
        ($this->bash)('git reset -q --hard 26.4.1 && rm -rf .git && touch storage/backups');

        expect(($this->bash)('./update.sh release-nogit --no-backup')[0])->toBe(0)
            ->and(file_get_contents($this->root . '/db'))->toBe('new');
    });

    it('puts the files back if Ctrl-C ends it while its own update.sh runs xcat', function (string $step) {
        [$code] = ($this->signal)('git reset -q --hard 26.4.1 && composer install && ./update.sh from-xcat close undo', $step, SIGINT);

        expect($code)->toBe(130)->and(($this->state)())->toBe($this->old);
    })->with(['Migration wait', 'Backup']);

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
