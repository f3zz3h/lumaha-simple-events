<?php
/**
 * Volunteer door check-in: link and PIN, time window, scanning and the name list.
 *
 * @package Lumaha_Simple_Event_Tickets
 */

class LSET_Test_Door extends LSET_Test_Case {

	public function tear_down() {
		$_COOKIE = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** An event happening now (started an hour ago, ends in two hours). */
	private function event_now() {
		$tz    = wp_timezone();
		$start = ( new DateTime( '-1 hour', $tz ) )->format( 'Y-m-d H:i:s' );
		$end   = ( new DateTime( '+2 hours', $tz ) )->format( 'Y-m-d H:i:s' );
		return $this->event( $start, $end );
	}

	/** Give this request the door cookie a correct PIN would have set. */
	private function sign_in( $event_id ) {
		$exp = LSET_Door::window( $event_id )[1];
		$m   = new ReflectionMethod( 'LSET_Door', 'sign' );
		$m->setAccessible( true );
		$_COOKIE[ LSET_Door::COOKIE . $event_id ] = $exp . '.' . $m->invoke( null, $event_id, $exp );
	}

	public function test_setup_makes_link_and_pin() {
		$eid = $this->event_now();
		$this->assertSame( '', LSET_Door::url( $eid ) );
		LSET_Door::setup( $eid );
		$token = LSET_Door::token( $eid );
		$this->assertSame( 24, strlen( $token ) );
		$this->assertMatchesRegularExpression( '/^\d{6}$/', LSET_Door::pin( $eid ) );
		$this->assertStringContainsString( 'lset_door=' . $token, LSET_Door::url( $eid ) );
		$this->assertSame( $eid, LSET_Door::event_for_token( $token ) );
		$this->assertSame( 0, LSET_Door::event_for_token( strtolower( $token ) === $token ? strtoupper( $token ) : strtolower( $token ) ), 'token is case sensitive' );
		$this->assertSame( 0, LSET_Door::event_for_token( 'short' ) );

		LSET_Door::setup( $eid, 'pin' );
		$this->assertSame( $token, LSET_Door::token( $eid ), 'new PIN keeps the link' );
		LSET_Door::setup( $eid, 'both' );
		$this->assertNotSame( $token, LSET_Door::token( $eid ) );

		LSET_Door::turn_off( $eid );
		$this->assertSame( '', LSET_Door::url( $eid ) );
	}

	public function test_window() {
		$eid = $this->event( '2030-07-03 18:00:00', '2030-07-03 20:00:00' );
		list( $opens, $closes ) = LSET_Door::window( $eid );
		$start = LSET_Time::ts( '2030-07-03 18:00:00' );
		$end   = LSET_Time::ts( '2030-07-03 20:00:00' );
		$this->assertSame( $start - 3 * HOUR_IN_SECONDS, $opens );
		$this->assertSame( $end + 3 * HOUR_IN_SECONDS, $closes );
		$this->assertSame( 'early', LSET_Door::window_state( $eid, $opens - 1 ) );
		$this->assertSame( 'open', LSET_Door::window_state( $eid, $opens ) );
		$this->assertSame( 'open', LSET_Door::window_state( $eid, $closes ) );
		$this->assertSame( 'closed', LSET_Door::window_state( $eid, $closes + 1 ) );
		$this->assertSame( 'open', LSET_Door::window_state( $this->event_now() ) );
	}

	public function test_pin_and_cookie() {
		$eid = $this->event_now();
		LSET_Door::setup( $eid );
		$this->assertFalse( LSET_Door::allowed( $eid ) );

		$this->assertWPError( LSET_Door::try_pin( $eid, '' ) );
		$wrong = '000000' === LSET_Door::pin( $eid ) ? '111111' : '000000';
		$this->assertSame( 'lset_door_wrong', LSET_Door::try_pin( $eid, $wrong )->get_error_code() );
		$this->assertTrue( LSET_Door::try_pin( $eid, LSET_Door::pin( $eid ) ) );
		$this->assertTrue( LSET_Door::try_pin( $eid, ' ' . substr( LSET_Door::pin( $eid ), 0, 3 ) . ' ' . substr( LSET_Door::pin( $eid ), 3 ) ), 'spaces ignored' );

		$this->sign_in( $eid );
		$this->assertTrue( LSET_Door::allowed( $eid ) );

		// A tampered cookie, or one from before a new PIN, doesn't work.
		$good                       = $_COOKIE[ LSET_Door::COOKIE . $eid ];
		$_COOKIE[ LSET_Door::COOKIE . $eid ] = ( (int) $good + 86400 ) . substr( $good, strpos( $good, '.' ) );
		$this->assertFalse( LSET_Door::allowed( $eid ) );
		$_COOKIE[ LSET_Door::COOKIE . $eid ] = $good;
		LSET_Door::setup( $eid, 'pin' );
		$this->assertFalse( LSET_Door::allowed( $eid ), 'new PIN signs phones out' );

		// The cookie is for one event only.
		$other = $this->event_now();
		LSET_Door::setup( $other );
		$this->sign_in( $eid );
		$this->assertFalse( LSET_Door::allowed( $other ) );

		// Outside the window a cookie doesn't help, but staff still can.
		$past = $this->event( '2020-01-01 18:00:00', '2020-01-01 20:00:00' );
		LSET_Door::setup( $past );
		$this->sign_in( $past );
		$this->assertFalse( LSET_Door::allowed( $past ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( LSET_Door::allowed( $past ) );
	}

	public function test_wrong_pins_pause_then_lock() {
		$eid   = $this->event_now();
		LSET_Door::setup( $eid );
		$wrong = '000000' === LSET_Door::pin( $eid ) ? '111111' : '000000';
		for ( $i = 0; $i < LSET_Door::TRIES_PER_IP; $i++ ) {
			LSET_Door::try_pin( $eid, $wrong );
		}
		$this->assertSame( 'lset_door_pause', LSET_Door::try_pin( $eid, LSET_Door::pin( $eid ) )->get_error_code(), 'even the right PIN waits' );

		// Many connections: the link locks until a new PIN.
		set_transient( 'lset_door_fails_' . $eid, LSET_Door::TRIES_TOTAL, DAY_IN_SECONDS );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.99';
		$this->assertSame( 'lset_door_locked', LSET_Door::try_pin( $eid, LSET_Door::pin( $eid ) )->get_error_code() );
		LSET_Door::setup( $eid, 'pin' );
		$this->assertTrue( LSET_Door::try_pin( $eid, LSET_Door::pin( $eid ) ) );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	}

	public function test_scan_checks_in_once() {
		$eid   = $this->event_now();
		$tid   = $this->ticket( $eid, array( 'name' => 'Child' ) );
		$order = $this->order( array( $tid => 2 ) );
		$rows  = LSET_Tickets::for_order( $order->get_id() );
		$code  = $rows[0]['ticket_code'];

		$res = LSET_Door::scan( $eid, LSET_Tickets::ticket_url( $code ) );
		$this->assertSame( 'in', $res['result'] );
		$this->assertSame( 'Child1 Test', $res['row']['name'] );
		$this->assertSame( 'Child', $res['row']['ticket'] );
		$this->assertNotSame( '', $res['row']['in'] );
		// Volunteers get names and ticket types only.
		$this->assertSame( array( 'id', 'name', 'by', 'ticket', 'state', 'in' ), array_keys( $res['row'] ) );

		$this->assertSame( 'already', LSET_Door::scan( $eid, LSET_Tickets::display_code( $code ) )['result'], 'typed code with dashes' );
		$this->assertSame( 'unknown', LSET_Door::scan( $eid, 'ZZZZZZZZZZZZ' )['result'] );

		$other = $this->event_now();
		$res   = LSET_Door::scan( $other, $rows[1]['ticket_code'] );
		$this->assertSame( 'other', $res['result'] );
		$this->assertSame( 'Test event', $res['event'] );

		list( $in, $all ) = LSET_Tickets::event_counts( $eid );
		$this->assertSame( array( 1, 2 ), array( $in, $all ) );
	}

	public function test_scan_refused_and_on_hold() {
		$eid = $this->event_now();
		$tid = $this->ticket( $eid );

		$refunded = $this->order( array( $tid => 1 ) );
		$refunded->update_status( 'refunded' );
		$code = LSET_Tickets::for_order( $refunded->get_id() )[0]['ticket_code'];
		$this->assertSame( 'bad', LSET_Door::scan( $eid, $code )['result'] );

		$hold = $this->order( array( $tid => 1 ), 'on-hold' );
		$code = LSET_Tickets::for_order( $hold->get_id() )[0]['ticket_code'];
		$this->assertSame( 'hold', LSET_Door::scan( $eid, $code )['result'] );
		$this->assertSame( 'in', LSET_Door::scan( $eid, $code, true )['result'] );
	}

	public function test_list_and_toggle() {
		$eid  = $this->event_now();
		$tid  = $this->ticket( $eid );
		$paid = $this->order( array( $tid => 2 ) );
		$this->order( array( $tid => 1 ), 'pending' );
		$gone = $this->order( array( $tid => 1 ) );
		$gone->update_status( 'cancelled' );

		$list = LSET_Door::list_rows( $eid );
		$this->assertCount( 2, $list, 'only paid, free or on-hold tickets' );
		$this->assertSame( 'Pat Parent', $list[0]['by'] );

		$row = LSET_Door::toggle( $eid, $list[0]['id'], false );
		$this->assertNotSame( '', $row['in'] );
		$row = LSET_Door::toggle( $eid, $list[0]['id'], true );
		$this->assertSame( '', $row['in'] );

		// An attendee of another event can't be toggled through this one.
		$other = $this->event_now();
		$this->assertWPError( LSET_Door::toggle( $other, $list[0]['id'], false ) );
		unset( $paid );
	}

	public function test_code_from_scan() {
		$this->assertSame( 'ABCDEFGHJKMN', LSET_Door::code_from_scan( 'https://example.org/?lset_t=ABCDEFGHJKMN' ) );
		$this->assertSame( 'ABCDEFGHJKMN', LSET_Door::code_from_scan( 'https://example.org/?foo=1&lset_t=abcd-efgh-jkmn' ) );
		$this->assertSame( 'ABCDEFGHJKMN', LSET_Door::code_from_scan( ' abcd efgh jkmn ' ) );
	}

	public function test_pages_render() {
		$eid = $this->event_now();
		LSET_Door::setup( $eid );
		$e   = LSET_Store::event( $eid );
		foreach ( array( 'page_pin' => array( $e, 'That PIN isn\'t right.' ), 'page_app' => array( $e ) ) as $method => $args ) {
			$m = new ReflectionMethod( 'LSET_Door', $method );
			$m->setAccessible( true );
			ob_start();
			$m->invokeArgs( null, $args );
			$html = ob_get_clean();
			$this->assertStringContainsString( 'Test event', $html );
			$this->assertStringNotContainsString( LSET_Door::pin( $eid ), $html, 'the PIN is never on the volunteer page' );
		}
		$this->assertStringContainsString( 'lset-door.js', $html );
		$this->assertStringContainsString( 'window.lsetDoor', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$box = LSET_Door::details_html( $eid );
		$this->assertStringContainsString( LSET_Door::pin( $eid ), $box );
		$this->assertStringContainsString( '<svg', $box );
	}
}
