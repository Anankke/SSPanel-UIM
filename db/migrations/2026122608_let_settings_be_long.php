<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('config', static function (Blueprint $table): void {
            $table->text('value')->comment('配置值')->change();
        });
    }
};
