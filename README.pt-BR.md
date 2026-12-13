<div align="center">

# 🔎 WP OpenSEO

### SEO para WordPress. Código aberto. Sem assinatura.

**Ajuste a aparência das páginas na busca, corrija links quebrados e acompanhe como os leitores chegam ao site.**<br>
Integrado ao Gutenberg, ao Elementor e ao painel do WordPress.

[![GPL v3+](https://img.shields.io/badge/license-GPL--3.0--or--later-245b93.svg)](COPYING)
![WordPress](https://img.shields.io/badge/WordPress-tested%207.1.5-21759b.svg)
![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4.svg)
[![Release](https://img.shields.io/github/v/release/gaetaniarthur/WPOpenSEO?label=release&color=34495e)](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest)
[![PRs welcome](https://img.shields.io/badge/PRs-welcome-25806b.svg)](CONTRIBUTING.md)

[Projeto](#projeto) · [Recursos](#recursos) · [Instalação](#instalação) · [Guia](docs/guia.pt-BR.md) · [English](README.md)

[**Baixar o plugin para WordPress ↓**](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest/download/seo-maxxing.zip)

</div>

---

## Projeto

Trocar o endereço de uma página leva segundos. Encontrar os links que quebraram, testar o redirecionamento e conferir o sitemap costuma dar mais trabalho. O WP OpenSEO reúne essas tarefas no WordPress.

Ative só os módulos que precisa. Títulos, dados estruturados, links internos e sitemaps funcionam sem conta Google. Conecte os relatórios quando quiser medir os resultados.

## Recursos

| | O que você pode fazer |
|---|---|
| ✍️ **Editor** | Visualizar títulos, descrições e cartões sociais no Gutenberg ou no Elementor. |
| 🧩 **Dados estruturados** | Reutilizar modelos de schema, aplicar regras de inserção e criar blocos de FAQ, passo a passo e índice. |
| 🗺️ **Sitemaps** | Gerar mapas XML, de vídeos e notícias e atualizar o cache após edições, inclusive com Redis. |
| 🔗 **Links internos** | Priorizar páginas pilares e revisar sugestões e substituições antes de aplicá-las. |
| 🚦 **Redirecionamentos e 404** | Investigar URLs ausentes e exportar regras para Apache ou Nginx. |
| 📈 **Busca e tráfego** | Comparar cliques, impressões, CTR, posições e sessões orgânicas com acesso de leitura ao Search Console e ao GA4. |
| 🛠️ **Administração** | Auditar o site, agendar relatórios, revisar importações e executar operações em lote pelo WP-CLI. |

### Da edição à análise

1. Confira a prévia da busca e o endereço canônico no editor.
2. Revise os links internos sugeridos e os dados estruturados.
3. Publique, confira o sitemap e teste o redirecionamento se o endereço mudou.
4. Acompanhe os cliques por 30 dias. O widget compara períodos completos e avisa quando a coleta está desatualizada.

O widget lê um resumo local atualizado a cada hora. Ao abrir o painel, ele não faz chamadas externas nem carrega JavaScript adicional.

## Instalação

**Requisitos** · PHP 8.3 ou superior com DOM, mbstring e Sodium. As gravações em lote exigem InnoDB. Elementor e Redis são opcionais.

1. Baixe o [ZIP instalável](https://github.com/gaetaniarthur/WPOpenSEO/releases/latest/download/seo-maxxing.zip). O arquivo de código-fonte gerado pelo GitHub é para desenvolvimento.
2. Acesse **Plugins → Adicionar plugin → Enviar plugin** e ative **SEO Maxxing Open Source**.
3. Abra **SEO Maxxing → Configuração e módulos**, escolha o perfil e confira a identidade do site e o sitemap.

**Vai migrar um site?** Faça backup e ensaie em uma cópia. Mantenha só um emissor de metadados ativo. Compare endereços canônicos, diretivas de indexação, dados estruturados e redirecionamentos.

WP OpenSEO é o nome do projeto. Para preservar a compatibilidade, mantivemos a pasta `seo-maxxing`, as chaves de dados, os blocos e os comandos `wp csgs-seo`.

## Privacidade

Search Console e GA4 usam suas credenciais OAuth. O PageSpeed envia as URLs selecionadas ao Google. O IndexNow envia endereços aos buscadores participantes. Confira cada integração antes de ativá-la e guarde credenciais e backups fora do repositório.

[Guia completo](docs/guia.pt-BR.md) · [Segurança](SECURITY.md) · [Contribua](CONTRIBUTING.md) · [Versões](CHANGELOG.md)

## Licença

[GPL-3.0 ou posterior](COPYING). O analisador determinístico, os dicionários e a fonte de ícones incluem trabalho do Rank Math Free 1.0.283. Consulte os [arquivos e créditos](plugin/assets/vendor/).

Conheça também o [⚡ WP OpenSpeed](https://github.com/gaetaniarthur/WPOpenSpeed) para desempenho no WordPress.
