<?php

declare(strict_types=1);

use App\Services\UpgradeBackups;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/uim-upgrades-' . bin2hex(random_bytes(6));
    $this->directory = $this->root . '/storage/backups/';
    mkdir($this->directory, 0700, true);
    $this->name = static fn (string $kind, int $days): string => $kind . '-' . date('Ymd-His', time() - $days * 86400) . '.zip';
    $this->put = function (string ...$names): void {
        array_map(fn (string $name): bool => touch($this->directory . $name), $names);
    };
    $this->left = fn (): array => array_map(basename(...), glob($this->directory . '*.zip'));
    $this->finish = fn (string $name): array => (new UpgradeBackups($this->root))->finish('storage/backups/' . $name);
    $this->said = static fn (string ...$names): array => array_map(
        static fn (string $name): string => '删掉了旧的升级备份：storage/backups/' . $name,
        $names
    );

    // As after two upgrades: what the next one may delete is $due.
    [$this->first, $this->second, $this->now] = array_map(fn (int $days): string => ($this->name)('upgrade', $days), [90, 45, 0]);
    $this->due = [($this->name)('failed', 50), $this->first, ($this->name)('upgrade', 60)];
    ($this->put)($this->second, $this->now, ...$this->due);
    file_put_contents($this->directory . 'upgraded', $this->first . PHP_EOL . $this->second . PHP_EOL);
    file_put_contents($this->directory . 'last-update', "0123abc storage/backups/{$this->now}\n");
    $this->record = fn (): string => (string) file_get_contents($this->directory . 'upgraded');
});

afterEach(function () {
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('deletes old backups of upgrades that are not from before the last two', function () {
    expect(($this->finish)($this->now))->toEqualCanonicalizing(($this->said)(...$this->due))
        ->and(($this->left)())->toBe([$this->second, $this->now])
        ->and(($this->record)())->toBe($this->second . PHP_EOL . $this->now . PHP_EOL);
});

it('keeps whatever else there is', function () {
    $kept = [
        ($this->name)('upgrade', 29),
        ($this->name)('failed', 29),
        ($this->name)('sspanel', 400),
        'before-' . ($this->name)('upgrade', 300),
        str_replace('.zip', '-keep.zip', ($this->name)('upgrade', 200)),
        'upgrade-20250230-120000.zip',
        'upgrade-00000000-000000.zip',
    ];
    ($this->put)(...$kept);
    mkdir($this->directory . 'upgrade-20250101-000001.zip');
    symlink('/dev/null', $this->directory . 'upgrade-20250101-000002.zip');

    expect(($this->finish)($this->now))->toEqualCanonicalizing(($this->said)(...$this->due))
        ->and(($this->left)())->toEqualCanonicalizing(
            [...$kept, $this->second, $this->now, 'upgrade-20250101-000001.zip', 'upgrade-20250101-000002.zip']
        );
});

it('counts no upgrade that was taken back', function () {
    ($this->put)($again = ($this->name)('upgrade', 1));
    ($this->finish)($again);
    ($this->put)($this->first);
    (new UpgradeBackups($this->root))->goBackTo('storage/backups/' . $again);

    expect(($this->finish)($this->now))->toBe(($this->said)($this->first))
        ->and(($this->left)())->toBe([$this->second, $again, $this->now]);
});

it('starts counting again after a restore by hand', function () {
    (new UpgradeBackups($this->root))->forget();
    ($this->put)($next = ($this->name)('upgrade', 1));

    expect(($this->finish)($next))->toBe([])
        ->and(($this->left)())->toContain($this->second, ...$this->due)
        ->and(($this->finish)($this->now))->toEqualCanonicalizing(($this->said)($this->second, ...$this->due));
});

it('deletes nothing while anything is in doubt, and sorts the record out for the next time', function (Closure $spoil) {
    $spoil->call($this);
    $before = ($this->left)();

    expect(($this->finish)($this->now))->toBe([])
        ->and(($this->left)())->toBe($before)
        ->and(file($this->directory . 'upgraded', FILE_IGNORE_NEW_LINES))->toContain($this->now)
        ->each->toMatch('/^upgrade-\d{8}-\d{6}\.zip$/');
})->with([
    'no record' => [fn () => unlink($this->directory . 'upgraded')],
    'an empty line' => [fn () => file_put_contents($this->directory . 'upgraded', PHP_EOL)],
    'rubbish' => [fn () => file_put_contents($this->directory . 'upgraded', $this->second . "\n\0\0\0")],
    'a line cut short' => [fn () => file_put_contents($this->directory . 'upgraded', substr(($this->record)(), 0, -20))],
    'files that are gone' => [fn () => file_put_contents($this->directory . 'upgraded', "upgrade-20250101-000000.zip\n{$this->second}\n")],
    'a date to come' => [fn () => ($this->put)(($this->name)('failed', -2))],
    'no way back in last-update' => [fn () => file_put_contents($this->directory . 'last-update', "\0\0")],
]);

it('deletes nothing when the clock was wrong in between', function () {
    // Two upgrades while it was 50 days behind, then one after it was put right.
    ($this->put)($behind = ($this->name)('upgrade', 51), $still_behind = ($this->name)('upgrade', 49));

    expect(($this->finish)($behind))->toBe([])
        ->and(($this->finish)($still_behind))->toBe([])
        ->and(($this->finish)($this->now))->toBe([])
        ->and(($this->left)())->toContain($behind, ...$this->due);
});

it('deletes nothing when it cannot keep its record', function () {
    unlink($this->directory . 'upgraded');
    mkdir($this->directory . 'upgraded');

    expect(($this->finish)($this->now))->toBe([])->and(($this->left)())->toContain(...$this->due);
});
