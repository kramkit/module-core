<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Integration;

use Composer\Autoload\ClassLoader;
use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\Core\Api\TransportInterface;
use KramKit\Core\Model\CatalogData;
use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\EnvironmentKey;
use KramKit\Core\Model\InstallationInventory;
use KramKit\Core\Model\InventoryConnection;
use KramKit\Core\Model\StateStore;
use KramKit\Core\Model\UpdateAssessment;
use KramKit\Core\ViewModel\Extensions;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Math\Random;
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
    require_once $vendor . '/composer/ClassLoader.php';
    $loader = new ClassLoader($vendor);
    $loader->addClassMap(require $vendor . '/composer/autoload_classmap.php');
    foreach (require $vendor . '/composer/autoload_psr4.php' as $namespace => $paths) {
        $loader->setPsr4($namespace, $paths);
    }
    $loader->register();
    require_once __DIR__ . '/../Unit/bootstrap.php';
    require_once $vendor . '/magento/framework/Phrase/__.php';
} catch (Throwable) {
    fwrite(STDERR, "Inventory fixture could not load its test dependencies.\n");
    exit(1);
}

final class InventoryWire extends TestCase
{
    public string $phase = 'setup';

    private function renderUpdates(Extensions $model): string
    {
        // Use the real Admin template and view model without bootstrapping an HTTP session.
        $block = new class ($model) {
            public function __construct(private readonly Extensions $model)
            {
            }

            public function getViewModel(): Extensions
            {
                return $this->model;
            }

            public function getUrl(string $route, array $parameters = []): string
            {
                return '/' . $route;
            }

            public function getFormKey(): string
            {
                return '';
            }
        };
        $escaper = new class {
            public function escapeHtml(mixed $value): string
            {
                return htmlspecialchars((string)$value, ENT_QUOTES);
            }

            public function escapeUrl(string $value): string
            {
                return $this->escapeHtml($value);
            }

            public function escapeHtmlAttr(string $value): string
            {
                return $this->escapeHtml($value);
            }
        };
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/extensions.phtml';
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function exchange(): void
    {
        $hostname = 'inventory-trial.example';
        $seed = base64_encode(random_bytes(32));
        putenv('KRAMKIT_CENTRAL_SIGNING_KEY=' . $seed);
        $key = new EnvironmentKey();
        $transport = new InventoryStdioTransport();
        $state = new InventoryMemoryState();
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn('base64' . base64_encode(random_bytes(32)));
        $encryptor = new Encryptor(new Random(), $deployment, new KeyValidator());
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->method('unlock')->willReturn(true);
        $modules = $this->createStub(ModuleListInterface::class);
        $registrar = $this->createStub(ComponentRegistrarInterface::class);
        $offline = new OfflineCentral($modules, $registrar);
        $catalog = new CatalogSynchronizer($transport, $state, new CatalogData(), $lock, $offline, 'extensions_catalog');

        writeInventoryLine(['public_key' => $key->publicKey(), 'hostname' => $hostname]);
        $input = readInventoryLine();
        $code = $input['authorization_code'] ?? null;
        if (!is_string($code)) {
            throw new RuntimeException();
        }
        $inventory = $this->createStub(InstallationInventory::class);
        $inventory->method('hostname')->willReturn($hostname);
        $inventory->method('payload')->willReturn([
            'hostname' => $hostname,
            'modules' => (object)[
                'KramKit_Checkout' => '0.6.2', 'KramKit_CheckoutAdobePayments' => '0.6.1',
                'KramKit_Core' => '0.1.1', 'KramKit_FreeGift' => '2.0.1',
            ],
            'runtime' => [
                'magento' => '2.4.9',
                'php' => '8.4.18',
                'extensions' => ['curl', 'json', 'mbstring', 'sodium', 'zend opcache'],
                'theme' => 'Magento/luma',
                'packages' => (object)[
                    'kramkit/module-checkout' => '0.6.2',
                    'kramkit/module-checkout-adobe-payments' => '0.6.1',
                    'kramkit/module-core' => '0.1.1',
                    'kramkit/module-free-gift' => '2.0.1',
                    'magento/framework' => '103.0.9',
                    'magento/module-payment-services-base' => '2.17.0',
                    'magento/module-payment-services-paypal' => '2.17.1',
                    'magento/module-quote' => '101.2.9',
                ],
            ],
        ]);
        $connection = new InventoryConnection($key, $transport, $encryptor, $state, $lock, $inventory, new UpdateAssessment());
        self::assertSame('offline', $connection->refresh()['status']);
        self::assertSame(0, $transport->requests);

        $this->phase = 'public catalog';
        self::assertSame('updated', $catalog->sync()['status']);
        self::assertNotEmpty($catalog->catalog()['products']);
        self::assertSame('unchanged', $catalog->sync()['status']);
        self::assertSame(3, $transport->requests);

        $this->phase = 'inventory enrollment';
        self::assertSame('ok', $connection->connect($code)['status']);
        self::assertSame('connected', $connection->status()['status']);
        self::assertNull($connection->status()['received_at']);

        $this->phase = 'send inventory';
        self::assertSame('ok', $connection->refresh()['status']);
        $updates = $connection->updates();
        self::assertIsInt($updates['received_at']);
        self::assertFalse($updates['outdated']);
        $assessments = array_column($updates['assessments'], null, 'module');
        foreach (($input['expected_assessments'] ?? []) as $name => $expected) {
            self::assertSame($expected['target'], $assessments[$name]['target'] ?? null);
            self::assertSame($expected['status'], $assessments[$name]['status'] ?? null);
        }
        if (isset($assessments['KramKit_CheckoutAdobePayments'])) {
            $adapter = $assessments['KramKit_CheckoutAdobePayments'];
            self::assertSame('incompatible', $adapter['status']);
            self::assertStringContainsString('magento/module-payment-services-base 2.17.0', implode("\n", $adapter['reasons']));
        }
        $this->phase = 'render Admin updates';
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn('updates');
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $model = new Extensions(
            $offline,
            $catalog,
            $connection,
            $request,
            $authorization
        );
        $markup = $this->renderUpdates($model);
        foreach ($assessments as $row) {
            self::assertStringContainsString('data-state="' . $row['status'] . '"', $markup);
            self::assertStringContainsString($row['package'], $markup);
            foreach (array_merge($row['reasons'], $row['plan']) as $part) {
                $text = is_array($part) ? implode("\n", $part) : $part;
                if ($text !== '') {
                    self::assertStringContainsString(htmlspecialchars($text, ENT_QUOTES), $markup);
                }
            }
        }
        self::assertSame(5, $transport->requests);

        $this->phase = 'cloned environment';
        putenv('KRAMKIT_CENTRAL_SIGNING_KEY=' . base64_encode(random_bytes(32)));
        self::assertSame('key_mismatch', $connection->status()['status']);
        self::assertSame([], $connection->updates()['assessments']);
        self::assertSame('offline', $connection->refresh()['status']);
        self::assertSame(5, $transport->requests);
        putenv('KRAMKIT_CENTRAL_SIGNING_KEY=' . $seed);

        $this->phase = 'disconnect';
        self::assertSame(['status' => 'ok', 'data' => ['disconnected' => true]], $connection->disconnect());
        self::assertSame('offline', $connection->refresh()['status']);
        self::assertNull($state->read('store_inventory'));
        self::assertSame(6, $transport->requests);
        writeInventoryLine(['done' => true]);
    }
}

final class InventoryStdioTransport implements TransportInterface
{
    public int $requests = 0;

    public function send(string $method, string $target, string $body = '', array $headers = []): array
    {
        if (++$this->requests > 6) {
            throw new RuntimeException();
        }
        writeInventoryLine(compact('method', 'target', 'body', 'headers'));
        $response = readInventoryLine();
        if (!is_int($response['status'] ?? null) || !is_string($response['body'] ?? null)
            || !is_array($response['headers'] ?? null)
        ) {
            throw new RuntimeException();
        }
        $responseHeaders = array_change_key_case($response['headers']);
        return ['status' => $response['status'], 'body' => $response['body'], 'etag' => $responseHeaders['etag'] ?? null];
    }
}

final class InventoryMemoryState extends StateStore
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

function readInventoryLine(): array
{
    $line = fgets(STDIN, 4194304);
    $result = $line === false ? null : json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($result) || array_is_list($result)) {
        throw new RuntimeException();
    }
    return $result;
}

function writeInventoryLine(#[\SensitiveParameter] array $data): void
{
    $line = json_encode($data, JSON_THROW_ON_ERROR) . "\n";
    if (fwrite(STDOUT, $line) !== strlen($line) || !fflush(STDOUT)) {
        throw new RuntimeException();
    }
}

try {
    $fixture = new InventoryWire('exchange');
    $fixture->exchange();
} catch (Throwable) {
    $phase = isset($fixture) ? $fixture->phase : 'setup';
    fwrite(STDERR, "Inventory fixture failed during $phase.\n");
    exit(1);
}
