<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class Analytics
{
    public const EVENT = 'csgs_ga4_collect';
    public const CONFIG = 'csgs_ga4_config';
    private const PHASES = ['total','prevtotal','day','page','prevpage','source','prevsource'];

    public function __construct(public readonly AnalyticsClient $client)
    {
    }

    public function register(): void
    {
        add_filter('cron_schedules',static function (array $items): array {
            $items['csgs_ga4_minute'] = ['interval'=>60,'display'=>'GA4 · 1 minuto'];
            return $items;
        });
        add_action('init',[$this,'schedule']);
        add_action(self::EVENT,[$this,'work']);
    }

    public function config(): array
    {
        return get_option(self::CONFIG,[]);
    }

    public function schedule(): void
    {
        if ($this->config() && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time()+60,'csgs_ga4_minute',self::EVENT);
        }
    }

    public function select(string $property,string $stream,bool $auto,bool $detail=false,int $retention=0): void
    {
        $item = get_option(AnalyticsClient::STREAMS,[])['items'][$stream] ?? [];
        if (!$this->client->connected() || !isset(get_option(AnalyticsClient::PROPERTIES,[])[$property])
            || !$item || $item['property']!==$property || $item['stream']!==$stream) {
            throw new RuntimeException('Fluxo indisponível.');
        }
        AnalyticsStore::install();
        $old = $this->config();
        if ($old && ($old['stream']!==$stream || $old['property']!==$property)) {
            $this->cancel();
        }
        update_option(self::CONFIG,$item+['auto'=>$auto,'detail'=>$detail,'retention'=>$retention?max(90,min(3650,$retention)):0],false);
        $this->schedule();
    }

    public function disconnect(): void
    {
        if ($this->config()) {
            $this->cancel();
        }
        wp_unschedule_hook(self::EVENT);
        delete_option(self::CONFIG);
        delete_option(AnalyticsClient::STREAMS);
        $this->client->forget();
    }

    private function key(): string
    {
        $config = $this->config();
        return 'csgs_ga4_state_' . ($config['property'] ?? '') . '_' . ($config['stream'] ?? '');
    }

    public function state(): array
    {
        return get_option($this->key(),[]);
    }

    private function save(array $state): void
    {
        $key = $this->key();
        if ($state!==get_option($key,[]) && !update_option($key,$state,false)) {
            throw new RuntimeException('Falha ao guardar o estado.',500);
        }
    }

    public function date(int $days): string
    {
        $zone = new \DateTimeZone($this->config()['timezone'] ?? 'UTC');
        return (new \DateTimeImmutable('today',$zone))->modify("-$days days")->format('Y-m-d');
    }

    public static function previous(string $start,string $end): array
    {
        if (!SearchConsoleStore::day($start) || !SearchConsoleStore::day($end) || $start>$end) {
            throw new RuntimeException('Período inválido.');
        }
        $from = strtotime($start.' UTC');
        $span = strtotime($end.' UTC')-$from+DAY_IN_SECONDS;
        return [gmdate('Y-m-d',$from-$span),gmdate('Y-m-d',$from-DAY_IN_SECONDS)];
    }

    public function queue(string $start,string $end,string $path='',string $source='',bool $auto=false): void
    {
        $state = $this->state();
        if (!$this->config() || !$this->client->connected() || !empty($state['job'])) {
            throw new RuntimeException('Confira a conexão e o lote em andamento.');
        }
        [$prevStart,$prevEnd] = self::previous($start,$end);
        if ($end>$this->date(0) || strtotime($end)-strtotime($start)>89*DAY_IN_SECONDS ||
            strlen($path)>512 || strlen($source)>256 || strpbrk($path,'?#')!==false) {
            throw new RuntimeException('Confira o período e os filtros.');
        }
        $state['job'] = compact('start','end','prevStart','prevEnd','path','source','auto') + [
            'detail'=>!empty($this->config()['detail']) && $path==='' && $source==='',
            'dataset'=>bin2hex(random_bytes(16)),'phase'=>0,'offset'=>0,'attempts'=>0,'due'=>time(),
        ];
        if ($auto) {
            $state['scheduled'] = $this->date(0);
        }
        $this->save($state);
    }

    public function cancel(): void
    {
        $state = $this->state();
        if (isset($state['job'])) {
            $id = $state['job']['dataset'];
            unset($state['job']);
            $this->save($state);
            AnalyticsStore::discard($id);
        }
    }

    public function work(): string
    {
        global $wpdb;
        $config = $this->config();
        if (!$config || !$this->client->connected() || !isset(get_option(AnalyticsClient::PROPERTIES,[])[$config['property']])) {
            return 'paused';
        }
        $lock = 'csgs_ga4_' . md5(DB_NAME.$wpdb->prefix);
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) {
            return 'busy';
        }
        try {
            $state = $this->state();
            if (empty($state['job']) && $config['auto'] && ($state['scheduled'] ?? '')!==$this->date(0)) {
                $this->queue($this->date(30),$this->date(1),'','',true);
                $state = $this->state();
            }
            if (empty($state['job'])) {
                return 'empty';
            }
            $job = $state['job'];
            if ($job['due']>time()) {
                return 'wait';
            }
            $state['attempt'] = time();
            $this->save($state);
            try {
                $phases=$job['auto']?[...self::PHASES,'prevday','organic','prevorganic']:self::PHASES;
                if (!empty($job['detail'])) $phases[]='detail';
                $phase = $phases[$job['phase']];
                $report = $this->client->report($config,$job,$phase);
                if (isset($job['expected']) && $job['expected']!==$report['count']) {
                    throw new RuntimeException('O tamanho do relatório mudou.',409);
                }
                $state['remaining'] = $report['remaining'];
                foreach (['threshold','other','sampled'] as $flag) {
                    $job[$flag] = !empty($job[$flag]) || $report[$flag];
                }
                $job['expected'] = $report['count'];
                $job['offset'] += count($report['rows']);
                $job['attempts'] = 0;
                $state['error'] = 0;
                AnalyticsStore::execute('START TRANSACTION');
                if (AnalyticsStore::put($job['dataset'],$phase,$report['rows'])!==count($report['rows'])) {
                    throw new RuntimeException('Dimensão repetida.',409);
                }
                if ($job['offset']===$job['expected']) {
                    $job['phase']++;
                    $job['offset'] = 0;
                    unset($job['expected']);
                }
                $complete = $job['phase']===count($phases);
                if ($complete) {
                    $slot = $job['auto']?'daily':'manual';
                    $previous = $state[$slot]['dataset'] ?? '';
                    $job['completed'] = $state['success'] = time();
                    $state[$slot] = $job;
                    unset($state['job']);
                    AnalyticsHistory::retain($config,$job);
                    AnalyticsStore::discard($previous);
                } else {
                    $state['job'] = $job;
                }
                $this->save($state);
                AnalyticsStore::execute('COMMIT');
                return $complete ? 'completed' : 'progress';
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                wp_cache_delete($this->key(),'options');
                $state = $this->state();
                $code = $state['error'] = (int) $e->getCode() ?: 500;
                do_action('seo_maxxing/diagnostic','ga4',$code);
                $job = $state['job'];
                $retry = ($code===408 || $code===429 || $code>=500) && $job['attempts']<3;
                if ($retry) {
                    $job['due'] = time()+($code===429?900:60)*(2**$job['attempts']);
                    ++$job['attempts'];
                    $state['job'] = $job;
                } else {
                    unset($state['job']);
                    AnalyticsStore::discard($job['dataset']);
                }
                $this->save($state);
                return $retry?'retry':'failed';
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
}
