<?php

use App\Utils\Cookie;

describe('Cookie::set', function () {
    it('accepts correct parameters without throwing error', function () {
        $data = ['testKey' => 'testValue'];
        $time = time() + 3600;

        expect(fn() => Cookie::set($data, $time))->not->toThrow(\Exception::class);
    });
});

describe('Cookie::setWithDomain', function () {
    it('accepts correct parameters with domain without throwing error', function () {
        $data = ['testKey' => 'testValue'];
        $time = time() + 3600;
        $domain = 'localhost';

        expect(fn() => Cookie::setWithDomain($data, $time, $domain))->not->toThrow(\Exception::class);
    });
});

describe('Cookie::get', function () {
    it('retrieves cookie value from $_COOKIE superglobal', function () {
        $_COOKIE['testKey'] = 'testValue';
        
        expect(Cookie::get('testKey'))->toBe('testValue');
        
        unset($_COOKIE['testKey']);
    });

    it('returns empty string for non-existent key', function () {
        expect(Cookie::get('nonExistentKey'))->toBe('');
    });

    it('returns empty string for a list', function () {
        $_COOKIE['testKey'] = ['testValue'];

        expect(Cookie::get('testKey'))->toBe('');

        unset($_COOKIE['testKey']);
    });
});
