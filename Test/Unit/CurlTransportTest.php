<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Unit;

use KramKit\Core\Model\CurlTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CurlTransportTest extends TestCase
{
    public function testCatalogUsesPublicStoreWithoutChangingSignedTransport(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 2) . '/etc/di.xml');
        $catalog = $config->xpath('//type[@name="KramKit\Core\Model\CatalogSynchronizer"]/arguments/argument[@name="transport"]');
        $transport = $config->xpath('//virtualType[@name="' . (string)$catalog[0] . '"]');
        self::assertSame('https://kramkit.com', (string)$transport[0]->arguments->argument);
        $default = $config->xpath('//preference[@for="KramKit\Core\Api\TransportInterface"]');
        self::assertSame(CurlTransport::class, (string)$default[0]['type']);
    }

    #[DataProvider('timeoutCases')]
    public function testTotalTimeout(string $origin, string $method, string $target, int $expected): void
    {
        $transport = new CurlTransport($origin);
        $timeout = new ReflectionMethod($transport, 'timeoutMs');
        self::assertSame($expected, $timeout->invoke($transport, $method, $target));
    }

    public static function timeoutCases(): array
    {
        return [
            'API chat POST' => ['https://api.kramkit.com', 'POST', '/v1/assistant/chat', 20000],
            'store origin' => ['https://kramkit.com', 'POST', '/v1/assistant/chat', 8000],
            'chat GET' => ['https://api.kramkit.com', 'GET', '/v1/assistant/chat', 8000],
            'chat query' => ['https://api.kramkit.com', 'POST', '/v1/assistant/chat?from=1', 8000],
            'chat suffix' => ['https://api.kramkit.com', 'POST', '/v1/assistant/chat/', 8000],
            'other API operation' => ['https://api.kramkit.com', 'POST', '/v1/assistant/support', 8000],
            'catalog' => ['https://kramkit.com', 'GET', '/v1/catalog/manifest', 8000],
            'untrusted origin' => ['https://api.kramkit.com.example', 'POST', '/v1/assistant/chat', 8000],
        ];
    }
}
