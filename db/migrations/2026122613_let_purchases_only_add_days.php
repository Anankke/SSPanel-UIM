<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;

return new class() extends Migration {
    public function up(): void
    {
        DB::connection()->table('config')->where('item', 'purchase_resets_traffic')->update(['type' => 'int']);
    }
};
