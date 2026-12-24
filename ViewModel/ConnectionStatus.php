<?php
declare(strict_types=1);

namespace KramKit\Core\ViewModel;

use KramKit\Core\Model\Connection;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;

class ConnectionStatus implements ArgumentInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getStatus(): array
    {
        $status = $this->connection->status();
        $scopes = $status['scopes'] ?? [];
        $status['other_scopes'] = array_diff($scopes, ['chat', 'support']) !== [];
        $publicKey = $status['public_key'] === null ? false : base64_decode($status['public_key'], true);
        $status['fingerprint'] = $publicKey === false ? null : substr(hash('sha256', $publicKey), 0, 16);
        return $status;
    }

    public function getLabel(array $status): Phrase
    {
        return match ($status['status']) {
            'connected' => match (true) {
                in_array('chat', $status['scopes'], true) && in_array('support', $status['scopes'], true)
                    => __('Shared AI chat and support authorized'),
                in_array('chat', $status['scopes'], true) => __('Shared AI chat authorized'),
                in_array('support', $status['scopes'], true) => __('Support authorized'),
                default => __('Connected for other scopes'),
            },
            'expired' => __('Connection expired'),
            'key_mismatch' => __('Connection belongs to a different signing key'),
            'unavailable' => __('Connection state unavailable'),
            default => $status['public_key'] === null ? __('Deployment signing key unavailable') : __('Disconnected'),
        };
    }
}
