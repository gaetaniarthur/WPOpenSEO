<?php

declare(strict_types=1);

namespace Csgs\Seo;

use CurlHandle;
use WP_Error;
use WP_Http;

final class PublicHttp
{
    public static function address(string $url): ?array
    {
        if (strlen($url) > 2048 || preg_match('~[\\\\\x00-\x20\x7f]~', $url)) {
            return null;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        $host = $parts['host'] ?? '';
        $port = $parts['scheme'] === 'https' ? 443 : 80;
        if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $host)
            || ($parts['port'] ?? $port) !== $port) {
            return null;
        }
        return $parts + ['port' => $port];
    }

    public static function connect(string $url, int $timeout): CurlHandle|WP_Error
    {
        $parts = self::address($url);
        if ($parts === null) {
            return new WP_Error('external_url', 'Informe uma URL HTTP ou HTTPS pública.');
        }
        if ((new WP_Http())->block_request($url)) {
            return new WP_Error('external_access', 'O WordPress bloqueou a conexão HTTP externa.');
        }
        if (!function_exists('curl_init')) {
            return new WP_Error('external_transport', 'As requisições externas requerem a extensão cURL.');
        }
        $host = $parts['host'];
        $address = gethostbyname($host);
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            return new WP_Error('external_host', 'O domínio precisa resolver para um IPv4 público.');
        }
        $port = $parts['port'];
        $handle = curl_init($url);
        if ($handle === false) {
            return new WP_Error('external_transport', 'Não foi possível iniciar a conexão HTTP.');
        }
        $options = [
            CURLOPT_RESOLVE => ["$host:$port:$address"],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeout, 2000),
            CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'HTTP,HTTPS';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (!curl_setopt_array($handle, $options)) {
            return new WP_Error('external_transport', 'Não foi possível configurar a conexão HTTP.');
        }
        return $handle;
    }
}
