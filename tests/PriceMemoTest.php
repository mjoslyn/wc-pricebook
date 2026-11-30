<?php
/**
 * Per-request effective-price memo: hits, keying and invalidation.
 *
 * @package WCPricebook\Tests
 */

declare( strict_types=1 );

namespace WCPricebook\Tests;

/**
 * @covers \WCPricebook\PriceEngine
 */
class PriceMemoTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Store::add_user( 40, array( 'customer' ), array() );
		Store::add_user( 41, array( 'dealer' ), array( 'dealer' ) );
		$this->set_meta( 10, array( '_regular_price' => '100', 'dealer_price' => '70' ) );
	}

	public function test_memo_is_off_unless_enabled() {
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
		$this->set_meta( 10, array( '_regular_price' => '90' ) );
		$this->assertSame( '90', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_repeat_lookup_is_served_from_memo() {
		$this->engine->enable_memo();
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );

		// Changing the store behind the engine's back (no meta hook) proves the second
		// lookup never re-resolved.
		$this->set_meta( 10, array( '_regular_price' => '90' ) );
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_post_meta_change_flushes_memo() {
		$this->engine->enable_memo();
		$this->engine->effective_price( '', new FakeProduct( 10 ), 40 );

		$this->set_meta( 10, array( '_regular_price' => '90' ) );
		do_action( 'updated_post_meta', 1, 10, '_regular_price', '90' );

		$this->assertSame( '90', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_user_meta_change_flushes_memo() {
		$this->engine->enable_memo();
		$this->engine->effective_price( '', new FakeProduct( 10 ), 40 );

		$this->set_meta( 10, array( '_regular_price' => '90' ) );
		do_action( 'updated_user_meta', 1, 40, 'anything', 'x' );

		$this->assertSame( '90', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_only_pricebook_option_updates_flush_memo() {
		$this->engine->enable_memo();
		$this->engine->effective_price( '', new FakeProduct( 10 ), 40 );
		$this->set_meta( 10, array( '_regular_price' => '90' ) );

		do_action( 'updated_option', 'blogname', 'a', 'b' );
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );

		do_action( 'updated_option', 'wc_pricebook_config', array(), array() );
		$this->assertSame( '90', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_explicit_users_are_cached_separately() {
		$this->engine->enable_memo();
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
		$this->assertSame( '70', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 41 ) );
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}

	public function test_current_user_change_is_a_different_key() {
		$this->engine->enable_memo();
		Store::$current_user = 40;
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ) ) );
		Store::$current_user = 41;
		$this->assertSame( '70', (string) $this->engine->effective_price( '', new FakeProduct( 10 ) ) );
	}

	public function test_manager_switcher_role_is_part_of_key() {
		Store::add_user( 9, array( 'shop_manager', 'dealer' ), array( 'manage_woocommerce', 'dealer' ) );
		Store::$current_user = 9;
		$this->engine->enable_memo();

		Store::$user_meta[9]['pricebook_switcher_role'] = 'msrp';
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 10 ) ) );

		// Set directly (no meta hook) so only the key can tell the two apart.
		Store::$user_meta[9]['pricebook_switcher_role'] = 'dealer';
		$this->assertSame( '70', (string) $this->engine->effective_price( '', new FakeProduct( 10 ) ) );
	}

	public function test_incoming_price_is_part_of_key() {
		$this->set_meta( 11, array( '_regular_price' => '100' ) );
		$this->engine->enable_memo();
		// The incoming price feeds the sale candidate, so different inputs must not collide.
		$this->assertSame( '100', (string) $this->engine->effective_price( '', new FakeProduct( 11 ), 40 ) );
		$this->assertSame( '80', (string) $this->engine->effective_price( '80', new FakeProduct( 11 ), 40 ) );
	}

	public function test_filter_can_disable_memo() {
		add_filter(
			'wc_pricebook_memoize_prices',
			static function () {
				return false;
			}
		);
		$this->engine->enable_memo();
		$this->engine->effective_price( '', new FakeProduct( 10 ), 40 );
		$this->set_meta( 10, array( '_regular_price' => '90' ) );
		$this->assertSame( '90', (string) $this->engine->effective_price( '', new FakeProduct( 10 ), 40 ) );
	}
}
