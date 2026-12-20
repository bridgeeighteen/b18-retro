<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\ApiException;
use B18Retro\Exception\CryptoException;

/**
 * Deep module for pre-shared client channel keys.
 *
 * It owns key lookup and cipher resolution for both sides of the channel-key seam:
 * unsealing handshake nonces and sealing Matrix credentials. Callers never see raw
 * key bytes or construct FieldCipher instances. Decoding and validation of the
 * configured keys happen once in Configuration.
 */
final class ChannelKeyRing
{
    /** @var array<string, FieldCipher> */
    private array $ciphers = [];

    /**
     * @param array<string, string> $rawKeys Raw 32-byte keys indexed by client channel.
     */
    public function __construct(array $rawKeys)
    {
        foreach ($rawKeys as $channel => $rawKey) {
            $this->ciphers[(string) $channel] = new FieldCipher($rawKey);
        }
    }

    /**
     * @throws ApiException 422 unknown_channel
     * @throws CryptoException When the client nonce ciphertext is invalid.
     */
    public function unsealNonce(string $channel, string $encodedNonce): string
    {
        if (!isset($this->ciphers[$channel])) {
            throw new ApiException(422, 'unknown_channel', '未知或未配置的客户端通道');
        }

        return $this->ciphers[$channel]->decrypt($encodedNonce);
    }

    /**
     * @throws ApiException 500 channel_key_missing
     */
    public function sealForClient(string $channel, string $plaintext): string
    {
        if (!isset($this->ciphers[$channel])) {
            throw new ApiException(500, 'channel_key_missing', '通道密钥未配置');
        }

        return $this->ciphers[$channel]->encrypt($plaintext);
    }
}
