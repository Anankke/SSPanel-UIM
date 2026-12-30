<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user_invite_code', static function (Blueprint $table): void {
            $table->string('note', 64)->default('')->comment('用户自己写的备注');
        });
    }
};
