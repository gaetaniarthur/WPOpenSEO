<?php

declare(strict_types=1);

namespace Csgs\Seo;

use DateTimeImmutable;
use RuntimeException;

/** A mail hand-off cannot be rolled back. Reserve a recipient before calling wp_mail and never retry an ambiguous hand-off. */
require_once __DIR__.'/ReportStyle.php';

final class SeoReports
{
    public const OPTION='csgs_seo_reports';
    public const SECTIONS=['search'=>'Pesquisa','ga4'=>'Analytics','rank'=>'Posições','index'=>'Inspeções',
        'opportunities'=>'Páginas e consultas em alta e queda','speed'=>'Desempenho','analysis'=>'Auditoria'];
    public const RECURRENCE=['weekly'=>'Semanal','fortnight'=>'A cada 15 dias','monthly'=>'Mensal'];

    public static function config(): array
    {
        return get_option(self::OPTION,[])+['enabled'=>false,'recipients'=>[],'brand'=>get_bloginfo('name'),'logo'=>'',
            'subject'=>'Relatório de SEO · {site} · {fim}','intro'=>'Veja os resultados do período.','footer'=>'',
            'sections'=>array_keys(self::SECTIONS),'frequency'=>'weekly','days'=>7,'hour'=>9,'first'=>wp_date('Y-m-d'),
            'source'=>'current','country'=>'','device'=>'','page'=>'','css'=>'','width'=>700,'layout'=>'standard','action_url'=>'','action_text'=>''];
    }

    public static function configure(array $input): void
    {
        Access::reports();
        $to=[];
        foreach (preg_split('/[\s,;]+/',trim((string)($input['recipients']??'')),-1,PREG_SPLIT_NO_EMPTY) as $email) {
            if (!is_email($email) || count($to)>=50) {
                throw new RuntimeException('Confira os destinatários. São permitidos até 50 e-mails válidos.');
            }
            $to[strtolower($email)]??=$email;
        }
        $c=['enabled'=>!empty($input['enabled']),'recipients'=>array_values($to),
            'sections'=>array_values(array_intersect(array_keys(self::SECTIONS),$input['sections']??[])),
            'frequency'=>$input['frequency']??'weekly','days'=>(int)($input['days']??7),
            'hour'=>max(0,min(23,(int)($input['hour']??9))),'first'=>$input['first']??wp_date('Y-m-d'),
            'source'=>($input['source']??'')==='legacy'?'legacy':'current',
            'logo'=>esc_url_raw(trim($input['logo']??''),['https']),
            'country'=>strtolower(sanitize_key($input['country']??'')),
            'device'=>sanitize_key($input['device']??''),'page'=>sanitize_text_field($input['page']??'')];
        $c['css']=trim((string)($input['css']??''));
        ReportStyle::parse($c['css']);
        $c['width']=max(480,min(960,(int)($input['width']??700)));
        $c['layout']=in_array($input['layout']??'',['compact','standard','summary'],true)?$input['layout']:'standard';
        $c['action_url']=Settings::url($input['action_url']??'');
        $c['action_text']=sanitize_text_field($input['action_text']??'');
        foreach (['brand','intro','subject','footer'] as $field) {
            $raw=$input[$field]??self::config()[$field];
            $c[$field]=in_array($field,['intro','footer'],true)?sanitize_textarea_field($raw):sanitize_text_field($raw);
        }
        if (($c['enabled'] && !$to) || !isset(self::RECURRENCE[$c['frequency']]) || !in_array($c['days'],[7,15,30],true)
            || !$c['subject'] || !$c['sections'] || !SearchConsoleStore::day($c['first'])
            || !in_array($c['device'],['','mobile','desktop','tablet'],true) || strlen($c['country'])>8
            || ($c['logo'] && (!str_starts_with($c['logo'],'https://') || !wp_parse_url($c['logo'],PHP_URL_HOST)))) {
            throw new RuntimeException('Confira o período, a data, as seções, a marca e a lista de envio.');
        }
        ServiceStore::install();
        update_option(self::OPTION,$c,false);
        ServiceStore::schedule();
    }

    /** Use local calendar arithmetic. Clamp months independently so a 31st schedule returns to the 31st. */
    public static function slot(array $c,?int $at=null): ?DateTimeImmutable
    {
        $zone=wp_timezone();
        $now=(new DateTimeImmutable('@'.($at??time())))->setTimezone($zone);
        $base=(new DateTimeImmutable($c['first'],$zone))->setTime($c['hour'],0);
        if ($now<$base) {
            return null;
        }
        if ($c['frequency']==='monthly') {
            $first=$now->modify('first day of this month')->setTime($c['hour'],0);
            for ($i=0;$i<2;++$i) {
                $day=min((int)$base->format('j'),(int)$first->format('t'));
                $candidate=$first->modify('+'.($day-1).' days');
                if ($candidate<=$now && $candidate>=$base) {
                    return $candidate;
                }
                $first=$first->modify('first day of previous month');
            }
            return null;
        }
        $step=$c['frequency']==='fortnight'?15:7;
        $days=(int)$base->diff($now)->days;
        $latest=$base->modify('+'.(intdiv($days,$step)*$step).' days');
        return $latest>$now?$latest->modify('-'.$step.' days'):$latest;
    }

    public static function preview(array $config=[],string $end=''): array
    {
        $c=$config+self::config();
        $data=ReportData::read($c,$end);
        $period=$data['dates']['current'];
        $subject=sanitize_text_field(strtr($c['subject'],['{site}'=>$c['brand'],'{inicio}'=>$period[0],'{fim}'=>$period[1]]));
        return ['subject'=>$subject,'html'=>ReportStyle::apply(ReportData::document($c,$data),$c),'dates'=>$period,'recipients'=>$c['recipients'],
            'frequency'=>$c['frequency'],'ad_authorization'=>!empty($data['ad_currency'])?AdSense::config()['share']:''];
    }

    public static function tick(?int $timestamp=null): array
    {
        $c=self::config();
        if (!$c['enabled'] || !$c['recipients'] || !($slot=self::slot($c,$timestamp))) {
            return [];
        }
        ServiceStore::install();
        return WorkStore::lock('report-schedule',static function () use ($slot,$c):array {
            $end=$slot->modify('-1 day')->format('Y-m-d');
            $token=hash('sha256',WorkStore::json([get_current_blog_id(),$c['frequency'],$c['days'],$end]));
            $frozen=WorkStore::get('report-window',$token);
            if (!$frozen) {
                $document=self::preview($c,$end);
                WorkStore::put('report-window',$token,$document,'frozen','',time()+95*DAY_IN_SECONDS);
            } else {
                $document=$frozen['body'];
            }
            if (!empty($document['ad_authorization']) &&
                (!AdSense::canShare($c) || !hash_equals(AdSense::config()['share'],$document['ad_authorization']))) return [];
            $summary=[];
            foreach ($document['recipients'] as $recipient) {
                // A removal or disabling the service takes precedence over a frozen recipient list.
                $live=self::config();
                if (!$live['enabled'] || !in_array($recipient,$live['recipients'],true)) {
                    continue;
                }
                $id=WorkStore::sign($token.'|'.strtolower($recipient));
                $status=self::deliver($id,$document,$recipient);
                $summary[$status]=($summary[$status]??0)+1;
            }
            return $summary;
        });
    }

    private static function deliver(string $id,array $document,string $recipient): string
    {
        $table=ServiceStore::table('reports');
        $now=gmdate('Y-m-d H:i:s');
        $digest=hash('sha256',$document['subject']."\n".$document['html']);
        $existing=WorkStore::rows('SELECT * FROM %i WHERE delivery_id=%s',$table,$id)[0]??null;
        if ($existing) {
            if ($existing['status']==='dispatching') {
                WorkStore::query("UPDATE %i SET status='uncertain',modified=%s WHERE delivery_id=%s AND status='dispatching'",$table,$now,$id);
                return 'uncertain';
            }
            if ($existing['status']!=='failed' || (int)$existing['attempts']>=3 || $existing['document_hash']!==$digest) {
                return 'skipped';
            }
            if (strtotime($existing['modified'].' UTC')+15*MINUTE_IN_SECONDS>time()) {
                return 'waiting';
            }
            if (WorkStore::query("UPDATE %i SET status='dispatching',modified=%s,attempts=attempts+1
                WHERE delivery_id=%s AND status='failed' AND attempts=%d",$table,$now,$id,$existing['attempts'])!==1) {
                return 'skipped';
            }
        } else {
            WorkStore::query("INSERT INTO %i (delivery_id,period_start,period_end,schedule,created,modified,status,attempts,document_hash)
                VALUES (%s,%s,%s,%s,%s,%s,'dispatching',1,%s)",$table,$id,$document['dates'][0],$document['dates'][1],
                $document['frequency'],$now,$now,$digest);
        }
        $status='uncertain';
        try {
            // No tracking headers or addresses from another recipient.
            $outcome=wp_mail($recipient,$document['subject'],$document['html'],['Content-Type: text/html; charset=UTF-8']);
            $status=$outcome===true?'sent':($outcome===false?'failed':'uncertain');
        } catch (\Throwable) {
            // The transport could already have accepted a message before throwing.
        }
        WorkStore::query("UPDATE %i SET status=%s,modified=%s WHERE delivery_id=%s AND status='dispatching'",
            $table,$status,gmdate('Y-m-d H:i:s'),$id);
        return $status;
    }

    public static function history(): array
    {
        return ServiceStore::ready()?WorkStore::rows('SELECT * FROM %i ORDER BY created DESC,delivery_id LIMIT 50',ServiceStore::table('reports')):[];
    }
}
