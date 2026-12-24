<?php
declare(strict_types=1);

namespace KramKit\Core\Controller\Adminhtml\Inventory;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Core::inventory';

    public function __construct(Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_Core::extensions');
        $page->getConfig()->getTitle()->prepend(__('KramKit Store Connection'));
        $page->setHeader('Cache-Control', 'no-store, private', true);
        return $page;
    }
}
