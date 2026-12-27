<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('paylist', static function (Blueprint $table): void {
            $table->decimal('asked_amount', 20, 2)->default(0)->comment('向网关报的金额，按网关的单位');
            $table->string('asked_currency', 16)->default('')->comment('向网关报的币种');
        });
    }
};
