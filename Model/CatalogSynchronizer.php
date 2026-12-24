<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\Core\Api\TransportInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Throwable;

class CatalogSynchronizer
{
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly StateStore $store,
        private readonly CatalogData $data,
        private readonly LockManagerInterface $lock,
        private readonly OfflineCentral $offline,
        private readonly string $stateKey = 'public_catalog',
        private readonly string $lockName = 'kramkit_core_public_catalog'
    ) {
    }

    public function catalog(): array
    {
        try {
            $state = $this->load();
            if ($state !== null) {
                return ['version' => $state['version'], 'updated_at' => $state['updated_at']] + $state['sections'];
            }
        } catch (Throwable) {
            return $this->offline->catalog();
        }
        return $this->offline->catalog();
    }

    public function sync(): array
    {
        $version = null;
        try {
            if (!$this->lock->lock($this->lockName, 0)) {
                return ['status' => 'busy', 'version' => $this->catalog()['version']];
            }
            try {
                $existing = $this->load();
                $version = $existing['version'] ?? null;
                return $this->refresh($existing);
            } finally {
                $this->lock->unlock($this->lockName);
            }
        } catch (Throwable) {
            return ['status' => 'unavailable', 'version' => $version];
        }
    }

    private function refresh(?array $existing): array
    {
        $headers = $existing === null ? [] : ['If-None-Match: ' . $existing['etag']];
        $response = $this->transport->send('GET', '/v1/catalog/manifest', '', $headers);
        $version = $existing['version'] ?? null;
        if ($response['status'] === 304 && $existing !== null) {
            return ['status' => 'unchanged', 'version' => $version];
        }
        if ($response['status'] !== 200) {
            $status = match ($response['status']) {
                304 => 'invalid',
                429 => 'rate_limited',
                default => 'unavailable',
            };
            return ['status' => $status, 'version' => $version];
        }

        $manifest = json_decode($response['body'], true, 8);
        $target = $manifest['version'] ?? null;
        $etag = $response['etag'];
        $deltaFrom = $manifest['delta_from'] ?? [];
        if (($manifest['schema'] ?? null) !== 1 || !is_int($target) || $target < 1 || ($version !== null && $target < $version)
            || !$this->etag($etag) || ($target !== $version && $etag === ($existing['etag'] ?? null))
            || !is_array($deltaFrom) || !array_is_list($deltaFrom) || count($deltaFrom) > 32
        ) {
            return ['status' => 'invalid', 'version' => $version];
        }
        foreach ($deltaFrom as $base) {
            if (!is_int($base) || $base < 1 || $base >= $target) {
                return ['status' => 'invalid', 'version' => $version];
            }
        }
        if ($target === $version) {
            if ($existing['etag'] !== $etag) {
                $existing['etag'] = $etag;
                $this->save($existing);
            }
            return ['status' => 'unchanged', 'version' => $version];
        }

        $path = '/v1/catalog/versions/' . $target;
        $sections = null;
        if ($existing !== null && in_array($version, $deltaFrom, true)) {
            $delta = $this->transport->send('GET', $path . '?from=' . $version);
            if ($delta['status'] === 429) {
                return ['status' => 'rate_limited', 'version' => $version];
            }
            $patch = $this->body($target, $delta);
            if ($patch !== null && ($patch['base'] ?? null) === $version) {
                $sections = $this->data->delta($existing['sections'], $patch['upsert'] ?? null, $patch['remove'] ?? null);
            }
        }

        if ($sections === null) {
            $full = $this->transport->send('GET', $path);
            if ($full['status'] !== 200) {
                return ['status' => $full['status'] === 429 ? 'rate_limited' : 'unavailable', 'version' => $version];
            }
            $body = $this->body($target, $full);
            $sections = $this->data->snapshot($body['sections'] ?? null);
        }
        if ($sections === null) {
            return ['status' => 'invalid', 'version' => $version];
        }

        $saved = $this->save([
            'version' => $target,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'etag' => $etag,
            'sections' => $sections,
        ]);
        return $saved ? ['status' => 'updated', 'version' => $target] : ['status' => 'invalid', 'version' => $version];
    }

    private function body(int $version, array $response): ?array
    {
        if ($response['status'] !== 200) {
            return null;
        }
        $body = json_decode($response['body'], true, 32);
        return ($body['schema'] ?? null) === 1 && ($body['version'] ?? null) === $version ? $body : null;
    }

    private function load(): ?array
    {
        $stored = $this->store->read($this->stateKey);
        if ($stored === null) {
            return null;
        }

        $data = json_decode($stored, true, 32);
        if (!is_int($data['version'] ?? null) || $data['version'] < 1 || !$this->etag($data['etag'] ?? null)
            || !is_string($data['updated_at'] ?? null)
        ) {
            return null;
        }
        $data['sections'] = $this->data->snapshot($data['sections'] ?? null);
        return $data['sections'] === null ? null : $data;
    }

    private function save(array $state): bool
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        if (strlen($json) > 2097152) {
            return false;
        }
        $this->store->write($this->stateKey, $json);
        return true;
    }

    private function etag(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:W\/)?"[!#-~]{1,120}"$/D', $value) === 1;
    }
}
