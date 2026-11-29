<?php

declare(strict_types=1);

namespace Tracksplash;

use RuntimeException;

/**
 * Authenticated symmetric encryption (AES-256-GCM) for per-user API credentials.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    /**
     * Encrypts plaintext using a 32-byte (64-char hex) key.
     */
    public static function encrypt(string $plaintext, string $hexKey): string
    {
        $key = self::decodeKey($hexKey);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts a payload produced by encrypt().
     */
    public static function decrypt(string $encoded, string $hexKey): string
    {
        $key = self::decodeKey($hexKey);
        $raw = base64_decode($encoded, true);

        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Invalid encrypted payload.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new RuntimeException('Decryption failed.');
        }

        return $plaintext;
    }

    private static function decodeKey(string $hexKey): string
    {
        $key = hex2bin(trim($hexKey));
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Invalid app_key: expected 64 hex characters (32 bytes).');
        }

        return $key;
    }
}
