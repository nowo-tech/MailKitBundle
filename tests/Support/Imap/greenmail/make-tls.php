<?php

declare(strict_types=1);

/*
 * Throw-away TLS material of the GreenMail integration test (2.14.0): a test CA and a server certificate for the
 * names `imap.test` and `greenmail`, generated on every run into the given directory (never committed). The PKCS#12
 * password is a fixed, public test value: it protects nothing.
 *
 *   php tests/Support/Imap/greenmail/make-tls.php var/imap-tls
 */

$dir = $argv[1] ?? 'var/imap-tls';
if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
    throw new RuntimeException('Cannot create ' . $dir);
}
$config = tempnam(sys_get_temp_dir(), 'mk-tls');
if ($config === false) {
    throw new RuntimeException('No temporary file.');
}
file_put_contents($config, <<<'CNF'
    [req]
    distinguished_name = dn
    [dn]
    [ca]
    basicConstraints = critical, CA:TRUE
    keyUsage = critical, keyCertSign, cRLSign
    subjectKeyIdentifier = hash
    [server]
    basicConstraints = critical, CA:FALSE
    keyUsage = critical, digitalSignature, keyEncipherment
    extendedKeyUsage = serverAuth
    subjectAltName = DNS:imap.test, DNS:greenmail
    CNF);
$options = static fn (string $section): array => ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => $section, 'private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA];

$caKey = openssl_pkey_new($options('ca'));
$caCsr = $caKey === false ? false : openssl_csr_new(['commonName' => 'MailKit throw-away test CA'], $caKey, $options('ca'));
if ($caKey === false || !$caCsr instanceof OpenSSLCertificateSigningRequest) {
    throw new RuntimeException('Test CA key or request failed.');
}
$caCert = openssl_csr_sign($caCsr, null, $caKey, 2, $options('ca'), random_int(1, \PHP_INT_MAX));

$key = openssl_pkey_new($options('server'));
$csr = $key === false ? false : openssl_csr_new(['commonName' => 'imap.test'], $key, $options('server'));
if ($key === false || !$csr instanceof OpenSSLCertificateSigningRequest || $caCert === false) {
    throw new RuntimeException('Server key, request or test CA failed.');
}
$cert = openssl_csr_sign($csr, $caCert, $caKey, 2, $options('server'), random_int(1, \PHP_INT_MAX));
unlink($config);

if ($cert === false || !openssl_x509_export($caCert, $caPem) || !openssl_pkcs12_export($cert, $p12, $key, 'mailkit-test', ['extracerts' => [$caCert], 'friendly_name' => 'greenmail'])) {
    throw new RuntimeException('TLS generation failed.');
}
file_put_contents($dir . '/ca.pem', $caPem);
file_put_contents($dir . '/server.p12', $p12);
chmod($dir . '/server.p12', 0o644);
echo "TLS material written to {$dir}\n";
