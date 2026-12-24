<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Unit;

use KramKit\Core\Api\TransportInterface;
use KramKit\Core\Model\EnvironmentKey;
use KramKit\Core\Model\InstallationInventory;
use KramKit\Core\Model\InventoryConnection;
use KramKit\Core\Model\StateStore;
use KramKit\Core\Model\UpdateAssessment;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Math\Random;
use PHPUnit\Framework\TestCase;

final class InventoryConnectionTest extends TestCase
{
    private const KEY = 'KRAMKIT_CENTRAL_SIGNING_KEY';
    private const CODE = 'inventory-trial-code';
    private const TOKEN = 'inventory-trial-token-12345678901';

    private string|false $previousKey;
    private EnvironmentKey $key;
    private Encryptor $encryptor;
    private InventoryConnection $connection;
    private string $hostname = 'store.example';
    private string $php = '8.4.18';
    private array $state = ['connection' => 'unrelated-ai-record'];
    private array $sent = [];
    private array $queue = [];

    protected function setUp(): void
    {
        $this->previousKey = getenv(self::KEY, true);
        $this->setKey('a');
        $this->key = new EnvironmentKey();
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn('base64' . base64_encode(random_bytes(32)));
        $this->encryptor = new Encryptor(new Random(), $deployment, new KeyValidator());
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->method('unlock')->willReturn(true);
        $store = $this->createStub(StateStore::class);
        $store->method('read')->willReturnCallback(fn ($name) => $this->state[$name] ?? null);
        $store->method('write')->willReturnCallback(function (string $name, string $value): void {
            $this->state[$name] = $value;
        });
        $store->method('delete')->willReturnCallback(function (string $name): void {
            unset($this->state[$name]);
        });
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (...$request): array {
            $this->sent[] = $request;
            return array_shift($this->queue) ?? ['status' => 0, 'body' => '', 'etag' => null];
        });
        $inventory = $this->createStub(InstallationInventory::class);
        $inventory->method('hostname')->willReturnCallback(fn () => $this->hostname);
        $inventory->method('payload')->willReturnCallback(fn ($hostname) => [
            'hostname' => $hostname,
            'modules' => (object)['KramKit_FreeGift' => '2.0.1'],
            'runtime' => [
                'magento' => '2.4.9', 'php' => $this->php, 'extensions' => ['curl'],
                'theme' => 'Magento/luma', 'packages' => (object)[],
            ],
        ]);
        $this->connection = new InventoryConnection($this->key, $transport, $this->encryptor, $store, $lock, $inventory, new UpdateAssessment());
    }

    protected function tearDown(): void
    {
        putenv($this->previousKey === false ? self::KEY : self::KEY . '=' . $this->previousKey);
    }

    public function testConsentAndCloneGuardsBlockInventoryTraffic(): void
    {
        self::assertSame('offline', $this->connection->refresh()['status']);
        self::assertCount(0, $this->sent);
        $this->connect();
        $request = $this->sent[0];
        self::assertSame(['POST', '/v1/installation/connect'], array_slice($request, 0, 2));
        self::assertSame([
            'authorization_code' => self::CODE,
            'public_key' => $this->key->publicKey(),
            'hostname' => 'store.example',
            'scopes' => ['inventory'],
        ], json_decode($request[2], true));
        self::assertStringNotContainsString(self::TOKEN, $this->state['store_inventory']);

        $this->hostname = 'stage.example';
        self::assertSame('hostname_mismatch', $this->connection->status()['status']);
        self::assertSame('offline', $this->connection->refresh()['status']);
        $this->hostname = 'store.example';
        $this->setKey('b');
        self::assertSame('key_mismatch', $this->connection->status()['status']);
        self::assertSame('offline', $this->connection->refresh()['status']);
        self::assertCount(1, $this->sent);
        self::assertSame('unrelated-ai-record', $this->state['connection']);
    }

    public function testAssessmentCacheSurvivesOutagesAndExpiresAcrossChangesAndRotation(): void
    {
        $this->connect();
        $this->assessment();
        self::assertSame('ok', $this->connection->refresh()['status']);
        [$method, $target, $body, $headers] = $this->sent[1];
        self::assertSame(['POST', '/v1/installation/inventory'], [$method, $target]);
        self::assertContains('Authorization: Bearer ' . self::TOKEN, $headers);
        self::assertSame(['KramKit_FreeGift' => '2.0.1'], json_decode($body, true)['modules']);
        self::assertSame('2.2.0', $this->connection->updates()['assessments'][0]['target']);
        self::assertStringNotContainsString('Dry-run evidence', $this->state['store_inventory']);

        self::assertSame('unavailable', $this->connection->refresh()['status']);
        self::assertSame('2.2.0', $this->connection->updates()['assessments'][0]['target']);
        $this->php = '8.4.19';
        self::assertTrue($this->connection->updates()['outdated']);
        self::assertSame([], $this->connection->updates()['assessments']);

        $this->connect('rotated-inventory-token-12345678901');
        self::assertNull($this->connection->updates()['received_at']);
        self::assertSame('connected', $this->connection->status()['status']);
    }

    public function testRemoteRevocationAndOfflineDisconnectClearLocalState(): void
    {
        $this->connect();
        $this->assessment();
        self::assertSame('ok', $this->connection->refresh()['status']);
        $this->respond(401);
        self::assertSame('unauthorized', $this->connection->refresh()['status']);
        self::assertNull($this->connection->updates()['received_at']);
        self::assertArrayNotHasKey('store_inventory', $this->state);

        $this->connect();
        self::assertSame(['status' => 'unavailable', 'data' => ['disconnected' => true]], $this->connection->disconnect());
        self::assertSame('offline', $this->connection->refresh()['status']);
        self::assertArrayNotHasKey('store_inventory', $this->state);
        self::assertSame('unrelated-ai-record', $this->state['connection']);
    }

    private function connect(string $token = self::TOKEN): void
    {
        $this->respond(200, [
            'customer_id' => 'demo_workspace', 'installation_id' => 'demo_store',
            'public_key' => $this->key->publicKey(), 'hostname' => $this->hostname,
            'expires_at' => time() + 600, 'scopes' => ['inventory'], 'token' => $token,
        ]);
        self::assertSame('ok', $this->connection->connect(self::CODE)['status']);
    }

    private function assessment(): void
    {
        $this->respond(200, ['received_at' => time(), 'assessments' => [[
            'module' => 'KramKit_FreeGift', 'package' => 'kramkit/module-free-gift', 'installed' => '2.0.1',
            'target' => '2.2.0', 'status' => 'unverified', 'reasons' => ['Dry-run evidence pending.'],
            'plan' => [
                'changes' => 'Update package.', 'risks' => '', 'dependencies' => 'Review the lock.',
                'database' => 'Verify schema.', 'configuration' => 'Read release notes.', 'maintenance' => 'Pause writes.',
                'checks' => 'Test checkout.', 'rollback' => 'Restore the verified snapshot.', 'commands' => ['composer check-platform-reqs'],
            ],
        ]]]);
    }

    private function respond(int $status, array $data = []): void
    {
        $this->queue[] = ['status' => $status, 'body' => json_encode(['data' => (object)$data]), 'etag' => null];
    }

    private function setKey(string $byte): void
    {
        putenv(self::KEY . '=' . base64_encode(str_repeat($byte, 32)));
    }
}
