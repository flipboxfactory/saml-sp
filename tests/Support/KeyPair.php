<?php

declare(strict_types=1);

namespace flipbox\saml\sp\tests\Support;

use RobRichards\XMLSecLibs\XMLSecurityKey;

/**
 * A throwaway RSA key pair and self-signed certificate, so no key material is committed.
 */
final class KeyPair
{
    private static array $cache = [];

    public function __construct(
        public readonly string $privateKeyPem,
        public readonly string $certificatePem,
    ) {}

    /**
     * One key pair per name for the whole run: generating RSA keys is slow.
     */
    public static function named(string $name): self
    {
        return self::$cache[$name] ??= self::generate();
    }

    public static function generate(): self
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'saml-sp-test'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        openssl_pkey_export($key, $privateKeyPem);
        openssl_x509_export($certificate, $certificatePem);

        return new self($privateKeyPem, $certificatePem);
    }

    public function signingKey(string $algorithm = XMLSecurityKey::RSA_SHA256): XMLSecurityKey
    {
        $key = new XMLSecurityKey($algorithm, ['type' => 'private']);
        $key->loadKey($this->privateKeyPem);

        return $key;
    }

    /**
     * The certificate's base64 body, as metadata and signatures carry it.
     */
    public function certificateBody(): string
    {
        return trim(preg_replace('/-----[^-]+-----|\s+/', '', $this->certificatePem));
    }
}
