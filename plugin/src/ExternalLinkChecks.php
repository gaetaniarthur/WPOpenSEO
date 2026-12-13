<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;

class ExternalLinkChecks
{
    private const AGENT = 'SEO Maxxing Link Audit';
    private const STORAGE = 'csgs_seo_external_link_checks_storage';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_external_link_checks';
    }

    public static function ready(): bool
    {
        return get_option(self::STORAGE) === '1';
    }

    /** Review is an editorial exception only. It never grants permission to fetch a URL. */
    public function review(string $url,string $hash,bool $safe): true|WP_Error
    {
        if (!hash_equals(hash('sha256',$url),$hash) || !self::eligible($url) || !$this->prepare())
            return new WP_Error('external_review','Confira o link e o armazenamento.');
        global $wpdb;
        if ($safe) {
            $query=$wpdb->prepare("INSERT INTO %i (url_hash,status,http_code,checked_at) VALUES (%s,'safe:external',0,UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE status=IF(LEFT(status,5)='safe:',status,CONCAT('safe:',status))", self::table(),$hash);
        } else {
            $query=$wpdb->prepare("UPDATE %i SET status=SUBSTRING(status,6) WHERE url_hash=%s AND LEFT(status,5)='safe:'",self::table(),$hash);
        }
        return $wpdb->query($query)!==false ? true : new WP_Error('review','Não foi possível salvar a revisão.');
    }

    public function check(string $url, string $hash, bool $batch = false): true|WP_Error
    {
        if (!self::eligible($url) || !hash_equals(hash('sha256', $url), $hash)) {
            return new WP_Error('external_url', 'Use uma URL externa HTTP ou HTTPS sem parâmetros e com porta padrão.');
        }
        global $wpdb;
        if (self::ready() && $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE url_hash=%s AND LEFT(status,5)='safe:'",self::table(),$hash))) {
            return $batch ? true : new WP_Error('reviewed','Desmarque o link como seguro para checar novamente.');
        }
        $allowed = $batch ? $this->allowed($url) : true;
        $code = $allowed === true ? $this->head($url) : 0;
        if ($batch && is_wp_error($code)) {
            $code = 0;
        }
        if (is_wp_error($code)) {
            return $code;
        }
        if (!$this->prepare()) {
            return new WP_Error('external_storage', 'O armazenamento da checagem externa está indisponível.');
        }
        $status = match (true) {
            $allowed === false => 'restricted',
            $code >= 200 && $code < 300 => 'ok',
            in_array($code, [301, 302, 303, 307, 308], true) => 'redirect',
            in_array($code, [404, 410], true) => 'broken',
            in_array($code, [401, 403, 405, 429], true) => 'restricted',
            default => 'unverified',
        };
        global $wpdb;
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (url_hash, status, http_code, checked_at) VALUES (%s, %s, %d, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE status = IF(LEFT(status,5)='safe:',status,%s), http_code = IF(LEFT(status,5)='safe:',http_code,%d), checked_at = IF(LEFT(status,5)='safe:',checked_at,UTC_TIMESTAMP())",
            self::table(), $hash, $status, $code, $status, $code,
        ));
        return $saved !== false ? true : new WP_Error('external_storage', 'O resultado não pôde ser salvo.');
    }

    public static function eligible(string $url): bool
    {
        $parts = PublicHttp::address($url);
        return $parts !== null && !isset($parts['query'])
            && strcasecmp($parts['host'], (string) wp_parse_url(home_url('/'), PHP_URL_HOST)) !== 0;
    }

    protected function connect(string $url, int $timeout): \CurlHandle|WP_Error
    {
        return PublicHttp::connect($url, $timeout);
    }

    protected function allowed(string $url): ?bool
    {
        $parts = wp_parse_url($url);
        $origin = $parts['scheme'] . '://' . $parts['host'];
        $key = 'csgs_seo_link_robots_' . md5($origin);
        $text = get_transient($key);
        if (!is_string($text)) {
            $handle = $this->connect($origin . '/robots.txt', 2500);
            if (is_wp_error($handle)) {
                return null;
            }
            $text = '';
            if (!curl_setopt_array($handle, [
                CURLOPT_USERAGENT => self::AGENT,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$text): int {
                    if (strlen($text) + strlen($data) > 512 * KB_IN_BYTES) {
                        return 0;
                    }
                    $text .= $data;
                    return strlen($data);
                },
            ]) || !curl_exec($handle)) {
                return null;
            }
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if (in_array($code, [404, 410], true)) {
                $text = '';
            } elseif ($code !== 200) {
                return null;
            }
            set_transient($key, $text, HOUR_IN_SECONDS);
        }
        return RobotsRules::test($text, $parts['path'] ?? '/', self::AGENT)['allowed'];
    }

    protected function head(string $url): int|WP_Error
    {
        $handle = $this->connect($url, 4000);
        if (is_wp_error($handle)) {
            return $handle;
        }
        $options = [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => self::AGENT,
        ];
        if (!curl_setopt_array($handle, $options)) {
            return new WP_Error('external_transport', 'Não foi possível configurar a conexão HTTP.');
        }
        $result = curl_exec($handle);
        $code = $result === false ? 0 : (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        return $code;
    }

    public function prepare(): bool
    {
        if (self::ready()) {
            return true;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            url_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            status varchar(20) NOT NULL,
            http_code smallint unsigned NOT NULL DEFAULT 0,
            checked_at datetime NOT NULL,
            PRIMARY KEY  (url_hash)
        ) $charset;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return false;
        }
        update_option(self::STORAGE, '1', true);
        return true;
    }
}
