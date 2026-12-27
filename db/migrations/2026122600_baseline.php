<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        foreach ($this->tables() as $name => $define) {
            DB::schema()->create($name, $define);
        }
    }

    /**
     * Also what App\Services\LegacyDatabase brings the databases of older releases to.
     *
     * @return array<string, Closure(Blueprint): void>
     */
    public function tables(): array
    {
        return [
            'announcement' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('公告ID');
                $table->unsignedTinyInteger('status')->default(1)->comment('公告状态');
                $table->unsignedTinyInteger('sort')->default(0)->comment('公告排序');
                $table->dateTime('date')->default('1989-06-04 00:05:00')->comment('公告日期');
                $table->longText('content')->comment('公告内容');
                $table->index('status');
                $table->index('sort');
            },
            'config' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('配置ID');
                $table->string('item')->default('')->comment('配置项');
                $table->string('value', 2048)->default('')->comment('配置值');
                $table->string('class', 16)->default('')->comment('配置类别');
                $table->unsignedTinyInteger('is_public')->default(0)->comment('是否为公共参数');
                $table->string('type', 16)->default('')->comment('配置值类型');
                $table->string('default', 2048)->default('')->comment('默认值');
                $table->string('mark')->default('')->comment('备注');
                $table->index('item');
                $table->index('class');
                $table->index('is_public');
            },
            'detect_ban_log' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('封禁记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->unsignedInteger('detect_number')->default(0)->comment('本次违规次数');
                $table->unsignedInteger('ban_time')->default(0)->comment('本次封禁时长');
                $table->unsignedBigInteger('start_time')->default(0)->comment('统计开始时间');
                $table->unsignedBigInteger('end_time')->default(0)->comment('统计结束时间');
                $table->unsignedInteger('all_detect_number')->default(0)->comment('累计违规次数');
                $table->index('user_id');
            },
            'detect_list' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('审计规则ID');
                $table->string('name')->default('')->comment('规则名称');
                $table->string('text')->default('')->comment('规则名称');
                $table->string('regex')->default('')->comment('正则表达式');
                $table->unsignedTinyInteger('type')->default(0)->comment('规则类型');
            },
            'detect_log' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->unsignedBigInteger('list_id')->default(0)->comment('规则ID');
                $table->unsignedBigInteger('datetime')->default(0)->comment('触发时间');
                $table->unsignedBigInteger('node_id')->default(0)->comment('节点ID');
                $table->unsignedTinyInteger('status')->default(0)->comment('状态');
                $table->index('user_id');
                $table->index('list_id');
                $table->index('node_id');
            },
            'docs' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('文档ID');
                $table->unsignedTinyInteger('status')->default(1)->comment('文档状态');
                $table->unsignedTinyInteger('sort')->default(0)->comment('文档排序');
                $table->dateTime('date')->default('1989-06-04 00:05:00')->comment('文档日期');
                $table->string('title')->default('')->comment('文档标题');
                $table->longText('content')->comment('文档内容');
                $table->index('status');
                $table->index('sort');
            },
            'email_queue' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->string('to_email')->default('')->comment('收件人邮箱');
                $table->string('subject')->default('')->comment('邮件标题');
                $table->string('template')->default('')->comment('邮件模板');
                $table->longText('array')->comment('模板参数');
                $table->unsignedBigInteger('time')->default(0)->comment('添加时间');
            },
            'gift_card' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('礼品卡ID');
                $table->text('card')->comment('卡号');
                $table->unsignedInteger('balance')->default(0)->comment('余额');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->unsignedTinyInteger('status')->default(0)->comment('使用状态');
                $table->unsignedBigInteger('use_time')->default(0)->comment('使用时间');
                $table->unsignedBigInteger('use_user')->default(0)->comment('使用用户');
                $table->index('status');
            },
            'hourly_usage' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->date('date')->comment('记录日期');
                $table->longText('usage')->comment('流量用量');
                $table->index('user_id');
                $table->index('date');
            },
            'invoice' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('账单ID');
                $table->string('type')->default('product')->comment('类型');
                $table->unsignedBigInteger('user_id')->default(0)->comment('归属用户ID');
                $table->unsignedBigInteger('order_id')->default(0)->comment('订单ID');
                $table->longText('content')->comment('账单内容');
                $table->decimal('price', 12, 2)->unsigned()->default(0)->comment('账单金额');
                $table->string('status')->default('')->comment('账单状态');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->unsignedBigInteger('update_time')->default(0)->comment('更新时间');
                $table->unsignedBigInteger('pay_time')->default(0)->comment('支付时间');
                $table->index('type');
                $table->index('user_id');
                $table->index('order_id');
                $table->index('status');
            },
            'link' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->string('token')->default('')->comment('订阅token');
                $table->unsignedBigInteger('userid')->default(0)->comment('用户ID');
                $table->unique('token');
                $table->unique('userid');
            },
            'login_ip' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('userid')->default(0)->comment('用户ID');
                $table->string('ip')->default('')->comment('登录IP');
                $table->unsignedBigInteger('datetime')->default(0)->comment('登录时间');
                $table->unsignedTinyInteger('type')->default(1)->comment('登录类型');
                $table->index('userid');
                $table->index('type');
            },
            'mfa_devices' => static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('userid')->comment('用户ID');
                $table->text('body')->comment('密钥内容');
                $table->string('name')->nullable()->comment('设备名称');
                $table->string('rawid')->nullable()->comment('设备ID');
                $table->dateTime('created_at')->comment('创建时间');
                $table->dateTime('used_at')->nullable()->comment('上次使用时间');
                $table->string('type', 50)->nullable()->comment('设备类型');
                $table->index('userid');
            },
            'node' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('节点ID');
                $table->string('name')->default('')->comment('节点名称');
                $table->unsignedTinyInteger('type')->default(1)->comment('节点显示');
                $table->string('server')->default('')->comment('节点地址');
                $table->longText('custom_config')->comment('自定义配置');
                $table->unsignedTinyInteger('sort')->default(14)->comment('节点类型');
                $table->decimal('traffic_rate', 5, 2)->unsigned()->default(1)->comment('流量倍率');
                $table->unsignedTinyInteger('is_dynamic_rate')->default(0)->comment('是否启用动态流量倍率');
                $table->unsignedTinyInteger('dynamic_rate_type')->default(0)->comment('动态流量倍率计算方式');
                $table->longText('dynamic_rate_config')->comment('动态流量倍率配置');
                $table->smallInteger('node_class')->default(0)->comment('节点等级');
                $table->unsignedInteger('node_speedlimit')->default(0)->comment('节点限速');
                $table->unsignedBigInteger('node_bandwidth')->default(0)->comment('节点流量');
                $table->unsignedBigInteger('node_bandwidth_limit')->default(0)->comment('节点流量限制');
                $table->unsignedTinyInteger('bandwidthlimit_resetday')->default(0)->comment('流量重置日');
                $table->unsignedBigInteger('node_heartbeat')->default(0)->comment('节点心跳');
                $table->unsignedInteger('online_user')->default(0)->comment('节点在线用户');
                $table->string('ipv4', 45)->default('127.0.0.1')->comment('IPv4地址');
                $table->string('ipv6', 45)->default('::1')->comment('IPv6地址');
                $table->unsignedSmallInteger('node_group')->default(0)->comment('节点群组');
                $table->unsignedTinyInteger('online')->default(1)->comment('在线状态');
                $table->unsignedTinyInteger('gfw_block')->default(0)->comment('是否被GFW封锁');
                $table->string('password')->default('')->comment('后端连接密码');
                $table->unsignedTinyInteger('legacy_mu_allowed')->default(1)->comment('是否接受全站 muKey');
                $table->unsignedBigInteger('legacy_mu_last_used_at')->nullable()->comment('muKey 最近使用时间');
                $table->unique('password');
                $table->index('type');
                $table->index('sort');
                $table->index('is_dynamic_rate');
                $table->index('node_class');
                $table->index('bandwidthlimit_resetday');
                $table->index('node_group');
                $table->index('online');
            },
            'node_credential' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('凭据ID');
                $table->unsignedBigInteger('node_id')->comment('节点ID');
                $table->string('deployment', 128)->comment('部署，主机/实例');
                $table->string('purpose', 16)->comment('用途');
                $table->char('verifier', 64)->comment('密钥的 SHA-256');
                $table->unsignedBigInteger('issued_at')->comment('签发时间');
                $table->unsignedBigInteger('revoked_at')->nullable()->comment('撤销时间');
                $table->unsignedBigInteger('last_used_at')->nullable()->comment('最近使用时间');
                $table->unique('verifier');
                $table->index(['deployment', 'node_id']);
                $table->index('node_id');
            },
            'node_traffic_report' => static function (Blueprint $table): void {
                $table->unsignedBigInteger('node_id')->comment('节点ID');
                $table->string('report_id', 64)->comment('上报编号');
                $table->unsignedBigInteger('applied_at_s')->comment('记账时间');
                $table->primary(['node_id', 'report_id']);
                $table->index('applied_at_s');
            },
            'online_log' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->comment('用户ID');
                $table->string('ip', 45)->comment('IP地址');
                $table->unsignedBigInteger('node_id')->comment('节点ID');
                $table->unsignedBigInteger('first_time')->comment('首次在线时间');
                $table->unsignedBigInteger('last_time')->comment('最后在线时间');
                $table->unique(['user_id', 'ip']);
                $table->index('node_id');
                $table->index('last_time');
            },
            'order' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('订单ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('提交用户');
                $table->unsignedBigInteger('product_id')->default(0)->comment('商品ID');
                $table->string('product_type')->default('')->comment('商品类型');
                $table->string('product_name')->default('')->comment('商品名称');
                $table->longText('product_content')->comment('商品内容');
                $table->string('coupon')->default('')->comment('订单优惠码');
                $table->decimal('price', 12, 2)->unsigned()->default(0)->comment('订单金额');
                $table->string('status')->default('')->comment('订单状态');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->unsignedBigInteger('update_time')->default(0)->comment('更新时间');
                $table->index('user_id');
                $table->index('product_id');
                $table->index('product_type');
                $table->index('status');
            },
            'payback' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->decimal('total', 12, 2)->unsigned()->default(0)->comment('总金额');
                $table->unsignedBigInteger('userid')->default(0)->comment('用户ID');
                $table->unsignedBigInteger('ref_by')->default(0)->comment('推荐人ID');
                $table->decimal('ref_get', 12, 2)->unsigned()->default(0)->comment('推荐人获得金额');
                $table->unsignedBigInteger('invoice_id')->default(0)->comment('账单ID');
                $table->unsignedBigInteger('datetime')->default(0)->comment('创建时间');
                $table->index('userid');
                $table->index('ref_by');
                $table->index('invoice_id');
            },
            'paylist' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('userid')->default(0)->comment('用户ID');
                $table->decimal('total', 12, 2)->default(0)->comment('总金额');
                $table->unsignedTinyInteger('status')->default(0)->comment('状态');
                $table->unsignedBigInteger('invoice_id')->default(0)->comment('账单ID');
                $table->string('tradeno')->default('')->comment('网关识别码');
                $table->string('gateway')->default('')->comment('支付网关');
                $table->unsignedBigInteger('datetime')->default(0)->comment('创建时间');
                $table->unique('tradeno');
                $table->index('userid');
                $table->index('status');
                $table->index('invoice_id');
            },
            'product' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('商品ID');
                $table->string('type')->default('tabp')->comment('类型');
                $table->string('name')->default('')->comment('名称');
                $table->decimal('price', 12, 2)->unsigned()->default(0)->comment('售价');
                $table->longText('content')->comment('内容');
                $table->longText('limit')->comment('购买限制');
                $table->unsignedTinyInteger('status')->default(1)->comment('销售状态');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->unsignedBigInteger('update_time')->default(0)->comment('更新时间');
                $table->unsignedInteger('sale_count')->default(0)->comment('累计销售数');
                $table->integer('stock')->default(-1)->comment('库存');
                $table->index('type');
                $table->index('status');
            },
            'scheduled_job' => static function (Blueprint $table): void {
                $table->string('name', 64)->comment('任务名');
                $table->string('slot', 20)->default('')->comment('上次跑的是哪一格');
                $table->unsignedBigInteger('started_at_s')->default(0)->comment('上次开始的时间，0 是还没跑过');
                $table->unsignedBigInteger('succeeded_at_s')->comment('上次跑成的时间，没跑过的是第一次见到它的时间');
                $table->string('error', 1000)->default('')->comment('从那以后最近一次的报错');
                $table->primary('name');
            },
            'subscribe_log' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->string('type')->default('')->comment('获取的订阅类型');
                $table->string('request_ip')->default('')->comment('请求IP');
                $table->unsignedBigInteger('request_time')->default(0)->comment('请求时间');
                $table->string('request_user_agent', 1024)->default('')->comment('请求UA');
                $table->index('user_id');
                $table->index('type');
                $table->index('request_ip');
                $table->index('request_time');
            },
            'syslog' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('触发用户');
                $table->string('ip')->default('')->comment('触发IP');
                $table->string('message', 1024)->default('')->comment('日志内容');
                $table->unsignedSmallInteger('level')->default(100)->comment('日志等级');
                $table->longText('context')->comment('日志内容');
                $table->string('channel')->default('')->comment('日志类别');
                $table->unsignedBigInteger('datetime')->default(0)->comment('记录时间');
                $table->index('user_id');
                $table->index('ip');
                $table->index('level');
                $table->index('channel');
                $table->index('datetime');
            },
            'ticket' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('工单ID');
                $table->string('title')->default('')->comment('工单标题');
                $table->longText('content')->comment('工单内容');
                $table->unsignedBigInteger('userid')->default(0)->comment('用户ID');
                $table->string('status')->default('')->comment('工单状态');
                $table->string('type')->default('')->comment('工单类型');
                $table->unsignedBigInteger('datetime')->default(0)->comment('创建时间');
                $table->index('userid');
                $table->index('status');
                $table->index('type');
            },
            'user' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('用户ID');
                $table->string('user_name')->default('')->comment('用户名');
                $table->string('email')->comment('Email');
                $table->string('pass')->comment('登录密码');
                $table->string('passwd')->comment('节点密码');
                $table->char('uuid', 36)->comment('UUID');
                $table->unsignedBigInteger('u')->default(0)->comment('账户当前上传流量');
                $table->unsignedBigInteger('d')->default(0)->comment('账户当前下载流量');
                $table->unsignedBigInteger('transfer_today')->default(0)->comment('账户今日所用流量');
                $table->unsignedBigInteger('transfer_total')->default(0)->comment('账户累计使用流量');
                $table->unsignedBigInteger('transfer_enable')->default(0)->comment('账户当前可用流量');
                $table->unsignedInteger('port')->comment('端口');
                $table->dateTime('last_detect_ban_time')->default('1989-06-04 00:05:00')->comment('最后一次被封禁的时间');
                $table->unsignedInteger('all_detect_number')->default(0)->comment('累计违规次数');
                $table->unsignedBigInteger('last_use_time')->default(0)->comment('最后使用时间');
                $table->unsignedBigInteger('last_check_in_time')->nullable()->default(0)->comment('最后签到时间');
                $table->unsignedBigInteger('last_login_time')->nullable()->default(0)->comment('最后登录时间');
                $table->dateTime('reg_date')->default('1989-06-04 00:05:00')->comment('注册时间');
                $table->decimal('money', 12, 2)->default(0)->comment('账户余额');
                $table->unsignedBigInteger('ref_by')->default(0)->comment('邀请人ID');
                $table->string('method')->default('aes-128-gcm')->comment('Shadowsocks加密方式');
                $table->string('reg_ip')->default('127.0.0.1')->comment('注册IP');
                $table->unsignedInteger('node_speedlimit')->default(0)->comment('用户限速');
                $table->unsignedSmallInteger('node_iplimit')->default(0)->comment('同时可连接IP数');
                $table->unsignedTinyInteger('is_admin')->default(0)->comment('是否管理员');
                $table->unsignedTinyInteger('im_type')->default(0)->comment('联系方式类型');
                $table->string('im_value')->default('')->comment('联系方式');
                $table->unsignedTinyInteger('contact_method')->default(1)->comment('偏好的联系方式');
                $table->unsignedTinyInteger('daily_mail_enable')->default(0)->comment('每日报告开关');
                $table->smallInteger('class')->default(0)->comment('等级');
                $table->dateTime('class_expire')->default('1989-06-04 00:05:00')->comment('等级过期时间');
                $table->string('theme')->default('tabler')->comment('网站主题');
                $table->text('remark')->comment('备注');
                $table->unsignedSmallInteger('node_group')->default(0)->comment('节点分组');
                $table->unsignedTinyInteger('is_banned')->default(0)->comment('是否封禁');
                $table->string('banned_reason')->default('')->comment('封禁理由');
                $table->unsignedTinyInteger('is_shadow_banned')->default(0)->comment('是否处于账户异常状态');
                $table->unsignedTinyInteger('traffic_notified')->default(0)->comment('流量提醒');
                $table->unsignedSmallInteger('auto_reset_day')->default(0)->comment('自动重置流量日');
                $table->decimal('auto_reset_bandwidth', 12, 2)->unsigned()->default(0)->comment('自动重置流量');
                $table->string('api_token')->default('')->comment('API Token');
                $table->unsignedTinyInteger('is_dark_mode')->default(0)->comment('是否启用暗黑模式');
                $table->unsignedTinyInteger('is_inactive')->default(0)->comment('是否处于闲置状态');
                $table->string('locale', 16)->default('zh-TW')->comment('显示语言');
                $table->unique('email');
                $table->unique('passwd');
                $table->unique('uuid');
                $table->unique('api_token');
                $table->index('is_admin');
                $table->index('contact_method');
                $table->index('class');
                $table->index('class_expire');
                $table->index('node_group');
                $table->index('is_banned');
                $table->index('is_shadow_banned');
                $table->index('is_inactive');
            },
            'user_coupon' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('优惠码ID');
                $table->string('code')->default('')->comment('优惠码');
                $table->longText('content')->comment('优惠码内容');
                $table->longText('limit')->comment('优惠码限制');
                $table->unsignedInteger('use_count')->default(0)->comment('累计使用次数');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->unsignedBigInteger('expire_time')->default(0)->comment('过期时间');
                $table->unique('code');
                $table->index('expire_time');
            },
            'user_invite_code' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->string('code')->default('')->comment('邀请码');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->unique('code');
                $table->unique('user_id');
            },
            'user_money_log' => static function (Blueprint $table): void {
                $table->bigIncrements('id')->comment('记录ID');
                $table->unsignedBigInteger('user_id')->default(0)->comment('用户ID');
                $table->decimal('before', 12, 2)->default(0)->comment('用户变动前账户余额');
                $table->decimal('after', 12, 2)->default(0)->comment('用户变动后账户余额');
                $table->decimal('amount', 12, 2)->default(0)->comment('变动总额');
                $table->text('remark')->comment('备注');
                $table->unsignedBigInteger('create_time')->default(0)->comment('创建时间');
                $table->index('user_id');
            },
        ];
    }
};
