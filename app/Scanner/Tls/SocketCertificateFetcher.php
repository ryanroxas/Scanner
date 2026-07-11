<?php

declare(strict_types=1);

namespace App\Scanner\Tls;

use DateTimeImmutable;
use RuntimeException;

class SocketCertificateFetcher implements CertificateFetcher
{
    public function fetch(string $host, int $port = 443): CertificateInfo
    {
        // verify_peer is intentionally false: this is a passive expiry/CN inspector, so we must complete the
        // handshake even against expired/self-signed/mis-issued certs to REPORT them. No trust decision is
        // made on this connection.
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false]]);
        $client = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            (float) config('scanner.http_timeout', 10),
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($client === false) {
            throw new RuntimeException("TLS connect to {$host}:{$port} failed: {$errstr}");
        }

        $params = stream_context_get_params($client);
        fclose($client);

        $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate']);

        if ($cert === false) {
            throw new RuntimeException("Failed to parse TLS certificate for {$host}");
        }

        $notAfter = (new DateTimeImmutable)->setTimestamp((int) $cert['validTo_time_t']);

        return new CertificateInfo($notAfter, $cert['subject']['CN'] ?? $host);
    }
}
