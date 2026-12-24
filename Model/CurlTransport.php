<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use CurlHandle;
use KramKit\Core\Api\TransportInterface;

class CurlTransport implements TransportInterface
{
    private const MAX_BODY = 2097152;

    public function __construct(private readonly string $origin = 'https://api.kramkit.com')
    {
    }

    public function send(
        string $method,
        string $target,
        #[\SensitiveParameter] string $body = '',
        #[\SensitiveParameter] array $headers = []
    ): array {
        $failure = ['status' => 0, 'body' => '', 'etag' => null];
        if (!in_array($this->origin, ['https://api.kramkit.com', 'https://kramkit.com'], true)
            || !in_array($method, ['GET', 'POST'], true)
            || preg_match('~^/v1/[a-z0-9/-]+(?:\?from=[1-9][0-9]*)?$~D', $target) !== 1
            || strlen($body) > 131072
        ) {
            return $failure;
        }

        $handle = curl_init($this->origin . $target);
        if ($handle === false) {
            return $failure;
        }

        $response = '';
        $etag = null;
        $headerSize = 0;
        $headers[] = 'Accept: application/json';
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => $this->timeoutMs($method, $target),
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $unused, string $chunk) use (&$response): int {
                $bytes = strlen($chunk);
                if (strlen($response) + $bytes > self::MAX_BODY) {
                    return 0;
                }
                $response .= $chunk;
                return $bytes;
            },
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $unused, string $line) use (&$etag, &$headerSize): int {
                $headerSize += strlen($line);
                if ($headerSize > 32768) {
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $etag = null;
                } elseif (strncasecmp($line, 'ETag:', 5) === 0) {
                    $etag = $etag === null ? trim(substr($line, 5)) : '';
                }
                return strlen($line);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = 'HTTPS';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (!curl_setopt_array($handle, $options) || curl_exec($handle) === false) {
            return $failure;
        }

        return [
            'status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $response,
            'etag' => $etag,
        ];
    }

    private function timeoutMs(string $method, string $target): int
    {
        return $this->origin === 'https://api.kramkit.com'
            && $method === 'POST'
            && $target === '/v1/assistant/chat'
            ? 20000
            : 8000;
    }
}
