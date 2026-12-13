<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class EditorialChanges
{
    public const LIMIT = 25;

    public function __construct(private readonly Settings $settings)
    {
    }

    public static function editable(int $id): ?WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof WP_Post && in_array($post->post_type, Settings::types(), true)
            && !in_array($post->post_status, ['trash', 'auto-draft', 'inherit'], true) && current_user_can('edit_post', $id)
            ? $post : null;
    }

    public function preview(array $posts, array $operations, array $values, array $controls): array
    {
        $clean = $this->settings->sanitizeFields($values);
        $patch = [];
        foreach ($controls as $field => $control) {
            $op = $operations[$field] ?? '';
            if ($op === 'clear') {
                $patch[$field] = null;
            } elseif ($op === 'set') {
                if (!isset($clean[$field])) {
                    throw new \InvalidArgumentException(sprintf('Informe um valor válido em %s ou selecione Limpar.', $control[0]));
                }
                $patch[$field] = $clean[$field];
            }
        }
        $rows = [];
        foreach ($posts as $post) {
            $before = self::read($post->ID);
            if ($before !== null && !is_array($before)) {
                throw new \InvalidArgumentException('Um conteúdo tem metadados inválidos. Corrija-o no editor antes de montar o lote.');
            }
            $after = $before ?? [];
            foreach ($patch as $field => $value) {
                if ($value === null) {
                    unset($after[$field]);
                } else {
                    $after[$field] = $value;
                }
            }
            if ($after !== ($before ?? [])) {
                $rows[$post->ID] = ['before' => $before, 'after' => $after];
            }
        }
        return $rows;
    }

    public static function store(string $mode, array $rows): string
    {
        $token = wp_generate_uuid4();
        $validity = $mode === 'undo' ? DAY_IN_SECONDS : 20 * MINUTE_IN_SECONDS;
        if (!set_transient(self::key($token), ['mode' => $mode, 'rows' => $rows], $validity)) {
            throw new \RuntimeException('Não foi possível guardar a operação.');
        }
        return $token;
    }

    public static function readToken(string $token, string $mode): array
    {
        $stored = wp_is_uuid($token, 4) ? get_transient(self::key($token)) : false;
        return is_array($stored) && $stored['mode'] === $mode ? $stored['rows'] : [];
    }

    public static function execute(string $token, string $mode): array
    {
        $rows = self::readToken($token, $mode);
        if (!$rows || !delete_transient(self::key($token))) {
            return ['completed' => [], 'rejected' => [], 'expired' => true];
        }
        $completed = [];
        $rejected = [];
        foreach ($rows as $id => $row) {
            $from = $row[$mode === 'undo' ? 'after' : 'before'];
            $to = $row[$mode === 'undo' ? 'before' : 'after'];
            if (!self::editable($id) || self::read($id) !== $from || !self::write($id, $from, $to)) {
                $rejected[] = $id;
                continue;
            }
            $completed[$id] = $row;
        }
        return compact('completed', 'rejected') + ['expired' => false];
    }

    private static function key(string $token): string
    {
        return 'csgs_seo_edit_' . get_current_user_id() . '_' . $token;
    }

    private static function read(int $id): mixed
    {
        $values = get_post_meta($id, Settings::META, false);
        return match (count($values)) {
            0 => null,
            1 => reset($values),
            default => false,
        };
    }

    private static function write(int $id, ?array $from, ?array $to): bool
    {
        if ($from === null) {
            return (bool) add_post_meta($id, Settings::META, wp_slash($to), true);
        }
        if ($to === null) {
            return delete_post_meta($id, Settings::META, $from);
        }
        return update_post_meta($id, Settings::META, wp_slash($to), $from) !== false;
    }
}
