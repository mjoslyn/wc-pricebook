# Catalog export

A print-ready **PDF** and a **CSV** of the product catalog, priced for the current customer.
Both come from one module (`src/CatalogPdf/CatalogPdf.php`) and one download endpoint; the PDF
is rendered with [mPDF](https://mpdf.github.io/) (a Composer dependency of the plugin).

The module is **off by default**. A host opts in with a single filter:

```php
add_filter( 'wc_pricebook_catalog_pdf_enabled', '__return_true' );
```

## What it renders

- **PDF** — a letter-format catalog grouped by product category, with a header built from your
  site identity (Customizer logo + site name). Each viewer sees either:
  - **their own price** — MSRP + a "Your Price" column (`price_for_user`), or
  - the **full tier matrix** — MSRP + one column per tier (`price_as_tier`) — for viewers the
    `wc_pricebook_catalog_pdf_show_full_matrix` filter returns `true` for (managers by default).
- **CSV** — one row per product: `SKU, Name, Price, Description, Category, URL`. `Price` is the
  viewer's own price; `URL` is a spreadsheet `=HYPERLINK(...)` cell that reads "Click to View".

Products and categories can be trimmed with `wc_pricebook_catalog_pdf_excluded_categories`
(term IDs) and `wc_pricebook_catalog_pdf_skip_product` (`$skip`, `$product_id`).

## Shortcodes

| Shortcode | Default tag | Output |
|---|---|---|
| Buttons | `wc_pricebook_catalog` | "Download (PDF)" + "Download (CSV)" buttons. `format="pdf"\|"csv"\|"both"` |
| PDF URL | `catalog_pdf_url` | Just the PDF download URL (for a custom link/button) |
| CSV URL | `catalog_csv_url` | Just the CSV download URL |

All three tags are filterable — see [Filters & hooks](/reference/filters#catalog-export).

## Download endpoint

The buttons and URL shortcodes point at `/catalog-download/pdf/` and `/catalog-download/csv/`
(or `?wc_pricebook_catalog=pdf|csv` without pretty permalinks). The endpoint is public and
needs no nonce, so the links are safe on page-cached URLs. Each viewer gets a catalog built
from their own pricing and visibility.

The catalog leaves out products hidden from the viewer, products set to
**Catalog visibility: Hidden**, and password-protected products.

### Caching

Building the catalog walks every product, so the output is cached on disk for 15 minutes
per viewer (all guests share one copy). The cache lives in the protected
`uploads/wc-pricebook/` directory under unguessable names, and is cleared whenever a product,
product category, user role or profile, or the Pricebook settings change. While one request
builds a file, concurrent requests for the same file get a `503` with `Retry-After`.
Managers are never cached, since they preview other pricing views. Tune it with
`wc_pricebook_catalog_cache_ttl` (seconds, `0` disables) and `wc_pricebook_catalog_cache_key`.

## Example — a store-specific catalog

```php
// Turn it on and bind it to a store's own shortcode tag.
add_filter( 'wc_pricebook_catalog_pdf_enabled', '__return_true' );
add_filter( 'wc_pricebook_catalog_pdf_shortcode', fn() => 'print-catalog-full' );

// Everyone sees their own price; only managers get the full matrix (the default).
// Leave categories 15 and 218 out of the catalog.
add_filter( 'wc_pricebook_catalog_pdf_excluded_categories', fn() => array( 15, 218 ) );
```
