<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Integration;

use Composer\Autoload\ClassLoader;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use KramKit\AiAssistant\Model\Knowledge;
use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\AiAssistant\Model\Review;
use KramKit\AiAssistant\Model\SafeText;
use KramKit\AiAssistant\Model\Support;
use KramKit\AiAssistant\Model\TicketDiagnostics;
use KramKit\AiAssistant\Model\Proposal;
use KramKit\AiAssistant\Model\Provider\ProviderException;
use KramKit\AiAssistant\Model\Provider\RequestGuard;
use KramKit\AiAssistant\Model\Provider\Router;
use KramKit\AiAssistant\Model\Provider\Settings;
use KramKit\Core\Api\TransportInterface;
use KramKit\Core\Model\CatalogData;
use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\Central;
use KramKit\Core\Model\Connection;
use KramKit\Core\Model\EnvironmentKey;
use KramKit\Core\Model\StateStore;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\Module\Manager;
use Magento\Framework\Module\ModuleListInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');

try {
    $autoload = getenv('KRAMKIT_TEST_AUTOLOAD', true);
    if (!is_string($autoload) || !str_starts_with($autoload, DIRECTORY_SEPARATOR) || !is_file($autoload)) {
        throw new RuntimeException();
    }
    $vendor = dirname($autoload);
    // Load dependency classes without running Magento component registration or application bootstrap.
    require_once $vendor . '/composer/ClassLoader.php';
    $loader = new ClassLoader($vendor);
    $loader->addClassMap(require $vendor . '/composer/autoload_classmap.php');
    foreach (require $vendor . '/composer/autoload_psr4.php' as $namespace => $paths) {
        $loader->setPsr4($namespace, $paths);
    }
    $loader->register();
    require_once $vendor . '/magento/framework/Phrase/__.php';
    require_once __DIR__ . '/../Unit/bootstrap.php';
} catch (Throwable) {
    fwrite(STDERR, "Gateway fixture could not load its test dependencies.\n");
    exit(1);
}

final class StdioTransport implements TransportInterface
{
    public int $requests = 0;

    public function __construct(private readonly int $limit)
    {
    }

    public function send(
        string $method,
        string $target,
        #[\SensitiveParameter] string $body = '',
        #[\SensitiveParameter] array $headers = []
    ): array {
        if (++$this->requests > $this->limit) {
            throw new RuntimeException();
        }
        writeLine(compact('method', 'target', 'body', 'headers'));
        $response = readLine();
        if (!is_int($response['status'] ?? null) || !is_string($response['body'] ?? null)
            || !is_array($response['headers'] ?? null)
        ) {
            throw new RuntimeException();
        }
        $headers = array_change_key_case($response['headers']);

        return ['status' => $response['status'], 'body' => $response['body'], 'etag' => $headers['etag'] ?? null];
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

    public function write(string $key, #[\SensitiveParameter] string $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }
}

final class GatewayRoundTrip extends TestCase
{
    public string $phase = 'setup';

    public function exchange(#[\SensitiveParameter] string $authorizationCode, bool $supportReport = false): void
    {
        $key = new EnvironmentKey();
        $root = dirname(__DIR__, 3);
        $products = [];
        if (!$supportReport) {
            $products = json_decode(file_get_contents($root . '/KramKit_AiAssistant/etc/products.json'), true, 8, JSON_THROW_ON_ERROR);
            $products = array_filter($products, static fn (array $entry): bool => empty($entry['guidance_only']));
        }
        $transport = new StdioTransport($supportReport ? 3 : count($products) + 2);
        $state = new MemoryState();
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn('base64' . base64_encode(random_bytes(32)));
        $encryptor = new Encryptor(new Random(), $deployment, new KeyValidator());
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            ['kramkit_assistant/general/enabled', 'default', null, true],
            ['kramkit_assistant/general/ai', 'default', null, true],
        ]);
        $config->method('getValue')->willReturnCallback(
            static fn(string $path): ?string => $path === 'kramkit_assistant/provider/mode' ? 'shared' : null
        );
        $settings = new Settings($config, $encryptor);
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->method('unlock')->willReturn(true);
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        $cache->method('save')->willReturn(true);

        $connection = new Connection($key, $transport, $encryptor, $state, $locks, $settings);
        $offline = new OfflineCentral(
            $this->createStub(ModuleListInterface::class),
            $this->createStub(ComponentRegistrarInterface::class)
        );
        $catalog = new CatalogSynchronizer($transport, $state, new CatalogData(), $locks, $offline);
        $central = new Central($connection, $catalog, $offline);
        if ($supportReport) {
            $this->supportReport($connection, $catalog, $encryptor, $authorizationCode);
            self::assertSame(3, $transport->requests);
            self::assertNull($state->read('connection'));
            return;
        }
        $router = new Router($settings, $central, new RequestGuard($cache, $locks));

        $this->phase = 'connect';
        self::assertFalse($central->connected());
        self::assertSame('ok', $connection->connect($authorizationCode, ['chat'])['status']);
        self::assertTrue($central->connected());
        self::assertSame(['chat'], $connection->status()['scopes']);
        self::assertSame(1, $transport->requests);

        $this->phase = 'chat';
        $proposal = new Proposal();
        require_once $root . '/KramKit_Checkout/Model/Config.php';
        require_once $root . '/KramKit_FreeGift/Model/Assistant/ConfigurationProvider.php';
        $registrar = $this->createStub(ComponentRegistrarInterface::class);
        $registrar->method('getPath')->willReturnCallback(static fn ($type, $name) => $root . '/' . $name);
        $manager = $this->createStub(Manager::class);
        $manager->method('isEnabled')->willReturn(true);
        $policy = $this->createStub(FieldPolicy::class);
        $policy->method('permits')->willReturn(true);
        $registry = new ProviderRegistry($manager, $policy, new Profiles($registrar), [
            'KramKit_FreeGift' => new \KramKit\FreeGift\Model\Assistant\ConfigurationProvider(),
        ]);
        self::assertNotEmpty($products);
        self::assertCount(count($products), array_unique(array_column($products, 'module')));
        foreach ($products as $product) {
            $module = $product['module'];
            $scope = $module === 'KramKit_CheckoutInsights' ? 'stores' : 'default';
            $definition = $registry->get($module, $scope);
            $fields = array_fill_keys(array_keys($definition['fields']), ['value' => false, 'writable' => true]);
            self::assertNotEmpty($fields, $module);
            $caps = ['current' => $fields, 'schema' => $registry->schema($definition['fields'])];
            $schema = $proposal->schema($caps);
            $context = [
                'locale' => 'en_US',
                'page' => 'adminhtml_system_config_edit',
                'module' => $module,
                'version' => null,
                'store' => ['scope' => $scope],
                'fields' => $fields,
                'descriptions' => $caps['schema']['properties'],
                'evidence' => [],
            ];
            $messages = [
                ['role' => 'system', 'content' => 'Propose changes only for writable fields.'],
                ['role' => 'user', 'content' => json_encode([
                    'context' => $context,
                    'question' => 'Suggest a configuration for this store.',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ];
            $result = $proposal->parse($router->complete($messages, $schema), $schema);
            self::assertSame('Review this placement.', $result['answer']);
            self::assertSame(array_fill_keys(array_keys($fields), true), $result['changes']);
        }
        self::assertSame(count($products) + 1, $transport->requests);

        $this->phase = 'disconnect';
        self::assertSame(['status' => 'ok', 'data' => ['disconnected' => true]], $connection->disconnect());
        self::assertFalse($central->connected());
        self::assertNull($state->read('connection'));
        self::assertSame(count($products) + 2, $transport->requests);

        $this->phase = 'chat without a grant';
        try {
            $router->complete($messages, $schema);
            self::fail();
        } catch (ProviderException $error) {
            self::assertSame(ProviderException::SHARED_ACCESS, $error->reason);
        }
        self::assertSame('offline', $central->request('chat', ['messages' => $messages, 'schema' => $schema])['status']);
        self::assertSame(count($products) + 2, $transport->requests);
    }

    private function supportReport(
        Connection $connection,
        CatalogSynchronizer $catalog,
        Encryptor $encryptor,
        #[\SensitiveParameter] string $authorizationCode
    ): void {
        $this->phase = 'support connect';
        $modules = ['KramKit_FreeGift' => '2.0.1', 'KramKit_Core' => '0.1.2-rc.1', 'KramKit_Unknown' => null];
        $offline = $this->createStub(OfflineCentral::class);
        $offline->method('inventory')->willReturn($modules);
        $central = new Central($connection, $catalog, $offline);
        self::assertTrue($central->supportsTicketDiagnostics());
        self::assertFalse($central->connected());
        self::assertSame('ok', $connection->connect($authorizationCode, ['support'])['status']);
        self::assertSame(['support'], $connection->status()['scopes']);

        $this->phase = 'support review';
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(14);
        $session = $this->createStub(Session::class);
        $review = null;
        $session->method('__call')->willReturnCallback(static function ($method, $args) use ($user, &$review) {
            if ($method === 'getUser') {
                return $user;
            }
            self::assertSame('setData', $method);
            self::assertSame('kramkit_review_ticket', $args[0]);
            $review = $args[1];
            return null;
        });
        $session->method('getData')->willReturnCallback(static function ($key, $clear) use (&$review) {
            self::assertSame('kramkit_review_ticket', $key);
            self::assertTrue($clear);
            $data = $review;
            $review = null;
            return $data;
        });
        $platform = $this->createStub(ProductMetadataInterface::class);
        $platform->method('getVersion')->willReturn('2.4.7-p3');
        $diagnostics = $this->createStub(TicketDiagnostics::class);
        $diagnostics->method('capture')->willReturn([
            'php' => '8.4.18', 'mode' => 'production', 'scope' => 'stores', 'modules' => $modules,
            'edition' => 'Community', 'page' => 'adminhtml_system_config_edit', 'locale' => 'en_US',
            'currency' => 'USD', 'theme' => 'Magento/luma', 'settings' => ['cart' => true, 'checkout' => false],
            'cron' => 'recent', 'caches' => ['config' => 'enabled', 'full_page' => 'invalidated'],
            'indexes' => ['catalog_product_price' => 'valid', 'catalogsearch_fulltext' => 'working'],
        ]);
        $support = new Support($central, new Review($session), new SafeText(), $session, $encryptor, $platform,
            $this->createStub(Knowledge::class), $diagnostics);
        $draft = $support->preview(['module' => 'KramKit_Core'], [
            'type' => 'bug_report', 'support_module' => 'KramKit_FreeGift', 'include_diagnostics' => true,
            'subject' => 'Gift selection disappears',
            'body' => 'The gift selector disappears after changing stores.',
            'steps' => "Open the gift selector.\nSwitch the selected store.",
            'expected' => 'The gift selector stays visible.',
        ]);
        self::assertSame($draft['preview'], $review['payload']);
        self::assertSame('KramKit_FreeGift', $draft['preview']['context']['module']);
        $this->phase = 'support report';
        $result = $support->run('send', $draft['review']);
        self::assertArrayHasKey('id', $result);
        self::assertNull($review);

        $this->phase = 'support disconnect';
        self::assertSame(['status' => 'ok', 'data' => ['disconnected' => true]], $connection->disconnect());
        self::assertFalse($central->connected());
    }
}

function readLine(): array
{
    $line = fgets(STDIN);
    if ($line === false) {
        throw new RuntimeException();
    }
    $message = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($message) || array_is_list($message)) {
        throw new RuntimeException();
    }

    return $message;
}

function writeLine(#[\SensitiveParameter] array $message): void
{
    $line = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    if (fwrite(STDOUT, $line) !== strlen($line) || !fflush(STDOUT)) {
        throw new RuntimeException();
    }
}

try {
    $input = readLine();
    if (!is_string($input['authorization_code'] ?? null)
        || (array_key_exists('support_report', $input) && !is_bool($input['support_report']))
    ) {
        throw new RuntimeException();
    }
    $fixture = new GatewayRoundTrip('exchange');
    $fixture->exchange($input['authorization_code'], $input['support_report'] ?? false);
    writeLine(['done' => true]);
} catch (Throwable) {
    $phase = isset($fixture) ? $fixture->phase : 'input';
    fwrite(STDERR, "Gateway fixture failed during $phase.\n");
    exit(1);
}
