<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('order', static function (Blueprint $table): void {
            $table->string('activate_mode', 16)->default('after_current')->comment('何时激活');
            $table->unsignedTinyInteger('auto_renew')->default(0)->index()->comment('是否自动续费');
            $table->unsignedTinyInteger('renew_notified')->default(0)->comment('是否已通知续费余额不足');
            $table->unsignedBigInteger('next_reset_at')->default(0)->index()->comment('下次重置流量的时间');
        });
    }
};
