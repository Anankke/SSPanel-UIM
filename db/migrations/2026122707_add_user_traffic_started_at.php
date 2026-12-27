<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->unsignedBigInteger('traffic_started_at')->default(0)->comment('流量最近一次重新计的时间，0 为没有记录');
        });
    }
};
