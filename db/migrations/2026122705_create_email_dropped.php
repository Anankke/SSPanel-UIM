<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->create('email_dropped', static function (Blueprint $table): void {
            $table->bigIncrements('id')->comment('记录ID');
            $table->unsignedBigInteger('time')->comment('丢弃时间');
            $table->string('domain')->comment('收件人邮箱的域名');
            $table->string('reason')->comment('最后一次没发出去的原因，不带收件人邮箱');
            $table->unsignedBigInteger('count')->comment('封数');
            $table->index('time');
        });
    }
};
