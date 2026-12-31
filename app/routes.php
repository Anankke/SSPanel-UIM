<?php

declare(strict_types=1);

use App\Middleware\Admin;
use App\Middleware\BodyLimit;
use App\Middleware\Guest;
use App\Middleware\MachineToken;
use App\Middleware\NodeToken;
use App\Middleware\PPanelToken;
use App\Middleware\SameOrigin;
use App\Middleware\SogaToken;
use App\Middleware\UniProxyToken;
use App\Middleware\User;
use App\Middleware\UserApi;
use App\Middleware\UserApiToken;
use App\Models\Config;
use Slim\Routing\RouteCollectorProxy;

return static function (Slim\App $app): void {
    // Home
    $app->get('/', App\Controllers\HomeController::class . ':index');
    $app->get('/tos', App\Controllers\HomeController::class . ':tos');
    $app->get('/staff', App\Controllers\HomeController::class . ':staff');
    $app->get('/favicon.ico', App\Controllers\HomeController::class . ':icon');
    $app->get('/healthz', App\Controllers\HealthController::class . ':index');
    // Error Page
    $app->get('/404', App\Controllers\HomeController::class . ':notFound');
    $app->get('/405', App\Controllers\HomeController::class . ':methodNotAllowed');
    $app->get('/500', App\Controllers\HomeController::class . ':internalServerError');
    // Bot Callback
    $app->post('/callback/{type}', App\Controllers\CallbackController::class . ':index');
    // OAuth
    $app->group('/oauth', static function (RouteCollectorProxy $group): void {
        $group->map(['GET', 'POST'], '/{type:slack|discord}', App\Controllers\OAuthController::class . ':index');
    })->add(new User())->add(new SameOrigin());
    // 通用订阅
    $app->get('/sub/{token}[/{subtype}]', App\Controllers\SubController::class . ':index')->add(new BodyLimit());
    // User
    $app->group('/user', static function (RouteCollectorProxy $group): void {
        $group->get('', App\Controllers\UserController::class . ':index');
        $group->get('/', App\Controllers\UserController::class . ':index');
        // 签到
        $group->post('/checkin', App\Controllers\UserController::class . ':checkin');
        $group->post('/trade_days', App\Controllers\UserController::class . ':tradeDays');
        // 公告
        $group->get('/announcement', App\Controllers\UserController::class . ':announcement');
        // 文档
        $group->get('/docs', App\Controllers\User\DocsController::class . ':index');
        $group->get('/docs/{id:[0-9]+}/view', App\Controllers\User\DocsController::class . ':detail');
        // 个人资料
        $group->get('/profile', App\Controllers\User\ProfileController::class . ':index');
        // Invite
        $group->get('/invite', App\Controllers\User\InviteController::class . ':index');
        $group->post('/invite/code', App\Controllers\User\InviteController::class . ':add');
        $group->post('/invite/code/{id:[0-9]+}', App\Controllers\User\InviteController::class . ':rename');
        $group->delete('/invite/code/{id:[0-9]+}', App\Controllers\User\InviteController::class . ':delete');
        $group->post('/invite/transfer', App\Controllers\User\InviteController::class . ':transfer');
        $group->post('/invite/withdraw', App\Controllers\User\InviteController::class . ':withdraw');
        // 封禁
        $group->get('/banned', App\Controllers\UserController::class . ':banned');
        // 节点
        $group->get('/server', App\Controllers\User\ServerController::class . ':index');
        // 动态倍率
        $group->get('/rate', App\Controllers\User\RateController::class . ':index');
        $group->post('/rate', App\Controllers\User\RateController::class . ':ajax');
        // 审计
        $group->get('/detect', App\Controllers\User\DetectRuleController::class . ':index');
        $group->get('/detect/log', App\Controllers\User\DetectLogController::class . ':index');
        // 工单
        $group->get('/ticket', App\Controllers\User\TicketController::class . ':index');
        $group->post('/ticket', App\Controllers\User\TicketController::class . ':add');
        $group->get('/ticket/{id:[0-9]+}/view', App\Controllers\User\TicketController::class . ':detail');
        $group->post('/ticket/{id:[0-9]+}', App\Controllers\User\TicketController::class . ':reply');
        // 资料编辑
        $group->get('/edit', App\Controllers\User\InfoController::class . ':index');
        $group->post('/edit/email', App\Controllers\User\InfoController::class . ':updateEmail');
        $group->post('/edit/username', App\Controllers\User\InfoController::class . ':updateUsername');
        $group->get('/edit/telegram_code', App\Controllers\User\InfoController::class . ':telegramCode');
        $group->post('/edit/unbind_im', App\Controllers\User\InfoController::class . ':unbindIm');
        $group->post('/edit/password', App\Controllers\User\InfoController::class . ':updatePassword');
        $group->post('/edit/passwd_reset', App\Controllers\User\InfoController::class . ':resetPasswd');
        $group->post('/edit/apitoken_reset', App\Controllers\User\InfoController::class . ':resetApiToken');
        $group->post('/edit/method', App\Controllers\User\InfoController::class . ':updateMethod');
        $group->post('/edit/url_reset', App\Controllers\User\InfoController::class . ':resetUrl');
        $group->post('/edit/subscription_reset', App\Controllers\User\InfoController::class . ':resetSubscription');
        $group->post('/edit/daily_mail', App\Controllers\User\InfoController::class . ':updateDailyMail');
        $group->post('/edit/reminders', App\Controllers\User\InfoController::class . ':updateReminders');
        $group->post('/edit/auto_day_trade', App\Controllers\User\InfoController::class . ':updateAutoDayTrade');
        $group->post('/edit/contact_method', App\Controllers\User\InfoController::class . ':updateContactMethod');
        $group->post('/edit/theme', App\Controllers\User\InfoController::class . ':updateTheme');
        $group->post('/edit/theme_mode', App\Controllers\User\InfoController::class . ':updateThemeMode');
        $group->post('/edit/kill', App\Controllers\User\InfoController::class . ':sendToGulag');
        // 发送验证邮件
        $group->post('/edit/send', App\Controllers\AuthController::class . ':sendVerify');
        // MFA
        $group->get('/identity', App\Controllers\User\MFAController::class . ':identityRequest');
        $group->get('/{type:totp|webauthn|fido}', App\Controllers\User\MFAController::class . ':registerRequest');
        $group->post('/totp/start', App\Controllers\User\MFAController::class . ':totpRegisterRequest');
        $group->post('/totp', App\Controllers\User\MFAController::class . ':totpRegisterHandle');
        $group->delete('/totp', App\Controllers\User\MFAController::class . ':totpDelete');
        $group->post('/webauthn/start', App\Controllers\User\MFAController::class . ':webauthnRegisterRequest');
        $group->post('/webauthn', App\Controllers\User\MFAController::class . ':webauthnRegisterHandle');
        $group->delete('/webauthn/{id:[0-9]+}', App\Controllers\User\MFAController::class . ':keyDelete');
        $group->post('/fido/start', App\Controllers\User\MFAController::class . ':fidoRegisterRequest');
        $group->post('/fido', App\Controllers\User\MFAController::class . ':fidoRegisterHandle');
        $group->delete('/fido/{id:[0-9]+}', App\Controllers\User\MFAController::class . ':keyDelete');
        // 账户余额
        $group->get('/money', App\Controllers\User\MoneyController::class . ':index');
        $group->post('/giftcard', App\Controllers\User\MoneyController::class . ':applyGiftCard');
        // 产品页面
        $group->get('/product', App\Controllers\User\ProductController::class . ':index');
        // 订单页面
        $group->get('/order', App\Controllers\User\OrderController::class . ':index');
        $group->get('/order/create', App\Controllers\User\OrderController::class . ':create');
        $group->post('/order/create', App\Controllers\User\OrderController::class . ':process');
        $group->get('/order/{id:[0-9]+}/view', App\Controllers\User\OrderController::class . ':detail');
        $group->post('/order/{id:[0-9]+}/cancel', App\Controllers\User\OrderController::class . ':cancel');
        $group->post('/order/{id:[0-9]+}/auto_renew', App\Controllers\User\OrderController::class . ':autoRenew');
        $group->post('/order/ajax', App\Controllers\User\OrderController::class . ':ajax');
        // 账单页面
        $group->get('/invoice', App\Controllers\User\InvoiceController::class . ':index');
        $group->get('/invoice/{id:[0-9]+}/view', App\Controllers\User\InvoiceController::class . ':detail');
        $group->get('/invoice/{id:[0-9]+}/status', App\Controllers\User\InvoiceController::class . ':status');
        $group->post('/invoice/pay_balance', App\Controllers\User\InvoiceController::class . ':payBalance');
        $group->post('/invoice/ajax', App\Controllers\User\InvoiceController::class . ':ajax');
        // 新优惠码系统
        $group->post('/coupon', App\Controllers\User\CouponController::class . ':check');
        // 支付
        $group->post('/payment/purchase/{type}', App\Services\Payment::class . ':purchase');
        $group->get('/payment/purchase/{type}', App\Services\Payment::class . ':purchase');
        $group->get('/payment/return/{type}', App\Services\Payment::class . ':returnHTML');
        // Get Clients
        $group->get('/clients/{name}', App\Controllers\User\ClientController::class . ':getClients');
        // 登出
        $group->get('/logout', App\Controllers\UserController::class . ':logout');
    })->add(new User())->add(new BodyLimit())->add(new SameOrigin());

    $app->group('/payment', static function (RouteCollectorProxy $group): void {
        $group->get('/notify/{type}', App\Services\Payment::class . ':notify');
        $group->post('/notify/{type}', App\Services\Payment::class . ':notify');
    });
    // Auth
    $app->group('/auth', static function (RouteCollectorProxy $group): void {
        $group->get('/login', App\Controllers\AuthController::class . ':login');
        $group->post('/login', App\Controllers\AuthController::class . ':loginHandle');
        $group->get('/register', App\Controllers\AuthController::class . ':register');
        $group->post('/register', App\Controllers\AuthController::class . ':registerHandle');
        $group->post('/send', App\Controllers\AuthController::class . ':sendVerify');
        $group->get('/logout', App\Controllers\AuthController::class . ':logout');
        $group->get('/webauthn', App\Controllers\AuthController::class . ':webauthnRequest');
        $group->post('/webauthn', App\Controllers\AuthController::class . ':webauthnHandle');
        $group->get('/mfa', App\Controllers\AuthController::class . ':mfaPage');
        $group->post('/totp', App\Controllers\AuthController::class . ':totpHandle');
        $group->get('/fido', App\Controllers\AuthController::class . ':fidoRequest');
        $group->post('/fido', App\Controllers\AuthController::class . ':fidoHandle');
    })->add(new Guest())->add(new BodyLimit());
    // Password
    $app->group('/password', static function (RouteCollectorProxy $group): void {
        $group->get('/reset', App\Controllers\PasswordController::class . ':reset');
        $group->post('/reset', App\Controllers\PasswordController::class . ':handleReset');
        $group->get('/token/{token}', App\Controllers\PasswordController::class . ':token');
        $group->post('/token', App\Controllers\PasswordController::class . ':handleToken');
    })->add(new Guest())->add(new BodyLimit());
    // Admin
    $app->group('/admin', static function (RouteCollectorProxy $group): void {
        $group->get('', App\Controllers\AdminController::class . ':index');
        $group->get('/', App\Controllers\AdminController::class . ':index');
        // Node
        $group->get('/node', App\Controllers\Admin\NodeController::class . ':index');
        $group->get('/node/create', App\Controllers\Admin\NodeController::class . ':create');
        $group->post('/node', App\Controllers\Admin\NodeController::class . ':add');
        $group->get('/node/{id:[0-9]+}/edit', App\Controllers\Admin\NodeController::class . ':edit');
        $group->post(
            '/node/{id:[0-9]+}/reset_password',
            App\Controllers\Admin\NodeController::class . ':resetPassword'
        );
        $group->post(
            '/node/{id:[0-9]+}/reset_bandwidth',
            App\Controllers\Admin\NodeController::class . ':resetBandwidth'
        );
        $group->post('/node/{id:[0-9]+}/copy', App\Controllers\Admin\NodeController::class . ':copy');
        $group->put('/node/{id:[0-9]+}', App\Controllers\Admin\NodeController::class . ':update');
        $group->delete('/node/{id:[0-9]+}', App\Controllers\Admin\NodeController::class . ':delete');
        $group->post('/node/ajax', App\Controllers\Admin\NodeController::class . ':ajax');
        // Ticket
        $group->get('/ticket', App\Controllers\Admin\TicketController::class . ':index');
        $group->post('/ticket/open', App\Controllers\Admin\TicketController::class . ':add');
        $group->get('/ticket/{id:[0-9]+}/view', App\Controllers\Admin\TicketController::class . ':detail');
        $group->post('/ticket/{id:[0-9]+}/close', App\Controllers\Admin\TicketController::class . ':close');
        $group->post('/ticket/{id:[0-9]+}', App\Controllers\Admin\TicketController::class . ':reply');
        $group->post('/ticket/{id:[0-9]+}/llm_reply', App\Controllers\Admin\TicketController::class . ':llmReply');
        $group->delete('/ticket/{id:[0-9]+}', App\Controllers\Admin\TicketController::class . ':delete');
        $group->post('/ticket/ajax', App\Controllers\Admin\TicketController::class . ':ajax');
        // Ann
        $group->get('/announcement', App\Controllers\Admin\AnnController::class . ':index');
        $group->get('/announcement/create', App\Controllers\Admin\AnnController::class . ':create');
        $group->post('/announcement', App\Controllers\Admin\AnnController::class . ':add');
        $group->get('/announcement/{id:[0-9]+}/edit', App\Controllers\Admin\AnnController::class . ':edit');
        $group->put('/announcement/{id:[0-9]+}', App\Controllers\Admin\AnnController::class . ':update');
        $group->delete('/announcement/{id:[0-9]+}', App\Controllers\Admin\AnnController::class . ':delete');
        $group->post('/announcement/ajax', App\Controllers\Admin\AnnController::class . ':ajax');
        // Docs
        $group->get('/docs', App\Controllers\Admin\DocsController::class . ':index');
        $group->get('/docs/create', App\Controllers\Admin\DocsController::class . ':create');
        $group->post('/docs', App\Controllers\Admin\DocsController::class . ':add');
        $group->post('/docs/generate', App\Controllers\Admin\DocsController::class . ':generate');
        $group->get('/docs/{id:[0-9]+}/edit', App\Controllers\Admin\DocsController::class . ':edit');
        $group->put('/docs/{id:[0-9]+}', App\Controllers\Admin\DocsController::class . ':update');
        $group->delete('/docs/{id:[0-9]+}', App\Controllers\Admin\DocsController::class . ':delete');
        $group->post('/docs/ajax', App\Controllers\Admin\DocsController::class . ':ajax');
        // 审计规则
        $group->get('/detect', App\Controllers\Admin\DetectRuleController::class . ':index');
        $group->post('/detect/add', App\Controllers\Admin\DetectRuleController::class . ':add');
        $group->delete('/detect/{id:[0-9]+}', App\Controllers\Admin\DetectRuleController::class . ':delete');
        $group->post('/detect/ajax', App\Controllers\Admin\DetectRuleController::class . ':ajax');
        // 审计触发日志
        $group->get('/detect/log', App\Controllers\Admin\DetectLogController::class . ':index');
        $group->post('/detect/log/ajax', App\Controllers\Admin\DetectLogController::class . ':ajax');
        // 审计封禁日志
        $group->get('/detect/ban', App\Controllers\Admin\DetectBanLogController::class . ':index');
        $group->post('/detect/ban/ajax', App\Controllers\Admin\DetectBanLogController::class . ':ajax');
        // User
        $group->get('/user', App\Controllers\Admin\UserController::class . ':index');
        $group->get('/user/{id:[0-9]+}/edit', App\Controllers\Admin\UserController::class . ':edit');
        $group->put('/user/{id:[0-9]+}', App\Controllers\Admin\UserController::class . ':update');
        $group->delete('/user/{id:[0-9]+}/mfa', App\Controllers\Admin\UserController::class . ':disableMfa');
        $group->post('/user/create', App\Controllers\Admin\UserController::class . ':create');
        $group->delete('/user/{id}', App\Controllers\Admin\UserController::class . ':delete');
        $group->post('/user/ajax', App\Controllers\Admin\UserController::class . ':ajax');
        // Coupon
        $group->get('/coupon', App\Controllers\Admin\CouponController::class . ':index');
        $group->post('/coupon', App\Controllers\Admin\CouponController::class . ':add');
        $group->post('/coupon/ajax', App\Controllers\Admin\CouponController::class . ':ajax');
        $group->delete('/coupon/{id:[0-9]+}', App\Controllers\Admin\CouponController::class . ':delete');
        $group->post('/coupon/{id:[0-9]+}/disable', App\Controllers\Admin\CouponController::class . ':disable');
        $group->post('/coupon/{id:[0-9]+}/enable', App\Controllers\Admin\CouponController::class . ':enable');
        // 登录日志
        $group->get('/login', App\Controllers\Admin\LoginLogController::class . ':index');
        $group->post('/login/ajax', App\Controllers\Admin\LoginLogController::class . ':ajax');
        // 在线IP日志
        $group->get('/online', App\Controllers\Admin\OnlineLogController::class . ':index');
        $group->post('/online/ajax', App\Controllers\Admin\OnlineLogController::class . ':ajax');
        // 订阅日志
        $group->get('/subscribe', App\Controllers\Admin\SubLogController::class . ':index');
        $group->post('/subscribe/ajax', App\Controllers\Admin\SubLogController::class . ':ajax');
        // 返利日志
        $group->get('/payback', App\Controllers\Admin\PaybackController::class . ':index');
        $group->post('/payback/ajax', App\Controllers\Admin\PaybackController::class . ':ajax');
        $group->get('/withdrawal', App\Controllers\Admin\WithdrawalController::class . ':index');
        $group->post('/withdrawal/ajax', App\Controllers\Admin\WithdrawalController::class . ':ajax');
        $group->post('/withdrawal/{id:[0-9]+}/pay', App\Controllers\Admin\WithdrawalController::class . ':pay');
        $group->post('/withdrawal/{id:[0-9]+}/reject', App\Controllers\Admin\WithdrawalController::class . ':reject');
        // 用户余额日志
        $group->get('/money', App\Controllers\Admin\MoneyLogController::class . ':index');
        $group->post('/money/ajax', App\Controllers\Admin\MoneyLogController::class . ':ajax');
        // 支付网关日志
        $group->get('/gateway', App\Controllers\Admin\PaylistController::class . ':index');
        $group->post('/gateway/ajax', App\Controllers\Admin\PaylistController::class . ':ajax');
        // 系统日志
        $group->get('/syslog', App\Controllers\Admin\SysLogController::class . ':index');
        $group->get('/syslog/{id:[0-9]+}/view', App\Controllers\Admin\SysLogController::class . ':detail');
        $group->post('/syslog/ajax', App\Controllers\Admin\SysLogController::class . ':ajax');
        // 系统状态
        $group->get('/system', App\Controllers\Admin\SystemController::class . ':index');
        $group->get('/system/template', App\Controllers\Admin\SystemController::class . ':template');
        $group->post('/system/check_update', App\Controllers\Admin\SystemController::class . ':checkUpdate');
        $group->post('/system/check_certificate', App\Controllers\Admin\SystemController::class . ':checkCertificate');
        // 设置中心
        $group->get('/setting/billing', App\Controllers\Admin\Setting\BillingController::class . ':index');
        $group->post('/setting/billing', App\Controllers\Admin\Setting\BillingController::class . ':save');
        $group->post(
            '/setting/billing/set_stripe_webhook',
            App\Controllers\Admin\Setting\BillingController::class . ':setStripeWebhook'
        );
        $group->post(
            '/setting/billing/set_paypal_webhook',
            App\Controllers\Admin\Setting\BillingController::class . ':setPaypalWebhook'
        );
        $group->get('/setting/captcha', App\Controllers\Admin\Setting\CaptchaController::class . ':index');
        $group->post('/setting/captcha', App\Controllers\Admin\Setting\CaptchaController::class . ':save');
        $group->get('/setting/cron', App\Controllers\Admin\Setting\CronController::class . ':index');
        $group->post('/setting/cron', App\Controllers\Admin\Setting\CronController::class . ':save');
        $group->get('/setting/email', App\Controllers\Admin\Setting\EmailController::class . ':index');
        $group->post('/setting/email', App\Controllers\Admin\Setting\EmailController::class . ':save');
        $group->get('/setting/feature', App\Controllers\Admin\Setting\FeatureController::class . ':index');
        $group->post('/setting/feature', App\Controllers\Admin\Setting\FeatureController::class . ':save');
        $group->get('/setting/im', App\Controllers\Admin\Setting\ImController::class . ':index');
        $group->post('/setting/im', App\Controllers\Admin\Setting\ImController::class . ':save');
        $group->post(
            '/setting/im/reset_webhook_token/{type}',
            App\Controllers\Admin\Setting\ImController::class . ':resetWebhookToken'
        );
        $group->post(
            '/setting/im/set_webhook/{type}',
            App\Controllers\Admin\Setting\ImController::class . ':setWebhook'
        );
        $group->get('/setting/llm', App\Controllers\Admin\Setting\LlmController::class . ':index');
        $group->post('/setting/llm', App\Controllers\Admin\Setting\LlmController::class . ':save');
        $group->get('/setting/ref', App\Controllers\Admin\Setting\RefController::class . ':index');
        $group->post('/setting/ref', App\Controllers\Admin\Setting\RefController::class . ':save');
        $group->get('/setting/reg', App\Controllers\Admin\Setting\RegController::class . ':index');
        $group->post('/setting/reg', App\Controllers\Admin\Setting\RegController::class . ':save');
        $group->get('/setting/site', App\Controllers\Admin\Setting\SiteController::class . ':index');
        $group->post('/setting/site', App\Controllers\Admin\Setting\SiteController::class . ':save');
        $group->get('/setting/sub', App\Controllers\Admin\Setting\SubController::class . ':index');
        $group->post('/setting/sub', App\Controllers\Admin\Setting\SubController::class . ':save');
        $group->get('/setting/support', App\Controllers\Admin\Setting\SupportController::class . ':index');
        $group->post('/setting/support', App\Controllers\Admin\Setting\SupportController::class . ':save');
        // 设置测试
        $group->post(
            '/setting/test/email',
            App\Controllers\Admin\Setting\EmailController::class . ':testEmail'
        );
        $group->post(
            '/setting/test/telegram',
            App\Controllers\Admin\Setting\ImController::class . ':testTelegram'
        );
        $group->post(
            '/setting/test/discord',
            App\Controllers\Admin\Setting\ImController::class . ':testDiscord'
        );
        $group->post(
            '/setting/test/slack',
            App\Controllers\Admin\Setting\ImController::class . ':testSlack'
        );
        // 礼品卡
        $group->get('/giftcard', App\Controllers\Admin\GiftCardController::class . ':index');
        $group->post('/giftcard', App\Controllers\Admin\GiftCardController::class . ':add');
        $group->post('/giftcard/ajax', App\Controllers\Admin\GiftCardController::class . ':ajax');
        $group->delete('/giftcard/{id:[0-9]+}', App\Controllers\Admin\GiftCardController::class . ':delete');
        // 商品
        $group->get('/product', App\Controllers\Admin\ProductController::class . ':index');
        $group->get('/product/create', App\Controllers\Admin\ProductController::class . ':create');
        $group->post('/product', App\Controllers\Admin\ProductController::class . ':add');
        $group->get('/product/{id:[0-9]+}/edit', App\Controllers\Admin\ProductController::class . ':edit');
        $group->post('/product/{id:[0-9]+}/copy', App\Controllers\Admin\ProductController::class . ':copy');
        $group->put('/product/{id:[0-9]+}', App\Controllers\Admin\ProductController::class . ':update');
        $group->delete('/product/{id:[0-9]+}', App\Controllers\Admin\ProductController::class . ':delete');
        $group->post('/product/ajax', App\Controllers\Admin\ProductController::class . ':ajax');
        // 订单
        $group->get('/order', App\Controllers\Admin\OrderController::class . ':index');
        $group->post('/order/search', App\Controllers\Admin\OrderController::class . ':search');
        $group->get('/order/{id:[0-9]+}/view', App\Controllers\Admin\OrderController::class . ':detail');
        $group->post('/order/{id:[0-9]+}/cancel', App\Controllers\Admin\OrderController::class . ':cancel');
        $group->post('/order/{id:[0-9]+}/refund', App\Controllers\Admin\OrderController::class . ':refund');
        $group->delete('/order/{id:[0-9]+}', App\Controllers\Admin\OrderController::class . ':delete');
        $group->post('/order/ajax', App\Controllers\Admin\OrderController::class . ':ajax');
        // 账单
        $group->get('/invoice', App\Controllers\Admin\InvoiceController::class . ':index');
        $group->get('/invoice/{id:[0-9]+}/view', App\Controllers\Admin\InvoiceController::class . ':detail');
        $group->post('/invoice/{id:[0-9]+}/mark_paid', App\Controllers\Admin\InvoiceController::class . ':markPaid');
        $group->post('/invoice/ajax', App\Controllers\Admin\InvoiceController::class . ':ajax');
    })->add(new Admin())->add(new SameOrigin());
    // WebAPI
    $app->group('/mod_mu', static function (RouteCollectorProxy $group): void {
        // 节点
        $group->get('/nodes/{id:[0-9]+}/info', App\Controllers\WebAPI\NodeController::class . ':getInfo');
        // 用户
        $group->get('/users', App\Controllers\WebAPI\UserController::class . ':index');
        $group->post('/users/traffic', App\Controllers\WebAPI\UserController::class . ':addTraffic');
        $group->post('/users/aliveip', App\Controllers\WebAPI\UserController::class . ':addAliveIp');
        $group->post('/users/detectlog', App\Controllers\WebAPI\UserController::class . ':addDetectLog');
        // 审计 & 杂七杂八的功能
        $group->get('/func/detect_rules', App\Controllers\WebAPI\FuncController::class . ':getDetectRules');
        $group->get('/func/ping', App\Controllers\WebAPI\FuncController::class . ':ping');
    })->add(new NodeToken());

    $app->group('', static function (RouteCollectorProxy $group): void {
        $group->get('/v2/server/{id:[0-9]+}', App\Controllers\NodeApi\PPanel::class . ':config');
        $group->get('/v1/server/user', App\Controllers\NodeApi\PPanel::class . ':users');
        $group->get('/v1/server/alivelist', App\Controllers\NodeApi\PPanel::class . ':alive');
        $group->post('/v1/server/push', App\Controllers\NodeApi\PPanel::class . ':traffic');
        $group->post('/v1/server/online', App\Controllers\NodeApi\PPanel::class . ':online');
        $group->post('/v1/server/device', App\Controllers\NodeApi\PPanel::class . ':device');
        $group->post('/v1/server/status', App\Controllers\NodeApi\PPanel::class . ':status');
    })->add(new PPanelToken());

    $app->group('/api', static function (RouteCollectorProxy $group): void {
        $group->get('/v1/server/UniProxy/config', App\Controllers\NodeApi\UniProxy::class . ':config');
        $group->get('/v1/server/UniProxy/user', App\Controllers\NodeApi\UniProxy::class . ':user');
        $group->get('/v1/server/UniProxy/alivelist', App\Controllers\NodeApi\UniProxy::class . ':aliveList');
        $group->post('/v1/server/UniProxy/push', App\Controllers\NodeApi\UniProxy::class . ':push');
        $group->post('/v1/server/UniProxy/alive', App\Controllers\NodeApi\UniProxy::class . ':alive');
        $group->post('/v1/server/UniProxy/status', App\Controllers\NodeApi\UniProxy::class . ':status');
        $group->get('/v2/server/config', App\Controllers\NodeApi\UniProxy::class . ':v2nodeConfig');
        $group->get('/v2/server/user', App\Controllers\NodeApi\UniProxy::class . ':user');
        $group->post('/v2/server/handshake', App\Controllers\NodeApi\UniProxy::class . ':handshake');
        $group->post('/v2/server/report', App\Controllers\NodeApi\UniProxy::class . ':report');
    })->add(new UniProxyToken());
    $app->group('/api/v2/server/machine', static function (RouteCollectorProxy $group): void {
        $group->post('/nodes', App\Controllers\NodeApi\UniProxy::class . ':machineNodes');
        $group->post('/status', App\Controllers\NodeApi\UniProxy::class . ':status');
    })->add(new MachineToken());

    $app->group('/api/v1', static function (RouteCollectorProxy $group): void {
        $group->get('/node', App\Controllers\NodeApi\SogaV1::class . ':config');
        $group->get('/users', App\Controllers\NodeApi\SogaV1::class . ':users');
        $group->get('/audit_rules', App\Controllers\NodeApi\SogaV1::class . ':auditRules');
        $group->get('/white_list', App\Controllers\NodeApi\SogaV1::class . ':whiteList');
        $group->post('/traffic', App\Controllers\NodeApi\SogaV1::class . ':traffic');
        $group->post('/alive_ip', App\Controllers\NodeApi\SogaV1::class . ':aliveIp');
        $group->post('/audit_log', App\Controllers\NodeApi\SogaV1::class . ':auditLog');
        $group->post('/status', App\Controllers\NodeApi\SogaV1::class . ':status');
    })->add(new SogaToken());

    $app->group('/api/v1', static function (RouteCollectorProxy $group): void {
        $group->get('/guest/comm/config', App\Controllers\UserApi\ConfigController::class . ':guest');
        $group->post('/passport/auth/login', App\Controllers\UserApi\PassportController::class . ':login');
        $group->post('/passport/auth/register', App\Controllers\UserApi\PassportController::class . ':register');
        $group->post('/passport/auth/forget', App\Controllers\UserApi\PassportController::class . ':forget');
        $group->post('/passport/comm/sendEmailVerify', App\Controllers\UserApi\PassportController::class . ':sendCode');
        $group->get('/client/subscribe', App\Controllers\UserApi\ServerController::class . ':subscribe');

        $group->group('/user', static function (RouteCollectorProxy $group): void {
            $group->get('/checkLogin', App\Controllers\UserApi\AccountController::class . ':checkLogin');
            $group->get('/info', App\Controllers\UserApi\AccountController::class . ':info');
            $group->post('/update', App\Controllers\UserApi\AccountController::class . ':update');
            $group->get('/getSubscribe', App\Controllers\UserApi\AccountController::class . ':subscription');
            $group->get('/resetSecurity', App\Controllers\UserApi\AccountController::class . ':resetSecurity');
            $group->post('/changePassword', App\Controllers\UserApi\AccountController::class . ':changePassword');
            $group->get('/getStat', App\Controllers\UserApi\AccountController::class . ':stat');
            $group->get('/stat/getTrafficLog', App\Controllers\UserApi\AccountController::class . ':trafficLog');
            $group->post('/redeemgiftcard', App\Controllers\UserApi\AccountController::class . ':redeemGiftCard');
            $group->get('/comm/config', App\Controllers\UserApi\ConfigController::class . ':member');
            $group->get('/plan/fetch', App\Controllers\UserApi\OrderController::class . ':plans');
            $group->post('/coupon/check', App\Controllers\UserApi\OrderController::class . ':checkCoupon');
            $group->post('/order/save', App\Controllers\UserApi\OrderController::class . ':save');
            $group->get('/order/fetch', App\Controllers\UserApi\OrderController::class . ':fetch');
            $group->get('/order/detail', App\Controllers\UserApi\OrderController::class . ':detail');
            $group->get('/order/check', App\Controllers\UserApi\OrderController::class . ':check');
            $group->post('/order/cancel', App\Controllers\UserApi\OrderController::class . ':cancel');
            $group->get(
                '/order/getPaymentMethod',
                App\Controllers\UserApi\OrderController::class . ':paymentMethods'
            );
            $group->post('/order/checkout', App\Controllers\UserApi\OrderController::class . ':checkout');
            $group->get('/server/fetch', App\Controllers\UserApi\ServerController::class . ':fetch');
            $group->get('/notice/fetch', App\Controllers\UserApi\ContentController::class . ':notices');
            $group->get('/knowledge/fetch', App\Controllers\UserApi\ContentController::class . ':knowledge');
            $group->get('/ticket/fetch', App\Controllers\UserApi\TicketController::class . ':fetch');
            $group->post('/ticket/save', App\Controllers\UserApi\TicketController::class . ':save');
            $group->post('/ticket/reply', App\Controllers\UserApi\TicketController::class . ':reply');
            $group->post('/ticket/close', App\Controllers\UserApi\TicketController::class . ':close');
            $group->get('/invite/fetch', App\Controllers\UserApi\InviteController::class . ':fetch');
            $group->get('/invite/save', App\Controllers\UserApi\InviteController::class . ':save');
            $group->get('/invite/details', App\Controllers\UserApi\InviteController::class . ':details');
            $group->post('/transfer', App\Controllers\UserApi\InviteController::class . ':transfer');
            $group->post('/ticket/withdraw', App\Controllers\UserApi\InviteController::class . ':withdraw');
        })->add(new UserApiToken());

        // 没做的地址也要带跨域头，页面才读得到 404
        $group->any(
            '/{area:guest|passport|user|client}/{path:.*}',
            App\Controllers\UserApi\ConfigController::class . ':missing'
        );
    })->add(new BodyLimit())->add(new UserApi());

    // 路径要写成变量：静态路径和上面哪条撞上，FastRoute 就抛错，整个站都打不开
    $old_subscribe_path = trim((string) Config::obtain('v2board_subscribe_path'), '/');
    $token_in_path = str_ends_with($old_subscribe_path, '/{token}') ? '/{token}' : '';
    $old_subscribe_path = substr($old_subscribe_path, 0, strlen($old_subscribe_path) - strlen($token_in_path));

    if ($old_subscribe_path !== '') {
        $app->get(
            '/{old_subscribe_path:' . preg_quote($old_subscribe_path, '~') . '}' . $token_in_path,
            App\Controllers\UserApi\ServerController::class . ':subscribe'
        )->add(new BodyLimit())->add(new UserApi());
    }
};
