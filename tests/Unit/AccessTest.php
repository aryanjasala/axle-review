<?php
/**
 * Tests for sessions, codes and passwords.
 *
 * @package AryanX\Axle\Review
 */

namespace AryanX\Axle\Review\Tests\Unit;

use AryanX\Axle\Review\Access;
use AryanX\Axle\Review\Events;
use AryanX\Axle\Review\Links;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Access.
 */
final class AccessTest extends ReviewTestCase {

	/**
	 * Access under test.
	 *
	 * @var Access
	 */
	private Access $access;

	/**
	 * Emails sent: to, subject, message.
	 *
	 * @var array[]
	 */
	private array $mail = array();

	protected function setUp(): void {
		parent::setUp();
		$this->access = new Access( new Links(), new Events() );
		$this->mail   = array();
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				$this->mail[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
		Functions\when( 'get_post' )->justReturn( new \WP_Post( array( 'ID' => 42, 'post_title' => 'Draft' ) ) );
		Functions\when( 'get_the_title' )->justReturn( 'Draft' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_privacy_anonymize_ip' )->returnArg();
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => 1 === (int) $id ? (object) array( 'user_email' => 'editor@example.com' ) : false );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url = '' ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( (array) $args ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		parent::tearDown();
	}

	/**
	 * A normalised link.
	 *
	 * @param array $fields Fields.
	 * @return array
	 */
	private function link( array $fields = array() ): array {
		return Links::normalize( $this->link_row( $fields ) );
	}

	public function test_a_signed_cookie_round_trips_and_tampering_fails(): void {
		$value = Access::cookie_value( 7, str_repeat( 'a', 24 ), time() + 60, true );
		$this->assertSame(
			array(
				'id'       => str_repeat( 'a', 24 ),
				'expires'  => time() + 60,
				'verified' => true,
			),
			Access::parse_cookie( 7, $value, time() )
		);

		// Another link, a flipped flag, an expired time.
		$this->assertNull( Access::parse_cookie( 8, $value, time() ) );
		$this->assertNull( Access::parse_cookie( 7, str_replace( '|1|', '|0|', $value ), time() ) );
		$this->assertNull( Access::parse_cookie( 7, $value, time() + 120 ) );
		$this->assertNull( Access::parse_cookie( 7, 'junk', time() ) );
	}

	public function test_session_reads_the_cookie(): void {
		$_COOKIE['axr_7'] = Access::cookie_value( 7, str_repeat( 'b', 24 ), time() + 60, false );
		$this->assertSame( str_repeat( 'b', 24 ), $this->access->session( $this->link() )['id'] );
	}

	public function test_starting_a_session_ends_with_the_link(): void {
		Functions\when( 'is_ssl' )->justReturn( false );
		Filters\expectApplied( 'axle_review_session_ttl' )->once()->with( 12 * HOUR_IN_SECONDS )->andReturn( 10 );
		$session = $this->access->start( $this->link( array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) ), false );

		// At least five minutes, at most the link's expiry.
		$this->assertEqualsWithDelta( time() + 5 * MINUTE_IN_SECONDS, $session['expires'], 2 );
		$this->assertArrayHasKey( 'axr_7', $_COOKIE );
	}

	public function test_nonce_and_form_tokens_are_bound_to_the_link(): void {
		$this->assertNotSame( Access::nonce( 7, 'abc' ), Access::nonce( 8, 'abc' ) );
		$this->assertTrue( Access::check_form_token( 7, Access::form_token( 7 ) ) );
		$this->assertFalse( Access::check_form_token( 8, Access::form_token( 7 ) ) );
		$this->assertTrue( Access::check_step_proof( 7, Access::step_proof( 7 ) ) );
	}

	public function test_code_rules_are_filtered_and_clamped(): void {
		Filters\expectApplied( 'axle_review_code_length' )->once()->with( 6 )->andReturn( 50 );
		Filters\expectApplied( 'axle_review_code_ttl' )->once()->with( 600 )->andReturn( 1 );
		Filters\expectApplied( 'axle_review_code_max_tries' )->once()->with( 5 )->andReturn( 3 );

		$this->assertSame(
			array(
				'length' => 10,
				'ttl'    => 60,
				'tries'  => 3,
			),
			Access::code_rules()
		);
	}

	public function test_send_code_emails_the_link_address_only(): void {
		Actions\expectDone( 'axle_review_code_sent' )->once();
		$this->assertTrue( $this->access->send_code( $this->link( array( 'email' => 'legal@example.com' ) ) ) );
		$this->assertSame( 'legal@example.com', $this->mail[0]['to'] );
		$this->assertMatchesRegularExpression( '/\b\d{6}\b/', $this->mail[0]['message'] );

		$this->assertSame( 'axle_review_no_email', $this->access->send_code( $this->link() )->get_error_code() );
	}

	public function test_the_right_code_works_once(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		preg_match( '/\b(\d{6})\b/', $this->mail[0]['message'], $match );

		$this->assertTrue( $this->access->check_code( $link, $match[1] ) );
		$this->assertSame( 'axle_review_bad_code', $this->access->check_code( $link, $match[1] )->get_error_code() );
	}

	public function test_wrong_codes_lock_the_link_out(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		preg_match( '/\b(\d{6})\b/', $this->mail[0]['message'], $match );
		$wrong = str_pad( (string) ( ( (int) $match[1] + 1 ) % 1000000 ), 6, '0', STR_PAD_LEFT );

		Actions\expectDone( 'axle_review_code_failed' )->times( 5 );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'axle_review_bad_code', $this->access->check_code( $link, $wrong )->get_error_code() );
		}

		$this->assertTrue( $this->access->locked( 7 ) );
		$this->assertSame( 'axle_review_locked', $this->access->check_code( $link, $match[1] )->get_error_code() );
		$this->assertSame( 'axle_review_locked', $this->access->send_code( $link )->get_error_code() );
	}

	public function test_passwords(): void {
		Functions\when( 'wp_check_password' )->alias( static fn( $password, $hash ) => 'hashed:' . $password === $hash );
		$link = $this->link( array( 'password_hash' => 'hashed:open' ) );

		$this->assertSame( 'axle_review_bad_password', $this->access->check_password( $link, 'nope' )->get_error_code() );
		$this->assertTrue( $this->access->check_password( $link, 'open' ) );
	}

	/**
	 * The code from the Nth email.
	 *
	 * @param int $n Index of the email, from 0.
	 * @return string
	 */
	private function code_from_mail( int $n ): string {
		preg_match( '/\b(\d{6})\b/', $this->mail[ $n ]['message'], $match );
		return $match[1];
	}

	public function test_the_last_two_codes_both_work(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		$this->access->send_code( $link );
		$this->access->send_code( $link );

		$first  = $this->code_from_mail( 0 );
		$second = $this->code_from_mail( 1 );
		$third  = $this->code_from_mail( 2 );

		// A double click sends two emails: the first one still opens the page. Only the last two are kept.
		$this->assertSame( 'axle_review_bad_code', $this->access->check_code( $link, $first )->get_error_code() );
		$this->assertTrue( $this->access->check_code( $link, $second ) );
		$this->assertSame( 'axle_review_bad_code', $this->access->check_code( $link, $third )->get_error_code(), 'A used code clears the rest.' );
	}

	public function test_a_double_click_does_not_make_the_first_code_wrong(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		$this->access->send_code( $link );

		$this->assertTrue( $this->access->check_code( $link, $this->code_from_mail( 0 ) ) );
		$this->assertArrayNotHasKey( 'axle_review_fails_link_7', $this->transients, 'The first code was right, so no failure is counted.' );
	}

	public function test_a_wrong_try_does_not_give_the_code_more_time(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		$this->assertSame( 10 * MINUTE_IN_SECONDS, $this->transient_ttl['axle_review_code_7'] );

		$stored                                  = $this->transients['axle_review_code_7'];
		$stored['codes'][0]['until']             = time() + 120;
		$this->transients['axle_review_code_7'] = $stored;

		$this->access->check_code( $link, '000000' );
		$this->assertSame( $stored, $this->transients['axle_review_code_7'], 'A wrong try leaves the codes as they are.' );
		$this->assertSame( 10 * MINUTE_IN_SECONDS, $this->transient_ttl['axle_review_code_7'] );
	}

	public function test_a_forwarded_link_cannot_lock_the_real_reviewer_out(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		$right = $this->code_from_mail( 0 );

		// Somebody else, from another address, has failed as often as the limit allows.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->access->check_code( $link, '000000' );
		}
		$this->assertTrue( $this->access->locked( 7 ) );

		// The reviewer arrives from their own address and is not locked out.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$this->assertFalse( $this->access->locked( 7 ), 'The failures of one visitor do not lock the link.' );
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertNotNull( $right );
	}

	public function test_the_creator_is_told_after_five_wrong_tries_once(): void {
		Actions\expectDone( 'axle_review_link_guessing' )->once();
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		$this->access->send_code( $link );
		$this->mail = array();

		for ( $i = 0; $i < 7; $i++ ) {
			$this->access->check_code( $link, '000000' );
		}

		$told = array_values( array_filter( $this->mail, static fn( $mail ) => 'editor@example.com' === $mail['to'] ) );
		$this->assertCount( 1, $told );
		$this->assertStringContainsString( 'Legal', $told[0]['subject'] );
		$this->assertStringContainsString( 'index.php?page=axle-review-notes&view=links', $told[0]['message'] );
	}

	public function test_failed_passwords_count_for_the_visitor_and_tell_the_creator(): void {
		Functions\when( 'wp_check_password' )->justReturn( false );
		$link = $this->link( array( 'password_hash' => 'hashed:open' ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->access->check_password( $link, 'nope' );
		}

		$this->assertTrue( $this->access->locked( 7 ) );
		$this->assertSame( 'editor@example.com', $this->mail[0]['to'] );
	}

	public function test_a_guesser_cannot_drop_the_reviewers_codes_or_use_up_their_sends(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );

		// Someone with the forwarded link asks for codes until refused, then guesses until locked.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( $this->access->send_code( $link ) );
		}
		$this->assertSame( 'axle_review_too_many_codes', $this->access->send_code( $link )->get_error_code() );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->access->check_code( $link, '000000' );
		}
		$this->assertSame( 'axle_review_locked', $this->access->check_code( $link, '000000' )->get_error_code() );

		// The reviewer, from their own address: the newest code they got still works, and they can ask for another.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$this->assertTrue( Access::has_live_code( 7 ) );
		$this->assertTrue( $this->access->send_code( $link ) );
		$to_reviewer = array_keys( array_filter( $this->mail, static fn( $mail ) => 'legal@example.com' === $mail['to'] ) );
		$this->assertCount( 6, $to_reviewer );
		$this->assertTrue( $this->access->check_code( $link, $this->code_from_mail( (int) end( $to_reviewer ) ) ) );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_sends_from_many_addresses_still_stop_at_the_link_ceiling(): void {
		$link = $this->link( array( 'email' => 'legal@example.com' ) );
		for ( $i = 1; $i <= 20; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . $i;
			$this->assertTrue( $this->access->send_code( $link ) );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
		$this->assertSame( 'axle_review_too_many_codes', $this->access->send_code( $link )->get_error_code() );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_failures_on_one_link_do_not_lock_the_same_address_out_of_another(): void {
		Functions\when( 'wp_check_password' )->justReturn( false );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$first = $this->link( array( 'password_hash' => 'hashed:open' ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->access->check_password( $first, 'nope' );
		}

		$this->assertTrue( $this->access->locked( 7 ) );
		$this->assertFalse( $this->access->locked( 8 ), 'Reviewers behind one office or CDN address are not all locked out.' );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_the_client_address_comes_from_a_trusted_proxy_only(): void {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.4, 10.0.0.7';

		// No trusted proxies by default: the forwarded header is ignored.
		$this->assertSame( '10.0.0.5', Events::client_ip() );

		Filters\expectApplied( 'axle_review_trusted_proxies' )->andReturn( array( '10.0.0.0/8' ) );
		$this->assertSame( '198.51.100.4', Events::client_ip(), 'The first address from the right that is not a trusted proxy.' );

		// A visitor cannot pick an address by sending the header straight to the site.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->assertSame( '203.0.113.9', Events::client_ip() );

		Filters\expectApplied( 'axle_review_client_ip' )->andReturn( '192.0.2.1' );
		$this->assertSame( '192.0.2.1', Events::client_ip() );
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	public function test_the_lockout_and_the_send_limit_are_filtered(): void {
		Filters\expectApplied( 'axle_review_lockout_duration' )->andReturn( 5 * MINUTE_IN_SECONDS );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, Access::lockout() );

		Filters\expectApplied( 'axle_review_code_send_limit' )->andReturn( 2 );
		$this->assertSame( 2, Access::send_limit() );
	}
}
