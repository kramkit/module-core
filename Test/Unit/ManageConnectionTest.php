<?php
declare(strict_types=1);

namespace KramKit\Core\Test\Unit;

use KramKit\Core\Controller\Adminhtml\Connection\Manage;
use KramKit\Core\Model\Connection;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Helper\Data;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\PathInfo;
use Magento\Framework\App\Request\PathInfoProcessorInterface;
use Magento\Framework\App\Route\ConfigInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\Cookie\CookieReaderInterface;
use Magento\Framework\Stdlib\StringUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManageConnectionTest extends TestCase
{
    private const CODE = 'synthetic-code-1234';

    public function testEnrollmentUsesOnlyThePostCodeAndExplicitChatConsent(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('connect')->with(self::CODE, ['chat'], true)
            ->willReturn(['status' => 'ok', 'data' => []]);
        $connection->expects($this->never())->method('disconnect');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage')->with(
            $this->callback(static fn($message): bool => !str_contains((string)$message, self::CODE))
        );

        $this->submit($connection, $messages);
    }

    #[DataProvider('rejectedSubmissions')]
    public function testEnrollmentRequiresPostFormKeyAndConsent(bool $post, bool $validKey, mixed $consent): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('connect');
        $connection->expects($this->never())->method('disconnect');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage');

        $this->submit($connection, $messages, post: $post, validKey: $validKey, consent: $consent);
    }

    public static function rejectedSubmissions(): array
    {
        return [
            'GET' => [false, true, '1'],
            'invalid form key' => [true, false, '1'],
            'missing consent' => [true, true, null],
            'malformed consent' => [true, true, ['1']],
        ];
    }

    public function testDisconnectionIsLimitedToChatAndReportsUnconfirmedRevocation(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('connect');
        $connection->expects($this->once())->method('disconnect')->with(true)
            ->willReturn(['status' => 'unavailable', 'data' => ['disconnected' => true]]);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage');
        $messages->expects($this->once())->method('addWarningMessage');

        $this->submit($connection, $messages, operation: 'disconnect', consent: null);
    }

    private function submit(
        Connection $connection,
        ManagerInterface $messages,
        string $operation = 'connect',
        bool $post = true,
        bool $validKey = true,
        mixed $consent = '1'
    ): void {
        $request = new Http(
            $this->createStub(CookieReaderInterface::class),
            $this->createStub(StringUtils::class),
            $this->createStub(ConfigInterface::class),
            $this->createStub(PathInfoProcessorInterface::class),
            $this->createStub(ObjectManagerInterface::class),
            pathInfoService: new PathInfo()
        );
        $request->setMethod($post ? 'POST' : 'GET');
        $request->setQueryValue('authorization_code', 'query-code');
        $originalPost = [
            'operation' => $operation,
            'authorization_code' => ' ' . self::CODE . ' ',
            'consent' => $consent,
            'scopes' => ['chat', 'support', 'inventory'],
            'form_key' => 'fixture-form-key',
        ];
        $request->setPostValue($originalPost);

        $validator = $this->createMock(Validator::class);
        $validator->expects($post ? $this->once() : $this->never())->method('validate')->with($request)->willReturn($validKey);
        $helper = $this->createStub(Data::class);
        $cleanUrl = 'https://magento.example.invalid/admin/kramkitcore/connection/index/';
        $helper->method('getUrl')->willReturnMap([['kramkitcore/connection/index', [], $cleanUrl]]);
        $result = $this->createMock(Redirect::class);
        $result->expects($this->once())->method('setHeader')->with('Cache-Control', 'no-store, private', true);
        $result->expects($this->once())->method('setHttpResponseCode')->with(303);
        $result->expects($this->once())->method('setUrl')->with($cleanUrl);
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($result);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getFormKeyValidator')->willReturn($validator);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getResultRedirectFactory')->willReturn($redirects);
        $context->method('getHelper')->willReturn($helper);

        self::assertSame($result, (new Manage($context, $connection))->execute());
        if ($post && $validKey) {
            unset($originalPost['authorization_code']);
        }
        self::assertSame($originalPost, $request->getPostValue());
    }
}
