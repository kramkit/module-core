<?php
declare(strict_types=1);

namespace KramKit\Core\Controller\Adminhtml\Extensions;

use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\InventoryConnection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Refresh extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Core::extensions';

    public function __construct(
        Context $context,
        private readonly CatalogSynchronizer $catalog,
        private readonly InventoryConnection $inventory
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $operation = $request->getPostValue('operation');
        $tab = $operation === 'inventory' ? 'updates' : $request->getPostValue('tab');
        $result = $this->resultRedirectFactory->create()
            ->setHttpResponseCode(303)
            ->setHeader('Cache-Control', 'no-store, private', true)
            ->setPath('kramkitcore/extensions/index', ['tab' => in_array($tab, ['updates', 'discover'], true) ? $tab : 'installed']);
        if (!$request->isPost() || !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Reload this Admin page and submit the form again.'));
            return $result;
        }

        if ($operation === 'catalog') {
            $this->catalogMessage($this->catalog->sync()['status']);
        } elseif ($operation === 'inventory' && $this->_authorization->isAllowed('KramKit_Core::inventory')) {
            $this->inventoryMessage($this->inventory->refresh()['status']);
        } else {
            $this->messageManager->addErrorMessage(__('This refresh action is unavailable for your Admin role.'));
        }

        return $result;
    }

    private function catalogMessage(string $status): void
    {
        $message = match ($status) {
            'updated' => __('The public catalog was refreshed.'),
            'unchanged' => __('The cached catalog is current.'),
            'busy' => __('A catalog refresh is already running. The latest local snapshot is available below.'),
            'rate_limited' => __('KramKit asked this installation to wait before refreshing the catalog.'),
            default => __('The catalog could not be refreshed. The most recent local snapshot is shown when available.'),
        };
        if (in_array($status, ['updated', 'unchanged'], true)) {
            $this->messageManager->addSuccessMessage($message);
        } else {
            $this->messageManager->addNoticeMessage($message);
        }
    }

    private function inventoryMessage(string $status): void
    {
        if ($status === 'ok') {
            $this->messageManager->addSuccessMessage(__('KramKit received the inventory and returned updated assessments.'));
            return;
        }
        $this->messageManager->addNoticeMessage(match ($status) {
            'offline' => __('Connect this environment and authorize inventory sharing to check for updates.'),
            'unauthorized', 'forbidden' => __('KramKit declined this authorization. Get a new code from your workspace.'),
            'busy' => __('An inventory operation is already running.'),
            'rate_limited' => __('KramKit asked this installation to wait before checking again.'),
            default => __('KramKit could not confirm this check. The most recent assessment for this configuration is shown when available.'),
        });
    }
}
