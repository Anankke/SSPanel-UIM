<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->table('user', static function (Blueprint $table): void {
            $table->string('account_standing', 16)->default('active')->index()->comment('是否封禁，以及由谁封禁');
            $table->unsignedBigInteger('detect_ban_until')->default(0)->comment('审计封禁到期的时间');
        });

        $users = DB::connection()->table('user');
        (clone $users)->where('is_banned', 1)->update(['account_standing' => 'banned_manual']);

        foreach ((clone $users)->where('is_banned', 1)->where('banned_reason', 'DetectBan')->pluck('id') as $id) {
            $last = DB::connection()->table('detect_ban_log')->where('user_id', $id)->orderByDesc('id')->first();

            (clone $users)->where('id', $id)->update([
                'account_standing' => 'banned_detect',
                'detect_ban_until' => $last === null ? time() : $last->end_time + $last->ban_time * 60,
            ]);
        }

        // Left by an administrator who lifted such a ban; the next ban of the user would be taken for one of the audit.
        (clone $users)->where('is_banned', 0)->where('banned_reason', 'DetectBan')->update(['banned_reason' => '']);
    }
};
