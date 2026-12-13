<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class ExternalLinkBatch
{
    public const EVENT = 'csgs_seo_external_batch';
    public const OPTION = 'csgs_seo_external_job';
    public const HISTORY = 'csgs_seo_external_runs';
    private const SIZE = 3;

    public function __construct(private readonly LinkAudit $audit, private readonly ExternalLinkChecks $checker)
    {
    }

    public function register(): void
    {
        add_action(self::EVENT, [$this, 'run']);
        add_action(LinkAudit::EVENT, [$this, 'recover']);
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::EVENT);
        delete_option(self::OPTION);
    }

    public function start(int $source, string $status): bool
    {
        if (!$this->audit->ready() || ($status !== '' && !isset(LinkAudit::STATUSES[$status]))) {
            return false;
        }
        $job = ['id' => wp_generate_uuid4(), 'source' => $source, 'status' => $status, 'actor' => get_current_user_id(),
            'started' => time(), 'cursor' => '', 'checked' => 0, 'skipped' => 0, 'failed' => 0, 'cancel' => false];
        if (!add_option(self::OPTION, $job, '', false)) {
            return false;
        }
        if (!$this->recover()) {
            delete_option(self::OPTION);
            return false;
        }
        return true;
    }

    public function recover(): bool
    {
        return !get_option(self::OPTION) || wp_next_scheduled(self::EVENT) || wp_schedule_single_event(time() + 10, self::EVENT);
    }

    public function cancel(string $id): bool
    {
        $job = get_option(self::OPTION);
        return $job && $job['id'] === $id && $this->replace($job, array_replace($job, ['cancel' => true]));
    }

    private function replace(array $old, ?array $new): bool
    {
        global $wpdb;
        $where = ' WHERE option_name=%s AND BINARY option_value=%s';
        $query = $new === null
            ? $wpdb->prepare("DELETE FROM %i$where", $wpdb->options, self::OPTION, maybe_serialize($old))
            : $wpdb->prepare("UPDATE %i SET option_value=%s$where", $wpdb->options, maybe_serialize($new), self::OPTION, maybe_serialize($old));
        $ok = $wpdb->query($query) === 1;
        wp_cache_delete(self::OPTION, 'options');
        return $ok;
    }

    public function run(): void
    {
        global $wpdb;
        $lock = 'csgs_external_' . md5(DB_NAME . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            $this->recover();
            return;
        }
        try {
            $job = get_option(self::OPTION);
            if (!$job) {
                return;
            }
            if (!user_can($job['actor'], 'seo_maxxing_links') || $job['cancel']) {
                $this->finish($job, 'Cancelado');
                return;
            }
            $rows = $this->audit->externalBatch($job['source'], $job['status'], $job['cursor'], self::SIZE + 1);
            if ($wpdb->last_error || !$this->audit->ready()) {
                $this->finish($job, 'Índice indisponível');
                return;
            }
            foreach (array_slice($rows, 0, self::SIZE) as $row) {
                $next = $job;
                $next['cursor'] = $row['url_hash'];
                if (!ExternalLinkChecks::eligible($row['url'])) {
                    ++$next['skipped'];
                } else {
                    $saved = $this->checker->check($row['url'], $row['url_hash'], true);
                    ++$next[is_wp_error($saved) ? 'failed' : 'checked'];
                }
                if (!$this->replace($job, $next)) {
                    return;
                }
                $job = $next;
            }
            if (count($rows) <= self::SIZE) {
                $this->finish($job, 'Concluído');
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $this->recover();
        }
    }

    private function finish(array $job, string $state): void
    {
        if ($this->replace($job, null)) {
            $history = (array) get_option(self::HISTORY, []);
            array_unshift($history, $job + ['finished' => time(), 'state' => $state]);
            update_option(self::HISTORY, array_slice($history, 0, 20), false);
        }
    }
}
