<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Same-site editing sheet. The signed identity covers the old record, not the planned edits. */
final class EditorialCsv
{
    public const OBJECTS=['post'=>'Posts e páginas','term'=>'Termos','user'=>'Usuários'];
    public const FIELDS=[
        'title'=>'Título SEO','description'=>'Descrição','focus_keyword'=>'Foco','pillar'=>'Pilar','primary_term'=>'Termo principal',
        'canonical'=>'URL canônica','index'=>'Indexação','follow'=>'Seguir links','noarchive'=>'Não arquivar',
        'noimageindex'=>'Não indexar imagens','nosnippet'=>'Sem trecho','max-snippet'=>'Limite de trecho',
        'max-image-preview'=>'Prévia da imagem','max-video-preview'=>'Prévia do vídeo',
        'schema_default'=>'Schema padrão','schema_author_image'=>'Imagem do autor','social_title'=>'Título social',
        'social_description'=>'Descrição social','social_image'=>'Imagem social','og_type'=>'Tipo Open Graph',
        'card'=>'Cartão do X','twitter_title'=>'Título no X','twitter_description'=>'Descrição no X','twitter_image'=>'Imagem no X',
    ];
    private const HEADER=['object_type','id','path','version'];
    private const LIMIT=20000;
    private const BYTES=16777216;

    private static function validate(array $fields): void
    {
        if (!$fields || !array_is_list($fields) || array_diff($fields,array_keys(self::FIELDS)) || count($fields)!==count(array_unique($fields))) {
            throw new RuntimeException('Escolha um conjunto de colunas de SEO sem duplicações.');
        }
    }

    public static function check(string $kind,int $id): array
    {
        $identity=TransferMap::identity($kind,$id);
        $valid=$identity && match ($kind) {
            'post'=>in_array($identity['type'],Settings::types(),true) && current_user_can('edit_post',$id),
            'term'=>is_taxonomy_viewable($identity['type']) && current_user_can('edit_term',$id),
            'user'=>is_user_member_of_blog($id) && current_user_can('edit_user',$id),
            default=>false,
        };
        if (!$valid) {
            throw new RuntimeException('O objeto não existe ou a permissão de edição mudou.');
        }
        return $identity;
    }

    private static function key(string $kind,int $id,array $columns,array $snapshot): array
    {
        $identity=self::check($kind,$id);
        $signed=WorkStore::sign(WorkStore::json(['editorial-v1',TransferPackage::site(),$kind,$id,$identity,$columns,$snapshot]));
        return [$kind,(string)$id,(string)LinkCsv::spreadsheetText($identity['path']),$signed];
    }

    private static function ids(string $kind,array $select): \Generator
    {
        if ($select) {
            yield from $select;
            return;
        }
        global $wpdb;
        $last=0;
        do {
            $ids=match ($kind) {
                'post'=>$wpdb->get_col($wpdb->prepare("SELECT ID FROM $wpdb->posts WHERE ID>%d AND post_type IN (".
                    implode(',',array_fill(0,count(Settings::types()),'%s')).") AND post_status NOT IN ('trash','auto-draft')
                    ORDER BY ID LIMIT 250",$last,...Settings::types())),
                'term'=>$wpdb->get_col($wpdb->prepare("SELECT term_id FROM $wpdb->terms WHERE term_id>%d ORDER BY term_id LIMIT 250",$last)),
                'user'=>$wpdb->get_col($wpdb->prepare("SELECT ID FROM $wpdb->users WHERE ID>%d ORDER BY ID LIMIT 250",$last)),
            };
            if ($wpdb->last_error) {
                throw new RuntimeException('Falha ao listar objetos da planilha.');
            }
            foreach ($ids as $id) {
                $last=(int)$id;
                if ($kind==='term') {
                    $term=get_term($last);
                    if (!$term instanceof \WP_Term || !is_taxonomy_viewable($term->taxonomy)) {
                        continue;
                    }
                }
                if ($kind==='user' && !is_user_member_of_blog($last)) {
                    continue;
                }
                yield $last;
            }
        } while (count($ids)===250);
    }

    private static function cell(mixed $value): string
    {
        if (!is_scalar($value) && $value!==null) {
            throw new RuntimeException('Use o pacote integral para editar dados estruturados.');
        }
        $text=is_bool($value)?(string)(int)$value:(string)$value;
        return (string)LinkCsv::spreadsheetText($text);
    }

    private static function line($stream,array $fields): void
    {
        if (fputcsv($stream,$fields,',','"','',"\r\n")===false || ftell($stream)>self::BYTES) {
            throw new RuntimeException('A planilha excede 16 MiB. Selecione menos objetos ou colunas.');
        }
    }

    public static function export($stream,array $kinds,array $fields,string $only=''): int
    {
        Restore::authorize();
        self::validate($fields);
        if (!$kinds || array_diff($kinds,array_keys(self::OBJECTS)) || !preg_match('/^[\d,\s]*$/D',$only)) {
            throw new RuntimeException('Confira os tipos e os IDs dos objetos.');
        }
        $selected=array_values(array_filter(wp_parse_id_list($only)));
        if (trim($only)!=='' && (!$selected || count($kinds)!==1)) {
            throw new RuntimeException('Para informar IDs, selecione um único tipo de objeto.');
        }
        $n=0;
        fwrite($stream,"\xEF\xBB\xBF");
        self::line($stream,[...self::HEADER,...$fields]);
        foreach (array_unique($kinds) as $kind) {
            foreach (self::ids($kind,$selected) as $id) {
                if (++$n>self::LIMIT) {
                    throw new RuntimeException('Escolha até 20.000 objetos por planilha.');
                }
                $before=LocalState::read([$kind,$id,Settings::META]);
                $row=self::key($kind,$id,$fields,$before);
                foreach ($fields as $column) {
                    $row[]=self::cell($before[0][$column]??null);
                }
                self::line($stream,$row);
            }
        }
        rewind($stream);
        return $n;
    }

    public static function edits($stream): \Generator
    {
        Restore::authorize();
        if (!is_resource($stream) || fstat($stream)['size']>self::BYTES) {
            throw new RuntimeException('Envie um CSV UTF-8 de até 16 MiB.');
        }
        rewind($stream);
        if (fread($stream,3)!=="\xEF\xBB\xBF") {
            rewind($stream);
        }
        $head=fgetcsv($stream,0,',','"','');
        if (!is_array($head) || array_slice($head,0,4)!==self::HEADER) {
            throw new RuntimeException('Cabeçalho inválido. Use o CSV editorial com vírgulas gerado neste site.');
        }
        $fields=array_slice($head,4);
        self::validate($fields);
        $seen=[];
        $line=1;
        $settings=new Settings();
        while (($cells=fgetcsv($stream,0,',','"',''))!==false) {
            ++$line;
            if ($cells===[null]) {
                continue;
            }
            [$kind,$raw]=array_pad($cells,2,null);
            if (count($cells)!==count($head) || !isset(self::OBJECTS[$kind]) || !ctype_digit((string)$raw)
                || (int)$raw<1 || isset($seen[$kind.':'.$raw]) || count($seen)>=self::LIMIT) {
                throw new RuntimeException('Linha '.$line.' inválida, repetida ou além do limite de 20.000 registros.');
            }
            $seen[$kind.':'.$raw]=true;
            $id=(int)$raw;
            $r=[$kind,$id,Settings::META];
            $before=LocalState::read($r);
            if (self::key($kind,$id,$fields,$before)!==array_slice($cells,0,4)) {
                throw new RuntimeException('Linha '.$line.' desatualizada ou de outra origem. Gere um novo CSV.');
            }
            $data=$before[0]??[];
            $diff=[];
            foreach ($fields as $i=>$name) {
                $value=$cells[$i+4];
                $old=self::cell($data[$name]??null);
                if ($value===$old || $value==='') {
                    continue;
                }
                if (!preg_match('//u',$value) || strlen($value)>8192 || str_contains($value,"\0") || is_serialized($value)) {
                    throw new RuntimeException('Valor inválido na linha '.$line.', coluna '.$name.'.');
                }
                if ($value==='[remover]') {
                    if (!array_key_exists($name,$data)) {
                        continue;
                    }
                    unset($data[$name]);
                } else {
                    $clean=$settings->sanitizeFields([$name=>$value]);
                    if (!array_key_exists($name,$clean) || $clean[$name]!==$value
                        || ($name==='primary_term' && ($kind!=='post' || !has_category((int)$value,$id)))) {
                        throw new RuntimeException('Revise a linha '.$line.', coluna '.$name.'.');
                    }
                    $data[$name]=$clean[$name];
                }
                $diff[$name]=[$old,$value];
            }
            yield [$r,$before,$diff?($data?[$data]:[]):$before,$diff];
        }
        if (!$seen || !feof($stream)) {
            throw new RuntimeException('CSV vazio ou interrompido.');
        }
    }
}
