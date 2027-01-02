<?php

declare(strict_types=1);

namespace App\Tests;

/** An issuer with a key made for the test. It writes tokens by hand, so that it can also write wrong ones. */
final readonly class TokenSigner
{
    private function __construct(private \OpenSSLAsymmetricKey $key, public string $algorithm) {}

    public static function es256(string $curve = 'prime256v1'): self
    {
        return new self(self::made(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]), 'ES256');
    }

    public static function rs256(int $bits = 2048): self
    {
        return new self(self::made(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]), 'RS256');
    }

    public function publicKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        \assert(\is_array($details) && \is_string($details['key']));

        return $details['key'];
    }

    public function privateKey(): string
    {
        openssl_pkey_export($this->key, $pem);
        \assert(\is_string($pem));

        return $pem;
    }

    /** @return array<string, string> as it stands in a registration */
    public function registered(string $id = 'k1'): array
    {
        return ['id' => $id, 'algorithm' => $this->algorithm, 'public_key' => $this->publicKey()];
    }

    /**
     * @param array<array-key, mixed>|string $claims
     * @param array<string, mixed> $header
     */
    public function sign(array|string $claims, array $header = []): string
    {
        $signed = self::unsigned($claims, $header + ['typ' => 'JWT', 'alg' => $this->algorithm, 'kid' => 'k1']);
        openssl_sign($signed, $signature, $this->key, \OPENSSL_ALGO_SHA256);
        \assert(\is_string($signature));

        return $signed . '.' . self::encoded($this->algorithm === 'ES256' ? self::twoNumbers($signature) : $signature);
    }

    /** @return array{string, string} the modulus and the exponent of a key for RSA */
    public function numbers(): array
    {
        $details = openssl_pkey_get_details($this->key);
        \assert(\is_array($details) && \is_array($details['rsa']) && \is_string($details['rsa']['n']) && \is_string($details['rsa']['e']));

        return [$details['rsa']['n'], $details['rsa']['e']];
    }

    /** A public key for RSA with any two numbers, as OpenSSL would not make it. */
    public static function rsaKeyOf(string $modulus, string $exponent): string
    {
        $der = static fn(string $tag, string $bytes): string => $tag . (\strlen($bytes) < 128 ? \chr(\strlen($bytes)) : "\x82" . pack('n', \strlen($bytes))) . $bytes;
        $numbers = $der("\x30", $der("\x02", "\0" . $modulus) . $der("\x02", \ord($exponent[0]) > 127 ? "\0" . $exponent : $exponent));
        $key = $der("\x30", $der("\x30", $der("\x06", "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\0") . $der("\x03", "\0" . $numbers));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($key), 64, "\n") . '-----END PUBLIC KEY-----';
    }

    /**
     * @param array<array-key, mixed>|string $claims
     * @param array<string, mixed> $header
     */
    public static function unsigned(array|string $claims, array $header): string
    {
        return self::encoded(json_encode($header, \JSON_THROW_ON_ERROR)) . '.' . self::encoded(\is_string($claims) ? $claims : json_encode($claims, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function encoded(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** OpenSSL writes them as DER, and a token has them one after the other with 32 bytes each. */
    private static function twoNumbers(string $der): string
    {
        $length = \ord($der[3]);

        return implode('', array_map(
            static fn(string $number): string => str_pad(ltrim($number, "\0"), 32, "\0", \STR_PAD_LEFT),
            [substr($der, 4, $length), substr($der, 6 + $length)],
        ));
    }

    /** @param array<string, int|string> $options */
    private static function made(array $options): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new($options);
        \assert($key instanceof \OpenSSLAsymmetricKey);

        return $key;
    }
}
