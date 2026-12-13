<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sm="http://www.sitemaps.org/schemas/sitemap/0.9"
    xmlns:v="http://www.google.com/schemas/sitemap-video/1.1"
    exclude-result-prefixes="sm v">
    <xsl:output method="html" encoding="UTF-8"/>
    <xsl:template match="/">
        <html lang="pt-BR">
            <head>
                <title>Sitemap XML</title>
                <meta name="viewport" content="width=device-width, initial-scale=1"/>
                <style>
                    body { margin:0; font:15px/1.55 system-ui,sans-serif; color:#253755; }
                    header { background:#2456be; color:white; padding:28px 0; }
                    .wrap, main { width:92%; max-width:1080px; margin:auto; }
                    h1 { margin:0 0 4px; font-size:26px; letter-spacing:-.5px; }
                    table { border-collapse:collapse; width:100%; margin:24px 0; }
                    th, td { padding:10px 14px; text-align:left; border-bottom:1px solid #dce4ef; }
                    th { background:#e7eefb; font-size:14px; }
                    td { overflow-wrap:anywhere; }
                    td:last-child { color:#485975; font-variant-numeric:tabular-nums; width:14em; }
                    tr:nth-child(even) { background:#f6f8fc; }
                    tbody tr:hover { background:#edf4ff; }
                    a { color:#174fad; text-decoration:none; }
                    a:hover, a:focus { text-decoration:underline; }
                    @media(max-width:600px) {
                        body, th { font-size:13px; }
                        th, td { padding:9px 6px; }
                        td:last-child { width:8em; }
                    }
                </style>
            </head>
            <body>
                <xsl:variable name="entries" select="sm:sitemapindex/sm:sitemap | sm:urlset/sm:url"/>
                <header><div class="wrap">
                    <h1><xsl:if test="sm:sitemapindex">Índice de sitemaps XML</xsl:if><xsl:if test="sm:urlset">Sitemap XML<xsl:if test="//v:video"> de vídeos</xsl:if></xsl:if></h1>
                    <xsl:value-of select="count($entries)"/>
                    <xsl:choose><xsl:when test="sm:sitemapindex"> sitemap</xsl:when><xsl:otherwise> URL</xsl:otherwise></xsl:choose>
                    <xsl:if test="count($entries) != 1">s</xsl:if>
                </div></header>
                <main>
                <table>
                    <thead><tr><th scope="col">URL</th><th scope="col">Última alteração</th></tr></thead>
                    <tbody>
                        <xsl:for-each select="$entries">
                            <tr><td><a href="{sm:loc}"><xsl:value-of select="sm:loc"/></a>
                                <xsl:for-each select="v:video">
                                    <p><strong><xsl:value-of select="v:title"/></strong>
                                    <xsl:if test="v:duration"> · <xsl:value-of select="v:duration"/> s</xsl:if>
                                    <br/><xsl:value-of select="v:description"/></p>
                                </xsl:for-each></td>
                                <td><xsl:choose><xsl:when test="sm:lastmod"><time datetime="{sm:lastmod}"><xsl:value-of select="translate(sm:lastmod, 'T', ' ')"/></time></xsl:when><xsl:otherwise>—</xsl:otherwise></xsl:choose></td></tr>
                        </xsl:for-each>
                    </tbody>
                </table>
                <footer><small>Gerado por WP OpenSEO</small></footer>
                </main>
            </body>
        </html>
    </xsl:template>
</xsl:stylesheet>
