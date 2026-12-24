<?php
declare(strict_types=1);

namespace KramKit\Core\ViewModel;

use KramKit\Core\Model\InventoryConnection;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;

class InventoryStatus implements ArgumentInterface
{
    public function __construct(private readonly InventoryConnection $inventory)
    {
    }

    public function status(): array
    {
        $status = $this->inventory->status();
        $key = $status['public_key'] === null ? false : base64_decode($status['public_key'], true);
        $status['fingerprint'] = $key === false ? null : substr(hash('sha256', $key), 0, 16);
        return $status;
    }

    public function label(array $status): Phrase
    {
        return match ($status['status']) {
            'connected' => __('Inventory sharing authorized'),
            'expired' => __('Authorization expired'),
            'key_mismatch' => __('The stored connection belongs to another signing key'),
            'hostname_mismatch' => __('The stored connection belongs to another hostname'),
            'unavailable' => __('Local connection status unavailable'),
            default => __('Inventory sharing disconnected'),
        };
    }
}
