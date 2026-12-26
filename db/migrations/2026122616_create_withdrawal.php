<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->create('withdrawal', static function (Blueprint $table): void {
            $table->bigIncrements('id')->comment('申请ID');
            $table->unsignedBigInteger('user_id')->comment('用户ID');
            $table->decimal('amount', 12, 2)->comment('金额');
            $table->string('method')->comment('提现方式');
            $table->string('account')->comment('收款账号');
            $table->string('status', 16)->default('pending')->comment('pending、paid 或 rejected');
            $table->text('note')->comment('退回的原因');
            $table->unsignedBigInteger('create_time')->comment('申请时间');
            $table->unsignedBigInteger('update_time')->comment('处理时间');
            $table->index('user_id');
        });
    }
};
