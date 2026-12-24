<?php
declare(strict_types=1);

namespace KramKit\Core\Cron;

use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\InventoryConnection;
use Magento\Framework\App\DeploymentConfig;

class Refresh
{
    public function __construct(
        private readonly CatalogSynchronizer $catalog,
        private readonly InventoryConnection $inventory,
        private readonly DeploymentConfig $deployment
    ) {
    }

    public function execute(): void
    {
        if (in_array($this->deployment->get('kramkit/central/public_sync'), [true, 1, '1'], true)) {
            $this->catalog->sync();
        }
        $this->inventory->refresh();
    }
}
