<?php
declare(strict_types=1);

namespace KramKit\Core\Controller\Adminhtml\Connection;

use KramKit\Core\Model\Connection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Core::connection';

    public function __construct(Context $context, private readonly Connection $connection)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $result = $this->resultRedirectFactory->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        $result->setHttpResponseCode(303);
        $result->setUrl($this->getUrl('kramkitcore/connection/index'));

        if (!$request->isPost() || !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Reload this Admin page and submit the form again.'));
            return $result;
        }

        $code = $request->getPostValue('authorization_code');
        unset($request->getPost()['authorization_code']);
        switch ($request->getPostValue('operation')) {
            case 'connect':
                $this->connect($code, $request->getPostValue('consent'), $request->getPostValue('support'));
                break;
            case 'disconnect':
                $this->disconnect($request->getPostValue('include_support') === '1');
                break;
            default:
                $this->messageManager->addErrorMessage(__('Choose a connection action.'));
        }

        return $result;
    }

    private function connect(#[\SensitiveParameter] mixed $code, mixed $consent, mixed $support): void
    {
        if (!is_string($code) || !in_array($consent, [null, '1'], true)
            || !in_array($support, [null, '1'], true) || ($consent === null && $support === null)
        ) {
            $this->messageManager->addErrorMessage(__('Enter the one-time code and select the permissions approved in your workspace.'));
            return;
        }

        $scopes = $consent === '1' ? ['chat'] : [];
        if ($support === '1') {
            $scopes[] = 'support';
        }
        $status = $this->connection->connect(trim($code), $scopes, preserveOtherScopes: true)['status'];
        if ($status === 'ok') {
            $this->messageManager->addSuccessMessage(__('This environment is connected with the approved permissions.'));
            return;
        }

        $this->messageManager->addErrorMessage(match ($status) {
            'other_scopes' => __('This connection also manages support or inventory. Use the Magento CLI to update its scopes.'),
            'offline' => __('Configure this environment’s deployment signing key before connecting.'),
            'invalid', 'unauthorized', 'forbidden', 'not_found', 'conflict' =>
                __('KramKit could not authorize this connection. Request a new one-time code for this environment and the selected permissions.'),
            'rate_limited' => __('Too many connection attempts. Wait before requesting and submitting a new code.'),
            default => __('The connection could not be verified. Check its status and your KramKit account before retrying.'),
        });
    }

    private function disconnect(bool $includeSupport): void
    {
        $result = $this->connection->disconnect(chatOnly: true, includeSupport: $includeSupport);
        if ($result['data']['disconnected'] ?? false) {
            $this->messageManager->addSuccessMessage(__('The local connection and selected permissions were cleared.'));
            if ($result['status'] !== 'ok') {
                $this->messageManager->addWarningMessage(
                    __('KramKit could not confirm revocation. Revoke the previous connection in your KramKit account.')
                );
            }
        } elseif ($result['status'] === 'other_scopes') {
            $this->messageManager->addErrorMessage(
                __('This connection also manages support or inventory. Use the Magento CLI to manage the full connection.')
            );
        } else {
            $this->messageManager->addErrorMessage(
                __('The local shared AI connection could not be cleared. Check its current status before retrying.')
            );
        }
    }
}
