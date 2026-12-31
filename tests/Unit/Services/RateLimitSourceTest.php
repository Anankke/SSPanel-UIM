<?php

declare(strict_types=1);

use App\Services\RateLimit;

it('counts an IPv6 network as one source', function (string $address, string $source) {
    expect(RateLimit::source($address))->toBe($source);
})->with([
    ['192.0.2.1', '192.0.2.1'],
    ['::ffff:192.0.2.1', '192.0.2.1'],
    ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'],
    ['2001:db8:1:2::1', '2001:db8:1:2::/64'],
    ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
    ['', ''],
]);
