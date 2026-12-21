<?php
/**
 * Catalog cache tests: the public catalog endpoint builds once per viewer and
 * cache generation, and serves the cached copy until it expires or is flushed.
 *
 * @package WCPricebook\Tests
 */

declare( strict_types=1 );

namespace WCPricebook\Tests;

use WCPricebook\CatalogPdf\CatalogPdf;

/**
 * @covers \WCPricebook\CatalogPdf\CatalogPdf
 */
class CatalogCacheTest extends TestCase {

	/**
	 * Temp uploads dir for this test.
	 *
	 * @var string
	 */
	private $uploads;

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->uploads = sys_get_temp_dir() . '/wc-pricebook-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->uploads );
		Store::$uploads_dir = $this->uploads;
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		$this->remove_dir( $this->uploads );
		parent::tearDown();
	}

	/**
	 * A catalog whose build step counts calls instead of rendering products.
	 *
	 * @return CatalogPdf
	 */
	private function catalog() {
		return new class( $this->config, $this->context, $this->engine ) extends CatalogPdf {
			/** @var int */
			public $builds = 0;

			protected function build( $format ) {
				++$this->builds;
				return $format . '-build-' . $this->builds;
			}
		};
	}

	/**
	 * Cached catalog files on disk.
	 *
	 * @return array<int,string>
	 */
	private function cache_files() {
		$files = glob( $this->uploads . '/wc-pricebook/catalog-*' );
		return is_array( $files ) ? $files : array();
	}

	public function test_second_request_is_served_from_the_cache() {
		$catalog = $this->catalog();

		$this->assertSame( 'pdf-build-1', $catalog->cached_body( 'pdf' ) );
		$this->assertSame( 'pdf-build-1', $catalog->cached_body( 'pdf' ) );
		$this->assertSame( 1, $catalog->builds );

		// The file sits in the protected export directory, not under a guessable name.
		$files = $this->cache_files();
		$this->assertSame( 1, count( $files ) );
		$this->assertSame( 1, preg_match( '/catalog-0-[0-9a-f]{64}\.pdf$/', $files[0] ) );
		$this->assertTrue( file_exists( $this->uploads . '/wc-pricebook/.htaccess' ) );

		// Formats are cached separately.
		$this->assertSame( 'csv-build-2', $catalog->cached_body( 'csv' ) );
		$this->assertSame( 2, $catalog->builds );
	}

	public function test_each_viewer_gets_their_own_copy() {
		$catalog = $this->catalog();
		Store::add_user( 5, array( 'dealer' ), array( 'dealer' ) );
		Store::add_user( 6, array( 'customer' ), array() );

		Store::$current_user = 5;
		$this->assertSame( 'pdf-build-1', $catalog->cached_body( 'pdf' ) );
		Store::$current_user = 6;
		$this->assertSame( 'pdf-build-2', $catalog->cached_body( 'pdf' ) );

		// Each viewer then gets their own cached copy back.
		Store::$current_user = 5;
		$this->assertSame( 'pdf-build-1', $catalog->cached_body( 'pdf' ) );
		Store::$current_user = 6;
		$this->assertSame( 'pdf-build-2', $catalog->cached_body( 'pdf' ) );
		$this->assertSame( 2, $catalog->builds );
	}

	public function test_managers_are_never_cached() {
		$catalog = $this->catalog();
		Store::add_user( 9, array( 'shop_manager' ), array( 'manage_woocommerce' ) );
		Store::$current_user = 9;

		$catalog->cached_body( 'pdf' );
		$catalog->cached_body( 'pdf' );
		$this->assertSame( 2, $catalog->builds );
		$this->assertSame( array(), $this->cache_files() );
	}

	public function test_flush_rebuilds_and_prunes_the_old_generation() {
		$catalog = $this->catalog();
		$catalog->cached_body( 'pdf' );

		CatalogPdf::flush_cache();
		$this->assertSame( 'pdf-build-2', $catalog->cached_body( 'pdf' ) );

		// Only the new generation's file is left on disk.
		$files = $this->cache_files();
		$this->assertSame( 1, count( $files ) );
		$this->assertSame( 0, strpos( basename( $files[0] ), 'catalog-1-' ) );
	}

	public function test_expired_copy_is_rebuilt() {
		$catalog = $this->catalog();
		$catalog->cached_body( 'pdf' );

		touch( $this->cache_files()[0], time() - 16 * MINUTE_IN_SECONDS );
		$this->assertSame( 'pdf-build-2', $catalog->cached_body( 'pdf' ) );
	}

	public function test_ttl_zero_disables_the_cache() {
		add_filter( 'wc_pricebook_catalog_cache_ttl', static function () {
			return 0;
		} );
		$catalog = $this->catalog();

		$catalog->cached_body( 'pdf' );
		$catalog->cached_body( 'pdf' );
		$this->assertSame( 2, $catalog->builds );
		$this->assertSame( array(), $this->cache_files() );
	}

	public function test_a_held_lock_defers_and_a_stale_lock_is_taken_over() {
		$catalog = $this->catalog();
		// Learn the lock name from a first build, then expire that copy.
		$catalog->cached_body( 'pdf' );
		$file = $this->cache_files()[0];
		$lock = CatalogPdf::LOCK_PREFIX . md5( $file );
		unlink( $file );

		// Another request is building: no second build, the caller answers 503.
		Store::$options[ $lock ] = time();
		$this->assertNull( $catalog->cached_body( 'pdf' ) );
		$this->assertSame( 1, $catalog->builds );

		// A lock left by a request that died is taken over, and released after.
		Store::$options[ $lock ] = time() - CatalogPdf::LOCK_SECONDS - 1;
		$this->assertSame( 'pdf-build-2', $catalog->cached_body( 'pdf' ) );
		$this->assertFalse( array_key_exists( $lock, Store::$options ) );
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	private function remove_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? $this->remove_dir( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}
}
