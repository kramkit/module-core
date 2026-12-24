<?php
declare(strict_types=1);

namespace KramKit\Core\Controller\Adminhtml\Inventory;

use KramKit\Core\Model\InventoryConnection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Core::inventory';

    public function __construct(Context $context, private readonly InventoryConnection $inventory)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $result = $this->resultRedirectFactory->create()
            ->setHttpResponseCode(303)
            ->setHeader('Cache-Control', 'no-store, private', true)
            ->setPath('kramkitcore/inventory/index');
        if (!$request->isPost() || !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Reload this Admin page and submit the form again.'));
            return $result;
        }

        $code = $request->getPostValue('authorization_code');
        unset($request->getPost()['authorization_code']);
        switch ($request->getPostValue('operation')) {
            case 'connect':
                $this->connect($code, $request->getPostValue('consent'));
                break;
            case 'disconnect':
                $this->disconnect();
                break;
            default:
                $this->messageManager->addErrorMessage(__('Choose a connection action.'));
        }
        return $result;
    }

    private function connect(#[\SensitiveParameter] mixed $code, mixed $consent): void
    {
        if (!is_string($code) || $consent !== '1') {
            $this->messageManager->addErrorMessage(__('Enter the one-time code and confirm inventory sharing.'));
            return;
        }
        $status = $this->inventory->connect(trim($code))['status'];
        if ($status === 'ok') {
            $this->messageManager->addSuccessMessage(__('This environment is connected and authorized to share inventory.'));
            return;
        }
        $this->messageManager->addErrorMessage(match ($status) {
            'offline' => __('Configure a signing key and a storefront hostname for this environment.'),
            'invalid', 'unauthorized', 'forbidden', 'not_found', 'conflict' =>
                __('KramKit could not authorize this connection. Check the verified hostname and fingerprint, then request a fresh code.'),
            'rate_limited', 'busy' => __('The connection could not be updated yet. Wait before trying again.'),
            default => __('KramKit could not confirm the connection. Check the workspace status before retrying.'),
        });
    }

    private function disconnect(): void
    {
        $result = $this->inventory->disconnect();
        if (!($result['data']['disconnected'] ?? false)) {
            $this->messageManager->addErrorMessage(__('The local connection could not be cleared. Check its status before retrying.'));
            return;
        }
        $this->messageManager->addSuccessMessage(__('Inventory sharing has stopped and the local connection and assessments were removed.'));
        if ($result['status'] !== 'ok') {
            $this->messageManager->addWarningMessage(__('KramKit could not confirm remote revocation. Revoke the connection in your workspace.'));
        }
    }
}
