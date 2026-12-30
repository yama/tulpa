<?php

namespace Tests\Support;

use RuntimeException;

/**
 * 偽の SMTP サーバーが使う証明書と鍵。テストのプロセスごとに作り、終わりに消す（鍵をリポジトリに置かない）。
 * 本番の検査（証明書の確かめ）を外さずに送れるよう、信じる証明書のファイルも作る（MailConfig が接続に足す）
 */
final class FakeCertificates
{
    private const NAMES = ['trusted' => 'IP:127.0.0.1', 'untrusted' => 'IP:127.0.0.1', 'wrong-name' => 'DNS:other.example.com'];

    /** @var array<string, string> */
    private static array $paths = [];

    /**
     * @param  'trusted'|'untrusted'|'wrong-name'  $kind
     */
    public static function path(string $kind): string
    {
        if (self::$paths === []) {
            self::create();
        }

        return self::$paths[$kind];
    }

    /**
     * 信じる証明書のファイル。自己署名の untrusted は入れない
     */
    public static function authorities(): string
    {
        self::path('trusted');

        return self::$paths['authorities'];
    }

    private static function create(): void
    {
        $trusted = '';
        foreach (self::NAMES as $kind => $name) {
            [$certificate, $key] = self::make($name);
            self::$paths[$kind] = self::write($certificate.$key);
            $trusted .= $kind === 'untrusted' ? '' : $certificate;
        }
        self::$paths['authorities'] = self::write($trusted);
    }

    /**
     * @return array{string, string}
     */
    private static function make(string $name): array
    {
        $config = self::write("[req]\ndistinguished_name = dn\n[dn]\n[v3]\nsubjectAltName = {$name}\nbasicConstraints = CA:TRUE\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048, 'curve_name' => 'prime256v1'];
        $key = openssl_pkey_new($options);
        $request = $key === false ? false : openssl_csr_new(['commonName' => 'fake.example.com'], $key, $options);
        $signed = $request instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($request, null, $key, 2, $options, random_int(1, PHP_INT_MAX)) : false;
        if ($signed === false || ! openssl_x509_export($signed, $certificate) || ! openssl_pkey_export($key, $private, null, $options) || ! is_string($certificate) || ! is_string($private)) {
            throw new RuntimeException('偽の送信先の証明書を作れない: '.openssl_error_string());
        }

        return [$certificate, $private];
    }

    private static function write(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tulpa-cert-');
        if ($path === false || file_put_contents($path, $content) === false) {
            throw new RuntimeException('偽の送信先の証明書を書けない');
        }
        register_shutdown_function(fn (): bool => ! file_exists($path) || unlink($path));

        return $path;
    }
}
