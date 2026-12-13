<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Private, per-site records. This table is never part of a portable backup. */
final class WorkStore
{
    private const VERSION = '1';
    private const READY = 'csgs_seo_work_version';
    private static array $checked = [];
    private static array $keys = [];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_work';
    }

    public static function install(): void
    {
        global $wpdb;
        $table = self::table();
        if (isset(self::$checked[$table])) {
            return;
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('Ative a extensão Sodium antes de usar o armazenamento privado.');
        }
        self::key();
        if (get_option(self::READY) !== self::VERSION) {
            // DDL must never run inside a business transaction.
            self::query("CREATE TABLE IF NOT EXISTS %i (
                kind varchar(32) CHARACTER SET ascii NOT NULL,
                token varchar(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                parent_id varchar(96) CHARACTER SET ascii NOT NULL DEFAULT '',
                status varchar(20) CHARACTER SET ascii NOT NULL,
                actor bigint unsigned NOT NULL, created bigint unsigned NOT NULL,
                modified bigint unsigned NOT NULL, due bigint unsigned NOT NULL DEFAULT 0,
                revision bigint unsigned NOT NULL DEFAULT 1, body longblob NOT NULL,
                PRIMARY KEY(kind, token), KEY queue(kind,status,due),
                KEY children(kind,parent_id,token), KEY recent(kind,created)
            ) ENGINE=InnoDB ".$wpdb->get_charset_collate(), $table);
            update_option(self::READY, self::VERSION, false);
        }
        self::$checked[$table] = true;
        LinkExports::ensureCleanup();
    }

    public static function ready(): bool
    {
        return get_option(self::READY) === self::VERSION;
    }

    private static function key(): string
    {
        $site = self::table();
        return self::$keys[$site] ??= hash_hkdf('sha256', wp_salt('auth'), SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            'seo-maxxing/private-store/'.$site, wp_salt('secure_auth'));
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE |
            JSON_PRESERVE_ZERO_FRACTION, 100);
    }

    public static function sign(string $data): string
    {
        return hash_hmac('sha256', $data, self::key());
    }

    private static function seal(string $kind, string $id, array $body): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $data = self::json([$kind, $id, $body]);
        return base64_encode($nonce.sodium_crypto_secretbox($data, $nonce, self::key()));
    }

    public static function open(array $row): array
    {
        $raw = base64_decode($row['body'], true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!is_string($raw) || strlen($raw) <= $size ||
            ($data = sodium_crypto_secretbox_open(substr($raw, $size), substr($raw, 0, $size), self::key())) === false) {
            throw new RuntimeException('A cópia local não pôde ser autenticada. Confira a chave da instalação.');
        }
        [$kind, $id, $body] = json_decode($data, true, 100, JSON_THROW_ON_ERROR);
        if ($kind !== $row['kind'] || $id !== $row['token']) {
            throw new RuntimeException('Identidade da cópia divergente.');
        }
        $row['body'] = $body;
        return $row;
    }

    public static function query(string $sql, mixed ...$args): int
    {
        global $wpdb;
        $result = $wpdb->query($args ? $wpdb->prepare($sql, $args) : $sql);
        if ($result === false) {
            throw new RuntimeException('Não foi possível confirmar a operação no banco local.');
        }
        return (int) $result;
    }

    public static function rows(string $sql, mixed ...$args): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql, ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException('Não foi possível conferir os registros no banco local.');
        }
        return $rows;
    }

    public static function put(string $kind, string $id, array $body, string $status = 'ready',
        string $parent = '', int $due = 0, ?int $actor = null, bool $ifMissing = false): bool
    {
        self::install();
        if (!preg_match('/^[a-z0-9_-]{1,32}$/D',$kind) || !preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D',$id)
            || strlen($parent)>96 || strlen($status)>20) {
            throw new RuntimeException('Identificador de operação inválido.');
        }
        $suffix = $ifMissing ? ' ON DUPLICATE KEY UPDATE token=token' : '';
        return self::query("INSERT INTO %i (kind,token,parent_id,status,actor,created,modified,due,body)
                VALUES (%s,%s,%s,%s,%d,%d,%d,%d,%s)$suffix", self::table(), $kind, $id, $parent, $status,
                $actor ?? get_current_user_id(), time(), time(), $due, self::seal($kind, $id, $body)) === 1;
    }

    public static function get(string $kind, string $id, bool $lock = false): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $row = self::rows('SELECT * FROM %i WHERE kind=%s AND token=%s'.($lock ? ' FOR UPDATE' : ''),
            self::table(), $kind, $id)[0] ?? null;
        return $row ? self::open($row) : null;
    }

    /** Compare-and-swap, including transitions to terminal states. */
    public static function save(array $row, array $body, string $status, int $due = 0): void
    {
        if (self::query('UPDATE %i SET status=%s,body=%s,modified=%d,due=%d,revision=revision+1
            WHERE kind=%s AND token=%s AND revision=%d', self::table(), $status,
            self::seal($row['kind'],$row['token'],$body), time(), $due, $row['kind'], $row['token'], $row['revision'])!==1) {
            throw new RuntimeException('Outra execução modificou este trabalho. Atualize a página.');
        }
    }

    public static function listing(string $kind, int $limit = 20, ?string $parent = null, ?string $status = null,
        int $offset = 0, ?int $actor = null): array
    {
        if (!self::ready()) {
            return [];
        }
        $params = [self::table(),$kind];
        $filter = '';
        foreach (['parent_id'=>$parent,'status'=>$status,'actor'=>$actor] as $key=>$value) {
            if ($value!==null) {
                $filter.=" AND $key=%s";
                $params[]=$value;
            }
        }
        $order = $parent === null ? 'created DESC,token DESC' : 'token';
        return array_map([self::class,'open'], self::rows("SELECT * FROM %i WHERE kind=%s$filter
            ORDER BY $order LIMIT %d OFFSET %d", ...[...$params, max(1,min($limit,1000)), max(0,$offset)]));
    }

    public static function remove(string $kind, string $id): void
    {
        self::query('DELETE FROM %i WHERE kind=%s AND token=%s',self::table(),$kind,$id);
    }

    public static function removeChildren(string $kind, string $id): void
    {
        if ($id==='') {
            throw new RuntimeException('É necessário indicar o lote.');
        }
        self::query('DELETE FROM %i WHERE kind=%s AND parent_id=%s',self::table(),$kind,$id);
    }

    public static function lock(string $name, callable $run, int $seconds=0): mixed
    {
        global $wpdb;
        $key = 'sx_'.substr(hash('sha256',DB_NAME.'|'.$wpdb->prefix.'|'.$name),0,55);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $key, $seconds)) !== 1) {
            throw new RuntimeException('Outro processo está trabalhando neste lote. Aguarde a conclusão.');
        }
        try {
            return $run();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    public static function transactional(array $tables): void
    {
        $names = array_unique([...$tables,self::table()]);
        $slots = implode(',',array_fill(0,count($names),'%s'));
        $rows = self::rows("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ($slots)",...array_values($names));
        if (count($rows)!==count($names) || array_filter($rows,static fn($r)=>strtolower($r['ENGINE'])!=='innodb')) {
            throw new RuntimeException('A operação exige todas as tabelas locais em InnoDB.');
        }
    }
}
