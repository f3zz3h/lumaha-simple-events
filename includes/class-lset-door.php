<?php
/**
 * Volunteer check-in at the door, with no WordPress account.
 *
 * Each event can have a door link (/?lset_door=<token>) and a 6-digit PIN. A volunteer opens the
 * link on their own phone, types the PIN once, and gets a page that scans ticket QR codes with the
 * phone's camera, checks each one in, and has a searchable name list as a fallback.
 *
 * - The link and PIN only work from a few hours before the event starts until a few hours after it
 *   ends (filters lset_door_opens_before and lset_door_closes_after, in seconds).
 * - After the PIN, the phone keeps a signed cookie for that event until the window closes. A new PIN
 *   or a new link signs every phone out.
 * - Volunteers see names, ticket types and whether a ticket is valid or used. Never emails, phone
 *   numbers, answers to checkout questions or anything about payment.
 * - Wrong PINs are counted: a few per connection, then a pause; too many in all and the link locks
 *   until someone makes a new PIN.
 * - Logged-in staff with lset_check_in can use the same page without the PIN.
 *
 * @package Lumaha_Simple_Event_Tickets
 */

defined( 'ABSPATH' ) || exit;

class LSET_Door {

	const Q          = 'lset_door';
	const META_TOKEN = '_lset_door_token';
	const META_PIN   = '_lset_door_pin';
	const COOKIE     = 'lset_door_';

	/** Wrong PINs from one connection before a pause, and how long the pause is. */
	const TRIES_PER_IP = 8;
	const PAUSE        = 600;
	/** Wrong PINs in all before the link locks (until a new PIN is made). */
	const TRIES_TOTAL = 40;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 0 );
		add_action( 'add_meta_boxes_' . LSET_CPT, array( __CLASS__, 'meta_box' ) );
		add_action( 'admin_post_lset_door', array( __CLASS__, 'handle_admin' ) );
	}

	/* ---------------------------------------------------------------------
	 * Link, PIN and the time window
	 * ------------------------------------------------------------------ */

	public static function token( $event_id ) {
		return (string) get_post_meta( (int) $event_id, self::META_TOKEN, true );
	}

	public static function pin( $event_id ) {
		return (string) get_post_meta( (int) $event_id, self::META_PIN, true );
	}

	public static function url( $event_id ) {
		$token = self::token( $event_id );
		return $token ? add_query_arg( self::Q, $token, home_url( '/' ) ) : '';
	}

	/** The event a door token belongs to, or 0. */
	public static function event_for_token( $token ) {
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
		if ( strlen( $token ) < 16 ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => LSET_CPT,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$id = $ids ? (int) $ids[0] : 0;
		// Meta values compare without case in MySQL; the token must match exactly.
		return $id && hash_equals( self::token( $id ), $token ) ? $id : 0;
	}

	/** Make (or remake) the link and PIN. $what: 'both' or 'pin'. */
	public static function setup( $event_id, $what = 'both' ) {
		$event_id = (int) $event_id;
		if ( 'pin' !== $what || ! self::token( $event_id ) ) {
			update_post_meta( $event_id, self::META_TOKEN, wp_generate_password( 24, false, false ) );
		}
		update_post_meta( $event_id, self::META_PIN, sprintf( '%06d', random_int( 0, 999999 ) ) );
		delete_transient( 'lset_door_fails_' . $event_id );
	}

	public static function turn_off( $event_id ) {
		delete_post_meta( (int) $event_id, self::META_TOKEN );
		delete_post_meta( (int) $event_id, self::META_PIN );
		delete_transient( 'lset_door_fails_' . (int) $event_id );
	}

	/**
	 * When the door link works: [opens, closes] as Unix times.
	 *
	 * @return int[]
	 */
	public static function window( $event_id ) {
		$start = (int) get_post_meta( (int) $event_id, '_lset_start_utc', true );
		$end   = (int) get_post_meta( (int) $event_id, '_lset_end_utc', true );
		if ( ! $start ) {
			return array( 0, 0 );
		}
		$end    = max( $start, $end );
		$before = (int) apply_filters( 'lset_door_opens_before', 3 * HOUR_IN_SECONDS, $event_id );
		$after  = (int) apply_filters( 'lset_door_closes_after', 3 * HOUR_IN_SECONDS, $event_id );
		return array( $start - $before, $end + $after );
	}

	/** 'early', 'open' or 'closed'. */
	public static function window_state( $event_id, $now = null ) {
		$now                   = null === $now ? time() : (int) $now;
		list( $opens, $closes ) = self::window( $event_id );
		if ( ! $opens || $now > $closes ) {
			return 'closed';
		}
		return $now < $opens ? 'early' : 'open';
	}

	/* ---------------------------------------------------------------------
	 * Who may use the door page
	 * ------------------------------------------------------------------ */

	private static function sign( $event_id, $exp ) {
		return hash_hmac( 'sha256', 'door|' . (int) $event_id . '|' . self::token( $event_id ) . '|' . self::pin( $event_id ) . '|' . (int) $exp, wp_salt( 'auth' ) );
	}

	/** The phone's door cookie for this event is genuine and still current. */
	public static function has_cookie( $event_id ) {
		$name = self::COOKIE . (int) $event_id;
		if ( empty( $_COOKIE[ $name ] ) || ! self::token( $event_id ) ) {
			return false;
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ), 2 );
		if ( 2 !== count( $parts ) || (int) $parts[0] < time() ) {
			return false;
		}
		return hash_equals( self::sign( $event_id, (int) $parts[0] ), $parts[1] );
	}

	/** May this visitor check people in for this event, now? */
	public static function allowed( $event_id ) {
		if ( current_user_can( LSET_CAP_CHECKIN ) ) {
			return true;
		}
		return 'open' === self::window_state( $event_id ) && self::has_cookie( $event_id );
	}

	/** Proof the request came from our own page, for the JSON calls. */
	private static function csrf( $event_id ) {
		$who = is_user_logged_in() ? 'u' . get_current_user_id() . '|' . wp_get_session_token() : ( isset( $_COOKIE[ self::COOKIE . (int) $event_id ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE . (int) $event_id ] ) ) : '' );
		return hash_hmac( 'sha256', 'csrf|' . (int) $event_id . '|' . $who, wp_salt( 'nonce' ) );
	}

	private static function set_cookie( $event_id, $value, $exp ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE . (int) $event_id,
			$value,
			array(
				'expires'  => $exp,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	private static function ip_key( $event_id ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'lset_door_ip_' . md5( (int) $event_id . '|' . $ip );
	}

	/**
	 * Check a PIN, counting wrong ones.
	 *
	 * @return true|WP_Error
	 */
	public static function try_pin( $event_id, $pin ) {
		$total = (int) get_transient( 'lset_door_fails_' . $event_id );
		if ( $total >= self::TRIES_TOTAL ) {
			return new WP_Error( 'lset_door_locked', __( 'Too many wrong PINs, so this link is locked. Ask the organiser to make a new PIN.', 'lumaha-simple-event-tickets' ) );
		}
		$ip_key = self::ip_key( $event_id );
		if ( (int) get_transient( $ip_key ) >= self::TRIES_PER_IP ) {
			return new WP_Error( 'lset_door_pause', __( 'Too many wrong PINs. Please wait 10 minutes and try again.', 'lumaha-simple-event-tickets' ) );
		}
		$pin = preg_replace( '/\D/', '', (string) $pin );
		if ( '' !== self::pin( $event_id ) && hash_equals( self::pin( $event_id ), $pin ) ) {
			delete_transient( $ip_key );
			return true;
		}
		set_transient( $ip_key, (int) get_transient( $ip_key ) + 1, self::PAUSE );
		set_transient( 'lset_door_fails_' . $event_id, $total + 1, DAY_IN_SECONDS );
		return new WP_Error( 'lset_door_wrong', __( 'That PIN isn\'t right.', 'lumaha-simple-event-tickets' ) );
	}

	/* ---------------------------------------------------------------------
	 * What the door page sends back
	 * ------------------------------------------------------------------ */

	/** A ticket as volunteers see it: name, ticket type and status, nothing else. */
	public static function public_row( array $r ) {
		static $tickets = array();
		$tid = (int) $r['ticket_id'];
		if ( ! array_key_exists( $tid, $tickets ) ) {
			$tickets[ $tid ] = LSET_Store::ticket( $tid );
		}
		$name = trim( $r['first_name'] . ' ' . $r['last_name'] );
		return array(
			'id'       => (int) $r['id'],
			'name'     => $name,
			'by'       => (string) $r['buyer_name'],
			'ticket'   => $tickets[ $tid ] ? $tickets[ $tid ]['name'] : __( 'Ticket', 'lumaha-simple-event-tickets' ),
			'state'    => $r['state'],
			'in'       => $r['checked_in_at'] ? wp_date( get_option( 'time_format' ), strtotime( $r['checked_in_at'] . ' UTC' ) ) : '',
		);
	}

	/** Every ticket that could come to the door (paid, free, on hold), by surname. */
	public static function list_rows( $event_id ) {
		global $wpdb;
		$a = LSET_Install::table( 'attendees' );
		$b = LSET_Install::table( 'bookings' );
		LSET_Tickets::ensure_codes( 'b.event_id = %d', array( (int) $event_id ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only; values are placeholders.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT a.id, a.booking_id, a.event_id, a.ticket_id, a.seq, a.first_name, a.last_name, a.ticket_code, a.checked_in_at,
					b.order_id, b.status, b.qty, b.refunded_qty, b.buyer_name
				FROM $a a JOIN $b b ON b.id = a.booking_id
				WHERE a.event_id = %d AND b.status IN ('completed','processing','on-hold') AND a.seq <= b.qty - b.refunded_qty
				ORDER BY a.last_name, a.first_name, b.buyer_name, a.id",
				(int) $event_id
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( $rows as $r ) {
			$r['refunded'] = false;
			$r['state']    = LSET_Tickets::state( $r );
			$out[]         = self::public_row( $r );
		}
		return $out;
	}

	/** A code or a scanned ticket link → the ticket code. */
	public static function code_from_scan( $text ) {
		$text = trim( (string) $text );
		if ( preg_match( '/[?&]' . LSET_Tickets::Q_TICKET . '=([A-Za-z0-9\-]+)/', $text, $m ) ) {
			$text = $m[1];
		}
		return LSET_Tickets::clean_code( $text );
	}

	/**
	 * A scan: look the ticket up and, if it's good for this event, check it in.
	 *
	 * @param bool $anyway Check in even though payment isn't confirmed (on-hold).
	 * @return array result: 'in' (just checked in), 'already', 'hold' (needs a decision), 'bad', 'other' (another event), 'unknown'.
	 */
	public static function scan( $event_id, $text, $anyway = false ) {
		$code = self::code_from_scan( $text );
		$r    = LSET_Tickets::by_code( $code );
		if ( ! $r ) {
			return array(
				'result' => 'unknown',
				'code'   => LSET_Tickets::display_code( $code ),
			);
		}
		$row = self::public_row( $r );
		if ( (int) $r['event_id'] !== (int) $event_id ) {
			$e = LSET_Store::event( $r['event_id'] );
			return array(
				'result' => 'other',
				'event'  => $e ? $e['title'] : '',
				'row'    => $row,
			);
		}
		if ( in_array( $r['state'], array( 'void', 'unpaid' ), true ) ) {
			return array(
				'result' => 'bad',
				'row'    => $row,
			);
		}
		if ( $r['checked_in_at'] ) {
			return array(
				'result' => 'already',
				'row'    => $row,
			);
		}
		if ( 'on-hold' === $r['state'] && ! $anyway ) {
			return array(
				'result' => 'hold',
				'row'    => $row,
			);
		}
		$res = LSET_Tickets::check_in( $r['id'] );
		$r   = LSET_Tickets::by_code( $code );
		return array(
			'result' => is_wp_error( $res ) ? 'already' : 'in',
			'row'    => self::public_row( $r ),
		);
	}

	/**
	 * Check in (or undo) by attendee id, from the name list.
	 *
	 * @return array|WP_Error The updated row.
	 */
	public static function toggle( $event_id, $attendee_id, $undo ) {
		global $wpdb;
		$a    = LSET_Install::table( 'attendees' );
		$code = $wpdb->get_var( $wpdb->prepare( "SELECT ticket_code FROM $a WHERE id = %d AND event_id = %d", (int) $attendee_id, (int) $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$r    = $code ? LSET_Tickets::by_code( $code ) : null;
		if ( ! $r || ( ! $undo && in_array( $r['state'], array( 'void', 'unpaid' ), true ) ) ) {
			return new WP_Error( 'lset_door_none', __( 'That ticket can\'t be checked in.', 'lumaha-simple-event-tickets' ) );
		}
		LSET_Tickets::check_in( $r['id'], $undo );
		return self::public_row( LSET_Tickets::by_code( $code ) );
	}

	/* ---------------------------------------------------------------------
	 * The page
	 * ------------------------------------------------------------------ */

	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- the door token, PIN cookie and CSRF header are the checks.
		if ( ! isset( $_GET[ self::Q ] ) ) {
			return;
		}
		$event_id = self::event_for_token( sanitize_text_field( wp_unslash( $_GET[ self::Q ] ) ) );
		$e        = $event_id ? LSET_Store::event( $event_id ) : null;
		if ( ! $e ) {
			LSET_Tickets::message_page( __( 'Check-in link not found', 'lumaha-simple-event-tickets' ), __( 'This check-in link isn\'t right or has been replaced. Ask the event organiser for the current one.', 'lumaha-simple-event-tickets' ) );
			exit;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$op     = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$staff  = current_user_can( LSET_CAP_CHECKIN );
		$state  = self::window_state( $event_id );

		if ( 'POST' === $method && 'pin' !== $op && '' !== $op ) {
			self::json( $event_id, $op );
			exit;
		}
		if ( ! $staff && 'open' !== $state ) {
			list( $opens, $closes ) = self::window( $event_id );
			$fmt                    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			if ( 'early' === $state ) {
				/* translators: 1: event, 2: date and time */
				$text = sprintf( __( 'Check-in for %1$s opens at %2$s. Come back then.', 'lumaha-simple-event-tickets' ), $e['title'], wp_date( $fmt, $opens ) );
			} else {
				/* translators: %s: event */
				$text = sprintf( __( 'Check-in for %s has closed.', 'lumaha-simple-event-tickets' ), $e['title'] );
			}
			LSET_Tickets::message_page( __( 'Check-in isn\'t open', 'lumaha-simple-event-tickets' ), $text, 403 );
			exit;
		}

		$error = '';
		if ( 'POST' === $method && 'pin' === $op && ! $staff ) {
			$res = self::try_pin( $event_id, isset( $_POST['pin'] ) ? sanitize_text_field( wp_unslash( $_POST['pin'] ) ) : '' );
			if ( true === $res ) {
				$exp = self::window( $event_id )[1];
				self::set_cookie( $event_id, $exp . '.' . self::sign( $event_id, $exp ), $exp );
				$back = self::url( $event_id );
				if ( ! empty( $_POST['code'] ) ) {
					$back = add_query_arg( 'code', rawurlencode( LSET_Tickets::clean_code( sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) ), $back );
				}
				wp_safe_redirect( $back, 303 );
				exit;
			}
			$error = $res->get_error_message();
		}

		if ( ! self::allowed( $event_id ) ) {
			self::page_pin( $e, $error );
			exit;
		}
		self::page_app( $e );
		exit;
		// phpcs:enable
	}

	private static function page_pin( array $e, $error ) {
		$code = isset( $_GET['code'] ) ? LSET_Tickets::clean_code( sanitize_text_field( wp_unslash( $_GET['code'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		LSET_Tickets::page_start( __( 'Door check-in', 'lumaha-simple-event-tickets' ), $error ? 403 : 200 );
		?>
		<div class="card">
			<h1><?php echo esc_html( sprintf( /* translators: %s: event */ __( 'Check-in: %s', 'lumaha-simple-event-tickets' ), $e['title'] ) ); ?></h1>
			<p class="muted"><?php echo esc_html( LSET_Frontend::when( $e ) ); ?></p>
			<?php if ( $error ) : ?>
				<div class="banner banner--bad"><strong><?php echo esc_html( $error ); ?></strong></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( self::url( $e['id'] ) ); ?>">
				<input type="hidden" name="op" value="pin">
				<?php if ( $code ) : ?>
					<input type="hidden" name="code" value="<?php echo esc_attr( $code ); ?>">
				<?php endif; ?>
				<p><label for="lset-pin"><?php esc_html_e( 'Enter the PIN the organiser gave you', 'lumaha-simple-event-tickets' ); ?></label></p>
				<div class="code-form">
					<input id="lset-pin" name="pin" inputmode="numeric" pattern="[0-9 ]*" maxlength="8" autocomplete="one-time-code" autofocus style="letter-spacing:4px">
					<button class="btn" type="submit"><?php esc_html_e( 'Start', 'lumaha-simple-event-tickets' ); ?></button>
				</div>
			</form>
			<p class="muted"><?php esc_html_e( 'You only need to do this once on this phone. It stays signed in until check-in closes after the event.', 'lumaha-simple-event-tickets' ); ?></p>
		</div>
		<?php
		LSET_Tickets::page_end();
	}

	private static function page_app( array $e ) {
		$cfg = array(
			'url'     => self::url( $e['id'] ),
			'csrf'    => self::csrf( $e['id'] ),
			'code'    => isset( $_GET['code'] ) ? LSET_Tickets::clean_code( sanitize_text_field( wp_unslash( $_GET['code'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'jsqr'    => LSET_URL . 'assets/vendor/jsQR.min.js?ver=1.4.0',
			'timeFmt' => get_option( 'time_format' ),
			'i18n'    => array(
				'in'        => __( 'Checked in ✓', 'lumaha-simple-event-tickets' ),
				'already'   => __( 'Already used', 'lumaha-simple-event-tickets' ),
				/* translators: %s: time */
				'alreadyAt' => __( 'Checked in at %s', 'lumaha-simple-event-tickets' ),
				'bad'       => __( 'Not valid', 'lumaha-simple-event-tickets' ),
				'badText'   => __( 'Cancelled, refunded or not paid. Send them to the organiser.', 'lumaha-simple-event-tickets' ),
				'other'     => __( 'Wrong event', 'lumaha-simple-event-tickets' ),
				/* translators: %s: event name */
				'otherText' => __( 'This ticket is for %s.', 'lumaha-simple-event-tickets' ),
				'unknown'   => __( 'Ticket not found', 'lumaha-simple-event-tickets' ),
				'hold'      => __( 'Payment not confirmed', 'lumaha-simple-event-tickets' ),
				'holdText'  => __( 'The payment hasn\'t come through yet. Check with the organiser, or let them in anyway.', 'lumaha-simple-event-tickets' ),
				'anyway'    => __( 'Let in anyway', 'lumaha-simple-event-tickets' ),
				'undo'      => __( 'Undo', 'lumaha-simple-event-tickets' ),
				/* translators: %s: name */
				'undoAsk'   => __( 'Undo check-in for %s?', 'lumaha-simple-event-tickets' ),
				'checkIn'   => __( 'Check in', 'lumaha-simple-event-tickets' ),
				'next'      => __( 'Scan next', 'lumaha-simple-event-tickets' ),
				'noName'    => __( '(no name given)', 'lumaha-simple-event-tickets' ),
				/* translators: %s: name of the person who booked */
				'bookedBy'  => __( 'Booked by %s', 'lumaha-simple-event-tickets' ),
				/* translators: 1: checked in, 2: total tickets */
				'count'     => __( '%1$d of %2$d in', 'lumaha-simple-event-tickets' ),
				'noCamera'  => __( 'The camera couldn\'t start. Allow camera access for this site, or use the name list or a code.', 'lumaha-simple-event-tickets' ),
				'offline'   => __( 'No connection. Try again.', 'lumaha-simple-event-tickets' ),
				'signedOut' => __( 'Signed out: check-in has closed or the PIN changed. Reload the page.', 'lumaha-simple-event-tickets' ),
				'none'      => __( 'No one matches.', 'lumaha-simple-event-tickets' ),
			),
		);
		LSET_Tickets::page_start( __( 'Door check-in', 'lumaha-simple-event-tickets' ) );
		?>
<style>
.door-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; }
.door-head h1 { margin: 0; }
.door-count { font-weight: 700; font-size: 18px; }
.tabs { display: flex; gap: 6px; margin: 12px 0; }
.tabs button { flex: 1; padding: 12px; border: 1px solid #ccc; border-radius: 6px; background: #fff; font: inherit; font-weight: 600; }
.tabs button[aria-selected="true"] { background: var(--accent); color: #fff; border-color: var(--accent); }
.cam { position: relative; background: #000; border-radius: 10px; overflow: hidden; aspect-ratio: 1 / 1; max-height: 60vh; margin: 0 auto 12px; }
.cam video { width: 100%; height: 100%; object-fit: cover; display: block; }
.cam .frame { position: absolute; inset: 18%; border: 3px solid rgba(255,255,255,.85); border-radius: 12px; pointer-events: none; }
.cam .start { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; }
#result { position: fixed; inset: 0; z-index: 10; display: none; flex-direction: column; justify-content: center; align-items: center; text-align: center; padding: 24px; color: #fff; }
#result.show { display: flex; }
#result.ok { background: #1e7a34; }
#result.warn { background: #b36b00; }
#result.bad { background: #b3261e; }
#result .big { font-size: 34px; font-weight: 800; margin: 0 0 8px; }
#result .who { font-size: 28px; font-weight: 700; margin: 0 0 4px; overflow-wrap: anywhere; }
#result .sub { font-size: 18px; margin: 0 0 4px; opacity: .95; }
#result .acts { display: flex; gap: 10px; margin-top: 24px; flex-wrap: wrap; justify-content: center; }
#result .btn { background: #fff; color: #1a1a1a; font-size: 18px; padding: 14px 22px; }
#result .btn--ghost { background: transparent; color: #fff; border: 2px solid #fff; }
.search { width: 100%; padding: 12px; font: inherit; font-size: 18px; border: 1px solid #aaa; border-radius: 6px; margin-bottom: 10px; }
.people { list-style: none; margin: 0; padding: 0; }
.people li { background: #fff; border-radius: 8px; padding: 10px 12px; margin-bottom: 6px; display: flex; align-items: center; gap: 10px; }
.people li .p { flex: 1; min-width: 0; }
.people li .n { font-weight: 700; overflow-wrap: anywhere; }
.people li .t { color: #555; font-size: 14px; }
.people li.done { opacity: .6; }
.people li.done .n::after { content: " ✓"; color: #1e7a34; }
.people li .hold { color: #b36b00; font-size: 13px; font-weight: 600; }
.people .btn { padding: 10px 14px; white-space: nowrap; }
.err { color: #b3261e; font-weight: 600; }
[hidden] { display: none !important; }
</style>
<div class="door-head">
	<h1><?php echo esc_html( $e['title'] ); ?></h1>
	<span class="door-count" id="count"></span>
</div>
<p class="muted"><?php echo esc_html( LSET_Frontend::when( $e ) ); ?></p>
<div class="tabs" role="tablist">
	<button type="button" role="tab" id="tab-scan" aria-selected="true"><?php esc_html_e( 'Scan', 'lumaha-simple-event-tickets' ); ?></button>
	<button type="button" role="tab" id="tab-list" aria-selected="false"><?php esc_html_e( 'Name list', 'lumaha-simple-event-tickets' ); ?></button>
</div>
<section id="pane-scan">
	<div class="cam">
		<video id="video" playsinline muted></video>
		<div class="frame" hidden id="frame"></div>
		<div class="start" id="cam-start"><button type="button" class="btn btn--big" id="start"><?php esc_html_e( 'Start camera', 'lumaha-simple-event-tickets' ); ?></button></div>
	</div>
	<p class="err" id="cam-err" hidden></p>
	<form class="code-form" id="code-form">
		<input id="code" placeholder="<?php esc_attr_e( 'Or type a ticket code', 'lumaha-simple-event-tickets' ); ?>" autocomplete="off" autocapitalize="characters">
		<button class="btn" type="submit"><?php esc_html_e( 'Check', 'lumaha-simple-event-tickets' ); ?></button>
	</form>
</section>
<section id="pane-list" hidden>
	<input type="search" class="search" id="search" placeholder="<?php esc_attr_e( 'Search by name', 'lumaha-simple-event-tickets' ); ?>" autocomplete="off">
	<ul class="people" id="people"></ul>
</section>
<div id="result" role="alert" aria-live="assertive"></div>
<p class="muted" style="margin-top:24px"><?php esc_html_e( 'Volunteers see names and ticket types only. Keep this phone with you and close the page when you\'re done.', 'lumaha-simple-event-tickets' ); ?></p>
		<?php
		wp_register_script( 'lset-door', LSET_URL . 'assets/lset-door.js', array(), LSET_VERSION, true );
		wp_add_inline_script( 'lset-door', 'window.lsetDoor = ' . wp_json_encode( $cfg ) . ';', 'before' );
		wp_print_scripts( 'lset-door' );
		LSET_Tickets::page_end();
	}

	/** The page's JSON calls: scan, list, toggle. */
	private static function json( $event_id, $op ) {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		$sent = isset( $_SERVER['HTTP_X_LSET_DOOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_LSET_DOOR'] ) ) : '';
		if ( ! self::allowed( $event_id ) || ! hash_equals( self::csrf( $event_id ), $sent ) ) {
			wp_send_json( array( 'error' => 'signed_out' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above (CSRF header).
		switch ( $op ) {
			case 'scan':
				$out = self::scan( $event_id, isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '', ! empty( $_POST['anyway'] ) );
				break;
			case 'toggle':
				$out = self::toggle( $event_id, isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0, ! empty( $_POST['undo'] ) );
				$out = is_wp_error( $out ) ? array( 'error' => $out->get_error_message() ) : array( 'row' => $out );
				break;
			case 'list':
				$out = array( 'rows' => self::list_rows( $event_id ) );
				break;
			default:
				wp_send_json( array( 'error' => 'unknown_op' ), 400 );
		}
		// phpcs:enable
		$out['count'] = LSET_Tickets::event_counts( $event_id );
		wp_send_json( $out );
	}

	/* ---------------------------------------------------------------------
	 * Admin: the box on each event
	 * ------------------------------------------------------------------ */

	public static function meta_box() {
		add_meta_box( 'lset-door', __( 'Volunteer check-in', 'lumaha-simple-event-tickets' ), array( __CLASS__, 'box' ), LSET_CPT, 'side', 'default' );
	}

	public static function admin_url( $event_id, $do ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'lset_door',
					'do'     => $do,
					'event'  => (int) $event_id,
				),
				admin_url( 'admin-post.php' )
			),
			'lset_door_' . (int) $event_id
		);
	}

	/** The link, PIN and QR, for the event screen and the Attendees screen. */
	public static function details_html( $event_id, $buttons = true ) {
		$event_id = (int) $event_id;
		$can_edit = current_user_can( 'edit_post', $event_id );
		ob_start();
		if ( ! self::token( $event_id ) ) {
			echo '<p>' . esc_html__( 'Let volunteers scan tickets on their own phones, with a link and a PIN. They don\'t need a login.', 'lumaha-simple-event-tickets' ) . '</p>';
			if ( $buttons && $can_edit && get_post_status( $event_id ) && 'auto-draft' !== get_post_status( $event_id ) ) {
				echo '<p><a class="button button-primary" href="' . esc_url( self::admin_url( $event_id, 'setup' ) ) . '">' . esc_html__( 'Make check-in link and PIN', 'lumaha-simple-event-tickets' ) . '</a></p>';
			}
			return ob_get_clean();
		}
		$url                    = self::url( $event_id );
		list( $opens, $closes ) = self::window( $event_id );
		$fmt                    = 'D j M, ' . get_option( 'time_format' );
		$locked                 = (int) get_transient( 'lset_door_fails_' . $event_id ) >= self::TRIES_TOTAL;
		?>
		<div class="lset-door">
			<p style="text-align:center;margin:0"><?php echo LSET_QR::encode( $url )->svg( 150, __( 'QR code for the check-in link', 'lumaha-simple-event-tickets' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from a fixed set of elements. ?></p>
			<p><strong><?php esc_html_e( 'Link', 'lumaha-simple-event-tickets' ); ?>:</strong><br><input type="text" readonly class="widefat" value="<?php echo esc_attr( $url ); ?>" onclick="this.select()"></p>
			<p><strong><?php esc_html_e( 'PIN', 'lumaha-simple-event-tickets' ); ?>:</strong> <code style="font-size:18px;letter-spacing:3px"><?php echo esc_html( self::pin( $event_id ) ); ?></code></p>
			<?php if ( $locked ) : ?>
				<p style="color:#b32d2e"><strong><?php esc_html_e( 'Locked after too many wrong PINs. Make a new PIN to unlock it.', 'lumaha-simple-event-tickets' ); ?></strong></p>
			<?php endif; ?>
			<p class="description">
				<?php
				if ( $opens ) {
					/* translators: 1: opens, 2: closes */
					echo esc_html( sprintf( __( 'Works from %1$s until %2$s.', 'lumaha-simple-event-tickets' ), wp_date( $fmt, $opens ), wp_date( $fmt, $closes ) ) ) . ' ';
				}
				esc_html_e( 'Send volunteers the link (or let them scan this QR code) and tell them the PIN separately. They see names and ticket types only.', 'lumaha-simple-event-tickets' );
				?>
			</p>
			<?php if ( $buttons && $can_edit ) : ?>
				<p>
					<a class="button" href="<?php echo esc_url( self::admin_url( $event_id, 'pin' ) ); ?>"><?php esc_html_e( 'New PIN', 'lumaha-simple-event-tickets' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::admin_url( $event_id, 'both' ) ); ?>"><?php esc_html_e( 'New link and PIN', 'lumaha-simple-event-tickets' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'Either signs out every phone that\'s using it.', 'lumaha-simple-event-tickets' ); ?> <a href="<?php echo esc_url( self::admin_url( $event_id, 'off' ) ); ?>" style="color:#b32d2e"><?php esc_html_e( 'Turn off', 'lumaha-simple-event-tickets' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function box( $post ) {
		echo self::details_html( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	}

	public static function handle_admin() {
		$event_id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0;
		check_admin_referer( 'lset_door_' . $event_id );
		if ( ! $event_id || LSET_CPT !== get_post_type( $event_id ) || ! current_user_can( 'edit_post', $event_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this event.', 'lumaha-simple-event-tickets' ) );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : '';
		if ( 'off' === $do ) {
			self::turn_off( $event_id );
		} elseif ( in_array( $do, array( 'setup', 'both' ), true ) ) {
			self::setup( $event_id, 'both' );
		} elseif ( 'pin' === $do ) {
			self::setup( $event_id, 'pin' );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : get_edit_post_link( $event_id, 'url' ) );
		exit;
	}
}
