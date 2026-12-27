<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->dateTime('expire_reminded_for')->nullable()->comment('上一次到期提醒说的是哪个等级过期时间');
        });
    }
};
