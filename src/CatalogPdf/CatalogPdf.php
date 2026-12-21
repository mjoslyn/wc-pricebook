<?php
/**
 * Product-catalog PDF module.
 *
 * A generic, print-ready product catalog rendered to PDF via mPDF. It loops the
 * WooCommerce product categories and renders a price table per category:
 *   - "full matrix" view: MSRP + one column per configured tier, and
 *   - "restricted" view: MSRP + the viewer's own price ("Your Price").
 *
 * Everything site-specific is exposed as a filter so a host (e.g. a companion
 * plugin or glue) can shape it without touching this class:
 *   - wc_pricebook_catalog_pdf_enabled            (bool)                 default false
 *   - wc_pricebook_catalog_pdf_shortcode          (string tag)           default 'wc_pricebook_catalog'
 *   - wc_pricebook_catalog_pdf_columns            (array key=>label)     default MSRP + all tiers
 *   - wc_pricebook_catalog_pdf_show_full_matrix   (bool, int $user_id)   default current-user-is-manager
 *   - wc_pricebook_catalog_pdf_excluded_categories(int[] term IDs)       default []
 *   - wc_pricebook_catalog_pdf_skip_product       (bool, int $product_id)default false
 *   - wc_pricebook_catalog_pdf_your_price_label   (string)               default 'Your Price'
 *   - wc_pricebook_catalog_pdf_button_label       (string)
 *   - wc_pricebook_catalog_pdf_filename           (string)
 *   - wc_pricebook_catalog_pdf_mpdf_config        (array)
 *
 * Requires the mPDF library (a Composer dependency of this plugin).
 *
 * @package WCPricebook\CatalogPdf
 */

namespace WCPricebook\CatalogPdf;

use WCPricebook\Config;
use WCPricebook\Context;
use WCPricebook\PriceEngine;
use WCPricebook\Export\Csv;
use WCPricebook\Export\ExportModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Downloadable PDF price catalog: shortcode plus front-end download endpoint.
 */
class CatalogPdf {

	/** Default front-end URL path for the download endpoint (host-overridable). */
	const ENDPOINT = 'catalog-download';

	/** Query var the front-end download endpoint routes through. */
	const QUERY_VAR = 'wc_pricebook_catalog';

	/** Option key recording the rewrite state, so rules self-heal after a change. */
	const REWRITE_OPTION = 'wc_pricebook_catalog_rewrite';

	/** Default shortcode tag (a host typically overrides this via filter). */
	const DEFAULT_SHORTCODE = 'wc_pricebook_catalog';

	/** Option holding the catalog cache generation. */
	const CACHE_VERSION_OPTION = 'wc_pricebook_catalog_cache_ver';

	/** Option-name prefix for the per-file build lock. */
	const LOCK_PREFIX = 'wc_pricebook_catalog_lock_';

	/** Seconds after which a build lock is treated as stale. */
	const LOCK_SECONDS = 120;

	/**
	 * Plugin config.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Viewer context.
	 *
	 * @var Context
	 */
	private $context;

	/**
	 * Price engine.
	 *
	 * @var PriceEngine
	 */
	private $engine;

	/**
	 * Constructor.
	 *
	 * @param Config      $config  Plugin config.
	 * @param Context     $context Viewer context.
	 * @param PriceEngine $engine  Price engine.
	 */
	public function __construct( Config $config, Context $context, PriceEngine $engine ) {
		$this->config  = $config;
		$this->context = $context;
		$this->engine  = $engine;
	}

	/**
	 * Register the shortcode + download endpoint. No-op unless a host enables the
	 * feature via the wc_pricebook_catalog_pdf_enabled filter.
	 */
	public function register() {
		// Invalidate cached catalogs whenever what they show can change. Registered
		// even while disabled so a re-enabled endpoint never serves stale files.
		foreach ( array( 'save_post_product', 'woocommerce_update_product', 'deleted_post', 'created_product_cat', 'edited_product_cat', 'delete_product_cat', 'profile_update', 'set_user_role', 'add_user_role', 'remove_user_role', 'update_option_' . Config::OPTION ) as $hook ) {
			add_action( $hook, array( self::class, 'flush_cache' ), 10, 0 );
		}

		$enabled = (bool) apply_filters( 'wc_pricebook_catalog_pdf_enabled', false );
		if ( ! $enabled ) {
			return;
		}

		$tag = (string) apply_filters( 'wc_pricebook_catalog_pdf_shortcode', self::DEFAULT_SHORTCODE );
		if ( '' !== $tag ) {
			add_shortcode( $tag, array( $this, 'render_buttons' ) );
		}

		// URL-only shortcodes: output just the download URL (for custom links/buttons).
		$pdf_url_tag = (string) apply_filters( 'wc_pricebook_catalog_pdf_url_shortcode', 'catalog_pdf_url' );
		if ( '' !== $pdf_url_tag ) {
			add_shortcode( $pdf_url_tag, array( $this, 'pdf_url_shortcode' ) );
		}
		$csv_url_tag = (string) apply_filters( 'wc_pricebook_catalog_csv_url_shortcode', 'catalog_csv_url' );
		if ( '' !== $csv_url_tag ) {
			add_shortcode( $csv_url_tag, array( $this, 'csv_url_shortcode' ) );
		}

		// Front-end download endpoint with a clean URL (e.g. /catalog-download/pdf/).
		// The old admin-post.php route put the request under wp-admin, where
		// WooCommerce's prevent_admin_access() redirects any non-admin visitor to the
		// My Account page on admin_init — before any handler runs. A front-end rewrite
		// avoids wp-admin entirely so logged-out, dealer and operator users reach it.
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'init', array( $this, 'add_rewrite' ) );
		add_action( 'template_redirect', array( $this, 'maybe_stream' ) );
	}

	/**
	 * The URL path segment the download endpoint lives under (host-overridable).
	 *
	 * @return string Trimmed path with no leading/trailing slashes.
	 */
	private function endpoint() {
		return trim( (string) apply_filters( 'wc_pricebook_catalog_endpoint', self::ENDPOINT ), '/' );
	}

	/**
	 * Register the endpoint's query var so WordPress preserves it through the request.
	 *
	 * @param array<int,string> $vars Public query vars.
	 * @return array<int,string>
	 */
	public function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Add the rewrite rule mapping /{endpoint}/{pdf|csv}/ to the endpoint query var,
	 * flushing rules once (self-healing) whenever the rule or endpoint changes.
	 */
	public function add_rewrite() {
		$endpoint = $this->endpoint();
		if ( '' === $endpoint ) {
			return;
		}
		add_rewrite_rule(
			'^' . preg_quote( $endpoint, '#' ) . '/(pdf|csv)/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);

		$token = 'v1:' . $endpoint;
		if ( get_option( self::REWRITE_OPTION ) !== $token ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, $token );
		}
	}

	/**
	 * Handler for template_redirect: stream the catalog when the endpoint is requested.
	 *
	 * The catalog is public and read-only (its content is derived from the current
	 * viewer's own pricing), so no nonce is required. Output is cached per viewer
	 * ({@see self::serve}) so the public URL cannot be used to exhaust the server.
	 */
	public function maybe_stream() {
		$format = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $format && isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$format = sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( 'pdf' !== $format && 'csv' !== $format ) {
			return;
		}
		$this->serve( $format );
	}

	/**
	 * Shortcode: the PDF download URL (raw, for use in an href / link field).
	 *
	 * @return string
	 */
	public function pdf_url_shortcode() {
		return esc_url_raw( $this->download_url( 'pdf' ) );
	}

	/**
	 * Shortcode: the CSV download URL (raw, for use in an href / link field).
	 *
	 * @return string
	 */
	public function csv_url_shortcode() {
		return esc_url_raw( $this->download_url( 'csv' ) );
	}

	/**
	 * Front-end download URL for the given format. Uses the clean rewrite path when
	 * pretty permalinks are on (e.g. /catalog-download/pdf/), else a query-var URL.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @return string Raw URL (plain ampersands); callers escape for their context.
	 */
	private function download_url( $format ) {
		$endpoint = $this->endpoint();
		if ( '' !== $endpoint && '' !== (string) get_option( 'permalink_structure' ) ) {
			return home_url( user_trailingslashit( $endpoint . '/' . $format ) );
		}
		return add_query_arg( array( self::QUERY_VAR => $format ), home_url( '/' ) );
	}

	/**
	 * Shortcode output: download buttons for the catalog. Renders both PDF and CSV
	 * by default; pass format="pdf" or format="csv" to render just one.
	 *
	 * @param array<string,string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_buttons( $atts = array() ) {
		$atts   = shortcode_atts( array( 'format' => 'both' ), is_array( $atts ) ? $atts : array() );
		$format = in_array( $atts['format'], array( 'pdf', 'csv', 'both' ), true ) ? $atts['format'] : 'both';

		$out = '';
		if ( 'csv' !== $format ) {
			$out .= $this->button(
				'pdf',
				(string) apply_filters( 'wc_pricebook_catalog_pdf_button_label', __( 'Download Product Catalog (PDF)', 'wc-pricebook' ) )
			);
		}
		if ( 'pdf' !== $format ) {
			$out .= $this->button(
				'csv',
				(string) apply_filters( 'wc_pricebook_catalog_csv_button_label', __( 'Download Product Catalog (CSV)', 'wc-pricebook' ) )
			);
		}
		return $out;
	}

	/**
	 * A single download button for the given format.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @param string $label  Button text.
	 * @return string
	 */
	private function button( $format, $label ) {
		$url = $this->download_url( $format );

		return sprintf(
			'<a href="%s" class="wc-pricebook-catalog-%s-button" style="display:inline-block;'
			. 'margin:0 8px 8px 0;padding:10px 18px;background:#2872c6;color:#fff;text-decoration:none;'
			. 'border-radius:4px;font-weight:600;">%s</a>',
			esc_url( $url ),
			esc_attr( $format ),
			esc_html( $label )
		);
	}

	/**
	 * Build the catalog PDF and return its bytes.
	 *
	 * @return string
	 */
	private function build_pdf() {
		if ( ! class_exists( \Mpdf\Mpdf::class ) ) {
			wp_die( esc_html__( 'PDF library (mPDF) is not installed.', 'wc-pricebook' ) );
		}

		$html = $this->build_html();

		$tmp_dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-pricebook-mpdf';
		wp_mkdir_p( $tmp_dir );

		$mpdf_config = apply_filters(
			'wc_pricebook_catalog_pdf_mpdf_config',
			array(
				'mode'          => 'utf-8',
				'format'        => 'Letter',
				'margin_left'   => 10,
				'margin_right'  => 10,
				'margin_top'    => 12,
				'margin_bottom' => 12,
				'tempDir'       => $tmp_dir,
			)
		);

		$mpdf                  = new \Mpdf\Mpdf( $mpdf_config );
		$mpdf->showImageErrors = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- mPDF API. // Skip (don't fatal on) an unreachable logo image.
		$mpdf->WriteHTML( $html );
		return (string) $mpdf->Output( '', \Mpdf\Output\Destination::STRING_RETURN );
	}

	/**
	 * Serve the catalog in the given format, from the cache when a fresh copy exists.
	 *
	 * The endpoint is public, and building the catalog walks every product (plus an
	 * mPDF render), so non-manager output is cached per viewer on disk and a cache miss
	 * holds a lock: a burst of requests builds the file once instead of once each.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @return void
	 */
	private function serve( $format ) {
		$body = $this->cached_body( $format );
		if ( null === $body ) {
			status_header( 503 );
			header( 'Retry-After: 10' );
			nocache_headers();
			exit;
		}
		$this->send( $format, $body );
	}

	/**
	 * The catalog body for the current viewer: a fresh cached copy when one exists,
	 * otherwise a new build (written to the cache). Returns null when another request
	 * is already building the same file, so the caller can answer 503.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @return string|null
	 */
	public function cached_body( $format ) {
		$cache_file = $this->cache_file( $format );
		$ttl        = $this->cache_ttl();

		if ( '' !== $cache_file && is_readable( $cache_file ) && ( time() - (int) filemtime( $cache_file ) ) < $ttl ) {
			return (string) file_get_contents( $cache_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		$lock = '' !== $cache_file ? self::LOCK_PREFIX . md5( $cache_file ) : '';
		if ( '' !== $lock ) {
			// add_option() returns false when the row exists, so a burst of requests
			// builds the file about once (best effort: the check is not atomic).
			if ( ! add_option( $lock, time(), '', false ) ) {
				if ( time() - (int) get_option( $lock, 0 ) < self::LOCK_SECONDS ) {
					return null;
				}
				update_option( $lock, time(), false ); // Stale lock from a request that died.
			}
		}

		try {
			$body = $this->build( $format );
			if ( '' !== $cache_file ) {
				$this->prune_cache();
				@file_put_contents( $cache_file, $body, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		} finally {
			if ( '' !== $lock ) {
				delete_option( $lock );
			}
		}

		return $body;
	}

	/**
	 * Build the catalog in the given format (uncached).
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @return string
	 */
	protected function build( $format ) {
		return 'csv' === $format ? "\xEF\xBB\xBF" . $this->build_csv() : $this->build_pdf();
	}

	/**
	 * Send a built catalog as a download and end the request.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @param string $body   File contents.
	 * @return void
	 */
	private function send( $format, $body ) {
		$default  = 'catalog-' . gmdate( 'Y-m-d' ) . '.' . $format;
		$filename = (string) apply_filters( 'wc_pricebook_catalog_' . $format . '_filename', $default );
		$filename = sanitize_file_name( $filename );
		if ( '' === $filename ) {
			$filename = $default;
		}

		nocache_headers();
		header( 'Content-Type: ' . ( 'csv' === $format ? 'text/csv; charset=utf-8' : 'application/pdf' ) );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- file download body, not HTML.
		exit;
	}

	/**
	 * Seconds a cached catalog stays fresh (0 disables the cache).
	 *
	 * @return int
	 */
	private function cache_ttl() {
		/**
		 * Filters how long a cached catalog PDF/CSV is served before it is rebuilt.
		 * Return 0 to disable caching (not recommended: the endpoint is public).
		 *
		 * @param int $seconds Lifetime in seconds. Default 15 minutes.
		 */
		return max( 0, (int) apply_filters( 'wc_pricebook_catalog_cache_ttl', 15 * MINUTE_IN_SECONDS ) );
	}

	/**
	 * Cache file for the current viewer and format, or '' when the output is not
	 * cached (managers, who preview other pricing views; caching disabled; or no
	 * writable uploads directory).
	 *
	 * The file lives in the protected uploads/wc-pricebook directory under a keyed
	 * HMAC name, so it cannot be guessed or fetched directly. The key covers the
	 * logged-in user (the PDF prints their email) and the resolved pricing user.
	 *
	 * @param string $format 'pdf' or 'csv'.
	 * @return string
	 */
	private function cache_file( $format ) {
		if ( $this->cache_ttl() <= 0 || $this->context->current_user_is_manager() ) {
			return '';
		}
		$dir = ExportModule::export_dir( true );
		if ( '' === $dir ) {
			return '';
		}
		$key = (string) apply_filters(
			'wc_pricebook_catalog_cache_key',
			$format . '|' . get_current_user_id() . '|' . $this->context->pricing_user_id(),
			$format
		);
		$name = hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
		return $dir . '/catalog-' . self::cache_version() . '-' . $name . '.' . $format;
	}

	/**
	 * The current cache generation. Bumped whenever products, categories, users or
	 * the plugin config change, which orphans every older cached file.
	 *
	 * @return string
	 */
	private static function cache_version() {
		$version = (string) get_option( self::CACHE_VERSION_OPTION, '' );
		return '' !== $version ? $version : '0';
	}

	/**
	 * Invalidate every cached catalog (hooked to product/category/user/config changes).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		update_option( self::CACHE_VERSION_OPTION, (string) ( (int) self::cache_version() + 1 ), true );
	}

	/**
	 * Delete cached catalogs from older generations or past their lifetime.
	 *
	 * @return void
	 */
	private function prune_cache() {
		$dir = ExportModule::export_dir( false );
		if ( '' === $dir ) {
			return;
		}
		$current = 'catalog-' . self::cache_version() . '-';
		$ttl     = $this->cache_ttl();
		$files   = glob( $dir . '/catalog-*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( 0 !== strpos( basename( $file ), $current ) || ( time() - (int) filemtime( $file ) ) >= $ttl ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Delete every cached catalog (plugin deactivation).
	 *
	 * @return void
	 */
	public static function purge_cache() {
		$dir = ExportModule::export_dir( false );
		if ( '' === $dir ) {
			return;
		}
		$files = glob( $dir . '/catalog-*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Build the catalog CSV body: SKU, Name, Price (viewer's own), Description,
	 * Category, URL (a =HYPERLINK "Click to View" cell). One row per product.
	 *
	 * @return string
	 */
	private function build_csv() {
		$fh = fopen( 'php://temp', 'r+' );
		Csv::put( $fh, array( 'SKU', 'Name', 'Price', 'Description', 'Category', 'URL' ) );

		foreach ( $this->catalog_groups() as $group ) {
			$category_name = $group['term']->name;
			foreach ( $group['products'] as $product ) {
				if ( apply_filters( 'wc_pricebook_catalog_pdf_skip_product', false, $product->ID ) ) {
					continue;
				}
				$wc_product = wc_get_product( $product->ID );
				if ( ! $wc_product ) {
					continue;
				}
				// Text cells are neutralized against formula injection; the URL cell is
				// the one deliberate formula (built from an escaped permalink).
				Csv::put(
					$fh,
					array(
						Csv::cell( $wc_product->get_sku() ),
						Csv::cell( $product->post_title ),
						$this->user_price_number( $wc_product ),
						Csv::cell( $this->product_description( $wc_product ) ),
						Csv::cell( $category_name ),
						$this->hyperlink_cell( get_permalink( $product->ID ) ),
					)
				);
			}
		}

		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );

		return $csv;
	}

	/**
	 * Build the full catalog HTML mPDF renders.
	 *
	 * @return string
	 */
	private function build_html() {
		$user_id          = $this->context->pricing_user_id();
		$show_all         = $this->show_full_matrix( $user_id );
		$columns          = $show_all ? $this->columns() : array( 'msrp' => __( 'MSRP', 'wc-pricebook' ) );
		$your_price_label = (string) apply_filters( 'wc_pricebook_catalog_pdf_your_price_label', __( 'Your Price', 'wc-pricebook' ) );

		$logo_html = $this->site_logo_html();
		$site_name = get_bloginfo( 'name' );
		$user      = wp_get_current_user();

		$groups = $this->catalog_groups();

		ob_start();
		?>
		<style>
			body { font-family: sans-serif; }
			h2 { margin-top: 18px; margin-bottom: 4px; font-size: 14px; color: #111; }
			table { width: 100%; border-collapse: collapse; }
			thead th { background-color: #f0f0f0; text-align: left; padding: 4px; font-size: 10px; }
			td { padding: 4px; font-size: 10px; border-bottom: 1px solid #e0e0e0; }
			.catalog-title { font-size: 22px; font-weight: 700; color: #2872c6; }
			.catalog-site { font-size: 12px; color: #333; }
			.catalog-date { font-size: 13px; color: #2872c6; }
			.catalog-user { font-size: 11px; color: #666; }
			.catalog-rule { border: 0; border-top: 3px solid #000; margin: 8px 0 12px 0; }
		</style>

		<table style="width:100%;border-collapse:collapse;margin-bottom:6px;">
			<tr>
				<td style="border:0;vertical-align:middle;">
					<?php echo $logo_html; // phpcs:ignore WordPress.Security.EscapeOutput -- built from an esc_attr'd local path / esc_url in site_logo_html(). ?>
					<?php if ( '' === $logo_html && '' !== $site_name ) : ?>
						<span class="catalog-title"><?php echo esc_html( $site_name ); ?></span>
					<?php endif; ?>
				</td>
				<td style="border:0;text-align:right;vertical-align:middle;">
					<div class="catalog-title"><?php esc_html_e( 'Product Catalog', 'wc-pricebook' ); ?></div>
					<?php if ( '' !== $logo_html && '' !== $site_name ) : ?>
						<div class="catalog-site"><?php echo esc_html( $site_name ); ?></div>
					<?php endif; ?>
					<div class="catalog-date"><?php echo esc_html( date_i18n( 'F j, Y' ) ); ?></div>
					<?php if ( $user->exists() ) : ?>
						<div class="catalog-user"><?php echo esc_html( $user->user_email ); ?></div>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<hr class="catalog-rule" />
		<?php

		if ( empty( $groups ) ) {
			echo '<p>' . esc_html__( 'No categories found.', 'wc-pricebook' ) . '</p>';
			return ob_get_clean();
		}

		foreach ( $groups as $group ) {
			$category = $group['term'];
			$products = $group['products'];

			echo '<h2>' . esc_html( $category->name ) . '</h2>';

			if ( empty( $products ) ) {
				echo '<p>' . esc_html__( 'No products found in this category.', 'wc-pricebook' ) . '</p>';
				continue;
			}

			echo '<table><thead><tr>';
			echo '<th style="width:' . ( $show_all ? '25' : '50' ) . '%;">' . esc_html__( 'Product Name', 'wc-pricebook' ) . '</th>';
			echo '<th>' . esc_html__( 'SKU', 'wc-pricebook' ) . '</th>';
			foreach ( $columns as $label ) {
				echo '<th>' . esc_html( $label ) . '</th>';
			}
			if ( ! $show_all ) {
				echo '<th>' . esc_html( $your_price_label ) . '</th>';
			}
			echo '</tr></thead><tbody>';

			foreach ( $products as $product ) {
				if ( apply_filters( 'wc_pricebook_catalog_pdf_skip_product', false, $product->ID ) ) {
					continue;
				}
				$wc_product = wc_get_product( $product->ID );
				if ( ! $wc_product ) {
					continue;
				}

				// The viewer's own price. When it resolves to empty the price is hidden
				// for them — a "Hide pricing" visibility role, a call-for-price product,
				// etc. In the restricted (non-manager) view, suppress EVERY price cell,
				// MSRP included, so a gated price never leaks as its MSRP. The MSRP column
				// uses price_as_tier(), which does not know about the pricing gate, so
				// without this it would print the MSRP even where "Your Price" is blank.
				$user_result = $this->engine->price_for_user( null, $wc_product );
				$user_price  = is_array( $user_result ) ? $user_result[0] : $user_result;
				$hide_price  = ! $show_all && ( '' === (string) $user_price || 0.0 === (float) $user_price );

				echo '<tr>';
				echo '<td>' . esc_html( $product->post_title ) . '</td>';
				echo '<td>' . esc_html( $wc_product->get_sku() ) . '</td>';
				foreach ( array_keys( $columns ) as $tier_key ) {
					$cell = $hide_price ? $this->call_for_price_label() : $this->tier_cell( $product->ID, $tier_key );
					echo '<td>' . wp_kses_post( $cell ) . '</td>';
				}
				if ( ! $show_all ) {
					$cell = $hide_price ? $this->call_for_price_label() : $this->format_price( $user_price );
					echo '<td>' . wp_kses_post( $cell ) . '</td>';
				}
				echo '</tr>';
			}

			echo '</tbody></table>';
		}

		return ob_get_clean();
	}

	/**
	 * Full-matrix column set: MSRP + every configured tier, filterable so a host
	 * can pick which tiers appear, in what order, with what labels.
	 *
	 * @return array<string,string> Ordered [ tier_key => column label ]. 'msrp' allowed.
	 */
	private function columns() {
		$default = array( 'msrp' => __( 'MSRP', 'wc-pricebook' ) );
		foreach ( $this->config->tiers() as $key => $tier ) {
			$default[ $key ] = isset( $tier['label'] ) ? $tier['label'] : $key;
		}
		$columns = apply_filters( 'wc_pricebook_catalog_pdf_columns', $default );
		return is_array( $columns ) ? $columns : $default;
	}

	/**
	 * Whether this viewer sees the full tier matrix (vs MSRP + "Your Price").
	 *
	 * @param int $user_id Resolved pricing user ID.
	 * @return bool
	 */
	private function show_full_matrix( $user_id ) {
		$default = $this->context->current_user_is_manager();
		return (bool) apply_filters( 'wc_pricebook_catalog_pdf_show_full_matrix', $default, $user_id );
	}

	/**
	 * Rendered price cell for a specific tier (or 'msrp').
	 *
	 * @param int    $product_id Product ID.
	 * @param string $tier_key   Tier key or 'msrp'.
	 * @return string
	 */
	private function tier_cell( $product_id, $tier_key ) {
		$result = $this->engine->price_as_tier( $product_id, $tier_key );
		return $this->format_price( is_array( $result ) ? $result[0] : $result );
	}

	/**
	 * Rendered "Your Price" cell for the current user.
	 *
	 * @param \WC_Product $product Product object.
	 * @return string
	 */
	/**
	 * The label shown in a price cell when the viewer's price is hidden/unavailable.
	 * Filterable so a host can match its storefront "Call for Price" wording.
	 *
	 * @return string
	 */
	private function call_for_price_label() {
		return (string) apply_filters( 'wc_pricebook_catalog_call_for_price_label', __( 'Call for Price', 'wc-pricebook' ) );
	}

	/**
	 * Catalog contents shared by the PDF and CSV builders: product categories
	 * (honoring the excluded-categories filter) each with their published products,
	 * so both outputs include exactly the same set.
	 *
	 * @return array<int,array{term:\WP_Term,products:array<int,\WP_Post>}>
	 */
	private function catalog_groups() {
		$excluded   = (array) apply_filters( 'wc_pricebook_catalog_pdf_excluded_categories', array() );
		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'name',
				'order'      => 'ASC',
				'exclude'    => $excluded,
			)
		);

		if ( empty( $categories ) || is_wp_error( $categories ) ) {
			return array();
		}

		// Per-viewer visibility: managers see the whole catalog (mirrors
		// WooHooks::filter_product_visibility, which returns early for managers);
		// everyone else is filtered to the products their visibility rules allow, so
		// the export never lists a product hidden from them on the storefront.
		$filter_visibility = ! $this->context->is_manager();
		$user_id           = $filter_visibility ? $this->context->pricing_user_id() : 0;

		$groups = array();
		foreach ( $categories as $category ) {
			$products = get_posts(
				array(
					'post_type'      => 'product',
					'posts_per_page' => -1,
					'post_status'    => 'publish',
					// Password-protected products keep their details behind the password.
					'has_password'   => false,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						'relation' => 'AND',
						array(
							'taxonomy' => 'product_cat',
							'field'    => 'term_id',
							'terms'    => $category->term_id,
						),
						// Products set to "Catalog visibility: Hidden" (or search-only)
						// stay out of the catalog, as on the storefront.
						array(
							'taxonomy' => 'product_visibility',
							'field'    => 'name',
							'terms'    => array( 'exclude-from-catalog' ),
							'operator' => 'NOT IN',
						),
					),
				)
			);

			if ( $filter_visibility ) {
				$products = array_values(
					array_filter(
						$products,
						function ( $product ) use ( $user_id ) {
							return (bool) $this->context->product_visible_for_user( $product->ID, $user_id )['visible'];
						}
					)
				);
				// Drop a category with nothing visible so its name never leaks into the
				// export as an empty section.
				if ( empty( $products ) ) {
					continue;
				}
			}

			$groups[] = array(
				'term'     => $category,
				'products' => $products,
			);
		}

		return $groups;
	}

	/**
	 * The viewer's own price as a plain number ("51.25"), or '' for empty/zero.
	 *
	 * @param \WC_Product $product Product object.
	 * @return string
	 */
	private function user_price_number( $product ) {
		$result = $this->engine->price_for_user( null, $product );
		$price  = is_array( $result ) ? $result[0] : $result;
		if ( empty( $price ) || 0.0 === (float) $price ) {
			return '';
		}
		return number_format( (float) $price, 2, '.', '' );
	}

	/**
	 * The product description as a single line of plain text (tags stripped,
	 * whitespace collapsed), falling back to the short description.
	 *
	 * @param \WC_Product $product Product object.
	 * @return string
	 */
	private function product_description( $product ) {
		$text = $product->get_description();
		if ( '' === trim( (string) $text ) ) {
			$text = $product->get_short_description();
		}
		$text = wp_strip_all_tags( (string) $text );
		return trim( preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * A spreadsheet HYPERLINK cell that renders "Click to View" linking to the URL.
	 *
	 * @param string $url Product permalink.
	 * @return string
	 */
	private function hyperlink_cell( $url ) {
		if ( ! $url ) {
			return '';
		}
		// Pass the raw formula; fputcsv wraps the field and doubles the inner quotes
		// so Excel/Sheets parse =HYPERLINK("url","Click to View") correctly.
		return '=HYPERLINK("' . esc_url_raw( $url ) . '","Click to View")';
	}

	/**
	 * Blank for empty/zero, otherwise wc_price().
	 *
	 * @param mixed $price Raw price.
	 * @return string
	 */
	private function format_price( $price ) {
		if ( empty( $price ) || 0.0 === (float) $price ) {
			return '';
		}
		return wc_price( $price );
	}

	/**
	 * The site's Customizer custom logo as an <img> mPDF can embed. Resolves to a
	 * local file path (no network round-trip), falling back to the attachment URL.
	 *
	 * @return string
	 */
	private function site_logo_html() {
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( ! $logo_id ) {
			return '';
		}

		$path = get_attached_file( $logo_id );
		if ( $path && file_exists( $path ) ) {
			return '<img src="' . esc_attr( $path ) . '" style="height:56px;" />';
		}

		$url = wp_get_attachment_image_url( $logo_id, 'full' );
		return $url ? '<img src="' . esc_url( $url ) . '" style="height:56px;" />' : '';
	}
}
