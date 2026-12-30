<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Integration;

use Composer\Autoload\ClassLoader;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use KramKit\AiAssistant\Model\OfflineCentral;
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
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\Module\Manager;
use Magento\Framework\Module\ModuleListInterface;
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

    public function send(
        string $method,
        string $target,
        #[\SensitiveParameter] string $body = '',
        #[\SensitiveParameter] array $headers = []
    ): array {
        if (++$this->requests > 28) {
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

    public function exchange(#[\SensitiveParameter] string $authorizationCode): void
    {
        $key = new EnvironmentKey();
        $transport = new StdioTransport();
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
        $router = new Router($settings, $central, new RequestGuard($cache, $locks));

        $this->phase = 'connect';
        self::assertFalse($central->connected());
        self::assertSame('ok', $connection->connect($authorizationCode, ['chat'])['status']);
        self::assertTrue($central->connected());
        self::assertSame(['chat'], $connection->status()['scopes']);
        self::assertSame(1, $transport->requests);

        $this->phase = 'chat';
        $proposal = new Proposal();
        $root = dirname(__DIR__, 3);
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
        $catalog = json_decode(file_get_contents($root . '/KramKit_AiAssistant/etc/products.json'), true, 8, JSON_THROW_ON_ERROR);
        $catalog = array_filter($catalog, static fn (array $entry): bool => empty($entry['guidance_only']));
        self::assertCount(26, array_unique(array_column($catalog, 'module')));
        $fieldCount = 0;
        foreach ($catalog as $product) {
            $module = $product['module'];
            $scope = $module === 'KramKit_CheckoutInsights' ? 'stores' : 'default';
            $definition = $registry->get($module, $scope);
            $fields = array_fill_keys(array_keys($definition['fields']), ['value' => false, 'writable' => true]);
            $fieldCount += count($fields);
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
        self::assertSame(41, $fieldCount);
        self::assertSame(27, $transport->requests);

        $this->phase = 'disconnect';
        self::assertSame(['status' => 'ok', 'data' => ['disconnected' => true]], $connection->disconnect());
        self::assertFalse($central->connected());
        self::assertNull($state->read('connection'));
        self::assertSame(28, $transport->requests);

        $this->phase = 'chat without a grant';
        try {
            $router->complete($messages, $schema);
            self::fail();
        } catch (ProviderException $error) {
            self::assertSame(ProviderException::SHARED_ACCESS, $error->reason);
        }
        self::assertSame('offline', $central->request('chat', ['messages' => $messages, 'schema' => $schema])['status']);
        self::assertSame(28, $transport->requests);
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
    if (!is_string($input['authorization_code'] ?? null)) {
        throw new RuntimeException();
    }
    $fixture = new GatewayRoundTrip('exchange');
    $fixture->exchange($input['authorization_code']);
    writeLine(['done' => true]);
} catch (Throwable) {
    $phase = isset($fixture) ? $fixture->phase : 'input';
    fwrite(STDERR, "Gateway fixture failed during $phase.\n");
    exit(1);
}
