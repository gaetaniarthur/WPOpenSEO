<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class AnalyticsClient extends GoogleReadClient
{
    protected const SERVICE = 'ga4';
    protected const ID = 'CSGS_GA4_CLIENT_ID';
    protected const SECRET = 'CSGS_GA4_CLIENT_SECRET';
    protected const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';
    public const PROPERTIES = 'csgs_ga4_properties';
    public const TOKEN = 'csgs_ga4_grant';
    public const STREAMS = 'csgs_ga4_streams';
    private const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta/';
    private const METRICS = ['screenPageViews','sessions','totalUsers'];
    private const DIMENSIONS = ['day'=>'date','organic'=>'date','page'=>'pagePath','source'=>'sessionSourceMedium'];

    private function listing(string $path,string $key): iterable
    {
        $params = ['pageSize'=>100];
        $seen = [];
        do {
            $data = $this->api(self::ADMIN.$path.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
            yield from $data[$key] ?? [];
            $token = $data['nextPageToken'] ?? '';
            if (isset($seen[$token])) {
                throw new RuntimeException('Paginação inválida.',502);
            }
            $seen[$token] = true;
            $params['pageToken'] = $token;
        } while ($token!=='');
    }

    public function accounts(): array
    {
        $properties = [];
        foreach ($this->listing('accountSummaries','accountSummaries') as $account) {
            foreach ($account['propertySummaries'] ?? [] as $property) {
                if (preg_match('~^properties/(\d+)$~D',$property['property'] ?? '',$m)) {
                    $properties[$m[1]] = ($account['displayName'] ?? '') . ' / ' . ($property['displayName'] ?? $m[1]);
                }
            }
        }
        update_option(self::PROPERTIES,$properties,false);
        delete_option(self::STREAMS);
        return $properties;
    }

    public function streams(string $property): array
    {
        if (!ctype_digit($property) || !isset(get_option(self::PROPERTIES,[])[$property])) {
            throw new RuntimeException('Propriedade não autorizada.');
        }
        $details = $this->api(self::ADMIN."properties/$property");
        $zone = $details['timeZone'] ?? '';
        if (!in_array($zone,timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC),true)) {
            throw new RuntimeException('Fuso indisponível.',502);
        }
        $streams = [];
        foreach ($this->listing("properties/$property/dataStreams",'dataStreams') as $stream) {
            if (($stream['type'] ?? '')!=='WEB_DATA_STREAM'
                || !preg_match("~^properties/$property/dataStreams/([0-9]+)$~D",$stream['name'] ?? '',$m)) {
                continue;
            }
            $streams[$m[1]] = ['property'=>$property,'stream'=>$m[1],'timezone'=>$zone,
                'name'=>$stream['displayName'] ?? $m[1], 'url'=>$stream['webStreamData']['defaultUri'] ?? '',
                'measurement'=>$stream['webStreamData']['measurementId'] ?? ''];
        }
        update_option(self::STREAMS,['property'=>$property,'items'=>$streams],false);
        return $streams;
    }

    public function report(array $config,array $job,string $phase): array
    {
        $property = $config['property'];
        $previous = str_starts_with($phase,'prev');
        $dimension = self::DIMENSIONS[$previous ? substr($phase,4) : $phase] ?? '';
        $detail=$phase==='detail';
        if ($detail) $dimension='date';
        $dimensions=$detail?['date','pagePath','sessionSourceMedium']:($dimension?[$dimension]:[]);
        $request = [
            'dateRanges'=>[['startDate'=>$job[$previous?'prevStart':'start'],'endDate'=>$job[$previous?'prevEnd':'end']]],
            'metrics'=>array_map(static fn($name)=>['name'=>$name],self::METRICS),
            'offset'=>(string) $job['offset'],'limit'=>'1000','returnPropertyQuota'=>true,
        ];
        if ($dimension) {
            $request['dimensions'] = array_map(static fn($name)=>['name'=>$name],$dimensions);
            $request['orderBys'] = array_map(static fn($name)=>['dimension'=>['dimensionName'=>$name,'orderType'=>'ALPHANUMERIC']],$dimensions);
        }
        $expressions = [];
        if (in_array($phase,['organic','prevorganic'],true)) {
            $expressions[]=['filter'=>['fieldName'=>'sessionMedium','stringFilter'=>[
                'matchType'=>'EXACT','value'=>'organic','caseSensitive'=>false,
            ]]];
        }
        foreach (['streamId'=>$config['stream'],'pagePath'=>$job['path'],'sessionSourceMedium'=>$job['source']] as $field=>$value) {
            if ($value!=='') {
                $expressions[] = ['filter'=>['fieldName'=>$field,'stringFilter'=>[
                    'matchType'=>$field==='streamId'?'EXACT':'CONTAINS','value'=>$value,'caseSensitive'=>true,
                ]]];
            }
        }
        $request['dimensionFilter'] = count($expressions)===1 ? $expressions[0] : ['andGroup'=>['expressions'=>$expressions]];
        $data = $this->api("https://analyticsdata.googleapis.com/v1beta/properties/$property:runReport",$request);
        $headers = array_column($data['metricHeaders'] ?? [],'name');
        if ($headers!==self::METRICS || array_column($data['dimensionHeaders'] ?? [],'name')!==$dimensions) {
            throw new RuntimeException('Resposta incompatível.',502);
        }
        $rows = [];
        foreach ($data['rows'] ?? [] as $row) {
            $raw = $dimension ? ($row['dimensionValues'][0]['value'] ?? null) : 'total';
            $numbers = array_column($row['metricValues'] ?? [],'value');
            if (!is_string($raw) || count($numbers)!==3 || ($dimension==='date' && !preg_match('/^\d{8}$/D',$raw))) {
                throw new RuntimeException('Resposta incompleta.',502);
            }
            $day = $dimension==='date' ? substr($raw,0,4).'-'.substr($raw,4,2).'-'.substr($raw,6,2) : '';
            if ($detail) {
                $page=$row['dimensionValues'][1]['value']??null;
                $source=$row['dimensionValues'][2]['value']??null;
                if (!is_string($page) || !is_string($source) || $day<$job['start'] || $day>$job['end']) {
                    throw new RuntimeException('Linha histórica inválida.',502);
                }
                $rows[]=[wp_json_encode([$day,$page,$source]),$day,$page,$source,...$numbers];
            } else {
                $rows[] = [$raw,$day,$dimension==='pagePath'?$raw:'',$dimension==='sessionSourceMedium'?$raw:'',...$numbers];
            }
        }
        $count = (int) ($data['rowCount'] ?? 0);
        if ($job['offset']+count($rows)>$count || (!$rows && $count>$job['offset']) || (!$dimension && $count>1)) {
            throw new RuntimeException('Paginação incompleta.',502);
        }
        $meta = $data['metadata'] ?? [];
        return ['rows'=>$rows,'count'=>$count,'threshold'=>!empty($meta['subjectToThresholding']),
            'other'=>!empty($meta['dataLossFromOtherRow']),'sampled'=>!empty($meta['samplingMetadatas']),
            'remaining'=>$data['propertyQuota']['tokensPerDay']['remaining'] ?? null];
    }
}
