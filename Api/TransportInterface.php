<?php
declare(strict_types=1);

namespace KramKit\Core\Api;

/** @internal */
interface TransportInterface
{
    /** @return array{status: int, body: string, etag: ?string} */
    public function send(
        string $method,
        string $target,
        #[\SensitiveParameter] string $body = '',
        #[\SensitiveParameter] array $headers = []
    ): array;
}
