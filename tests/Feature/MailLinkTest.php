<?php

declare(strict_types=1);

use App\Models\EmailQueue;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;
use App\Services\Mail;

beforeEach(function (): void {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->env = $_ENV;
    $this->previousUser = $GLOBALS['user'] ?? null;
    $_ENV['baseUrl'] = 'https://panel.example';
    unset($_ENV['mailUrl']);
});

afterEach(function (): void {
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('links mails to the site itself unless they have an address of their own', function (?string $own, string $links): void {
    if ($own !== null) {
        $_ENV['mailUrl'] = $own;
    }

    $user = User::find(paymentUser('0')->id);
    $user->isLogin = true;
    $user->is_admin = 1;
    $GLOBALS['user'] = $user;
    $ticket = (new Ticket())->create([
        'title' => 'title',
        'content' => '[]',
        'userid' => $user->id,
        'datetime' => time(),
        'status' => 'open_wait_admin',
        'type' => 'howto',
    ]);
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => 'answer']);
    $mail = (new EmailQueue())->where('to_email', $user->email)->sole();
    $html = Mail::genHtml($mail->template, json_decode($mail->array, true));

    expect($html)->toContain('"' . $links . '/user/ticket/' . $ticket->id . '/view"')
        ->toContain('"' . $links . '/user/edit"')
        ->and(substr_count($html, 'href="https://'))->toBe(substr_count($html, 'href="' . $links));
})->with([
    'the site itself' => [null, 'https://panel.example'],
    'none filled in' => ['', 'https://panel.example'],
    'their own' => ['https://mail.example', 'https://mail.example'],
]);
