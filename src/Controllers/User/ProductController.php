<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Product;
use App\Services\Purchase\PlanValue;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_filter;
use function array_values;

final class ProductController extends BaseController
{
    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $products = (new Product())->where('status', 1)->orderBy('display_order')->orderBy('id')->get();

        foreach ($products as $product) {
            $product->content = $product->content();
        }

        $types = array_values(array_filter(
            ['tabp', 'bandwidth', 'time'],
            static fn (string $type): bool => $products->contains('type', $type)
        ));

        return $response->write(
            $this->view()
                ->assign('reset_price', PlanValue::resettable($this->user)?->content()->reset_price)
                ->assign('types', $types)
                ->assign('tabps', $products->where('type', 'tabp'))
                ->assign('bandwidths', $products->where('type', 'bandwidth'))
                ->assign('times', $products->where('type', 'time'))
                ->fetch('user/product.tpl')
        );
    }
}
