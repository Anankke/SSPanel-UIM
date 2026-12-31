<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Models\MFADevice;
use App\Models\User;
use App\Services\Account\EmailCode;
use App\Services\Account\Identity;
use App\Services\Account\Login;
use App\Services\Auth;
use App\Services\Cache;
use App\Services\Extension;
use App\Services\Filter;
use App\Services\IM\ImType;
use App\Services\Password;
use App\Services\Refused;
use App\Services\Subscribe;
use App\Utils\Cookie;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_column;
use function in_array;
use function strtolower;
use function time;
use function trim;
use const BASE_PATH;

final class InfoController extends BaseController
{
    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $themes = Tools::getDir(BASE_PATH . '/resources/views');
        $methods = Tools::getSsMethod();
        $devices = MFADevice::query()->where('userid', $this->user->id)->orderBy('id')->get()->map(
            static fn (MFADevice $device): object => (object) [...$device->toArray(), 'is_second_factor' => $device->isSecondFactor()]
        );
        $totpDevices = $devices->where('type', 'totp')->all();
        $webauthnDevices = $devices->where('type', 'passkey')->unique('rawid');
        $fidoDevices = $devices->where('type', 'fido')->unique('rawid')->whereNotIn('rawid', $webauthnDevices->pluck('rawid'))->all();
        $im_services = $this->user->im_type === ImType::None->value ? array_column(ImType::configured(), 'name') : [];
        $telegram_code = in_array(ImType::Telegram->name, $im_services, true) ? $this->newTelegramCode() : null;

        return $response->write(
            $this->view()
                ->assign('user', $this->user)
                ->assign('can_trade_days', Config::obtain('enable_day_trade'))
                ->assign('reminds_expire', (int) Config::obtain('expire_remind_days') > 0)
                ->assign('reminds_traffic', Config::obtain('notify_limit_mode') !== '')
                ->assign('auto_day_trade_name', Extension::get()->autoDayTradeName())
                ->assign('themes', $themes)
                ->assign('im_types', ImType::map())
                ->assign('im_services', $im_services)
                ->assign('telegram_code', $telegram_code)
                ->assign('subscription_link', Subscribe::getUniversalSubLink($this->user))
                ->assign('methods', $methods)
                ->assign('webauthnDevices', $webauthnDevices->all())
                ->assign('totpDevices', $totpDevices)
                ->assign('method', $this->user->checkMfaStatus())
                ->assign('none_here', Identity::NONE_HERE)
                ->assign('fidoDevices', $fidoDevices)
                ->fetch('user/edit.tpl')
        );
    }

    public function updateEmail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $new_email = strtolower($this->antiXss->xss_clean($request->getParam('newemail')));
        $user = $this->user;
        $old_email = $user->email;

        if (! Config::obtain('enable_change_email') || $user->is_shadow_banned) {
            return ResponseHelper::error($response, '修改失败');
        }

        if ($new_email === '') {
            return ResponseHelper::error($response, '未填写邮箱');
        }

        if (! Filter::checkEmailFilter($new_email)) {
            return ResponseHelper::error($response, '无效的邮箱');
        }

        if ($new_email === $old_email) {
            return ResponseHelper::error($response, '新邮箱不能和旧邮箱一样');
        }

        if ((new User())->where('email', $new_email)->first() !== null) {
            return ResponseHelper::error($response, '邮箱已经被使用了');
        }

        try {
            Identity::check($user, (array) $request->getParsedBody());

            if (Config::obtain('reg_email_verify')) {
                EmailCode::takeForNewAddress($new_email, trim((string) $request->getParam('emailcode')));
            }
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        $user->email = $new_email;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        // The login cookies name the address.
        Auth::login($user->id, (int) Cookie::get('expire_in') - time());

        return $response->withJson([
            'ret' => 1,
            'msg' => '修改成功',
            'data' => [
                'email' => $user->email,
            ],
        ]);
    }

    public function updateUsername(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $newusername = trim($this->antiXss->xss_clean(self::input($request, 'newusername')));
        $user = $this->user;

        if ($user->is_shadow_banned) {
            return ResponseHelper::error($response, '修改失败');
        }

        if ($newusername === '') {
            return ResponseHelper::error($response, '请填写新用户名');
        }

        $user->user_name = $newusername;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '修改成功',
            'data' => [
                'username' => $user->user_name,
            ],
        ]);
    }

    public function telegramCode(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->withJson([
            'code' => $this->user->im_type === ImType::None->value ? $this->newTelegramCode() : null,
        ]);
    }

    public function unbindIm(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (! $this->user->unbindIM()) {
            return ResponseHelper::error($response, '解绑失败');
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function updatePassword(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $password = $request->getParam('password');
        $new_password = $request->getParam('new_password');
        $confirm_new_password = $request->getParam('confirm_new_password');

        if ($password === '' || $new_password === '' || $confirm_new_password === '') {
            return ResponseHelper::error($response, '密码不能为空');
        }

        if ($new_password !== $confirm_new_password) {
            return ResponseHelper::error($response, '两次输入不符合');
        }

        try {
            Password::replace($this->user, $password, $new_password);
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return ResponseHelper::success($response, '修改成功');
    }

    public function resetPasswd(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $user->renewConnection();

        if (! $user->save()) {
            return ResponseHelper::error($response, '重置失败');
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '重置成功',
            'data' => [
                'passwd' => $user->passwd,
                'uuid' => $user->uuid,
            ],
        ]);
    }

    public function resetApiToken(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $user->api_token = Tools::genRandomChar(32);

        if (! $user->save()) {
            return ResponseHelper::error($response, '重置失败');
        }

        return ResponseHelper::success($response, '重置成功');
    }

    public function updateMethod(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $method = strtolower($this->antiXss->xss_clean($request->getParam('method')));

        if ($method === '') {
            return ResponseHelper::error($response, '非法输入');
        }

        if (! Tools::isParamValidate('method', $method)) {
            return ResponseHelper::error($response, '加密无效');
        }

        $user->method = $method;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        return ResponseHelper::success($response, '修改成功');
    }

    public function resetUrl(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $this->user->removeLink();

        return $response->withJson([
            'ret' => 1,
            'msg' => '重置成功',
            'data' => [
                'subscription-link' => Subscribe::getUniversalSubLink($this->user),
            ],
        ]);
    }

    public function resetSubscription(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $user->revokeSubscription();

        return $response->withJson([
            'ret' => 1,
            'msg' => '旧订阅已作废，请把新的订阅地址导入客户端',
            'data' => [
                'passwd' => $user->passwd,
                'uuid' => $user->uuid,
                'subscription-link' => Subscribe::getUniversalSubLink($user),
            ],
        ]);
    }

    public function updateDailyMail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $value = (int) $request->getParam('mail');

        if (! in_array($value, [0, 1, 2])) {
            return ResponseHelper::error($response, '参数错误');
        }

        $user = $this->user;
        $user->daily_mail_enable = $value;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        return ResponseHelper::success($response, '修改成功');
    }

    public function updateReminders(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;

        foreach (['remind_expire', 'remind_traffic'] as $reminder) {
            $on = $request->getParam($reminder);

            if ($on !== null) {
                $user->setAttribute($reminder, $on === '1' ? 1 : 0);
            }
        }

        $user->save();

        return ResponseHelper::success($response, '修改成功');
    }

    public function updateAutoDayTrade(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $user->auto_day_trade = $request->getParam('on') === '1' ? 1 : 0;
        $user->save();

        return ResponseHelper::success($response, '修改成功');
    }

    public function updateContactMethod(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $value = (int) $request->getParam('contact');

        if (! in_array($value, [1, 2])) {
            return ResponseHelper::error($response, '参数错误');
        }

        $user = $this->user;
        $user->contact_method = $value;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        return ResponseHelper::success($response, '修改成功');
    }

    public function updateTheme(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $theme = $this->antiXss->xss_clean($request->getParam('theme'));
        $user = $this->user;

        if ($theme !== '' && ! in_array($theme, Tools::getDir(BASE_PATH . '/resources/views'), true)) {
            return ResponseHelper::error($response, '主题不存在');
        }

        $user->theme = $theme;

        if (! $user->save()) {
            return ResponseHelper::error($response, '修改失败');
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function updateThemeMode(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $theme_mode = (int) $this->antiXss->xss_clean($request->getParam('theme_mode'));
        $user = $this->user;

        $user->is_dark_mode = in_array($theme_mode, [0, 1, 2]) ? $theme_mode : 0;

        if (! $user->save()) {
            return ResponseHelper::error($response, '切换失败');
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function sendToGulag(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;

        try {
            Login::checkPassword($user, self::input($request, 'password'), '密码错误');
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        if (Config::obtain('enable_kill')) {
            Auth::logout();
            $user->kill();

            return $response->withHeader('HX-Redirect', '/auth/login');
        }

        return ResponseHelper::error($response, '自助账号删除未启用');
    }

    private function newTelegramCode(): string
    {
        $code = Tools::genRandomChar(32);
        (new Cache())->initRedis()->setex('telegram_bind:' . $code, 600, $this->user->id);

        return $code;
    }
}
