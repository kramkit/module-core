<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use KramKit\AiAssistant\Model\Provider\Settings;
use KramKit\Core\Api\TransportInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Throwable;
use UnexpectedValueException;

class Connection
{
    public const SCOPES = ['chat', 'support', 'inventory'];

    private const STATE = 'connection';
    private const LOCK = 'kramkit_core_connection';

    public function __construct(
        private readonly EnvironmentKey $key,
        private readonly TransportInterface $transport,
        private readonly EncryptorInterface $encryptor,
        private readonly StateStore $store,
        private readonly LockManagerInterface $lock,
        private readonly Settings $settings
    ) {
    }

    public function status(): array
    {
        $status = ['status' => 'offline', 'public_key' => null];
        try {
            $publicKey = $this->key->publicKey();
            $status['public_key'] = $publicKey;
            $credentials = $this->storedCredentials();
            if ($credentials !== null) {
                $status['status'] = match (true) {
                    $publicKey === null => 'offline',
                    $credentials['public_key'] !== $publicKey => 'key_mismatch',
                    $credentials['expires_at'] <= time() => 'expired',
                    default => 'connected',
                };
                foreach (['customer_id', 'installation_id', 'expires_at', 'scopes', 'consented_at', 'inventory_synced_at'] as $field) {
                    $status[$field] = $credentials[$field];
                }
            }
        } catch (Throwable) {
            $status['status'] = 'unavailable';
        }

        return $status;
    }

    public function connect(
        #[\SensitiveParameter] string $authorizationCode,
        array $scopes,
        bool $preserveOtherScopes = false
    ): array {
        if (!$this->token($authorizationCode, 16, 512) || !$this->validScopes($scopes)) {
            return Protocol::result('invalid');
        }
        $publicKey = $this->key->publicKey();
        if ($publicKey === null) {
            return Protocol::result('offline');
        }

        return $this->locked(function () use ($authorizationCode, $scopes, $publicKey, $preserveOtherScopes): array {
            $existingScopes = $preserveOtherScopes ? $this->storedCredentials()['scopes'] ?? [] : [];
            if (array_diff($existingScopes, $scopes) !== []) {
                return Protocol::result('other_scopes');
            }

            $response = $this->send('/v1/installation/connect', [
                'authorization_code' => $authorizationCode,
                'public_key' => $publicKey,
                'scopes' => $scopes,
            ]);
            if ($response['status'] !== 'ok') {
                return $response;
            }

            $data = $response['data'];
            if (!Protocol::id($data['customer_id'] ?? null)
                || !Protocol::id($data['installation_id'] ?? null)
                || !$this->token($data['token'] ?? null, 32, 2048)
                || ($data['public_key'] ?? null) !== $publicKey
                || !is_int($data['expires_at'] ?? null) || $data['expires_at'] <= time()
                || !$this->validScopes($data['scopes'] ?? null)
                || array_diff($data['scopes'], $scopes) !== []
                || array_diff($existingScopes, $data['scopes']) !== []
            ) {
                return Protocol::result('invalid');
            }

            $this->save([
                'customer_id' => $data['customer_id'],
                'installation_id' => $data['installation_id'],
                'token' => $data['token'],
                'public_key' => $publicKey,
                'expires_at' => $data['expires_at'],
                'scopes' => $data['scopes'],
                'consented_at' => time(),
                'inventory_synced_at' => null,
            ]);

            return Protocol::result('ok');
        });
    }

    public function disconnect(bool $chatOnly = false, bool $includeSupport = false): array
    {
        return $this->locked(function () use ($chatOnly, $includeSupport): array {
            try {
                $stored = $this->storedCredentials();
            } catch (Throwable) {
                if ($chatOnly) {
                    return Protocol::result('unavailable');
                }
                $stored = null;
            }
            $managed = $includeSupport ? ['chat', 'support'] : ['chat'];
            if ($chatOnly && array_diff($stored['scopes'] ?? [], $managed) !== []) {
                return Protocol::result('other_scopes');
            }

            $this->store->delete(self::STATE);
            if ($stored === null) {
                return Protocol::result('ok', ['disconnected' => true]);
            }

            try {
                $status = $this->usable($stored, $this->key->publicKey())
                    ? $this->send('/v1/installation/disconnect', [], $stored['token'])['status']
                    : ($chatOnly ? 'offline' : 'ok');
            } catch (Throwable) {
                $status = 'unavailable';
            }
            return Protocol::result($status, ['disconnected' => true]);
        });
    }

    public function chatScope(): ?string
    {
        try {
            $credentials = $this->activeCredentials();
            return $credentials !== null && in_array('chat', $credentials['scopes'], true)
                ? $this->conversationScope($credentials) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function authorized(
        string $operation,
        #[\SensitiveParameter] array $payload,
        ?string $conversationScope = null
    ): array {
        if (!isset(Protocol::OPERATIONS[$operation])) {
            return Protocol::result('invalid');
        }

        if ($operation === 'chat') {
            try {
                if (!$this->settings->enabled() || $this->settings->mode() !== 'shared') {
                    return Protocol::result('forbidden');
                }
            } catch (Throwable) {
                return Protocol::result('forbidden');
            }
        }
        [$target, $scope] = Protocol::OPERATIONS[$operation];
        return $this->locked(function () use ($operation, $target, $scope, $payload, $conversationScope): array {
            $credentials = $this->activeCredentials();
            if ($credentials === null) {
                return Protocol::result('offline');
            }
            if (!in_array($scope, $credentials['scopes'], true)) {
                return Protocol::result('forbidden');
            }
            if ($conversationScope !== null && !hash_equals($this->conversationScope($credentials), $conversationScope)) {
                return Protocol::result('connection_changed');
            }

            $result = $this->send($target, $payload, $credentials['token']);
            if ($operation === 'inventory.sync' && $result['status'] === 'ok') {
                $credentials['inventory_synced_at'] = time();
                $this->save($credentials);
            }
            return $result;
        });
    }

    private function activeCredentials(): ?array
    {
        $publicKey = $this->key->publicKey();
        $credentials = $publicKey === null ? null : $this->storedCredentials();
        return $credentials !== null && $this->usable($credentials, $publicKey) ? $credentials : null;
    }

    private function usable(#[\SensitiveParameter] array $credentials, ?string $publicKey): bool
    {
        return $credentials['public_key'] === $publicKey && $credentials['expires_at'] > time();
    }

    private function conversationScope(#[\SensitiveParameter] array $credentials): string
    {
        return hash('sha256', implode("\0", [
            $credentials['public_key'],
            $credentials['customer_id'],
            $credentials['installation_id'],
            $credentials['token'],
        ]));
    }

    private function storedCredentials(): ?array
    {
        $stored = $this->store->read(self::STATE);
        if ($stored === null) {
            return null;
        }
        $data = json_decode($this->encryptor->decrypt($stored), true, 16);
        if (!is_array($data) || !is_string($data['public_key'] ?? null)
            || !is_int($data['expires_at'] ?? null)
            || !$this->token($data['token'] ?? null, 32, 2048)
            || !Protocol::id($data['customer_id'] ?? null)
            || !Protocol::id($data['installation_id'] ?? null)
            || !$this->validScopes($data['scopes'] ?? null)
            || !is_int($data['consented_at'] ?? null)
        ) {
            throw new UnexpectedValueException();
        }

        $data['inventory_synced_at'] = is_int($data['inventory_synced_at'] ?? null)
            ? $data['inventory_synced_at'] : null;
        return $data;
    }

    private function save(#[\SensitiveParameter] array $credentials): void
    {
        $this->store->write(
            self::STATE,
            $this->encryptor->encrypt(json_encode($credentials, JSON_THROW_ON_ERROR))
        );
    }

    private function send(
        string $target,
        #[\SensitiveParameter] array $payload,
        #[\SensitiveParameter] string $token = ''
    ): array {
        $body = json_encode((object)$payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
        $headers = $this->key->sign('POST', $target, $body, $token);
        if ($headers === []) {
            return Protocol::result('offline');
        }
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        return Protocol::response(
            $this->transport->send('POST', $target, $body, $headers),
            $target === Protocol::OPERATIONS['chat'][0]
        );
    }

    private function locked(callable $operation): array
    {
        try {
            if (!$this->lock->lock(self::LOCK, 0)) {
                return Protocol::result('unavailable');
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

    private function validScopes(mixed $scopes): bool
    {
        if (!is_array($scopes) || !array_is_list($scopes) || $scopes === [] || count($scopes) > count(self::SCOPES)) {
            return false;
        }
        foreach ($scopes as $scope) {
            if (!in_array($scope, self::SCOPES, true)) {
                return false;
            }
        }
        return count(array_unique($scopes)) === count($scopes);
    }

    private function token(mixed $value, int $min, int $max): bool
    {
        return is_string($value) && strlen($value) >= $min && strlen($value) <= $max
            && preg_match('/^[A-Za-z0-9._~-]+$/D', $value) === 1;
    }
}
