<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class AdSenseClient extends GoogleReadClient
{
    protected const SERVICE='adsense';
    protected const ID='SEO_MAXXING_ADSENSE_CLIENT_ID';
    protected const SECRET='SEO_MAXXING_ADSENSE_CLIENT_SECRET';
    protected const SCOPE='https://www.googleapis.com/auth/adsense.readonly';
    public const TOKEN='sx_adsense_grant';
    public const PROPERTIES='sx_adsense_accounts';
    private const ENDPOINT='https://adsense.googleapis.com/v2/';

    public static function valid(string $account): bool
    {
        return preg_match('~^accounts/pub-[0-9]{1,32}$~D',$account)===1;
    }

    public function accounts(): array
    {
        $out=$seen=[];
        $next='';
        do {
            $result=$this->api(self::ENDPOINT.'accounts?pageSize=100'.($next!==''?'&pageToken='.rawurlencode($next):''));
            foreach ($result['accounts']??[] as $account) {
                $name=$account['name']??'';
                if (!is_string($name) || !self::valid($name)) continue;
                $out[$name]=sanitize_text_field($account['displayName']??'')?:$name;
            }
            $next=$result['nextPageToken']??'';
            if (!is_string($next) || isset($seen[$next]) || count($seen)>=100) throw new RuntimeException('Paginação inválida.',502);
            $seen[$next]=true;
        } while ($next!=='');
        update_option(self::PROPERTIES,$out,false);
        return $out;
    }

    public function report(string $account,string $start,string $end,string $currency): array
    {
        if (!self::valid($account) || !isset(get_option(self::PROPERTIES,[])[$account]) || !SearchConsoleStore::day($start)
            || !SearchConsoleStore::day($end) || $start>$end || !preg_match('/^[A-Z]{3}$/D',$currency)) {
            throw new RuntimeException('Confira a conta, a moeda e o intervalo.');
        }
        $q=['dateRange'=>'CUSTOM','dimensions'=>'DATE','currencyCode'=>$currency];
        foreach (['startDate'=>$start,'endDate'=>$end] as $key=>$date) {
            foreach (array_combine(['year','month','day'],explode('-',$date)) as $name=>$v) $q[$key.'.'.$name]=(int)$v;
        }
        $result=$this->api(self::ENDPOINT.$account.'/reports:generate?'.http_build_query($q,'','&',PHP_QUERY_RFC3986).
            '&metrics=ESTIMATED_EARNINGS&metrics=PAGE_VIEWS');
        $headers=array_column($result['headers']??[],'name');
        $rows=$result['rows']??[];
        if ($headers!==['DATE','ESTIMATED_EARNINGS','PAGE_VIEWS'] || ($result['headers'][1]['currencyCode']??$currency)!==$currency
            || !is_array($rows) || (isset($result['totalMatchedRows']) && (int)$result['totalMatchedRows']!==count($rows))) {
            throw new RuntimeException('Relatório incompleto ou moeda divergente.',502);
        }
        $days=[];
        foreach ($rows as $row) {
            $cells=array_column($row['cells']??[],'value');
            [$date,$amount,$views]=array_pad($cells,3,'');
            if (count($cells)!==3 || !SearchConsoleStore::day($date) || $date<$start || $date>$end || isset($days[$date])
                || !preg_match('/^-?[0-9]{1,11}(?:\.[0-9]{1,12})?$/D',(string)$amount) || !preg_match('/^[0-9]{1,14}$/D',(string)$views)) {
                throw new RuntimeException('Linha de receita inválida.',502);
            }
            $days[$date]=['micros'=>(int)round((float)$amount*1000000),'views'=>(int)$views];
        }
        ksort($days);
        return ['days'=>$days,'warnings'=>!empty($result['warnings'])];
    }
}
