<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use WP_Post;

final class SpecializedSchemaPresets
{
    public const LABELS = [
        'Book' => 'Livro', 'Recipe' => 'Receita', 'JobPosting' => 'Vaga de emprego', 'Music' => 'Música',
        'Person' => 'Pessoa', 'Restaurant' => 'Restaurante', 'HowTo' => 'Passo a passo', 'Dataset' => 'Conjunto de dados',
        'ClaimReview' => 'Verificação de fatos', 'Movie' => 'Filme', 'PodcastEpisode' => 'Episódio de podcast',
        'ItemList' => 'Carrossel (lista de itens)', 'LocalBusiness' => 'Empresa local',
    ];
    private const URL = ['URL', 'url', 'Endereço público do item.'];
    private const AUTHOR = ['Autor', 'text', 'Nome público do autor.'];
    private const DATE = ['Publicação', 'date', 'Em branco, usa a data do conteúdo.'];
    private const STEPS = ['Etapas', 'textarea', 'Uma etapa por linha. Use Título | Instrução para indicar um título.'];
    private const ADDRESS = [
        'streetAddress' => ['Endereço', 'text', 'Rua e número.'],
        'addressLocality' => ['Cidade', 'text', 'Município.'],
        'addressRegion' => ['Estado', 'text', 'Estado ou região.'],
        'postalCode' => ['CEP', 'text', 'Código postal.'],
        'addressCountry' => ['País', 'text', 'Use o código do país, como BR.'],
    ];
    private const DURATION = ['Duração', 'duration', 'Use o formato ISO 8601, como PT45M ou PT2H.'];

    private const BUSINESS = [
        'url' => self::URL,
        'telephone' => ['Telefone', 'text', 'Telefone público da empresa.'],
        'priceRange' => ['Faixa de preços', 'text', 'Faixa de preços exibida na página.'],
        'latitude' => ['Latitude', 'latitude', 'Coordenada entre −90 e 90.'],
        'longitude' => ['Longitude', 'longitude', 'Coordenada entre −180 e 180.'],
        'openingHours' => ['Horário de funcionamento', 'textarea', 'Um intervalo por linha. Use Mo-Fr 09:00-18:00 para dias e horários.'],
    ] + self::ADDRESS;
    public const FIELDS = [
        'Book' => [
            'author' => self::AUTHOR, 'url' => self::URL,
            'isbn' => ['ISBN', 'text', 'ISBN da edição descrita.'],
            'bookEdition' => ['Edição', 'text', 'Número ou nome da edição.'],
            'editions' => ['Outras edições', 'textarea', 'Uma por linha. Use título | ISBN | formato | URL. Formatos aceitos são Hardcover, Paperback, EBook e AudiobookFormat.'],
            'bookFormat' => ['Formato', ['Hardcover' => 'Capa dura', 'Paperback' => 'Brochura', 'EBook' => 'E-book', 'AudiobookFormat' => 'Audiolivro'], 'Formato da edição.'],
            'datePublished' => self::DATE,
        ],
        'Recipe' => [
            'author' => self::AUTHOR, 'datePublished' => self::DATE,
            'prepTime' => ['Tempo de preparo', 'duration', 'Use uma duração como PT20M.'],
            'cookTime' => ['Tempo de cozimento', 'duration', 'Use uma duração como PT30M.'],
            'totalTime' => self::DURATION,
            'recipeCategory' => ['Categoria', 'text', 'Tipo de prato.'],
            'recipeCuisine' => ['Culinária', 'text', 'Tradição culinária da receita.'],
            'recipeYield' => ['Rendimento', 'text', 'Porções ou quantidade produzida.'],
            'keywords' => ['Palavras-chave', 'text', 'Palavras-chave separadas por vírgulas.'],
            'calories' => ['Calorias', 'text', 'Valor por porção, como 250 kcal.'],
            'recipeIngredient' => ['Ingredientes', 'textarea', 'Um ingrediente por linha.'],
            'instructionMode' => ['Formato das instruções', ['single' => 'Texto único', 'steps' => 'Etapas'], 'Em branco, usa etapas.'],
            'recipeInstructions' => self::STEPS,
        ],
        'JobPosting' => [
            'hiringOrganization' => ['Empresa contratante', 'text', 'Nome da organização que oferece a vaga.'],
            'organizationUrl' => ['Site da empresa', 'url', 'Site público da empresa contratante.'],
            'organizationLogo' => ['Logotipo da empresa', 'url', 'Endereço público do arquivo do logotipo.'],
            'datePosted' => self::DATE,
            'validThrough' => ['Validade', 'date', 'Último dia para candidatura.'],
            'employmentType' => ['Tipo de contratação', ['FULL_TIME' => 'Tempo integral', 'PART_TIME' => 'Meio período', 'CONTRACTOR' => 'Prestador de serviços', 'TEMPORARY' => 'Temporário', 'INTERN' => 'Estágio', 'VOLUNTEER' => 'Voluntário', 'PER_DIEM' => 'Diária', 'OTHER' => 'Outro'], 'Regime da vaga.'],
            'locationType' => ['Local de trabalho', ['onsite' => 'Presencial', 'remote' => 'Remoto'], 'Vagas remotas usam o país de residência exigido abaixo.'],
            'salaryMin' => ['Salário inicial', 'amount', 'Valor mínimo ou fixo, sem separador de milhares.'],
            'salaryMax' => ['Salário máximo', 'amount', 'Preencha para anunciar uma faixa salarial.'],
            'salaryCurrency' => ['Moeda', 'currency', 'Código de três letras, como BRL.'],
            'salaryUnit' => ['Período do salário', ['HOUR' => 'Hora', 'DAY' => 'Dia', 'WEEK' => 'Semana', 'MONTH' => 'Mês', 'YEAR' => 'Ano'], 'Período ao qual o valor informado se refere.'],
        ] + self::ADDRESS,
        'Music' => [
            'musicType' => ['Tipo', ['MusicGroup' => 'Grupo musical', 'MusicAlbum' => 'Álbum musical'], 'Escolha grupo ou álbum.'],
            'url' => self::URL,
            'genre' => ['Gênero musical', 'text', 'Gênero do grupo ou álbum.'],
            'byArtist' => ['Artista', 'text', 'Grupo ou artista que gravou o álbum.'],
        ],
        'Person' => [
            'url' => self::URL,
            'email' => ['E-mail', 'email', 'Endereço de contato publicado na página.'],
            'gender' => ['Gênero', 'text', 'Informe apenas quando publicado na página.'],
            'jobTitle' => ['Cargo', 'text', 'Título profissional da pessoa.'],
            'sameAs' => ['Perfis oficiais', 'textarea', 'Uma URL por linha.'],
        ] + self::ADDRESS,
        'LocalBusiness' => self::BUSINESS + [
            'legalName' => ['Razão social', 'text', 'Nome de registro.'],
            'taxID' => ['Identificação fiscal', 'text', 'Por exemplo, o CNPJ.'],
            'paymentAccepted' => ['Pagamentos aceitos', 'text', 'Meios de pagamento disponíveis.'],
            'foundingDate' => ['Fundação', 'date', 'Data de fundação da empresa.'],
            'numberOfEmployees' => ['Funcionários', 'integer', 'Quantidade de funcionários da empresa.'],
            'email' => ['E-mail', 'email', 'Endereço público de contato.'],
            'sameAs' => ['Perfis públicos', 'textarea', 'Uma URL por linha.'],
        ],
        'Restaurant' => self::BUSINESS + [
            'servesCuisine' => ['Culinária', 'textarea', 'Um tipo de culinária por linha.'],
            'hasMenu' => ['Cardápio', 'url', 'Endereço público do cardápio.'],
        ],
        'HowTo' => [
            'totalTime' => self::DURATION,
            'step' => self::STEPS,
            'tool' => ['Ferramentas', 'textarea', 'Uma ferramenta por linha.'],
            'supply' => ['Materiais', 'textarea', 'Um insumo por linha.'],
        ],
        'Dataset' => [
            'url' => self::URL,
            'identifier' => ['Identificador', 'text', 'DOI ou código público do conjunto de dados.'],
            'creator' => ['Criador', 'text', 'Nome do responsável pelo conjunto de dados.'],
            'creatorType' => ['Tipo de criador', ['Person' => 'Pessoa', 'Organization' => 'Organização'], 'Tipo da entidade responsável.'],
            'license' => ['Licença', 'url', 'URL da licença de uso.'],
            'keywords' => ['Palavras-chave', 'text', 'Palavras-chave separadas por vírgulas.'],
            'sameAs' => ['Referências do conjunto', 'textarea', 'Uma URL por linha.'],
            'catalog' => ['Catálogo', 'text', 'Nome do catálogo de dados.'],
            'catalogUrl' => ['URL do catálogo', 'url', 'Endereço público do catálogo.'],
            'downloadUrl' => ['Download dos dados', 'url', 'Endereço público para baixar os dados.'],
            'encodingFormat' => ['Formato do arquivo', 'text', 'Tipo do arquivo, como text/csv.'],
            'temporalCoverage' => ['Cobertura temporal', 'text', 'Ano ou intervalo abrangido pelo conjunto.'],
            'spatialCoverage' => ['Cobertura geográfica', 'text', 'Nome da região abrangida pelo conjunto.'],
        ],
        'ClaimReview' => [
            'url' => self::URL, 'author' => self::AUTHOR, 'datePublished' => self::DATE,
            'claimReviewed' => ['Alegação verificada', 'textarea', 'Resuma a alegação que a página verifica.'],
            'claimSource' => ['Fonte da alegação', 'url', 'URL pública da alegação original.'],
            'claimAuthor' => ['Autor da alegação', 'text', 'Nome de quem fez a alegação.'],
            'ratingValue' => ['Nota', 'rating', 'Use uma nota numérica de 0 a 5.'],
            'ratingLabel' => ['Veredicto', 'text', 'Classificação publicada, como Falso ou Verdadeiro.'],
        ],
        'Movie' => [
            'url' => self::URL,
            'director' => ['Direção', 'textarea', 'Um diretor por linha.'],
            'actor' => ['Elenco', 'textarea', 'Um integrante do elenco por linha.'],
            'dateCreated' => ['Lançamento', 'date', 'Data de lançamento do filme.'],
            'duration' => self::DURATION,
            'genre' => ['Gênero', 'text', 'Gênero do filme.'],
            'trailer' => ['Trailer', 'url', 'URL de incorporação do trailer.'],
        ],
        'PodcastEpisode' => [
            'url' => self::URL, 'author' => self::AUTHOR, 'datePublished' => self::DATE, 'timeRequired' => self::DURATION,
            'episodeNumber' => ['Número do episódio', 'integer', 'Número inteiro do episódio.'],
            'series' => ['Podcast', 'text', 'Nome do podcast ao qual o episódio pertence.'],
            'seriesUrl' => ['URL do podcast', 'url', 'Endereço público da série.'],
            'seasonNumber' => ['Temporada', 'integer', 'Número inteiro da temporada.'],
            'contentUrl' => ['Áudio do episódio', 'url', 'Endereço direto do arquivo de áudio.'],
            'encodingFormat' => ['Formato do áudio', 'text', 'Tipo do arquivo, como audio/mpeg.'],
        ],
        'ItemList' => [
            'items' => ['Itens em ordem', 'textarea', 'Um item por linha. Informe a URL ou use Título | URL.'],
        ],
    ];

    public static function validate(string $type, array $values, bool $enabled): void
    {
        $required = match ($type) {
            'JobPosting' => ['hiringOrganization' => 'empresa contratante'],
            'ClaimReview' => ['claimReviewed' => 'alegação', 'ratingLabel' => 'veredicto', 'ratingValue' => 'nota'],
            'HowTo' => ['step' => 'etapas'],
            'Recipe' => ['recipeIngredient' => 'ingredientes', 'recipeInstructions' => 'etapas'],
            'ItemList' => ['items' => 'itens'],
            default => [],
        };
        $missing = array_diff_key($required, $values);
        if ($enabled && $missing) {
            throw new InvalidArgumentException('Preencha os campos obrigatórios: ' . implode(', ', $missing) . '.');
        }
        if ($enabled && $type === 'JobPosting' && ($values['locationType'] ?? '') !== 'remote'
            && !isset($values['addressLocality'], $values['addressCountry'])) {
            throw new InvalidArgumentException('Informe a cidade e o país da vaga presencial.');
        }
        if (isset($values['datePosted'], $values['validThrough']) && $values['datePosted'] > $values['validThrough']) {
            throw new InvalidArgumentException('A validade precisa ser igual ou posterior à data da vaga.');
        }
        if (array_intersect_key($values, array_fill_keys(['salaryMin', 'salaryMax', 'salaryCurrency', 'salaryUnit'], true))
            && (!isset($values['salaryMin'], $values['salaryCurrency'], $values['salaryUnit'])
                || (isset($values['salaryMax']) && (float) $values['salaryMax'] < (float) $values['salaryMin']))) {
            throw new InvalidArgumentException('Confira o valor, a moeda, o período e os limites da faixa salarial.');
        }
        if (isset($values['latitude']) !== isset($values['longitude'])) {
            throw new InvalidArgumentException('Preencha latitude e longitude juntas.');
        }
        foreach (self::lines($values['sameAs'] ?? '') as $url) {
            if (Settings::url($url) === '') {
                throw new InvalidArgumentException('Cada referência deve ser uma URL pública.');
            }
        }
        if (isset($values['items'])) {
            self::listItems($values['items']);
        }
        if (isset($values['editions'])) {
            self::book($values);
        }
        foreach (['step', 'recipeInstructions'] as $field) {
            if (isset($values[$field])) {
                if ($field !== 'recipeInstructions' || ($values['instructionMode'] ?? '') !== 'single') {
                    self::steps($values[$field]);
                }
            }
        }
        foreach (['actor', 'director', 'openingHours', 'recipeIngredient', 'servesCuisine', 'supply', 'tool'] as $field) {
            if (isset($values[$field])) {
                self::lines($values[$field]);
            }
        }
    }

    public static function node(string $type, array $node, array $v, WP_Post $post, array $page): array
    {
        $published = (string) get_post_time(DATE_W3C, false, $post);
        $url = $v['url'] ?? $page['url'];
        $author = isset($v['author']) ? ['@type' => 'Person', 'name' => $v['author']] : null;
        $address = self::address($v);
        $dateAuthor = array_filter(['datePublished' => $v['datePublished'] ?? $published, 'author' => $author]);
        $fields = match ($type) {
            'Book' => ['url' => $url] + $dateAuthor + self::book($v),
            'Music' => ['@type' => $v['musicType'] ?? 'MusicGroup', 'url' => $url,
                'genre' => $v['genre'] ?? '', 'byArtist' => isset($v['byArtist']) && ($v['musicType'] ?? '') === 'MusicAlbum'
                    ? ['@type' => 'MusicGroup', 'name' => $v['byArtist']] : null],
            'Person' => ['url' => $url, 'address' => $address, 'sameAs' => self::urls($v['sameAs'] ?? '')]
                + self::properties($v, 'email', 'jobTitle', 'gender'),
            'Restaurant', 'LocalBusiness' => ['url' => $url, 'address' => $address, 'servesCuisine' => self::lines($v['servesCuisine'] ?? ''),
                'sameAs' => self::urls($v['sameAs'] ?? ''),
                'numberOfEmployees' => isset($v['numberOfEmployees']) ? ['@type' => 'QuantitativeValue', 'value' => (int) $v['numberOfEmployees']] : null,
                'openingHours' => self::lines($v['openingHours'] ?? ''), 'geo' => isset($v['latitude'], $v['longitude'])
                    ? ['@type' => 'GeoCoordinates', 'latitude' => (float) $v['latitude'], 'longitude' => (float) $v['longitude']] : null]
                + self::properties($v, 'telephone', 'priceRange', 'hasMenu', 'legalName', 'foundingDate', 'taxID', 'paymentAccepted', 'email'),
            'Recipe' => $dateAuthor + self::recipe($v),
            'HowTo' => ['step' => self::steps($v['step'] ?? ''), 'tool' => self::named($v['tool'] ?? '', 'HowToTool'),
                'supply' => self::named($v['supply'] ?? '', 'HowToSupply')] + self::properties($v, 'totalTime'),
            'JobPosting' => self::job($node['name'], $v, $address, $published),
            'Dataset' => ['url' => $url] + self::dataset($v),
            'ClaimReview' => ['url' => $url] + $dateAuthor + self::claim($v),
            'Movie' => ['url' => $url, 'director' => self::named($v['director'] ?? '', 'Person'),
                'actor' => self::named($v['actor'] ?? '', 'Person'),
                'trailer' => isset($v['trailer']) ? ['@type' => 'VideoObject', 'embedUrl' => $v['trailer']] : null]
                + self::properties($v, 'dateCreated', 'duration', 'genre'),
            'PodcastEpisode' => ['url' => $url] + $dateAuthor + self::episode($v),
            'ItemList' => ['itemListElement' => self::listItems($v['items'] ?? '')],
        };
        if ($type === 'JobPosting') {
            unset($node['name']);
        } elseif ($type === 'PodcastEpisode' && isset($node['image'])) {
            $node['thumbnailUrl'] = $node['image'];
            unset($node['image']);
        }
        return array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []) + $node;
    }

    private static function book(array $v): array
    {
        $editions = [];
        foreach (self::lines($v['editions'] ?? '') as $line) {
            [$name, $isbn, $format, $url] = array_pad(array_map('trim', explode('|', $line, 4)), 4, '');
            if ($name === '' || $isbn === '' || !isset(self::FIELDS['Book']['bookFormat'][1][$format]) || !Settings::url($url)) {
                throw new InvalidArgumentException('Confira título, ISBN, formato e URL de cada edição.');
            }
            $editions[] = ['@type' => 'Book', 'name' => $name, 'isbn' => $isbn, 'bookFormat' => 'https://schema.org/' . $format,
                'url' => Settings::url($url)];
        }
        return ['workExample' => $editions] + self::properties($v, 'isbn', 'bookEdition')
            + (isset($v['bookFormat']) ? ['bookFormat' => 'https://schema.org/' . $v['bookFormat']] : []);
    }

    private static function recipe(array $v): array
    {
        return ['recipeIngredient' => self::lines($v['recipeIngredient'] ?? ''),
            'recipeInstructions' => ($v['instructionMode'] ?? '') === 'single'
                ? ($v['recipeInstructions'] ?? '') : self::steps($v['recipeInstructions'] ?? ''),
            'nutrition' => isset($v['calories']) ? ['@type' => 'NutritionInformation', 'calories' => $v['calories']] : null]
            + self::properties($v, 'prepTime', 'cookTime', 'totalTime', 'recipeCategory', 'recipeCuisine', 'recipeYield', 'keywords');
    }

    private static function job(string $title, array $v, array $address, string $published): array
    {
        $job = ['title' => $title, 'datePosted' => $v['datePosted'] ?? substr($published, 0, 10),
            'hiringOrganization' => array_filter(['@type' => 'Organization', 'name' => $v['hiringOrganization'] ?? '',
                'sameAs' => $v['organizationUrl'] ?? '', 'logo' => $v['organizationLogo'] ?? ''])]
            + self::properties($v, 'validThrough', 'employmentType');
        if (($v['locationType'] ?? '') === 'remote') {
            $job['jobLocationType'] = 'TELECOMMUTE';
            if (isset($v['addressCountry'])) {
                $job['applicantLocationRequirements'] = ['@type' => 'Country', 'name' => $v['addressCountry']];
            }
        } elseif ($address) {
            $job['jobLocation'] = ['@type' => 'Place', 'address' => $address];
        }
        if (isset($v['salaryMin'])) {
            $value = isset($v['salaryMax']) ? ['minValue' => (float) $v['salaryMin'], 'maxValue' => (float) $v['salaryMax']]
                : ['value' => (float) $v['salaryMin']];
            $job['baseSalary'] = ['@type' => 'MonetaryAmount', 'currency' => $v['salaryCurrency'],
                'value' => ['@type' => 'QuantitativeValue', 'unitText' => $v['salaryUnit']] + $value];
        }
        return $job;
    }

    private static function dataset(array $v): array
    {
        return [
            'sameAs' => self::urls($v['sameAs'] ?? ''),
            'creator' => isset($v['creator']) ? ['@type' => $v['creatorType'] ?? 'Organization', 'name' => $v['creator']] : null,
            'includedInDataCatalog' => isset($v['catalog']) || isset($v['catalogUrl'])
                ? array_filter(['@type' => 'DataCatalog', 'name' => $v['catalog'] ?? '', 'url' => $v['catalogUrl'] ?? '']) : null,
            'distribution' => isset($v['downloadUrl'])
                ? [array_filter(['@type' => 'DataDownload', 'contentUrl' => $v['downloadUrl'], 'encodingFormat' => $v['encodingFormat'] ?? ''])] : null,
            'spatialCoverage' => isset($v['spatialCoverage']) ? ['@type' => 'Place', 'name' => $v['spatialCoverage']] : null,
        ] + self::properties($v, 'identifier', 'license', 'keywords', 'temporalCoverage');
    }

    private static function claim(array $v): array
    {
        $source = array_filter(['@type' => 'Claim', 'url' => $v['claimSource'] ?? '']);
        if (isset($v['claimAuthor'])) {
            $source['author'] = ['@type' => 'Person', 'name' => $v['claimAuthor']];
        }
        return ['reviewRating' => isset($v['ratingValue'], $v['ratingLabel']) ? [
            '@type' => 'Rating', 'ratingValue' => (float) $v['ratingValue'], 'worstRating' => 0, 'bestRating' => 5,
            'alternateName' => $v['ratingLabel'],
        ] : null, 'itemReviewed' => count($source) > 1 ? $source : null] + self::properties($v, 'claimReviewed');
    }

    private static function episode(array $v): array
    {
        $episode = self::properties($v, 'timeRequired');
        if (isset($v['episodeNumber'])) {
            $episode['episodeNumber'] = (int) $v['episodeNumber'];
        }
        if (isset($v['series']) || isset($v['seriesUrl'])) {
            $episode['partOfSeries'] = array_filter(['@type' => 'PodcastSeries', 'name' => $v['series'] ?? '', 'url' => $v['seriesUrl'] ?? '']);
        }
        if (isset($v['seasonNumber'])) {
            $episode['partOfSeason'] = ['@type' => 'PodcastSeason', 'seasonNumber' => (int) $v['seasonNumber']];
        }
        if (isset($v['contentUrl'])) {
            $episode['associatedMedia'] = array_filter(['@type' => 'MediaObject', 'contentUrl' => $v['contentUrl'],
                'encodingFormat' => $v['encodingFormat'] ?? '']);
        }
        return $episode;
    }

    private static function address(array $v): array
    {
        $fields = array_intersect_key($v, self::ADDRESS);
        return $fields ? ['@type' => 'PostalAddress'] + $fields : [];
    }

    private static function properties(array $v, string ...$keys): array
    {
        return array_intersect_key($v, array_fill_keys($keys, true));
    }

    private static function lines(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn (string $line): bool => $line !== ''));
        if (count($lines) > 50) {
            throw new InvalidArgumentException('Use até 50 linhas em cada campo de lista.');
        }
        return $lines;
    }

    private static function named(string $text, string $type): array
    {
        return array_map(static fn (string $name): array => ['@type' => $type, 'name' => $name], self::lines($text));
    }

    private static function urls(string $text): array
    {
        return array_values(array_unique(array_map([Settings::class, 'url'], self::lines($text))));
    }

    public static function steps(string $text): array
    {
        // Existing presets use one line per step. Only multiline instructions need the array form.
        if (str_starts_with($text, '@steps:')) {
            $lines = json_decode(substr($text, 7), true, 3);
            if (!is_array($lines) || !array_is_list($lines) || !$lines || count($lines) > 50) {
                throw new InvalidArgumentException('Confira a lista de etapas.');
            }
        } else {
            $lines = self::lines($text);
        }
        $steps = [];
        foreach ($lines as $line) {
            if (!is_string($line)) {
                throw new InvalidArgumentException('Confira o texto da etapa.');
            }
            $line = sanitize_textarea_field($line);
            $parts = array_map('trim', explode('|', $line, 2));
            $instruction = array_pop($parts);
            if ($instruction === '') {
                throw new InvalidArgumentException('Informe a instrução de cada etapa.');
            }
            $steps[] = ['@type' => 'HowToStep', 'text' => $instruction] + (!empty($parts[0]) ? ['name' => $parts[0]] : []);
        }
        return $steps;
    }

    private static function listItems(string $text): array
    {
        $items = [];
        foreach (self::lines($text) as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            $url = Settings::url(array_pop($parts));
            if ($url === '' || isset($items[$url])) {
                throw new InvalidArgumentException('Cada item do carrossel precisa de uma URL válida e única.');
            }
            $items[$url] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'url' => $url]
                + (!empty($parts[0]) ? ['name' => $parts[0]] : []);
        }
        return array_values($items);
    }
}
