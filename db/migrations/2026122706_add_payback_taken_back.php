<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('payback', static function (Blueprint $table): void {
            $table->decimal('taken_back', 12, 2)->unsigned()->default(0)->comment('订单退款时收回的金额');
            $table->decimal('not_taken_back', 12, 2)->unsigned()->default(0)->comment('订单退款时推荐人不够扣的金额');
        });
    }
};
