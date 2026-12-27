<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Services\DB;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use function array_merge_recursive;
use function in_array;
use function preg_match;
use function touch;

/**
 * The tables of a V2Board site, in memory: a column for every key of the rows, null where a row does not have it.
 */
final class OldV2board
{
    private const TABLES = [
        'v2_user' => ['id', 'email', 'password', 'password_algo', 'password_salt', 'uuid', 'token', 'balance', 'commission_balance', 'u', 'd', 'transfer_enable',
            'plan_id', 'group_id', 'expired_at', 'speed_limit', 'banned', 'is_admin', 'is_staff', 'invite_user_id', 'telegram_id', 'remarks',
            'created_at', 'last_login_at', 't', 'discount', 'commission_rate', 'commission_type', 'remind_expire', 'remind_traffic'],
        'v2_plan' => ['id', 'group_id', 'transfer_enable', 'name', 'speed_limit', 'show', 'renew', 'content', 'month_price', 'quarter_price',
            'half_year_price', 'year_price', 'two_year_price', 'three_year_price', 'onetime_price', 'reset_price', 'reset_traffic_method', 'capacity_limit', 'sort', 'created_at'],
        'v2_order' => ['id', 'type', 'user_id', 'plan_id', 'coupon_id', 'payment_id', 'period', 'trade_no', 'total_amount', 'balance_amount', 'surplus_amount', 'refund_amount', 'status', 'invite_user_id', 'commission_status', 'commission_balance',
            'paid_at', 'created_at', 'updated_at'],
        'v2_payment' => ['id', 'name', 'payment', 'config', 'enable', 'sort'],
        'v2_coupon' => ['id', 'code', 'type', 'value', 'show', 'limit_use', 'limit_use_with_user', 'limit_plan_ids', 'limit_period',
            'started_at', 'ended_at', 'created_at'],
        'v2_invite_code' => ['id', 'user_id', 'code', 'status', 'pv'],
        'v2_ticket' => ['id', 'user_id', 'subject', 'status', 'created_at'],
        'v2_ticket_message' => ['id', 'ticket_id', 'user_id', 'message', 'created_at'],
        'v2_notice' => ['id', 'title', 'content', 'show', 'created_at'],
        'v2_knowledge' => ['id', 'category', 'title', 'body', 'sort', 'show', 'updated_at'],
        'v2_commission_log' => ['id', 'user_id', 'invite_user_id', 'trade_no', 'order_amount', 'get_amount', 'created_at'],
        'v2_server_route' => ['id'],
    ];
    private const NUMBERS = ['id', 'show', 'status', 'pv', 'sort'];

    public readonly Connection $db;

    /**
     * @param array<string, list<string>> $more tables and columns that only the fork has
     * @param string $file for one that is not in memory
     */
    public function __construct(array $more = [], string $file = ':memory:')
    {
        if ($file !== ':memory:') {
            touch($file);
        }

        $manager = new DB();
        $manager->addConnection(['driver' => 'sqlite', 'database' => $file]);
        $this->db = $manager->getConnection();

        foreach (array_merge_recursive(self::TABLES, $more) as $name => $columns) {
            $this->db->getSchemaBuilder()->create($name, static function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    in_array($column, self::NUMBERS, true) || preg_match('/_(id|at|amount|price|balance|limit|enable|method)$/', $column) === 1
                        ? $table->bigInteger($column)->nullable()
                        : $table->text($column)->nullable();
                }
            });
        }
    }

    public function add(string $table, array ...$rows): void
    {
        foreach ($rows as $row) {
            $this->db->table($table)->insert($row + ['id' => $this->db->table($table)->count() + 1]);
        }
    }
}
