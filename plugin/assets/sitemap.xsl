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
                    body { margin: 2rem auto; padding: 0 1rem; max-width: 70rem; font: 1rem/1.5 system-ui, sans-serif; color: #20252a; }
                    table { border-collapse: collapse; width: 100%; }
                    th, td { padding: .55rem; border-bottom: 1px solid #ddd; text-align: left; }
                    td:first-child { overflow-wrap: anywhere; }
                </style>
            </head>
            <body>
                <h1>Sitemap XML<xsl:if test="//v:video"> de vídeos</xsl:if></h1>
                <table>
                    <thead><tr><th scope="col">URL</th><th scope="col">Última alteração</th></tr></thead>
                    <tbody>
                        <xsl:for-each select="sm:sitemapindex/sm:sitemap | sm:urlset/sm:url">
                            <tr><td><a href="{sm:loc}"><xsl:value-of select="sm:loc"/></a>
                                <xsl:for-each select="v:video">
                                    <p><strong><xsl:value-of select="v:title"/></strong>
                                    <xsl:if test="v:duration"> · <xsl:value-of select="v:duration"/> s</xsl:if>
                                    <br/><xsl:value-of select="v:description"/></p>
                                </xsl:for-each></td>
                                <td><xsl:value-of select="sm:lastmod"/></td></tr>
                        </xsl:for-each>
                    </tbody>
                </table>
            </body>
        </html>
    </xsl:template>
</xsl:stylesheet>
