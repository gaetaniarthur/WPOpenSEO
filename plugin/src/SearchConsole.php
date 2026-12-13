<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;
use Csgs\Seo\SearchConsoleStore as Store;

final class SearchConsole
{
    public const SITE = 'csgs_gsc_property';
    public const EVENT = 'csgs_gsc_worker';
    public const INSPECT = 'csgs_gsc_auto_inspect';
    public const AUTO = 'csgs_gsc_auto';

    public function __construct(public readonly SearchConsoleClient $client)
    {
    }

    public function register(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['csgs_gsc_minute'] = ['interval'=>60,'display'=>'Search Console · 1 minuto'];
            return $schedules;
        });
        add_action('init', [$this,'schedule']);
        add_action(self::EVENT, [$this,'work']);
    }

    public function property(): string
    {
        $property = (string) get_option(self::SITE,'');
        return $property && SearchConsoleClient::covers($property,home_url('/'))
            && in_array($property,get_option(SearchConsoleClient::PROPERTIES,[]),true) ? $property : '';
    }

    public function scope(): string
    {
        return hash('sha256',$this->property());
    }

    public function schedule(): void
    {
        if (get_option(self::SITE) && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time()+60,'csgs_gsc_minute',self::EVENT);
        }
    }

    public function select(string $property, bool $auto, int $daily=0, int $days=30): void
    {
        if (!$this->client->connected() || !in_array($property,get_option(SearchConsoleClient::PROPERTIES,[]),true)
            || !SearchConsoleClient::covers($property,home_url('/'))) {
            throw new RuntimeException('Propriedade indisponível.');
        }
        Store::install();
        update_option(self::SITE,$property,false);
        update_option(self::AUTO,(int) $auto,false);
        update_option(self::INSPECT,['limit'=>min(100,max(0,$daily)),'days'=>max(1,min(365,$days))],false);
        $this->schedule();
    }

    public function pause(): void
    {
        delete_option(self::SITE);
        delete_option(self::AUTO);
        delete_option(self::INSPECT);
        wp_unschedule_hook(self::EVENT);
    }

    private function statusKey(): string
    {
        return 'csgs_gsc_status_' . $this->scope();
    }

    public function status(): array
    {
        return get_option($this->statusKey(),[]);
    }

    public function jobs(): array
    {
        global $wpdb;
        if (!$this->property() || !Store::ready()) {
            return [];
        }
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE scope=%s ORDER BY due, fingerprint',
            Store::table('jobs'),$this->scope()));
    }

    public function queue(string $kind, array $targets): int
    {
        $site = $this->property();
        if (!$site || !$this->client->connected() || !in_array($kind,['metrics','inspect'],true)
            || !$targets || count($targets)>100) {
            throw new RuntimeException('Revise a conexão e os itens selecionados.');
        }
        $targets = array_unique($targets);
        foreach ($targets as $target) {
            if ($kind==='metrics') {
                if (!Store::day($target) || $target>self::date(0)) {
                    throw new RuntimeException('Data inválida.');
                }
            } elseif (!str_starts_with($target,home_url('/')) || !SearchConsoleClient::covers($site,$target)
                || strlen($target)>2048 || preg_match('~[\x00-\x20#\\\\]|(?:^|/)\.\.(?:/|$)~',rawurldecode($target))
                || esc_url_raw($target)!==$target || (str_contains($target,'?') && !preg_match('/\?(p|page_id)=\d+$/D',$target))) {
                throw new RuntimeException('Use endereços completos do site sem parâmetros de rastreamento.');
            }
        }
        $count = 0;
        foreach ($targets as $target) {
            $count += Store::sql('INSERT INTO %i (scope,fingerprint,kind,target,due) VALUES (%s,%s,%s,%s,%d)
                ON DUPLICATE KEY UPDATE due=IF(attempts>=4,0,due),attempts=IF(attempts>=4,0,attempts)',Store::table('jobs'),$this->scope(),
                hash('sha256',$kind . $target),$kind,$target,time());
        }
        return $count;
    }

    public static function date(int $ago): string
    {
        return (new \DateTimeImmutable('today',new \DateTimeZone('America/Los_Angeles')))->modify("-$ago days")->format('Y-m-d');
    }

    public function range(string $start, string $end): void
    {
        if (!Store::day($start) || !Store::day($end) || $end<$start || $end>self::date(0) ||
            strtotime($end)-strtotime($start)>89*DAY_IN_SECONDS) {
            throw new RuntimeException('Selecione um período de até 90 dias.');
        }
        $days = [];
        for ($day=$start; $day<=$end; $day=gmdate('Y-m-d',strtotime($day)+DAY_IN_SECONDS)) {
            $days[] = $day;
        }
        $this->queue('metrics',$days);
    }

    private function stage(string $day): string
    {
        return hash('sha256','stage' . $this->scope() . $day);
    }

    public function cancel(): void
    {
        foreach ($this->jobs() as $job) {
            if ($job->kind==='metrics') {
                Store::sql('DELETE FROM %i WHERE scope=%s',Store::table('metrics'),$this->stage($job->target));
            }
        }
        Store::sql('DELETE FROM %i WHERE scope=%s',Store::table('jobs'),$this->scope());
        $status=$this->status();
        unset($status['automatic']);
        update_option($this->statusKey(),$status,false);
    }

    /** Only replace the visible day after the last page has been validated. */
    private function collect(string $day): bool
    {
        global $wpdb;
        Store::install();
        $stage = $this->stage($day);
        $table = Store::table('metrics');
        // Restart only incomplete batches from before the device dimension.
        Store::sql("DELETE FROM %i WHERE scope=%s AND device=''",$table,$stage);
        $offset = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE scope=%s',$table,$stage));
        $rows = $this->client->performance($this->property(),$day,$offset);
        $metrics = [];
        foreach ($rows as $row) {
            if (count($row['keys'] ?? [])!==4) {
                throw new RuntimeException('Dimensões inválidas.',502);
            }
            [$page,$term,$country,$device] = $row['keys'];
            $metrics[] = [$day,$page,$term,$country,$row['clicks'] ?? null,$row['impressions'] ?? null,$row['position'] ?? null,$device];
        }
        Store::sql('START TRANSACTION');
        try {
            if (Store::metrics($stage,$metrics)!==count($metrics)) {
                throw new RuntimeException('Linhas repetidas na paginação.',409);
            }
            $done = count($metrics)<1000;
            if ($done) {
                Store::sql('DELETE FROM %i WHERE scope=%s AND day=%s',$table,$this->scope(),$day);
                Store::sql('UPDATE %i SET scope=%s WHERE scope=%s',$table,$this->scope(),$stage);
            }
            Store::sql('COMMIT');
            return $done;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public static function inspections(): array
    {
        $cfg=(array)get_option(self::INSPECT,[]);
        return ['limit'=>min(100,max(0,(int)($cfg['limit']??0))),'days'=>max(1,min(365,(int)($cfg['days']??30)))];
    }

    /** Rotate through large catalogs under the same lock and quota as manual inspection. */
    private function discover(array &$status, string $today): void
    {
        global $wpdb;
        $cfg=self::inspections();
        if (!$cfg['limit'] || !get_option('blog_public') || ($status['discovery']['day']??'')===$today) return;
        $jobs=[];
        foreach ($this->jobs() as $job) if ($job->kind==='inspect') $jobs[$job->target]=true;
        $used=($status['quota']['day']??'')===$today ? (int)$status['quota']['used'] : 0;
        $limit=min($cfg['limit'],2000-$used-count($jobs));
        if ($limit<1) return;
        $settings=new Settings();
        $types=Settings::types();
        if (!$types || !$settings->get()['enabled'] || Settings::rankMathActive()) return;
        $public=new IndexNow($settings);
        $after=(int)($status['discovery']['cursor']??0);
        $candidates=[];
        $max=500;
        $ids=$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_status='publish' AND post_password=''
            AND ID>%d AND post_type IN (".implode(',',array_fill(0,count($types),'%s')).') ORDER BY ID LIMIT %d',
            [$wpdb->posts,$after,...$types,$max]));
        _prime_post_caches(array_map('intval',$ids),false,true);
        foreach ($ids as $id) {
            $post=get_post($id);
            $url=$public->published($post);
            if (!$url || isset($jobs[$url]) || !SearchConsoleClient::covers($this->property(),$url)) continue;
            $candidates[$url]=['id'=>(int)$id,'modified'=>$post->post_modified_gmt];
        }
        $seen=[];
        foreach (array_chunk(array_keys($candidates),100) as $urls) {
            $sql='SELECT page,MAX(observed) AS recent FROM %i WHERE scope=%s AND page IN ('.
                implode(',',array_fill(0,count($urls),'%s')).') GROUP BY page';
            foreach ($wpdb->get_results($wpdb->prepare($sql,[Store::table('inspections'),$this->scope(),...$urls])) as $row) {
                $seen[$row->page]=$row->recent;
            }
        }
        $cut=gmdate('Y-m-d H:i:s',time()-DAY_IN_SECONDS*$cfg['days']);
        $choices=[];
        foreach ($candidates as $url=>$data) {
            $last=$seen[$url]??'';
            if ($last==='' || $last<$cut || $last<$data['modified']) {
                $choices[$url]=[$last===''?0:($last<$data['modified']?1:2),$last,-$data['id']];
            }
        }
        asort($choices);
        $added=0;
        foreach (array_keys(array_slice($choices,0,$limit,true)) as $url) {
            if ($this->queue('inspect',[$url])) {
                $status['automatic'][hash('sha256','inspect'.$url)]=$candidates[$url]['id'];
                ++$added;
            }
        }
        $status['discovery']=['day'=>$today,'cursor'=>count($ids)===$max?(int)end($ids):0,'queued'=>$added,'scanned'=>count($ids)];
        update_option($this->statusKey(),$status,false);
    }

    public function work(): string
    {
        global $wpdb;
        if (!$this->property() || !$this->client->connected()) {
            return 'paused';
        }
        $lock = 'csgs_gsc_' . md5(DB_NAME . $wpdb->prefix);
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) {
            return 'busy';
        }
        try {
            $status = $this->status();
            $today = self::date(0);
            // Backfill the two report windows only when the user enabled both schedules.
            $report=get_option('csgs_seo_reports',[]);
            $window=!empty($report['enabled']) && ($report['source']??'current')==='current'
                && array_intersect((array)($report['sections']??[]),['search','rank','opportunities'])
                ? min(30,max(0,(int)($report['days']??0))) : 0;
            $backfill=$window>(int)($status['report_days']??0);
            if (get_option(self::AUTO) && (($status['scheduled'] ?? '')!==$today || $backfill)) {
                $last = $status['scheduled'] ?? self::date(5);
                $start=max(self::date(90),gmdate('Y-m-d',strtotime($last)-4*DAY_IN_SECONDS));
                if ($backfill) {
                    $start=min($start,self::date(2*$window+1));
                }
                $this->range($start,self::date(2));
                $status['report_days']=$window;
                $status['scheduled'] = $today;
                update_option($this->statusKey(),$status,false);
            }
            $this->discover($status,$today);
            $outcome = 'empty';
            $seen = [];
            foreach ($this->jobs() as $job) {
                $kind = $job->kind;
                if ($job->attempts>=4 || isset($seen[$kind]) || $job->due>time() || ($status[$kind]['wait'] ?? 0)>time()) {
                    continue;
                }
                if (isset($status['automatic'][$job->fingerprint])) {
                    $post=get_post($status['automatic'][$job->fingerprint]);
                    if (!self::inspections()['limit'] || !get_option('blog_public') || Settings::rankMathActive()
                        || !(new Settings())->get()['enabled'] || (new IndexNow(new Settings()))->published($post)!==$job->target) {
                        $wpdb->delete(Store::table('jobs'),['scope'=>$job->scope,'fingerprint'=>$job->fingerprint]);
                        unset($status['automatic'][$job->fingerprint]);
                        update_option($this->statusKey(),$status,false);
                        continue;
                    }
                }
                $seen[$kind] = true;
                if ($kind==='inspect') {
                    $quota = ($status['quota']['day'] ?? '')===$today ? $status['quota'] : ['day'=>$today,'used'=>0];
                    if ($quota['used']>=2000) {
                        $outcome = 'quota';
                        continue;
                    }
                    $quota['used']++;
                    $status['quota'] = $quota;
                }
                $status[$kind]['attempt'] = time();
                $status[$kind]['wait'] = time()+1;
                update_option($this->statusKey(),$status,false);
                $where = ['scope'=>$job->scope,'fingerprint'=>$job->fingerprint];
                try {
                    if ($kind==='inspect') {
                        $data = $this->client->inspect($this->property(),$job->target);
                        Store::inspection($job->scope,$job->target,gmdate('Y-m-d H:i:s'),$data);
                        $done = true;
                    } else {
                        $done = $this->collect($job->target);
                    }
                    if ($done) {
                        $wpdb->delete(Store::table('jobs'),$where);
                        unset($status['automatic'][$job->fingerprint]);
                        $status[$kind]['success'] = time();
                    }
                    $status[$kind]['error'] = 0;
                    if ($outcome==='empty') {
                        $outcome = 'processed';
                    }
                } catch (\Throwable $error) {
                    $code = (int) $error->getCode() ?: 500;
                    $status[$kind]['error'] = $code;
                    do_action('seo_maxxing/diagnostic','gsc_'.$kind,$code);
                    $retry = $code===429 || $code===408 || $code>=500;
                    $wait = time()+($code===429 ? 900 : 60*(2**min(3,(int) $job->attempts)));
                    $status[$kind]['wait'] = $wait;
                    $attempt = $retry && $job->attempts<3 ? $job->attempts+1 : 4;
                    if ($attempt===4 && $kind==='metrics') {
                        $wpdb->delete(Store::table('metrics'),['scope'=>$this->stage($job->target)]);
                    }
                    $wpdb->update(Store::table('jobs'),['attempts'=>$attempt,'due'=>$attempt===4 ? 2147483647 : $wait],$where);
                    $outcome = $attempt===4 ? 'failed' : 'retry';
                }
                update_option($this->statusKey(),$status,false);
            }
            return $outcome;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
}
