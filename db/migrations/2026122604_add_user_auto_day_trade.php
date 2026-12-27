<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->unsignedTinyInteger('auto_day_trade')->default(0)->comment('流量不足时自动用等级天数换');
        });
    }
};
