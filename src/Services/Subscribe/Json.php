<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;

final class Json extends Base
{
    public function getContent($user): string
    {
        return json_encode([
            'version' => 4,
            'sub_name' => Config::obtain('appName'),
            'email' => $user->email,
            'user_name' => $user->user_name,
            'class' => $user->class,
            'class_expire_date' => $user->class_expire,
            'total_traffic' => $user->transfer_enable,
            'used_upload_traffic' => $user->u,
            'used_download_traffic' => $user->d,
            'sub_url' => [
                'sing-box' => $this->askedByLink()->link($user, 'singbox'),
                'clash' => $this->askedByLink()->link($user, 'clash'),
                'hysteria2' => $this->askedByLink()->link($user, 'hysteria2'),
            ],
        ]);
    }
}
