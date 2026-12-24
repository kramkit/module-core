<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use KramKit\Core\Api\TransportInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Throwable;
use UnexpectedValueException;

class InventoryConnection
{
    private const STATE = 'store_inventory';
    private const LOCK = 'kramkit_core_store_inventory';
    private const SCOPES = ['inventory'];

    public function __construct(
        private readonly EnvironmentKey $key,
        private readonly TransportInterface $transport,
        private readonly EncryptorInterface $encryptor,
        private readonly StateStore $store,
        private readonly LockManagerInterface $lock,
        private readonly InstallationInventory $inventory,
        private readonly UpdateAssessment $assessment
    ) {
    }

    public function status(): array
    {
        $status = ['status' => 'offline', 'public_key' => null, 'hostname' => null, 'registered' => false];
        try {
            $status['public_key'] = $this->key->publicKey();
            $status['hostname'] = $this->inventory->hostname();
            $stored = $this->load();
            $status['registered'] = $stored !== null;
            $status['status'] = $this->state($stored, $status['public_key'], $status['hostname']);
            if ($status['status'] === 'connected') {
                $status['expires_at'] = $stored['expires_at'];
                $status['received_at'] = $stored['report']['received_at'] ?? null;
            }
        } catch (Throwable) {
            $status['status'] = 'unavailable';
        }
        return $status;
    }

    public function connect(#[\SensitiveParameter] string $code): array
    {
        if (!$this->token($code, 16, 512)) {
            return Protocol::result('invalid');
        }

        return $this->locked(function () use ($code): array {
            $publicKey = $this->key->publicKey();
            $hostname = $this->inventory->hostname();
            if ($publicKey === null || $hostname === null) {
                return Protocol::result('offline');
            }

            $response = $this->post('/v1/installation/connect', [
                'authorization_code' => $code,
                'public_key' => $publicKey,
                'hostname' => $hostname,
                'scopes' => self::SCOPES,
            ]);
            if ($response['status'] !== 'ok') {
                return Protocol::result($response['status']);
            }

            $grant = $response['data'];
            if (($grant['public_key'] ?? null) !== $publicKey || ($grant['scopes'] ?? null) !== self::SCOPES
                || (isset($grant['hostname']) && $grant['hostname'] !== $hostname)
                || !$this->validGrant($grant) || $grant['expires_at'] <= time()
            ) {
                return Protocol::result('invalid');
            }

            $this->save([
                'hostname' => $hostname,
                'public_key' => $publicKey,
                'customer_id' => $grant['customer_id'],
                'installation_id' => $grant['installation_id'],
                'token' => $grant['token'],
                'expires_at' => $grant['expires_at'],
                'scopes' => self::SCOPES,
                'consented_at' => time(),
                'report' => null,
            ]);
            return Protocol::result('ok');
        });
    }

    public function disconnect(): array
    {
        return $this->locked(function (): array {
            try {
                $stored = $this->load();
            } catch (Throwable) {
                $this->store->delete(self::STATE);
                return Protocol::result('unavailable', ['disconnected' => true]);
            }
            $this->store->delete(self::STATE);
            try {
                $status = $stored === null ? 'ok' : 'offline';
                if ($this->state($stored, $this->key->publicKey(), $this->inventory->hostname()) === 'connected') {
                    $status = $this->post('/v1/installation/disconnect', [], $stored['token'])['status'];
                }
            } catch (Throwable) {
                $status = 'unavailable';
            }
            return Protocol::result($status, ['disconnected' => true]);
        });
    }

    public function refresh(): array
    {
        return $this->locked(function (): array {
            $hostname = $this->inventory->hostname();
            $stored = $this->load();
            if ($this->state($stored, $this->key->publicKey(), $hostname) !== 'connected') {
                return Protocol::result('offline');
            }

            $payload = $this->inventory->payload($hostname);
            $body = $this->encode($payload);
            $response = $this->post('/v1/installation/inventory', $payload, $stored['token']);
            if (in_array($response['status'], ['unauthorized', 'forbidden'], true)) {
                $this->store->delete(self::STATE);
            }
            if ($response['status'] !== 'ok') {
                return Protocol::result($response['status']);
            }

            $data = $response['data'];
            $receivedAt = $data['received_at'] ?? null;
            $assessments = $this->assessment->validate($data['assessments'] ?? null, (array)$payload['modules']);
            if (!is_int($receivedAt) || $receivedAt <= 0 || $receivedAt < ($stored['report']['received_at'] ?? 0)
                || $assessments === null
            ) {
                return Protocol::result('invalid');
            }

            $stored['report'] = [
                'received_at' => $receivedAt,
                'profile' => hash('sha256', $body),
                'assessments' => $assessments,
            ];
            $this->save($stored);
            return Protocol::result('ok', ['received_at' => $receivedAt]);
        });
    }

    public function updates(): array
    {
        $updates = ['received_at' => null, 'assessments' => [], 'outdated' => false];
        try {
            $hostname = $this->inventory->hostname();
            $stored = $this->load();
            if ($this->state($stored, $this->key->publicKey(), $hostname) !== 'connected' || $stored['report'] === null) {
                return $updates;
            }

            $report = $stored['report'];
            $updates['received_at'] = $report['received_at'];
            $payload = $this->inventory->payload($hostname);
            if (hash('sha256', $this->encode($payload)) !== $report['profile']) {
                $updates['outdated'] = true;
                return $updates;
            }
            $updates['assessments'] = $this->assessment->validate($report['assessments'], (array)$payload['modules']) ?? [];
        } catch (Throwable) {
            $updates['outdated'] = $updates['received_at'] !== null;
        }
        return $updates;
    }

    private function state(?array $stored, ?string $publicKey, ?string $hostname): string
    {
        return match (true) {
            $stored === null || $publicKey === null || $hostname === null => 'offline',
            $stored['public_key'] !== $publicKey => 'key_mismatch',
            $stored['hostname'] !== $hostname => 'hostname_mismatch',
            $stored['expires_at'] <= time() => 'expired',
            default => 'connected',
        };
    }

    private function load(): ?array
    {
        $encrypted = $this->store->read(self::STATE);
        if ($encrypted === null) {
            return null;
        }

        $data = json_decode($this->encryptor->decrypt($encrypted), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !$this->validGrant($data) || !is_string($data['public_key'] ?? null)
            || ($data['scopes'] ?? null) !== self::SCOPES || !is_string($data['hostname'] ?? null)
            || !is_int($data['consented_at'] ?? null) || !array_key_exists('report', $data)
            || ($data['report'] !== null && (!is_int($data['report']['received_at'] ?? null)
                || !is_string($data['report']['profile'] ?? null) || !is_array($data['report']['assessments'] ?? null)))
        ) {
            throw new UnexpectedValueException('Invalid store connection state.');
        }
        return $data;
    }

    private function save(#[\SensitiveParameter] array $credentials): void
    {
        $this->store->write(self::STATE, $this->encryptor->encrypt($this->encode($credentials)));
    }

    private function encode(#[\SensitiveParameter] array $data): string
    {
        return json_encode((object)$data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
    }

    private function post(
        string $target,
        #[\SensitiveParameter] array $payload,
        #[\SensitiveParameter] string $token = ''
    ): array {
        $body = $this->encode($payload);
        $headers = $this->key->sign('POST', $target, $body, $token);
        if ($headers === []) {
            return Protocol::result('offline');
        }
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return Protocol::response($this->transport->send('POST', $target, $body, $headers));
    }

    private function locked(callable $operation): array
    {
        try {
            if (!$this->lock->lock(self::LOCK, 0)) {
                return Protocol::result('busy');
            }
            try {
                return $operation();
            } finally {
                $this->lock->unlock(self::LOCK);
            }
        } catch (Throwable) {
            return Protocol::result('unavailable');
        }
    }

    private function validGrant(#[\SensitiveParameter] array $grant): bool
    {
        return Protocol::id($grant['customer_id'] ?? null) && Protocol::id($grant['installation_id'] ?? null)
            && is_int($grant['expires_at'] ?? null) && $this->token($grant['token'] ?? null, 32, 2048);
    }

    private function token(mixed $value, int $min, int $max): bool
    {
        return is_string($value) && strlen($value) >= $min && strlen($value) <= $max
            && preg_match('/^[A-Za-z0-9._~-]+$/D', $value) === 1;
    }
}
