<?php
declare(strict_types=1);

namespace KramKit\Core\ViewModel;

use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\Core\Model\CatalogSynchronizer;
use KramKit\Core\Model\InventoryConnection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;

class Extensions implements ArgumentInterface
{
    public function __construct(
        private readonly OfflineCentral $offline,
        private readonly CatalogSynchronizer $catalog,
        private readonly InventoryConnection $inventory,
        private readonly RequestInterface $request,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function tab(): string
    {
        $tab = $this->request->getParam('tab');
        return in_array($tab, ['updates', 'discover'], true) ? $tab : 'installed';
    }

    public function catalog(): array
    {
        return $this->catalog->catalog();
    }

    public function modules(): array
    {
        return $this->offline->inventory();
    }

    public function connected(): bool
    {
        return $this->inventory->status()['status'] === 'connected';
    }

    public function canManageInventory(): bool
    {
        return $this->authorization->isAllowed('KramKit_Core::inventory');
    }

    public function updates(): array
    {
        return $this->inventory->updates();
    }

    public function discover(array $products): array
    {
        $query = $this->request->getParam('q');
        $query = is_string($query) && preg_match('//u', $query) === 1 ? trim(mb_substr($query, 0, 120)) : '';
        $category = $this->request->getParam('category');
        $categories = array_values(array_unique(array_column($products, 'category')));
        sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
        $category = in_array($category, $categories, true) ? $category : '';

        $matches = array_filter($products, static function (array $item) use ($query, $category): bool {
            if ($category !== '' && $category !== ($item['category'] ?? null)) {
                return false;
            }
            return $query === '' || mb_stripos(
                implode(' ', [$item['name'], $item['summary'], $item['module'], $item['package'] ?? '']),
                $query,
                0,
                'UTF-8'
            ) !== false;
        });
        usort($matches, static fn (array $first, array $second): int => strnatcasecmp($first['name'], $second['name']));
        return ['query' => $query, 'category' => $category, 'categories' => $categories, 'products' => $matches];
    }

    public function assessmentLabel(string $status): Phrase
    {
        return match ($status) {
            'compatible' => __('Compatible'),
            'configuration_required' => __('Configuration required'),
            'incompatible' => __('Incompatible'),
            default => __('Unverified'),
        };
    }

    public function categoryLabel(string $category): string
    {
        return ucwords(str_replace('-', ' ', $category));
    }
}
