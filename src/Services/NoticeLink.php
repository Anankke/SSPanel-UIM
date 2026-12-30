<?php

declare(strict_types=1);

namespace App\Services;

use function htmlspecialchars;
use function str_starts_with;

final readonly class NoticeLink
{
    public function __construct(public string $url, public string $label)
    {
    }

    public static function to(string $path, string $label): self
    {
        return new self((str_starts_with($path, '/admin') ? $_ENV['baseUrl'] : Mail::siteUrl()) . $path, $label);
    }

    public function forMail(): array
    {
        return ['link_url' => $this->url, 'link_label' => $this->label];
    }

    public function forChat(string $html = ''): string
    {
        $url = htmlspecialchars($this->url);

        return $html . '<p>' . htmlspecialchars($this->label) . '：<br><a href="' . $url . '">' . $url . '</a></p>';
    }
}
