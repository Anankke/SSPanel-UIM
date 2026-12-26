<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('product', static function (Blueprint $table): void {
            $table->integer('display_order')->default(0)->comment('显示次序，小的在前');
        });
    }
};
