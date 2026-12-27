<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('node', static function (Blueprint $table): void {
            $table->unsignedBigInteger('parent_id')->default(0)->index()->comment('中转入口的落地节点');
        });
    }
};
