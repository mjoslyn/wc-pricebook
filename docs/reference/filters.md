# Filters & hooks

Every configurable value is also a filter, so a theme or companion plugin can override
it without touching the stored option.

## Configuration

| Filter | Overrides |
|---|---|
| `wc_pricebook_tiers` | Tier definitions |
| `wc_pricebook_rules` | Rule → taxonomy bindings |
| `wc_pricebook_visibility_roles` | Visibility role definitions |

## Identity & membership

| Filter | Overrides |
|---|---|
| `wc_pricebook_pricing_user` | Resolve the effective (parent) pricing user — see [Multi-account](/concepts/multi-account) |
| `wc_pricebook_is_manager` | Whether a user is a pricing manager |
| `wc_pricebook_user_tier` | Whether a user belongs to a given tier |
| `wc_pricebook_category_roles` | A user's category → role mappings |

## Meta keys

Point the plugin at a store's existing meta instead of its defaults:

| Filter | Overrides |
|---|---|
| `wc_pricebook_user_meta_keys` | Per-user meta keys (My Products, include/exclude categories, category roles) |
| `wc_pricebook_user_pricing_meta` | Per-customer product-price override meta key |
| `wc_pricebook_base_meta` | MSRP / base price meta key |
| `wc_pricebook_bulk_pricing_meta` | Quantity-break meta key |

## Pricing

| Filter | Overrides |
|---|---|
| `wc_pricebook_tier_requires_explicit_sale_price` | Require a tier's own sale price to be "on sale" (default: fall back to the MSRP sale price when lower) |
| `wc_pricebook_allow_zero_price` | Keep a resolved $0 as a real price. Default `false` blanks it to "Call for Price" — see [Price resolution](/concepts/resolution#zero-prices) |
| `wc_pricebook_bulk_table_allow_role_attr` | Whether the bulk-pricing shortcodes honor `role="all"` or a tier key for this viewer (`$allowed`, `$role`, `$product_id`). Default: managers only; others always see their own tier |
| `wc_pricebook_memoize_prices` | Cache each resolved price for the rest of the request. Default `true`; the cache clears on any product meta, user meta, user role or `wc_pricebook*` option change. Return `false` to resolve every lookup from scratch |

## Pricelist export

Used by the [pricelist export](/reference/pricelist-export):

| Filter | Overrides |
|---|---|
| `wc_pricebook_export_settings` | Recipient / schedule / role filter |
| `wc_pricebook_export_product_ids` | The product refs included in the export |
| `wc_pricebook_export_user_query` | The `WP_User_Query` args used to gather users |
| `wc_pricebook_export_batch_rows` | Target CSV rows per background (Action Scheduler) batch — default 5,000 |

## Catalog export

Used by the [catalog export](/reference/catalog-export). The module is **off by default** —
`wc_pricebook_catalog_pdf_enabled` opts in.

| Filter | Overrides |
|---|---|
| `wc_pricebook_catalog_pdf_enabled` | Register the shortcode + download endpoint (default `false`) |
| `wc_pricebook_catalog_pdf_shortcode` | The buttons shortcode tag (default `wc_pricebook_catalog`) |
| `wc_pricebook_catalog_pdf_url_shortcode` / `wc_pricebook_catalog_csv_url_shortcode` | The URL-only shortcode tags (default `catalog_pdf_url` / `catalog_csv_url`) |
| `wc_pricebook_catalog_pdf_columns` | Full-matrix columns — ordered `[ tier_key => label ]` (default MSRP + every tier) |
| `wc_pricebook_catalog_pdf_show_full_matrix` | Whether a viewer sees the full matrix vs MSRP + their own price (default: managers) |
| `wc_pricebook_catalog_pdf_excluded_categories` | Product-category term IDs to leave out |
| `wc_pricebook_catalog_pdf_skip_product` | Per-product skip flag (`$skip`, `$product_id`) |
| `wc_pricebook_catalog_pdf_your_price_label` | Header for the customer's own-price column (default "Your Price") |
| `wc_pricebook_catalog_pdf_button_label` / `wc_pricebook_catalog_csv_button_label` | Download button text |
| `wc_pricebook_catalog_pdf_filename` / `wc_pricebook_catalog_csv_filename` | Downloaded file names |
| `wc_pricebook_catalog_pdf_mpdf_config` | mPDF constructor config (format, margins, tempDir) |
| `wc_pricebook_catalog_cache_ttl` | Seconds a cached catalog is served before rebuilding (default 900; `0` disables) |
| `wc_pricebook_catalog_cache_key` | Cache key for the viewer (`$key`, `$format`); default covers the logged-in and pricing user |

## Example

```php
// Treat a custom capability as the "distributor" tier.
add_filter( 'wc_pricebook_user_tier', function ( $has, $user_id, $tier_key ) {
    if ( 'distributor' === $tier_key ) {
        return user_can( $user_id, 'b2b_customer' );
    }
    return $has;
}, 10, 3 );
```
