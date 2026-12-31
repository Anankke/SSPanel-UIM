<?php

declare(strict_types=1);

function sspanel_env(string $name, ?string $default = null): ?string
{
    $file = getenv($name . '_FILE');

    if ($file !== false && $file !== '') {
        if (! is_file($file) || ! is_readable($file)) {
            throw new RuntimeException("{$name}_FILE: cannot read {$file}");
        }

        return rtrim(file_get_contents($file), "\r\n");
    }

    $value = getenv($name);

    return $value === false ? $default : $value;
}
