<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('hourly_usage', static function (Blueprint $table): void {
            $table->index(['user_id', 'date']);
        });
    }
};
