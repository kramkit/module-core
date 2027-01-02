<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Unit;

use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\AiAssistant\Model\Proposal;
use KramKit\AiAssistant\Model\Provider\Settings;
use KramKit\Core\Api\TransportInterface;
use KramKit\Core\Model\CatalogData;
use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\Central;
use KramKit\Core\Model\Connection;
use KramKit\Core\Model\EnvironmentKey;
use KramKit\Core\Model\Protocol;
use KramKit\Core\Model\StateStore;
use KramKit\Core\ViewModel\ConnectionStatus;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;

final class CentralTest extends TestCase
{
    private const TOKEN = 'synthetic-token-1234567890123456789';
    private const CODE = 'synthetic-code-1234';
    private const KEY = 'KRAMKIT_CENTRAL_SIGNING_KEY';

    private QueueTransport $transport;
    private MemoryState $state;
    private EnvironmentKey $key;
    private Connection $connection;
    private Encryptor $encryptor;
    private string $mode = 'shared';
    private Central $central;
    private OfflineCentral $offline;
    private string $coreVersion;
    private string|false $previousKey;

    protected function setUp(): void
    {
        $this->previousKey = getenv(self::KEY);
        $this->key = new EnvironmentKey();
        $this->setKey('a');
        $this->transport = new QueueTransport();
        $this->state = new MemoryState();
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->method('unlock')->willReturn(true);
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn(str_repeat('e', 32));
        $this->encryptor = new Encryptor(new Random(), $deployment, new KeyValidator());
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturn(true);
        $settings->method('mode')->willReturnCallback(fn () => $this->mode);
        $this->connection = new Connection(
            $this->key,
            $this->transport,
            $this->encryptor,
            $this->state,
            $lock,
            $settings
        );

        $modules = $this->createStub(ModuleListInterface::class);
        $modules->method('getNames')->willReturn(['Magento_Store', 'KramKit_Core', 'KramKit_Unknown']);
        $registrar = $this->createStub(ComponentRegistrarInterface::class);
        $registrar->method('getPath')->willReturnMap([
            [ComponentRegistrar::MODULE, 'KramKit_Core', dirname(__DIR__, 2)],
            [ComponentRegistrar::MODULE, 'KramKit_Unknown', null],
        ]);
        $this->coreVersion = trim(file_get_contents(dirname(__DIR__, 2) . '/VERSION'));
        $this->offline = new OfflineCentral($modules, $registrar);
        $catalog = new CatalogSynchronizer($this->transport, $this->state, new CatalogData(), $lock, $this->offline);
        $this->central = new Central($this->connection, $catalog, $this->offline);
    }

    protected function tearDown(): void
    {
        putenv($this->previousKey === false ? self::KEY : self::KEY . '=' . $this->previousKey);
    }

    public function testOfflineInventoryDoesNotClaimUnknownVersions(): void
    {
        self::assertSame(['KramKit_Core' => $this->coreVersion, 'KramKit_Unknown' => null], $this->offline->inventory());
        self::assertFalse($this->central->connected());
        self::assertSame('offline', $this->central->request('inventory.sync')['status']);
        self::assertSame([], $this->transport->requests);
    }

    public function testPublicCatalogRefreshUsesConditionalManifestAndDelta(): void
    {
        $this->full();
        self::assertSame(['status' => 'updated', 'version' => 7], $this->central->sync());
        self::assertCount(2, $this->central->catalog()['products']);
        self::assertSame(['GET', '/v1/catalog/manifest', '', []], $this->transport->requests[0]);

        $this->transport->enqueue(304);
        self::assertSame(['status' => 'unchanged', 'version' => 7], $this->central->sync());
        self::assertSame(['If-None-Match: "v7"'], $this->transport->requests[2][3]);

        $this->transport->fixture('manifest-delta', '"v8"');
        $this->transport->fixture('delta');
        self::assertSame(['status' => 'updated', 'version' => 8], $this->central->sync());
        self::assertSame('/v1/catalog/versions/8?from=7', $this->transport->requests[4][1]);
        self::assertCount(5, $this->transport->requests);
        $catalog = $this->central->catalog();
        self::assertSame(['free-gift'], array_column($catalog['products'], 'id'));
        self::assertSame('2.1.0', $catalog['products'][0]['latest_version']);
        self::assertSame(['2.0.1'], $catalog['documents'][0]['versions']);
    }

    public function testInvalidAndUnreachableCatalogRetainLastKnownGoodState(): void
    {
        $this->full();
        $this->central->sync();
        $before = $this->central->catalog();

        $this->transport->fixture('manifest-delta', '"v8"');
        $this->transport->enqueue(200, '{"schema":1,"version":8,"base":6,"upsert":{},"remove":{}}');
        $this->transport->enqueue(200, '{"schema":1,"version":8,"sections":{}}');
        self::assertSame(['status' => 'invalid', 'version' => 7], $this->central->sync());
        self::assertSame('/v1/catalog/versions/8', $this->transport->requests[4][1]);
        self::assertSame($before, $this->central->catalog());

        $this->transport->enqueue(503);
        self::assertSame(['status' => 'unavailable', 'version' => 7], $this->central->sync());
        self::assertSame($before, $this->central->catalog());
    }

    public function testConnectionEncryptsConsentAndRequiresTheOriginalEnvironmentKey(): void
    {
        $this->connect(['inventory']);
        self::assertTrue($this->central->connected());
        self::assertStringNotContainsString(self::TOKEN, (string)$this->state->read('connection'));
        self::assertStringNotContainsString('inventory', (string)$this->state->read('connection'));
        $this->assertSigned($this->transport->requests[0], '');
        self::assertSame('forbidden', $this->central->request('chat', [
            'messages' => [['role' => 'user', 'content' => 'Configure an offer.']],
        ])['status']);

        $this->transport->enqueue(204);
        self::assertSame('ok', $this->central->request('inventory.sync')['status']);
        self::assertIsInt($this->connection->status()['inventory_synced_at']);
        self::assertSame(['modules' => ['KramKit_Core' => $this->coreVersion, 'KramKit_Unknown' => null]],
            json_decode($this->transport->requests[1][2], true));
        $this->assertSigned($this->transport->requests[1], self::TOKEN);

        $this->setKey('b');
        self::assertFalse($this->central->connected());
        self::assertSame('offline', $this->central->request('inventory.sync')['status']);
        self::assertCount(2, $this->transport->requests);
        self::assertNotNull($this->state->read('connection'));
    }

    public function testSupportCanBeApprovedWithoutChatAndCountingRequiresAFeatureRequest(): void
    {
        $this->connect(['support']);
        self::assertNull($this->connection->chatScope());
        self::assertSame('other_scopes', $this->connection->disconnect(chatOnly: true)['status']);
        $payload = [
            'actor' => str_repeat('b', 64), 'request_id' => str_repeat('a', 32),
            'context' => ['module' => 'KramKit_Blog'], 'subject' => 'Search',
            'body' => 'Include article categories.', 'share_need' => true,
        ];
        self::assertSame('invalid', $this->central->request('ticket.create', ['type' => 'support'] + $payload)['status']);
        $this->transport->enqueue(200, '{"data":{"id":"request_2"}}');
        $result = $this->central->request('ticket.create', ['type' => 'feature_request'] + $payload);
        self::assertSame('ok', $result['status']);
        self::assertTrue(json_decode($this->transport->requests[1][2], true)['share_need']);
        $this->transport->enqueue(204);
        self::assertSame('ok', $this->connection->disconnect(chatOnly: true, includeSupport: true)['status']);
    }

    public function testTicketContextIsLimitedAndRemoteLinksAreValidated(): void
    {
        $this->connect(['support']);
        $this->transport->enqueue(201, '{"data":{"id":"ticket_1","internal_note":"private"}}');
        $result = $this->central->request('ticket.create', [
            'actor' => 'administrator-1',
            'type' => 'support',
            'subject' => 'Gift selection',
            'body' => 'Please help with the selection step.',
            'context' => ['module' => 'KramKit_FreeGift', 'version' => '2.0.1', 'store_name' => 'Hidden'],
            'request_id' => 'request-1',
        ]);
        self::assertSame(['status' => 'ok', 'data' => ['id' => 'ticket_1']], $result);
        self::assertStringNotContainsString('Hidden', $this->transport->requests[1][2]);

        $this->transport->enqueue(200, '{"data":{"id":"ticket_1","subject":"Gift selection","messages":[],"url":"https://kramkit.com@example.net/ticket"}}');
        self::assertSame('invalid', $this->central->request('ticket.read', [
            'actor' => 'administrator-1', 'id' => 'ticket_1',
        ])['status']);
        self::assertFalse(Protocol::url('https://kramkit.com\\@example.net/ticket'));

        $this->transport->enqueue(503);
        self::assertSame(['status' => 'unavailable', 'data' => ['disconnected' => true]], $this->connection->disconnect());
        self::assertFalse($this->central->connected());
        self::assertNull($this->state->read('connection'));
    }

    public function testTroubleReportsForwardReviewedEvidenceAsSignedObjects(): void
    {
        $this->connect(['support']);
        self::assertTrue($this->central->supportsTicketDiagnostics());
        $diagnostics = self::diagnostics();
        $diagnostics['modules']['KramKit_' . str_repeat('A', 132)] = '2.4.7-p3';
        $diagnostics['modules']['KramKit_FreeGift'] = '2.4.7-p3';
        $diagnostics['settings'] = ['cart' => true, 'checkout' => false];
        for ($index = 1; count($diagnostics['modules']) < 128; ++$index) {
            $diagnostics['modules']['KramKit_Extra' . $index] = null;
        }
        $context = [
            'module' => 'KramKit_FreeGift', 'version' => '2.4.7-p3', 'magento' => '2.4.9',
            'diagnostics' => $diagnostics,
        ];
        $steps = "Open the gift selector.\nSwitch the selected store.";
        $expected = str_repeat('é', 800);
        foreach (['support', 'bug_report', 'configuration_help', 'magento_diagnostics'] as $index => $type) {
            $this->transport->enqueue(201, '{"data":{"id":"ticket_1","internal_note":"private"}}');
            $result = $this->central->request('ticket.create', [
                'type' => $type, 'context' => $context + ['store_name' => 'Hidden'],
                'steps' => $steps, 'expected' => $expected, 'unknown' => 'Hidden',
            ] + self::ticketPayload());
            self::assertSame(['status' => 'ok', 'data' => ['id' => 'ticket_1']], $result);
            $request = $this->transport->requests[$index + 1];
            self::assertSame('/v1/support/tickets/create', $request[1]);
            $this->assertSigned($request, self::TOKEN);
            $wire = json_decode($request[2], false, 32, JSON_THROW_ON_ERROR);
            self::assertSame($steps, $wire->steps);
            self::assertSame($expected, $wire->expected);
            self::assertInstanceOf(\stdClass::class, $wire->context->diagnostics);
            foreach (['modules', 'caches', 'indexes', 'settings'] as $field) {
                self::assertInstanceOf(\stdClass::class, $wire->context->diagnostics->$field);
            }
            self::assertSame($context, json_decode($request[2], true, 32, JSON_THROW_ON_ERROR)['context']);
            self::assertStringNotContainsString('Hidden', $request[2]);
        }
    }

    public function testMalformedTroubleReportNeverReachesTransport(): void
    {
        $this->connect(['support']);
        $valid = self::diagnostics();
        $badReports = [
            null, 'text', [], [$valid], array_diff_key($valid, ['modules' => true]),
            ['php' => '8.4.18-dev'] + $valid,
            ['mode' => 'Production'] + $valid,
            ['scope' => 'website'] + $valid,
            ['edition' => null] + $valid,
            ['page' => str_repeat('a', 121)] + $valid,
            ['locale' => 'en-US'] + $valid,
            ['currency' => 'usd'] + $valid,
            ['theme' => 'Magento/luma/custom'] + $valid,
            ['theme' => 'Vendor/' . str_repeat('a', 134)] + $valid,
            ['cron' => '2026-12-30'] + $valid,
            ['modules' => []] + $valid,
            ['modules' => array_fill_keys(array_map(static fn ($i) => 'KramKit_M' . $i, range(1, 129)), null)] + $valid,
            ['modules' => ['KramKit_' . str_repeat('a', 133) => null]] + $valid,
            ['modules' => ['Magento_Store' => '1.2.3']] + $valid,
            ['modules' => ['KramKit_Core' => '0.1.2-' . str_repeat('a', 35)]] + $valid,
            ['modules' => ['KramKit_Core' => 'dev-main']] + $valid,
            ['modules' => ['KramKit_Core' => false]] + $valid,
            ['caches' => []] + $valid,
            ['caches' => ['custom_cache' => 'enabled']] + $valid,
            ['indexes' => ['catalogsearch_fulltext' => 'unknown']] + $valid,
            ['settings' => ['cart' => '0']] + $valid,
            ['settings' => ['path/to/private' => true]] + $valid,
            ['settings' => ['cart' => true]] + $valid,
            ['host' => 'store.example'] + $valid,
        ];
        foreach ($badReports as $diagnostics) {
            self::assertSame('invalid', $this->central->request('ticket.create', [
                'context' => ['diagnostics' => $diagnostics],
            ] + self::ticketPayload())['status']);
        }
        foreach ([['steps' => str_repeat('é', 1201)], ['expected' => str_repeat('x', 801)],
            ['steps' => null], ['expected' => '  '], ['steps' => "Open\0Admin"], ['expected' => "\xFF"],
        ] as $invalid) {
            self::assertSame('invalid', $this->central->request('ticket.create', $invalid + self::ticketPayload())['status']);
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testOtherTicketTypesAndRepliesKeepTheirExistingWireFields(): void
    {
        $this->connect(['support']);
        $ignored = ['context' => ['diagnostics' => self::diagnostics()], 'steps' => 'Open Admin.', 'expected' => 'Saved.'];
        foreach (['feature_request', 'custom_development', 'service_request'] as $index => $type) {
            $this->transport->enqueue(201, '{"data":{"id":"ticket_1"}}');
            self::assertSame('ok', $this->central->request('ticket.create', [
                'type' => $type,
            ] + $ignored + self::ticketPayload())['status']);
            $wire = json_decode($this->transport->requests[$index + 1][2], false, 32, JSON_THROW_ON_ERROR);
            self::assertSame([], get_object_vars($wire->context));
            self::assertObjectNotHasProperty('steps', $wire);
            self::assertObjectNotHasProperty('expected', $wire);
        }
        $this->transport->enqueue(200, '{"data":{"id":"ticket_1"}}');
        self::assertSame('ok', $this->central->request('ticket.reply', [
            'id' => 'ticket_1',
        ] + $ignored + self::ticketPayload())['status']);
        self::assertSame(['actor', 'id', 'body', 'request_id'], array_keys(json_decode(
            $this->transport->requests[4][2], true, 32, JSON_THROW_ON_ERROR
        )));
    }

    public function testPersonalRoutingBlocksEvenDirectCentralChat(): void
    {
        $this->connect(['chat', 'support']);
        $this->mode = 'personal';
        $result = $this->central->request('chat', ['messages' => [['role' => 'user', 'content' => 'Question']]]);
        self::assertSame('forbidden', $result['status']);
    }

    public function testChatEnrollmentCannotReplaceOrClearOtherScopesEvenAfterExpirationOrKeyRotation(): void
    {
        $this->connect(['support', 'inventory']);
        $this->expire();
        $stored = $this->state->read('connection');
        self::assertSame('expired', $this->connection->status()['status']);
        $this->setKey('b');
        $status = (new ConnectionStatus($this->connection))->getStatus();
        self::assertSame('key_mismatch', $status['status']);
        self::assertTrue($status['other_scopes']);
        self::assertSame('other_scopes', $this->connection->connect(self::CODE, ['chat'], true)['status']);
        self::assertSame('other_scopes', $this->connection->disconnect(chatOnly: true)['status']);
        self::assertSame($stored, $this->state->read('connection'));
        self::assertCount(1, $this->transport->requests);
    }

    public function testAdminStatusReportsPublicKeyFingerprintAndChatConsent(): void
    {
        $this->connect(['chat'], preserveOtherScopes: true);
        $viewModel = new ConnectionStatus($this->connection);
        $status = $viewModel->getStatus();
        $keyId = substr($this->transport->requests[0][3][0], strlen('X-KramKit-Key-Id: '));
        self::assertSame(substr($keyId, 0, 16), $status['fingerprint']);
        self::assertSame($this->key->publicKey(), $status['public_key']);
        self::assertSame('Shared AI chat authorized', (string)$viewModel->getLabel($status));
        self::assertSame(['chat'], $status['scopes']);
        self::assertFalse($status['other_scopes']);
        $record = json_encode($status, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::TOKEN, $record);
        self::assertStringNotContainsString(self::CODE, $record);
        self::assertArrayNotHasKey('token', $status);

        $this->expire();
        self::assertSame('Connection expired', (string)$viewModel->getLabel($viewModel->getStatus()));
        self::assertNull($this->central->chatScope());
        self::assertSame('offline', $this->central->request('chat', [
            'messages' => [['role' => 'user', 'content' => 'Question after expiration']],
        ])['status']);
        self::assertSame(['status' => 'offline', 'data' => ['disconnected' => true]], $this->connection->disconnect(chatOnly: true));
        self::assertNull($this->state->read('connection'));
        self::assertCount(1, $this->transport->requests);
    }

    public function testAdminChangesFailClosedWhenExistingScopesCannotBeRead(): void
    {
        $this->state->write('connection', $this->encryptor->encrypt('invalid enrollment'));

        self::assertSame('unavailable', $this->connection->status()['status']);
        self::assertSame('unavailable', $this->connection->connect(self::CODE, ['chat'], true)['status']);
        self::assertSame('unavailable', $this->connection->disconnect(chatOnly: true)['status']);
        self::assertNotNull($this->state->read('connection'));
        self::assertSame([], $this->transport->requests);
    }

    public function testChatConsentClearsLocallyEvenWhenRemoteRevocationFails(): void
    {
        $this->connect(['chat'], preserveOtherScopes: true);
        $this->transport->enqueue(503);

        self::assertSame(['status' => 'unavailable', 'data' => ['disconnected' => true]], $this->connection->disconnect(chatOnly: true));
        self::assertNull($this->central->chatScope());
        self::assertNull($this->state->read('connection'));
        $this->assertSigned($this->transport->requests[1], self::TOKEN);
    }

    public function testReconnectRejectsHistoryBoundToThePreviousCredentialWithoutChangingTheWire(): void
    {
        $this->connect(['chat']);
        $stale = $this->central->chatScope();
        self::assertNotNull($stale);
        $newToken = 'replacement-token-1234567890123456789';
        $this->connect(['chat'], $newToken, true);
        $current = $this->central->chatScope();
        self::assertNotNull($current);
        self::assertNotSame($stale, $current);
        $payload = ['messages' => [['role' => 'user', 'content' => 'Please explain the settings.']]];
        self::assertSame('connection_changed', $this->central->requestChat($payload, $stale)['status']);
        self::assertCount(2, $this->transport->requests);

        $this->transport->enqueue(200, '{"data":{"text":"{}"}}');
        self::assertSame('ok', $this->central->requestChat($payload, $current)['status']);
        self::assertSame($payload, json_decode($this->transport->requests[2][2], true, 32, JSON_THROW_ON_ERROR));
        $this->assertSigned($this->transport->requests[2], $newToken);
    }

    public function testChatPreservesStructuredContentAndQuotaStatus(): void
    {
        $this->connect(['chat']);
        $payload = [
            'messages' => [['role' => 'user', 'content' => 'Configurar ofertas em São Paulo.']],
            'schema' => (new Proposal())->schema([
                'schema' => ['properties' => ['enabled' => ['type' => 'boolean']]],
                'current' => ['enabled' => ['writable' => true]],
            ]),
        ];
        $this->transport->enqueue(402);
        self::assertSame('quota_exhausted', $this->central->request('chat', $payload)['status']);
        $text = '{"reply":"Configure uma oferta."}';
        $this->transport->enqueue(200, json_encode(['data' => ['text' => $text]], JSON_THROW_ON_ERROR));
        self::assertSame(['status' => 'ok', 'data' => ['text' => $text]], $this->central->request('chat', $payload));
        self::assertSame($payload, json_decode($this->transport->requests[2][2], true, 32, JSON_THROW_ON_ERROR));
    }

    public function testOnlyChatRecognizesProviderTimeoutAndTruncationWithoutExposingResponseBodies(): void
    {
        $this->connect(['chat']);
        $payload = ['messages' => [['role' => 'user', 'content' => 'Which fields are visible?']]];
        foreach ([
            [502, '{"code":"incomplete_reply","error":"private details"}', 'incomplete_reply'],
            [502, 'Bad gateway', 'unavailable'],
            [502, '{"code":"unexpected"}', 'unavailable'],
            [503, '{"code":"incomplete_reply"}', 'unavailable'],
            [504, 'Upstream details', 'timeout'],
        ] as [$status, $body, $expected]) {
            $this->transport->enqueue($status, $body);
            self::assertSame(Protocol::result($expected), $this->central->request('chat', $payload));
            self::assertSame(Protocol::result('unavailable'), Protocol::response(compact('status', 'body')));
        }
    }

    private function full(): void
    {
        $this->transport->fixture('manifest-full', '"v7"');
        $this->transport->fixture('snapshot');
    }

    private function connect(array $scopes, string $token = self::TOKEN, bool $preserveOtherScopes = false): void
    {
        $this->transport->enqueue(201, json_encode(['data' => [
            'public_key' => $this->key->publicKey(),
            'customer_id' => 'customer_1',
            'installation_id' => 'installation_1',
            'token' => $token,
            'expires_at' => time() + 600,
            'scopes' => $scopes,
        ]], JSON_THROW_ON_ERROR));
        self::assertSame('ok', $this->connection->connect(self::CODE, $scopes, $preserveOtherScopes)['status']);
    }

    private static function ticketPayload(): array
    {
        return [
            'actor' => 'administrator-1', 'request_id' => 'request-1', 'type' => 'bug_report',
            'subject' => 'Gift selection', 'body' => 'The gift selector disappears.', 'context' => [],
        ];
    }

    private static function diagnostics(): array
    {
        return [
            'php' => '8.4.18', 'mode' => 'production', 'scope' => 'stores',
            'modules' => ['KramKit_Core' => '0.1.2-rc.1', 'KramKit_Unknown' => null],
            'edition' => 'Community', 'page' => 'adminhtml_system_config_edit', 'locale' => 'en_US',
            'currency' => 'USD', 'theme' => 'Magento/luma', 'cron' => 'recent',
            'caches' => ['config' => 'enabled', 'full_page' => 'invalidated'],
            'indexes' => ['catalog_product_price' => 'valid', 'catalogsearch_fulltext' => 'working'],
        ];
    }

    private function expire(): void
    {
        $record = json_decode($this->encryptor->decrypt((string)$this->state->read('connection')), true, 16, JSON_THROW_ON_ERROR);
        $record['expires_at'] = time() - 1;
        $this->state->write('connection', $this->encryptor->encrypt(json_encode($record, JSON_THROW_ON_ERROR)));
    }

    private function setKey(string $character): void
    {
        putenv(self::KEY . '=' . base64_encode(str_repeat($character, SODIUM_CRYPTO_SIGN_SEEDBYTES)));
    }

    private function assertSigned(array $request, string $token): void
    {
        [$method, $path, $body, $headers] = $request;
        $values = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $values[$name] = $value;
        }
        $publicKey = base64_decode((string)$this->key->publicKey(), true);
        self::assertSame(hash('sha256', $publicKey), $values['X-KramKit-Key-Id']);
        $serialized = implode("\n", [
            'kramkit-central-v1', $method, $path, $values['X-KramKit-Timestamp'],
            $values['X-KramKit-Nonce'], $values['X-KramKit-Key-Id'], hash('sha256', $token), hash('sha256', $body),
        ]);
        self::assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode($values['X-KramKit-Signature'], true),
            $serialized,
            $publicKey
        ));
        if ($token !== '') {
            self::assertSame('Bearer ' . $token, $values['Authorization']);
        } else {
            self::assertArrayNotHasKey('Authorization', $values);
        }
    }
}

final class QueueTransport implements TransportInterface
{
    /** @var list<array> */
    public array $requests = [];
    private array $responses = [];

    public function enqueue(int $status, string $body = '', ?string $etag = null): void
    {
        $this->responses[] = ['status' => $status, 'body' => $body, 'etag' => $etag];
    }

    public function fixture(string $name, ?string $etag = null): void
    {
        $this->enqueue(200, (string)file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), $etag);
    }

    public function send(string $method, string $target, string $body = '', array $headers = []): array
    {
        $this->requests[] = [$method, $target, $body, $headers];
        return array_shift($this->responses) ?? ['status' => 0, 'body' => '', 'etag' => null];
    }
}

final class MemoryState extends StateStore
{
    private array $values = [];

    public function __construct()
    {
    }

    public function read(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function write(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }
}
