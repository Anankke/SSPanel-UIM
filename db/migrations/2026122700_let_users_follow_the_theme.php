<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class() extends Migration {
    public function up(): void
    {
        User::query()->where('theme', Config::obtain('theme'))->update(['theme' => '']);
    }
};
