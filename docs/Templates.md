# Twig and XSLT export templates

Use Twig or XSLT in **File & delivery** when a receiving system needs a custom document. Each artifact part is rendered as one document with its own records, so put any header, footer, or root element in the template. An unsplit export renders one document.

Set `format` to `twig` or `xslt`, enter the source in **Document template** (`document_template`), and select an **Output file extension** (`template_extension`). The extensions are `txt`, `csv`, `tsv`, `json`, `jsonl`, and `xml`. The chosen extension names the file. The template owns its UTF-8 content, quoting, delimiters, escaping, and formula protection.

The template receives mapped values as strings, including any column transformations and fallbacks. Reference fields by their exact column labels. With nested lines enabled, each parent has a collection under the configured collection key. It contains the mapped child records and can be empty. Selection and delivery tracking count input records. Use profile filters to exclude records from an export. Omitting a record inside the template only changes the generated document.

Profile validation renders a sample that sets every mapped value to `1` and includes one child when nested lines are configured. **Render sample output** uses up to 10 matching rows and the current order selection for previews. Use it to check value-dependent branches and download the sample to test it with the receiving system.

## Twig

The `records` variable is a list of records for this part. Bracket notation works with any column label. Lookup of a missing label raises an error unless the expression guards the lookup, for example with `is defined` or `|default('')`.

This example uses the labels `Order ID` and `SKU` and the collection key `Items`. Adapt these names to the profile.

```twig
<orders>
{% for record in records %}
  <order id="{{ record['Order ID']|e('html_attr') }}">
  {% for item in record['Items'] %}
    <item>{{ item['SKU']|e }}</item>
  {% endfor %}
  </order>
{% endfor %}
</orders>
```

Twig writes interpolated values as plain text by default. Use `|e` for markup text and an appropriate escaping strategy for attributes. For other structured outputs, make the template quote and escape values according to the receiving format.

Templates can use `for` and `if`, basic expressions and built-in value tests such as `defined` and `empty`. The available filters are `default`, `e`, `escape`, `join`, `length`, `lower`, `number_format`, `replace`, `trim`, `upper`, and `url_encode`. Template loading, inheritance, macros, functions and callback filters are blocked by the sandbox.

## XSLT

Supply a complete XSLT 1.0 stylesheet. It transforms a UTF-8 XML document of the mapped records. Every scalar value uses a `field` element. Labels and collection keys appear in the `name` attributes, including labels with spaces or punctuation.

```xml
<records>
  <record>
    <field name="Order ID">01234</field>
    <collection name="Items">
      <record>
        <field name="SKU">A&amp;B-01</field>
      </record>
    </collection>
  </record>
</records>
```

This stylesheet produces the same shape as the Twig example.

```xml
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
  <xsl:output method="xml" encoding="UTF-8" omit-xml-declaration="yes"/>
  <xsl:template match="/">
    <orders>
      <xsl:for-each select="records/record">
        <order id="{field[@name='Order ID']}">
          <xsl:for-each select="collection[@name='Items']/record">
            <item><xsl:value-of select="field[@name='SKU']"/></item>
          </xsl:for-each>
        </order>
      </xsl:for-each>
    </orders>
  </xsl:template>
</xsl:stylesheet>
```

The processor supports UTF-8 XML, HTML, and text output methods. In XML output, ordinary text nodes and attributes are escaped by the serializer. Characters excluded from XML 1.0 are stripped from mapped values before the transform, as in standard XML export. Stylesheets cannot declare DTDs or output doctypes, import or include stylesheets, access secondary documents, or use extension instructions or functions.

## Limits

| Limit | Value |
|---|---:|
| Template source | 65,536 bytes |
| Parent input records per part | 5,000 |
| Mapped values per part, including children | 100,000 |
| Serialized mapped input per part, including labels | 8 MiB |
| Rendered output per part | 16 MiB |
| Worker time per part | 15 seconds |
| Worker PHP memory | 192 MiB |
| Workers for a split template export | 1–4 |
| Workers for an unsplit template export | 1 |

Render failures, limit violations, and empty rendered output fail the export. For large selections, enable artifact splitting and choose a part size that stays within the input and output limits. Set **Parallel workers** (`workers`) to render multiple split parts concurrently.

Twig requires `twig/twig` 3.32.1 or later in the 3.x series. XSLT requires PHP's DOM and XSL extensions.
