<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class SearchConsoleClient extends GoogleReadClient
{
    protected const SERVICE = 'gsc';
    protected const ID = 'CSGS_GSC_CLIENT_ID';
    protected const SECRET = 'CSGS_GSC_CLIENT_SECRET';
    public const PROPERTIES = 'csgs_gsc_properties';
    public const TOKEN = 'csgs_gsc_grant';
    protected const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const API = 'https://www.googleapis.com/webmasters/v3/sites';
    private const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    public static function covers(string $property, string $url): bool
    {
        $host = strtolower((string) wp_parse_url($url,PHP_URL_HOST));
        if (str_starts_with($property,'sc-domain:')) {
            $domain = strtolower(substr($property,10));
            return $domain!=='' && ($host===$domain || str_ends_with($host,'.'.$domain));
        }
        return preg_match('~^https?://~',$property) && str_starts_with($url,trailingslashit($property));
    }

    public function properties(): array
    {
        $entries = $this->api(self::API);
        $allowed = [];
        foreach ($entries['siteEntry'] ?? [] as $site) {
            $url = $site['siteUrl'] ?? '';
            if (in_array($site['permissionLevel'] ?? '', ['siteOwner','siteFullUser','siteRestrictedUser'],true)
                && self::covers($url,home_url('/'))) {
                $allowed[] = $url;
            }
        }
        update_option(self::PROPERTIES,$allowed,false);
        return $allowed;
    }

    public function performance(string $property, string $day, int $offset): array
    {
        $data = $this->api(self::API . '/' . rawurlencode($property) . '/searchAnalytics/query', [
            'startDate'=>$day,'endDate'=>$day,'dimensions'=>['page','query','country','device'],'type'=>'web',
            'rowLimit'=>1000,'startRow'=>$offset,'dataState'=>'final',
        ]);
        if (!isset($data['rows']) && !isset($data['responseAggregationType'])) {
            throw new RuntimeException('Resposta incompleta.',502);
        }
        return $data['rows'] ?? [];
    }

    public function inspect(string $property, string $url): array
    {
        $data = $this->api(self::INSPECT,['siteUrl'=>$property,'inspectionUrl'=>$url,'languageCode'=>'pt-BR']);
        if (empty($data['inspectionResult']['indexStatusResult']['verdict'])) {
            throw new RuntimeException('Inspeção incompleta.',502);
        }
        return $data['inspectionResult'];
    }
}
