<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\UserCoupon;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function implode;
use function in_array;
use function is_numeric;
use function json_decode;
use function json_encode;
use function preg_match;
use function property_exists;
use function str_replace;
use function time;

final class CouponController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => 'ID',
            'code' => '优惠码',
            'type' => '类型',
            'value' => '额度',
            'product_id' => '可用商品ID',
            'periods' => '可用周期（天）',
            'use_time' => '使用次数（每用户）',
            'total_use_time' => '使用次数（累计）',
            'new_user' => '仅限新用户使用',
            'disabled' => '已禁用',
            'use_count' => '总使用次数',
            'create_time' => '创建时间',
            'start_time' => '开始时间',
            'expire_time' => '过期时间',
        ],
        'create_dialog' => [
            [
                'id' => 'code',
                'info' => '优惠码',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'type',
                'info' => '优惠码类型',
                'type' => 'select',
                'select' => [
                    'percentage' => '百分比',
                    'fixed' => '固定金额',
                ],
            ],
            [
                'id' => 'value',
                'info' => '优惠码额度',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'product_id',
                'info' => '可用商品ID（多个ID以英文半角逗号分隔）',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'periods',
                'info' => '可用周期（天数，多个以英文半角逗号分隔，留空为不限）',
                'type' => 'input',
                'placeholder' => '365,730',
            ],
            [
                'id' => 'use_time',
                'info' => '每个用户可使用次数限制（小于0为不限）',
                'type' => 'input',
                'placeholder' => '-1',
            ],
            [
                'id' => 'total_use_time',
                'info' => '累计可使用次数限制（小于0为不限）',
                'type' => 'input',
                'placeholder' => '-1',
            ],
            [
                'id' => 'new_user',
                'info' => '仅限新用户使用',
                'type' => 'select',
                'select' => [
                    '1' => '启用',
                    '0' => '禁用',
                ],
            ],
            [
                'id' => 'generate_method',
                'info' => '生成方式',
                'type' => 'select',
                'select' => [
                    'char' => '指定字符',
                    'random' => '随机字符（无视优惠码参数）',
                    'char_random' => '指定字符+随机字符',
                ],
            ],
        ],
    ];

    /**
     * 后台优惠码页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/coupon.tpl')
        );
    }

    /**
     * 添加优惠码
     */
    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $code = UserCoupon::canonical($request->getParam('code'));
        $type = $request->getParam('type');
        $value = $request->getParam('value');
        $product_id = $request->getParam('product_id');
        $use_time = $request->getParam('use_time');
        $total_use_time = $request->getParam('total_use_time');
        $new_user = $request->getParam('new_user');
        $generate_method = $request->getParam('generate_method');
        $expire_time = $request->getParam('expire_time');
        $start_time = $request->getParam('start_time') ?? '';
        $periods = str_replace([' ', '，'], ['', ','], $request->getParam('periods') ?? '');

        if ($code === '' && in_array($generate_method, ['char', 'char_random'])) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '优惠码不能为空',
            ]);
        }

        $problem = $type === '' ? '无效的优惠码参数' : null;
        $problem ??= Tools::numberProblem([
            'value' => $value ?? '',
            'use_time' => $use_time ?: 0,
            'total_use_time' => $total_use_time ?: 0,
        ], [
            'value' => ['优惠码额度', 0, 9999999999.99],
            'use_time' => ['每个用户可使用次数', -2147483648, 2147483647],
            'total_use_time' => ['累计可使用次数', -2147483648, 2147483647],
        ]);
        $problem ??= $expire_time !== '' && (! is_numeric($expire_time) || $expire_time < time()) ? '过期时间要晚于现在' : null;
        $problem ??= $start_time !== '' && (! is_numeric($start_time) || ($expire_time !== '' && $start_time >= $expire_time))
            ? '开始时间要早于过期时间' : null;
        $problem ??= preg_match('/^([1-9]\d{0,4}(,[1-9]\d{0,4})*)?$/D', $periods) !== 1 ? '可用周期要填天数，多个用逗号隔开，如 365,730' : null;

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        if ($generate_method === 'char' && (new UserCoupon())->where('code', $code)->count() !== 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '优惠码已存在',
            ]);
        }

        if ($generate_method === 'char_random') {
            $code .= Tools::genRandomChar();

            if ((new UserCoupon())->where('code', $code)->count() !== 0) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '出现了一些问题，请稍后重试',
                ]);
            }
        }

        if ($generate_method === 'random') {
            $code = Tools::genRandomChar();

            if ((new UserCoupon())->where('code', $code)->count() !== 0) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '出现了一些问题，请稍后重试',
                ]);
            }
        }

        $content = [
            'type' => $type,
            'value' => $value,
        ];

        $limit = [
            'product_id' => $product_id,
            'periods' => $periods,
            'start_time' => (int) $start_time,
            'use_time' => $use_time,
            'total_use_time' => $total_use_time,
            'new_user' => $new_user,
            'disabled' => 0,
        ];

        $coupon = new UserCoupon();
        $coupon->code = $code;
        $coupon->content = json_encode($content);
        $coupon->limit = json_encode($limit);
        $coupon->create_time = time();

        if ($expire_time !== '') {
            $coupon->expire_time = $expire_time;
        } else {
            $coupon->expire_time = 0;
        }

        $coupon->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => '优惠码 ' . $code . ' 添加成功',
        ]);
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $coupon_id = $args['id'];
        (new UserCoupon())->findOrFail($coupon_id)->delete();

        return $response->withJson([
            'ret' => 1,
            'msg' => '删除成功',
        ]);
    }

    public function disable(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return self::setDisabled($response, $args['id'], 1, '禁用成功');
    }

    public function enable(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return self::setDisabled($response, $args['id'], 0, '启用成功');
    }

    /**
     * 后台商品优惠码页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $coupons = (new UserCoupon())->orderBy('id', 'desc')->get();

        foreach ($coupons as $coupon) {
            $content = json_decode($coupon->content);
            $limit = json_decode($coupon->limit);

            $coupon->op = '<button class="btn btn-red" id="delete-coupon-' . $coupon->id . '"
                onclick="deleteCoupon(' . $coupon->id . ')">删除</button>' .
                ($limit->disabled !== 1 ? '
                <button class="btn btn-orange" id="disable-coupon-' .
                    $coupon->id . '" onclick="disableCoupon(' . $coupon->id . ')">禁用</button>' : '
                <button class="btn btn-green" id="enable-coupon-' .
                    $coupon->id . '" onclick="enableCoupon(' . $coupon->id . ')">启用</button>');

            $coupon->type = $coupon->type();
            $coupon->value = $content->value;
            $coupon->product_id = $limit->product_id;
            $coupon->start_time = $coupon->startsAt() === 0 ? '不限' : Tools::toDateTime($coupon->startsAt());
            $coupon->setAttribute('periods', implode(',', $coupon->periods()) ?: '不限');
            $coupon->use_time = (int) $limit->use_time < 0 ? '不限次数' : $limit->use_time;
            $coupon->total_use_time = ! property_exists($limit, 'total_use_time') ||
            (int) $limit->total_use_time < 0 ? '不限次数' : $limit->total_use_time;
            $coupon->new_user = $coupon->isNewUserOnly() ? '是' : '否';
            $coupon->disabled = $limit->disabled === 1 ? '是' : '否';
            $coupon->create_time = Tools::toDateTime((int) $coupon->create_time);
            $coupon->expire_time = $coupon->expire_time === 0 ? '永久有效' : Tools::toDateTime((int) $coupon->expire_time);
        }

        return $response->withJson([
            'coupons' => $coupons,
        ]);
    }

    private static function setDisabled(Response $response, string $coupon_id, int $disabled, string $msg): ResponseInterface
    {
        $coupon = (new UserCoupon())->find($coupon_id);

        if ($coupon === null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '优惠码不存在',
            ]);
        }

        $limit = json_decode($coupon->limit);
        $limit->disabled = $disabled;
        $coupon->limit = json_encode($limit);
        $coupon->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => $msg,
        ]);
    }
}
