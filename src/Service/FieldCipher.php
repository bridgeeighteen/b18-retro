<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\CryptoException;
use SodiumException;

/**
 * XChaCha20-Poly1305 field encryption, output = base64(nonce . ciphertext . tag).
 */
final class FieldCipher
{
    public const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    private const TAG_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    public function __construct(
        private readonly string $key,
    ) {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new \InvalidArgumentException('FieldCipher key must be exactly ' . self::KEY_BYTES . ' bytes');
        }
    }

    public static function decodeBase64Key(string $encoded): string
    {
        $raw = base64_decode(trim($encoded), true);
        if ($raw === false || strlen($raw) !== self::KEY_BYTES) {
            throw new \InvalidArgumentException('Key must be base64 encoded and exactly ' . self::KEY_BYTES . ' bytes');
        }

        return $raw;
    }

    public static function generateKeyBase64(): string
    {
        return base64_encode(random_bytes(self::KEY_BYTES));
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        try {
            $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, '', $nonce, $this->key);
        } catch (SodiumException $e) {
            throw new CryptoException('Field encryption failed', 0, $e);
        }

        return base64_encode($nonce . $cipher);
    }

    public function decrypt(string $encoded): string
    {
        if ($encoded === '') {
            throw new CryptoException('Ciphertext is empty');
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false) {
            throw new CryptoException('Ciphertext is not valid base64');
        }
        if (strlen($raw) < self::NONCE_BYTES + self::TAG_BYTES) {
            throw new CryptoException('Ciphertext is truncated');
        }

        $nonce = substr($raw, 0, self::NONCE_BYTES);
        $cipher = substr($raw, self::NONCE_BYTES);
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, '', $nonce, $this->key);
        } catch (SodiumException $e) {
            throw new CryptoException('Field decryption failed', 0, $e);
        }
        if ($plain === false) {
            throw new CryptoException('Field decryption failed');
        }

        return $plain;
    }
}
