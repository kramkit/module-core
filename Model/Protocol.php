<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

class Protocol
{
    public const OPERATIONS = [
        'chat' => ['/v1/assistant/chat', 'chat'],
        'ticket.create' => ['/v1/support/tickets/create', 'support'],
        'ticket.list' => ['/v1/support/tickets/list', 'support'],
        'ticket.read' => ['/v1/support/tickets/read', 'support'],
        'ticket.reply' => ['/v1/support/tickets/reply', 'support'],
        'notifications' => ['/v1/support/notifications/list', 'support'],
        'inventory.sync' => ['/v1/installation/inventory', 'inventory'],
    ];

    public static function response(#[\SensitiveParameter] array $response, bool $chat = false): array
    {
        if ($chat && $response['status'] === 504) {
            return self::result('timeout');
        }
        if ($chat && $response['status'] === 502) {
            // A generic proxy error must not be mistaken for a provider output limit.
            $error = json_decode($response['body'] ?? '', true, 4);
            if (($error['code'] ?? null) === 'incomplete_reply') {
                return self::result('incomplete_reply');
            }
        }

        $status = match ($response['status']) {
            200, 201, 204 => 'ok',
            400, 422 => 'invalid',
            401 => 'unauthorized',
            402 => 'quota_exhausted',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            429 => 'rate_limited',
            default => 'unavailable',
        };

        if ($status !== 'ok' || $response['status'] === 204) {
            return self::result($status);
        }

        $body = json_decode($response['body'], true, 32);
        return is_array($body['data'] ?? null)
            ? self::result('ok', $body['data'])
            : self::result('invalid');
    }

    public static function result(string $status, array $data = []): array
    {
        return ['status' => $status, 'data' => $data];
    }

    public static function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    public static function text(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $max
            && preg_match('//u', $value) === 1 && !str_contains($value, "\0");
    }

    public static function module(mixed $value): bool
    {
        return is_string($value) && preg_match('/^KramKit_[A-Za-z0-9]{1,100}$/D', $value) === 1;
    }

    public static function package(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 128
            && preg_match('~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~D', $value) === 1;
    }

    public static function url(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 1024 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) !== 0) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && in_array($parts['host'] ?? null, ['kramkit.com', 'docs.kramkit.com'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']);
    }
}
