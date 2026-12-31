<?php

declare(strict_types=1);

namespace App\Command;

use App\Models\Config;
use App\Models\Link;
use App\Models\MFADevice;
use App\Models\Node;
use App\Models\User as ModelsUser;
use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Entitlement;
use App\Services\GeoIP2;
use App\Services\Health;
use App\Services\ImageUpgrade;
use App\Services\LegacyConfigFile;
use App\Services\LegacyUpgrade;
use App\Services\Node\PushNotice;
use App\Services\Password;
use App\Services\TableLocks;
use App\Services\ThemedSmarty;
use App\Utils\Hash;
use App\Utils\Tools;
use Exception;
use PDOException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use function array_pop;
use function chmod;
use function count;
use function date;
use function fgets;
use function fileowner;
use function fileperms;
use function fwrite;
use function implode;
use function in_array;
use function is_executable;
use function is_file;
use function method_exists;
use function posix_geteuid;
use function strtolower;
use function trim;
use const BASE_PATH;
use const PHP_EOL;
use const STDIN;
use const STDOUT;

final class Tool extends Command
{
    public string $description = <<<EOL
├─=: php xcat Tool [选项]
│ ├─ resetSetting        - 使用默认值覆盖数据库配置
│ ├─ importSetting       - 导入数据库配置
│ ├─ resetNodePassword   - 重置所有节点通讯密钥
│ ├─ resetNodeBandwidth  - 重置所有节点流量
│ ├─ resetPort           - 重置所有用户端口
│ ├─ resetBandwidth      - 重置所有用户流量
│ ├─ resetTodayBandwidth - 重置今日流量
│ ├─ resetPassword       - 重置所有用户登录密码
│ ├─ resetPasswd         - 重置所有用户连接密码
│ ├─ clearSubToken       - 清除用户 Sub Token
│ ├─ generateUUID        - 为所有用户生成新的 UUID
│ ├─ generateApiToken    - 为所有用户生成新的 API Token
│ ├─ setTheme            - 换站点的默认主题，所有用户都跟着换
│ ├─ setLocale           - 为所有用户设置新的语言
│ ├─ createAdmin         - 创建管理员帐号
│ ├─ disableMfa <邮箱>   - 清掉这个用户的全部验证方式，含通行密钥
│ ├─ forgetPasskeys <旧域名> - 换域名后删掉绑在旧域名上的通行密钥和安全密钥
│ ├─ updateGeoIP2        - 更新 GeoIP2 数据库
│ └─ updateAppProfile    - 去掉 config/appprofile.php 里从没改过的默认模板

EOL;

    public function boot(): void
    {
        if (count($this->argv) === 2) {
            echo $this->description;
        } else {
            $methodName = $this->argv[2];
            if (method_exists($this, $methodName)) {
                $this->$methodName();
            } else {
                echo '方法不存在' . PHP_EOL;
            }
        }
    }

    public function resetSetting(): void
    {
        $settings = Config::all();

        foreach ($settings as $setting) {
            $setting->value = $setting->default;
            $setting->save();
        }

        Config::reload();

        echo '已使用默认值覆盖所有数据库设置' . PHP_EOL;
    }

    public function importSetting(): void
    {
        // Has to throw if a file cannot be read: what is missing from $settings is deleted below.
        $settings = Config::shipped();
        $config = [];
        $ignored = [];
        $add_counter = 0;
        $update_counter = 0;
        $del_counter = 0;

        // 检查新增
        foreach ($settings as $item) {
            $config[] = $item['item'];
            $item_name = $item['item'];
            $query = (new Config())->where('item', $item['item'])->first();

            if ($query === null) {
                $new_item = new Config();
                $new_item->item = $item['item'];
                $new_item->value = LegacyConfigFile::firstValue($item);
                $new_item->class = $item['class'];
                $new_item->is_public = $item['is_public'];
                $new_item->type = $item['type'];
                $new_item->default = $item['default'];
                $new_item->mark = $item['mark'];
                $new_item->save();

                echo '添加新数据库设置：' . $item_name . PHP_EOL;
                $add_counter += 1;
                continue;
            }

            if (LegacyConfigFile::value($item) !== null) {
                $ignored[] = $item_name;
            }

            // Not value: that is up to the site.
            if ($query->class !== $item['class'] ||
                $query->type !== $item['type'] ||
                (int) $query->is_public !== (int) $item['is_public']
            ) {
                $query->class = $item['class'];
                $query->type = $item['type'];
                $query->is_public = $item['is_public'];
                $query->save();
                echo '更新数据库设置：' . $item_name . PHP_EOL;
                $update_counter += 1;
            }
        }
        // 检查移除
        $db_settings = Config::all();

        foreach ($db_settings as $db_setting) {
            if (! in_array($db_setting->item, [...$config, ImageUpgrade::MARK])) {
                $db_setting->delete();
                $del_counter += 1;
            }
        }

        Config::reload();

        if ($add_counter !== 0) {
            echo '添加了 ' . $add_counter . ' 项新数据库设置' . PHP_EOL;
        }

        if ($update_counter !== 0) {
            echo '更新了 ' . $update_counter . ' 项数据库设置' . PHP_EOL;
        }

        if ($del_counter !== 0) {
            echo '移除了 ' . $del_counter . ' 项数据库设置' . PHP_EOL;
        }

        Health::deployed();
        self::makeUpdateScriptExecutable();

        if ($ignored !== []) {
            echo '.config.php 里的 ' . implode('、', $ignored) . ' 已不起作用，请到后台「设置 → 站点」修改' . PHP_EOL;
        }

        LegacyUpgrade::giveBack();
    }

    public function resetNodePassword(): void
    {
        $nodes = Node::all();

        foreach ($nodes as $node) {
            $node->password = Tools::genRandomChar(32);
            $node->save();
        }

        echo '已重置所有节点密码' . PHP_EOL;
    }

    public function resetNodeBandwidth(): void
    {
        Node::query()->update(['node_bandwidth' => 0]);
        PushNotice::due();

        echo '已重置所有节点流量' . PHP_EOL;
    }

    /**
     * 重置所有用户端口
     */
    public function resetPort(): void
    {
        $count = ModelsUser::query()->count();

        if ($count === 0 || $count >= 65535) {
            echo '无效的用户数量' . PHP_EOL;
            return;
        }

        ModelsUser::query()->update(['port' => 0]);
        $ports = Tools::freeSsPorts();

        foreach (ModelsUser::query()->lazyById() as $user) {
            $user->port = array_pop($ports) ?? 0;
            $user->save();
        }

        echo '已重置所有用户端口' . PHP_EOL;
    }

    /**
     * 重置所有用户流量
     */
    public function resetBandwidth(): void
    {
        Entitlement::clearUsage();

        echo '已重置所有用户流量' . PHP_EOL;
    }

    /**
     * 重置今日流量
     */
    public function resetTodayBandwidth(): void
    {
        Entitlement::clearToday();

        echo '已重置今日流量' . PHP_EOL;
    }

    /**
     * 重置所有用户登录密码
     */
    public function resetPassword(): void
    {
        foreach (ModelsUser::query()->lazyById() as $user) {
            Password::store($user, Tools::genRandomChar(32));
        }

        echo '已重置所有用户登录密码' . PHP_EOL;
    }

    /**
     * 重置所有用户连接密码
     */
    public function resetPasswd(): void
    {
        foreach (ModelsUser::query()->lazyById() as $user) {
            $user->passwd = Tools::genRandomChar(16);
            $user->save();
        }

        echo '已重置所有用户连接密码' . PHP_EOL;
    }

    /**
     * 清除用户 Sub Token
     */
    public function clearSubToken(): void
    {
        try {
            TableLocks::limit(DB::connection());
            Link::query()->truncate();
        } catch (PDOException $e) {
            echo (TableLocks::explain($e) ?? throw $e) . '数据库没有改动。' . PHP_EOL;
            exit(1);
        }

        echo '已清除所有用户 Sub Token' . PHP_EOL;
    }

    /**
     * 为所有用户生成新的 UUID
     */
    public function generateUUID(): void
    {
        foreach (ModelsUser::query()->lazyById() as $user) {
            $user->uuid = Uuid::uuid4();
            $user->save();
        }

        echo '已为所有用户生成新的 UUID' . PHP_EOL;
    }

    /**
     * 为所有用户生成新的 Api Token
     */
    public function generateApiToken(): void
    {
        foreach (ModelsUser::query()->lazyById() as $user) {
            $user->api_token = Tools::genRandomChar(32);
            $user->save();
        }

        echo '已为所有用户生成新的 Api Token' . PHP_EOL;
    }

    public function setTheme(): void
    {
        fwrite(STDOUT, '请输入要设置的主题名称: ');
        $theme = trim((string) fgets(STDIN));

        if (! ThemedSmarty::hasTheme($theme)) {
            echo '没有这个主题: ' . $theme . PHP_EOL;
            exit(1);
        }

        Config::set('theme', $theme);
        ModelsUser::query()->update(['theme' => '']);

        echo '站点默认主题已设为 ' . $theme . '，所有用户都跟随它' . PHP_EOL;
    }

    /**
     * Set locale for all users
     */
    public function setLocale(): void
    {
        fwrite(STDOUT, 'Please input the new locale: ');
        $locale = trim(fgets(STDIN));

        foreach (ModelsUser::query()->lazyById() as $user) {
            $user->locale = $locale;
            $user->save();
        }

        echo 'Set locale for all users successfully.' . PHP_EOL;
    }

    /**
     * 创建 Admin 账户
     *
     * @throws Exception
     */
    public function createAdmin(): void
    {
        $y = '';
        $email = '';
        $passwd = '';

        if (count($this->argv) === 3) {
            // ask for input
            echo '(1/3) 请输入管理员邮箱：' . PHP_EOL;
            // get input
            $email = trim(fgets(STDIN));
            // write input back
            echo '(2/3) 请输入管理员账户密码：' . PHP_EOL;
            $passwd = trim(fgets(STDIN));
            echo '(3/3) 按 Y 或 y 确认创建：';
            $y = trim(fgets(STDIN));
        } elseif (count($this->argv) === 5) {
            [,,, $email, $passwd] = $this->argv;
            $y = 'y';
        }

        if (strtolower($y) === 'y') {
            // do reg user
            $user = new ModelsUser();
            $user->user_name = 'Admin';
            $user->email = strtolower($email);
            $user->remark = '';
            $user->pass = Hash::passwordHash($passwd);
            $user->passwd = Tools::genRandomChar(16);
            $user->uuid = Uuid::uuid4();
            $user->api_token = Tools::genRandomChar(32);
            $user->port = Tools::getSsPort();
            $user->ref_by = 0;
            $user->is_admin = 1;
            $user->reg_date = date('Y-m-d H:i:s');
            $user->money = 0;
            $user->im_type = 0;
            $user->im_value = '';
            $user->theme = '';
            $user->locale = Config::obtain('locale');

            if ($user->save()) {
                echo '创建成功，请在主页登录' . PHP_EOL;
            } else {
                echo '创建失败，请检查数据库配置' . PHP_EOL;
            }
        } else {
            echo '已取消创建' . PHP_EOL;
        }
    }

    public function disableMfa(): void
    {
        $email = strtolower(trim($this->argv[3] ?? ''));
        $user = (new ModelsUser())->where('email', $email)->first();

        if ($user === null) {
            echo ($email === '' ? '用法：php xcat Tool disableMfa <邮箱>' : '没有邮箱是 ' . $email . ' 的用户') . PHP_EOL;
            exit(1);
        }

        $user->disableMfa();

        echo '已清掉 ' . $email . ' 的全部验证方式，用密码就能登录' . PHP_EOL;
    }

    public function forgetPasskeys(): void
    {
        $domain = strtolower(trim($this->argv[3] ?? ''));

        if ($domain === '' || $domain === strtolower(Tools::getSiteDomain())) {
            echo ($domain === '' ? '用法：php xcat Tool forgetPasskeys <旧域名>' : $domain . ' 是现在的 baseUrl，不能删') . PHP_EOL;
            exit(1);
        }

        $keys = MFADevice::query()->whereIn('type', MFADevice::KEYS)->lazyById()
            ->filter(static fn (MFADevice $key): bool => strtolower((string) $key->rpId()) === $domain)
            ->collect();

        if ($keys->isEmpty()) {
            echo '没有绑在 ' . $domain . ' 上的密钥' . PHP_EOL;
            return;
        }

        $owners = $keys->pluck('userid')->unique();
        $password_only = $owners->reject(static fn (int $id): bool => MFADevice::query()->where('userid', $id)->get()->contains(
            static fn (MFADevice $device): bool => $device->isSecondFactor() && ! $keys->contains('id', $device->id)
        ));

        echo '绑在 ' . $domain . ' 上的密钥有 ' . $keys->unique('rawid')->count() . ' 把，属于 ' . $owners->count()
            . ' 个人，其中 ' . $password_only->count() . ' 个人删完就只剩密码。' . PHP_EOL;
        fwrite(STDOUT, '按 Y 或 y 确认删除: ');

        if (strtolower(trim((string) fgets(STDIN))) !== 'y') {
            echo '没有删除' . PHP_EOL;
            return;
        }

        foreach ($keys->pluck('id')->chunk(500) as $ids) {
            MFADevice::query()->whereIn('id', $ids)->delete();
        }

        echo '已删除' . PHP_EOL;
    }

    public function updateGeoIP2(): void
    {
        if (! GeoIP2::updatesItself()) {
            echo '请先在后台「设置 → 站点」填写 MaxMind 账号 ID 和许可证密钥' . PHP_EOL;
            return;
        }

        echo 'Updating GeoIP2 database...' . PHP_EOL;

        try {
            GeoIP2::update();
            echo 'Successfully updated GeoIP2 database.' . PHP_EOL;
        } catch (Exception $e) {
            echo 'Update GeoIP2 database failed.' . PHP_EOL;
            echo $e->getMessage() . PHP_EOL;
            exit(1);
        }
    }

    public function updateAppProfile(): void
    {
        $profile = new AppProfile();

        try {
            $parts = $profile->shrink();
        } catch (RuntimeException $e) {
            echo '订阅模板：' . $e->getMessage() . PHP_EOL;
            return;
        }

        $where = '和默认模板的差别在后台「系统状态」的「订阅模板」里看。';

        if ($parts !== null) {
            echo '订阅模板：' . implode('、', $parts['followed']) . ' 没有改过，以后跟着默认模板更新。' . PHP_EOL
                . $profile->path() . ' 只留下了改过的部分，原文件在它旁边的 appprofile.php.bak。' . PHP_EOL
                . ($parts['kept'] === [] ? '' : '改过的是 ' . implode('、', $parts['kept']) . '，仍用你的，' . $where . PHP_EOL);
            return;
        }

        $missed = $profile->missedUpdates();

        if ($missed !== []) {
            echo '订阅模板：' . implode('、', $missed) . ' 的默认模板这次有更新，你用的是自己的，没有跟着变，' . $where . PHP_EOL;
        }
    }

    private static function makeUpdateScriptExecutable(): void
    {
        $script = BASE_PATH . '/update.sh';

        if (is_file($script) && ! is_executable($script) && in_array(posix_geteuid(), [0, fileowner($script)], true)) {
            chmod($script, (int) fileperms($script) | 0111);
        }
    }
}
