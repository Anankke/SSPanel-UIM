<?php

declare(strict_types=1);

use App\Services\Gateway\Epay;

afterEach(function (): void {
    $_ENV = $this->env;
});

it('sends gateways to the callback address, which is the site itself unless set', function (): void {
    $this->env = $_ENV;
    $_ENV['baseUrl'] = 'https://panel.example';
    $_ENV['callbackUrl'] = 'https://pay.example';
    $own = Epay::getCallbackUrl();
    unset($_ENV['callbackUrl']);

    expect($own)->toBe('https://pay.example/payment/notify/epay')
        ->and(Epay::getCallbackUrl())->toBe('https://panel.example/payment/notify/epay');
});
