<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Product;
use App\Models\UserCoupon;
use App\Services\Purchase\Quote;
use App\Services\Purchase\Refused;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final class CouponController extends BaseController
{
    public function check(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $code = UserCoupon::canonical($this->antiXss->xss_clean($request->getParam('coupon')));
        $product = (new Product())->find((int) $this->antiXss->xss_clean($request->getParam('product_id')));
        $days = $request->getParam('days');
        $period = $product?->period($days === null ? null : (int) $days);

        try {
            if ($code === '' || $product === null || $period === null) {
                throw new Refused();
            }

            $quote = Quote::of($this->user, $product, $period, $code);
        } catch (Refused) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '优惠码无效',
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '优惠码可用',
            'data' => [
                'coupon-code' => $quote->coupon->code,
                'product-buy-discount' => $quote->discount,
                'product-buy-total' => $quote->price,
            ],
        ]);
    }
}
