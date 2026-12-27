<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->unsignedTinyInteger('remind_expire')->default(1)->comment('到期前提醒他');
            $table->unsignedTinyInteger('remind_traffic')->default(1)->comment('流量不多时提醒他');
        });
    }
};
