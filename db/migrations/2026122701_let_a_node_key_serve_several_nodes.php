<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('node_credential', static function (Blueprint $table): void {
            $table->dropUnique(['verifier']);
            $table->unique(['verifier', 'node_id']);
        });
    }
};
