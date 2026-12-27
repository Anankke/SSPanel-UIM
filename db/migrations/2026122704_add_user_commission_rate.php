<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->decimal('commission_rate', 5, 2)->default(0)->comment('返利比例，10 为 10%，0 跟随站点');
            $table->unsignedTinyInteger('commission_type')->default(0)->comment('每个被邀请人返几次：0 跟随站点，1 每单都返，2 只返首单');
        });
    }
};
