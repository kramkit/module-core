<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

/** The signing seed is injected separately into each environment's PHP processes. */
class EnvironmentKey
{
    public function publicKey(): ?string
    {
        $pair = $this->keyPair();
        return $pair === null ? null : base64_encode(sodium_crypto_sign_publickey($pair));
    }

    public function sign(
        string $method,
        string $target,
        #[\SensitiveParameter] string $body,
        #[\SensitiveParameter] string $token = ''
    ): array {
        $pair = $this->keyPair();
        if ($pair === null) {
            return [];
        }
        $id = hash('sha256', sodium_crypto_sign_publickey($pair));
        $time = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $message = implode("\n", [
            'kramkit-central-v1',
            $method,
            $target,
            $time,
            $nonce,
            $id,
            hash('sha256', $token),
            hash('sha256', $body),
        ]);
        $signature = sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($pair));

        return [
            'X-KramKit-Key-Id: ' . $id,
            'X-KramKit-Timestamp: ' . $time,
            'X-KramKit-Nonce: ' . $nonce,
            'X-KramKit-Signature: ' . base64_encode($signature),
        ];
    }

    private function keyPair(): ?string
    {
        $setting = getenv('KRAMKIT_CENTRAL_SIGNING_KEY', true);
        $seed = is_string($setting) && strlen($setting) === 44 ? base64_decode($setting, true) : false;
        return is_string($seed) && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES
            ? sodium_crypto_sign_seed_keypair($seed)
            : null;
    }
}
