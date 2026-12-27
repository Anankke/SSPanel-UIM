<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\Filter;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    $this->originalEnv = $_ENV;
});

afterEach(function () {
    $_ENV = $this->originalEnv;
    DB::connection()->rollBack();
});

it('allows email when filter is set to whitelist mode and email domain is in list', function () {
    siteSetting('mail_filter', 1);
    siteSetting('mail_filter_list', ['example.com']);
    
    expect(Filter::checkEmailFilter('test@example.com'))->toBeTrue();
});

it('blocks email when filter is set to blacklist mode and email domain is in list', function () {
    siteSetting('mail_filter', 2);
    siteSetting('mail_filter_list', ['example.com']);
    
    expect(Filter::checkEmailFilter('test@example.com'))->toBeFalse();
});

it('blocks invalid email addresses', function () {
    siteSetting('mail_filter', 2);
    siteSetting('mail_filter_list', ['example.com']);
    
    expect(Filter::checkEmailFilter('invalid_email'))->toBeFalse();
});

it('allows any email when filter is disabled', function () {
    siteSetting('mail_filter', 0);
    
    expect(Filter::checkEmailFilter('test@example.com'))->toBeTrue();
});

it('blocks email when filter is set to whitelist mode and email domain is not in list', function () {
    siteSetting('mail_filter', 1);
    siteSetting('mail_filter_list', ['example.com']);
    
    expect(Filter::checkEmailFilter('test@notexample.com'))->toBeFalse();
});

it('allows email when filter is set to blacklist mode and email domain is not in list', function () {
    siteSetting('mail_filter', 2);
    siteSetting('mail_filter_list', ['example.com']);
    
    expect(Filter::checkEmailFilter('test@notexample.com'))->toBeTrue();
});