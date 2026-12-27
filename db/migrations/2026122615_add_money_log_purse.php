<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user_money_log', static function (Blueprint $table): void {
            $table->string('purse', 16)->default('money')->comment('变动的是余额还是佣金：money 或 commission');
        });
    }
};
