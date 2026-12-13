# WP OpenSEO · Guia de configuração

Versão **0.19.4** para WordPress. Código do plugin em [plugin/](../plugin/seo-maxxing.php). A distribuição usa o diretório `seo-maxxing` e mantém as chaves de dados, os blocos registrados e os comandos `csgs-seo` para permitir a troca entre edições. Ative apenas uma edição por site.

## Atualização 0.19.4

O widget da página inicial do WordPress mostra cliques, impressões, CTR, posição média, termos no top 100, sessões orgânicas e alertas conforme as permissões e os módulos ativos. O gráfico usa os últimos 30 dias da coleta disponível. A comparação do Search Console exige dois períodos completos.

Ao abrir o painel pela primeira vez, o WordPress agenda o resumo local por hora. A primeira atualização depende do cron. A renderização não consulta APIs externas nem carrega JavaScript adicional. O teste sintético `tests/widget73.php` integra a suíte local.

## Atualização 0.19.2

O sitemap omite a data de modificação da página configurada como listagem de posts. As datas do índice continuam calculadas a partir das entradas datadas de cada parte. A nova versão ignora os mapas antigos em cache, inclusive com Redis.

## Atualização 0.19.1

- O filtro `seo_maxxing/social_image` recebe o array com `url`, a rede (`facebook` ou `twitter`) e o objeto consultado. Para trocar a capa, devolva uma nova URL e os campos `width`, `height`, `type` e `alt`. Use `csgs_seo/json_ld` para complementar o grafo. O provedor de imagens e de autoria é opcional e externo à distribuição.
- O blog configurado como página de posts passa a integrar a trilha estruturada. O título e o endereço são os da página local.
- Para recuperar dados de importações antigas, mantenha as tabelas de origem, faça backup e repita as prévias `wp csgs-seo import-search-console` e `wp csgs-seo import-link-checks`. Confira os resultados antes de usar `--apply`. A resposta bruta e a mensagem de erro são opcionais no final de cada linha dos arquivos de entrada. Trate históricos, CSV e pacotes de transferência como privados.

## Requisitos

Use PHP 8.3 ou posterior com DOM, mbstring e Sodium. Os trabalhos que gravam dados em lote exigem tabelas InnoDB. A matriz local usa WordPress 7.1.5 com MariaDB 11.4 ou MySQL 8.4. Redis e Elementor são opcionais. Os testes de integração com Redis usam o Redis Object Cache e o cliente Predis.

## Uso

- **Sitemaps** — O índice e as páginas XML usam as datas persistidas. A revisão do cache é isolada por site. Em integrações SQL próprias, limpe os caches dos objetos afetados e chame `do_action('csgs_seo/sitemap/after_batch')` após confirmar ou desfazer o lote.
- **Links** — As listas de posts e páginas mostram links internos, externos e recebidos. Enquanto a extração está incompleta, o painel identifica a pendência. As sugestões usam conteúdo pilar elegível. Ajuste as preferências em **Mapas de links** e em cada documento.
- **Mapas de links** — Cadastre a expressão principal, as variações e o destino. Confira a prévia por origem. Escolha exibição dinâmica, aplicação manual ou gravação ao salvar. Mapas legados chegam pausados. A versão, os documentos processados e as cópias de reversão são armazenados no próprio site. Uma alteração posterior pode bloquear a reversão do documento afetado.
- **Exportar links** — O CSV de correções e os arquivos de segundo plano usam uma visão consistente do índice. A fila aceita CSV, JSON e tabela HTML compatível com Excel com extensão XLS. O download exige o usuário que o solicitou e expira em 24 horas.
- **Relatórios e desempenho** — Escolha as fontes atuais ou o histórico, os destinatários e as seções. Frequência e janela de 7, 15 ou 30 dias são independentes. Confira o fuso e a cobertura de cada período. O histórico distingue aceitação pelo transporte, falha e resultado incerto.
- **PageSpeed** — Habilite a coleta apenas para URLs públicas que você deseja enviar ao Google. Escolha dispositivos, intervalo, limite diário e tipos de conteúdo. Se usar uma chave, mantenha `SEO_MAXXING_PSI_KEY` na configuração privada do servidor.
- **SEO Analyzer** — O desempenho e a captura móvel dependem de uma medição válida. A comparação do domínio alternativo requer confirmação de controle dos dois nomes. A avaliação de minificação usa uma amostra da própria origem. A configuração booleana `SEO_MAXXING_DIRECTORY_LISTING` só deve ser definida com evidência do servidor. Sem evidência, o teste fica inconclusivo.
- **Google Trends** — Use o filtro `seo_maxxing/trends_query` para um provedor autorizado ou configure `SEO_MAXXING_SERPAPI_KEY` no servidor e selecione SerpApi. As consultas automáticas começam desligadas. Rascunhos e conteúdos protegidos exigem ação explícita. O link e o CSV continuam disponíveis no Elementor.

Para conectar um cache de página externo, assine `seo_maxxing/refresh_site` com o motivo da invalidação e `seo_maxxing/refresh_urls` com uma lista de URLs. A edição aberta oferece `csgs_seo/json_ld` para políticas de autoria personalizadas.

## Recuperação

Em **Recuperação**, exporte os grupos necessários. O arquivo NDJSON é **legível** e assinado. Guarde a chave de transferência separadamente. O limite é 128 MiB por pacote e 4 MiB por linha. O limite de upload do servidor também se aplica ao painel. A prévia vale uma hora.

O pacote pressupõe que as páginas, os termos, as mídias e os usuários editoriais já existam. Confira as associações. Os modelos de Schema podem ser criados com IDs novos. A opção padrão completa lacunas. A opção de substituição grava os registros selecionados sem apagar registros ausentes do pacote. Não há transferência de concessões OAuth, segredos, destinatários ou documentos editoriais completos. Reveja permissões, credenciais, domínio e agendas antes de voltar a ativar serviços.

A planilha de SEO do próprio site aceita até 20.000 registros e 16 MiB. Mantenha o cabeçalho e as quatro primeiras colunas. Deixe vazio para preservar e use `[remover]` para excluir um campo. Para desfazer, confira a operação ou reverta a restauração inteira. As cópias locais cifradas dependem das chaves do WordPress e do prefixo original. Inclua essas chaves no backup protegido do ambiente.

O comando `wp help csgs-seo recovery` descreve as ações do WP-CLI. Use um administrador e um arquivo fora da raiz pública. Forneça `SEO_MAXXING_TRANSFER_KEY` no ambiente do processo, com 64 dígitos hexadecimais aleatórios. Evite gravar a chave no histórico do terminal.

## Configuração e recursos da versão 0.19.0

Em **SEO Maxxing → Configuração e módulos**, escolha o perfil simples ou avançado e confira a identidade, as dependências e os serviços. As configurações já instaladas permanecem disponíveis. O assistente oferece reversão em lote. A desativação de um módulo interrompe os agendamentos correspondentes.

- **Compartilhamento e imagens** — Configure perfis de rede social, cartões, datas, imagens e marca-d’água. O processamento de imagem depende de um editor local compatível. Em Sitemaps, escolha os campos públicos de imagem e as regras de notícias. Na biblioteca de mídia, abra a imagem e use **Sitemap XML** para permitir ou excluir o anexo. O padrão respeita as exclusões anteriores do Rank Math. A escolha exige a permissão de sitemaps e a de editar a imagem.
- **Editor e migração** — Revise Schema de posts e termos, blocos, atalhos e locais. A conversão de conteúdo externo depende da estrutura de origem. Confira avisos e quantidade de itens na prévia antes de aplicar.
- **Arquivos de categorias e autores** — Em Imagens, links e anexos, escolha se quer remover a base das categorias, trocar a base de autores ou atribuir um slug por ID. Os caminhos atuais permanecem como padrão. Verifique os conflitos e a paginação em uma cópia local.
- **CSV e configurações** — O CSV editorial usa ID, tipo e slug. O limite é de 500 linhas e 2 MiB. A prévia guarda o arquivo criptografado por até 20 minutos. A opção de atualizar campos existentes afeta apenas títulos, descrições e imagens sociais. A cópia de configurações lê as opções gerais, títulos e sitemaps. Revise as permissões e importe as regras nas telas próprias.
- **Administração** — Use Permissões para delegar ações por função. O diagnóstico informa as condições de execução das ferramentas locais. Teste a restauração em uma cópia descartável.
- **Lojas** — O WooCommerce e o Easy Digital Downloads são opcionais. Ative Schema antes de delegar os dados de produto. A remoção de bases de links é opcional. Verifique rotas e conflitos antes de habilitá-la.
- **Medições** — A inspeção automática de URLs exige seleção de propriedade e limite explícito. O GA4 mantém séries por propriedade e fluxo. O acompanhamento de palavras-chave distingue movimento e variação entre períodos.
- **AdSense** — Configure `SEO_MAXXING_ADSENSE_CLIENT_ID` e `SEO_MAXXING_ADSENSE_CLIENT_SECRET` no servidor e registre a URL de retorno indicada no painel. O acesso é de leitura. A receita se refere à conta inteira e pode ser revista pelo provedor. Autorizar envio por e-mail exige revisar os destinatários. Mudar a lista suspende essa autorização.

## Testes isolados

Os scripts exigem Python 3, Docker Compose e as imagens já disponíveis localmente. O laboratório cria e remove apenas seus próprios volumes. O WordPress fica sem acesso externo. Respostas de APIs e entregas de e-mail são simuladas.

```powershell
python -X utf8 tests/run.py
python -X utf8 tests/run.py --large
python -X utf8 tests/e2e_sitemap54.py --redis-dir CAMINHO_DA_PASTA_REDIS_CACHE
```

O primeiro comando confere os manifestos, cria instalações independentes e testa os fluxos do editor, mapas, CSV, coleta, relatórios, importação e reversão. O segundo inclui a restauração de 50.203 alterações. O terceiro compara as leituras XML com e sem Redis. A pasta informada deve conter o arquivo `redis-cache.php`.

## Licença e créditos

Esta árvore local usa [GPL-3.0-or-later](../COPYING). O motor determinístico adaptado de Rank Math Free 1.0.283, os dicionários e a fonte de ícones são mantidos em [assets/vendor](../plugin/assets/vendor/). Os avisos de terceiros são preservados. A árvore inclui apenas o código distribuível do plugin e ensaios sintéticos. A referência Pro e os dados de sites ficam fora do pacote.
