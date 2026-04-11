<?php

declare(strict_types=1);

namespace CartoFLU\Interconnect;

final class Config
{
    public const DEFAULT_MAX_BODY_BYTES = 1048576;

    public static function maxBodyBytes(): int
    {
        $value = getenv('INTERCONNECT_MAX_BODY_BYTES');

        if ($value === false || !ctype_digit($value)) {
            return self::DEFAULT_MAX_BODY_BYTES;
        }

        return (int) $value;
    }

    public static function bearerToken(): ?string
    {
        $value = getenv('INTERCONNECT_BEARER_TOKEN');

        return $value === false || $value === '' ? null : $value;
    }

    public static function postgresDsn(): string
    {
        $dsn = getenv('POSTGRES_DSN');

        if ($dsn === false || $dsn === '') {
            $host = getenv('POSTGRES_HOST') ?: '127.0.0.1';
            $port = getenv('POSTGRES_PORT') ?: '5432';
            $db = getenv('POSTGRES_DB') ?: 'cartoflu';
            return sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db);
        }

        return $dsn;
    }

    public static function postgresUser(): ?string
    {
        $user = getenv('POSTGRES_USER');

        return $user === false || $user === '' ? null : $user;
    }

    public static function postgresPassword(): ?string
    {
        $password = getenv('POSTGRES_PASSWORD');

        return $password === false ? null : $password;
    }
}
