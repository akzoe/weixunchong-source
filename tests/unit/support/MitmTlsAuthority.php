<?php

declare(strict_types=1);

/**
 * 测试用自签 CA + SAN 服务器证书生成器（纯 openssl_*，不依赖 openssl CLI）。
 *
 * 供 MITM https-connect-proxy.php fixture 使用：worker 子进程以
 * `-d openssl.cafile=<ca.pem>` 信任该 CA，libcurl 校验被终结端证书的
 * host SAN 一致即可完整走通 V3 签名请求 → 受控 JSON 响应链路。
 */
final class MitmTlsAuthority
{
    /** @var array{ca:string,cert:string,key:string}|null */
    private static $last = null;

    /**
     * @param string[] $sans 需要签进 leaf SAN 的 DNS 名
     * @return array{ca:string,cert:string,key:string} 生成文件绝对路径
     */
    public static function issue(string $dir, array $sans): array
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException("MitmTlsAuthority: cannot create dir {$dir}");
        }
        if (!function_exists('openssl_pkey_new')) {
            throw new RuntimeException('MitmTlsAuthority: openssl extension required');
        }

        $caKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($caKey === false) {
            throw new RuntimeException('MitmTlsAuthority: CA keygen failed');
        }
        $caCsr = openssl_csr_new(['commonName' => 'WXC Test MITM CA'], $caKey);
        $caCert = openssl_csr_sign($caCsr, null, $caKey, 3650, ['digest_alg' => 'sha256']);

        $sanList = implode(',', array_map(static function (string $name): string {
            return 'DNS:' . $name;
        }, $sans));
        $cnf = tempnam(sys_get_temp_dir(), 'wxc_ocnf_');
        file_put_contents($cnf, implode("\n", [
            '[req]',
            'distinguished_name=dn',
            '[dn]',
            '[v3_req]',
            'subjectAltName=' . $sanList,
            'basicConstraints=CA:FALSE',
            'keyUsage=digitalSignature,keyEncipherment',
            'extendedKeyUsage=serverAuth',
            '',
        ]));

        $leafKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $leafCsr = openssl_csr_new(
            ['commonName' => $sans[0] ?? 'localhost'],
            $leafKey,
            ['config' => $cnf, 'req_extensions' => 'v3_req']
        );
        $leafCert = openssl_csr_sign($leafCsr, $caCert, $caKey, 3650, [
            'digest_alg'       => 'sha256',
            'config'           => $cnf,
            'x509_extensions'  => 'v3_req',
        ]);
        @unlink($cnf);
        if ($leafCert === false) {
            throw new RuntimeException('MitmTlsAuthority: leaf sign failed');
        }

        openssl_x509_export($caCert, $caPem);
        openssl_x509_export($leafCert, $leafPem);
        openssl_pkey_export($leafKey, $leafKeyPem);

        $paths = [
            'ca'   => $dir . '/mitm_ca.pem',
            'cert' => $dir . '/mitm_leaf.pem',
            'key'  => $dir . '/mitm_leaf.key',
        ];
        file_put_contents($paths['ca'], (string) $caPem);
        file_put_contents($paths['cert'], (string) $leafPem);
        file_put_contents($paths['key'], (string) $leafKeyPem);

        self::$last = $paths;
        return $paths;
    }
}
