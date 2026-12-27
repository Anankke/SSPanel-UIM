<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('order', static function (Blueprint $table): void {
            $table->decimal('plan_credit', 12, 2)->unsigned()->nullable()->comment('激活时退回余额的旧套餐剩余，没有顶掉旧套餐的为空');
        });
    }
};
