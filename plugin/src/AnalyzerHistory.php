<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class AnalyzerHistory
{
    public const OPTION = 'csgs_seo_analysis_history';

    public static function all(): array
    {
        $reports = get_option(self::OPTION,[]);
        foreach ($reports as &$report) {
            if ($report['source']!=='Rank Math') {
                $report['source'] = 'SEO Maxxing';
            }
        }
        unset($report);
        return $reports;
    }

    public static function save(array $report): string
    {
        $reports = self::all();
        $id = $report['source']==='Rank Math' ? md5(serialize($report)) : wp_generate_uuid4();
        if (isset($reports[$id])) {
            return $id;
        }
        $reports[$id] = $report;
        uasort($reports,static fn($a,$b)=>$b['date']<=>$a['date']);
        $n = [];
        foreach ($reports as $key=>$row) {
            $group = $row['source'].$row['kind'];
            $n[$group] = ($n[$group] ?? 0)+1;
            if ($n[$group]>20) {
                unset($reports[$key]);
            }
        }
        if (!isset($reports[$id]) || !update_option(self::OPTION,$reports,false)) {
            throw new RuntimeException('Não foi possível registrar a análise no histórico.');
        }
        return $id;
    }

    public static function import(array $args,array $flags): void
    {
        global $wpdb;
        $data = [];
        if (isset($flags['file'])) {
            $path = realpath($flags['file']);
            if (!$path || !is_file($path) || filesize($path)>MB_IN_BYTES) {
                \WP_CLI::error('Informe um JSON local de até 1 MiB.');
            }
            $data = json_decode((string) file_get_contents($path),true);
        } else {
            foreach (['site'=>'rank_math_seo_analysis_','competitor'=>'rank_math_seo_analysis_competitor_'] as $key=>$prefix) {
                $items = [];
                foreach ((array) get_option($prefix.'results',[]) as $test=>$v) {
                    if (is_array($v)) {
                        $items[$test] = [$v['status'] ?? '',$v['category'] ?? ''];
                    }
                }
                if ($items) {
                    $data[$key] = ['date'=>(int) get_option($prefix.'date'),'url'=>get_option($prefix.'url') ?: ($key==='site'?home_url('/'):''),
                        'items'=>$items];
                }
            }
        }
        if (!$data || !is_array($data)) {
            \WP_CLI::error('Nenhuma análise válida.');
        }
        $pending = [];
        foreach ($data as $kind=>$row) {
            $url = Settings::url($row['url'] ?? '');
            if (!in_array($kind,['site','competitor'],true) || !$url || str_contains($url,'?')
                || !is_int($row['date'] ?? null) || $row['date']<=0 || !is_array($row['items'] ?? null)) {
                \WP_CLI::error('Dados de análise inválidos.');
            }
            $checks = $unmapped = [];
            foreach ($row['items'] as $id=>$item) {
                if (!isset(SeoAnalyzer::LABELS[$id])) {
                    // Preserve only inert identifiers. Do not store HTML, remote callbacks or arbitrary payloads.
                    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D',$id)
                        || !is_array($item) || !is_string($item[0]??null) || !is_string($item[1]??null)
                        || !preg_match('/^[a-zA-Z0-9_.: -]{0,64}$/D',$item[0])
                        || !preg_match('/^[a-zA-Z0-9_.: -]{0,64}$/D',$item[1])) {
                        \WP_CLI::error('Identificador histórico inválido.');
                    }
                    $unmapped[$id]=['status'=>$item[0],'group'=>$item[1]];
                    continue;
                }
                if (!is_array($item) || !is_string($item[0] ?? null) || !is_string($item[1] ?? null)
                    || !isset(SeoAnalyzer::STATES[$item[0]],SeoAnalyzer::GROUPS[$item[1]])) {
                    \WP_CLI::error('Resultado inválido.');
                }
                $checks[$id] = ['status'=>$item[0],'group'=>$item[1],'detail'=>'Estado registrado pelo Rank Math','fix'=>''];
            }
            if (!$checks && !$unmapped) {
                \WP_CLI::error('Nenhuma verificação encontrada.');
            }
            $report = compact('kind','url','checks')+['source'=>'Rank Math','score'=>null,'date'=>$row['date']];
            if ($unmapped) {
                $report['unmapped']=$unmapped;
                \WP_CLI::line(count($unmapped).' verificações arquivadas sem avaliação.');
            }
            \WP_CLI::line($kind.' · '.count($checks).' verificações.');
            if (!isset(self::all()[md5(serialize($report))])) {
                $pending[] = $report;
            }
        }
        \WP_CLI::line(count($pending).' novas análises.');
        if (isset($flags['apply']) && $pending) {
            $result=ChangeJournal::batch('legacy-analyzer',[$wpdb->options],static function () use ($pending):array {
                ChangeJournal::watch(['option',self::OPTION]);
                foreach ($pending as $report) {
                    self::save($report);
                }
                return [];
            });
            \WP_CLI::line($result['journal']??'');
        }
    }
}
