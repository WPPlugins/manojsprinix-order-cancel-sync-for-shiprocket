<?php
/**
 * Plugin Name:          Manojsprinix Order Cancel Sync for Shiprocket
 * Description:          When an order is cancelled in WooCommerce, the same order is cancelled in Shiprocket too, as long as the courier has not picked it up yet. For stores connected through the Shiprocket WooCommerce channel integration.
 * Version:              1.0.0
 * Requires at least:    5.8
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               manojsprinix
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          manojsprinix-order-cancel-sync-for-shiprocket
 * WC requires at least: 6.0
 * WC tested up to:      11.3
 *
 * @package Manojsprinix_Order_Cancel_Sync
 *
 * HOW IT WORKS
 * 1. An order changes to "Cancelled" in WooCommerce (by the admin, the customer, a payment timeout, anything).
 * 2. The plugin queues a background job (WooCommerce Action Scheduler), so the cancel itself is never slowed down.
 * 3. The job logs in to the Shiprocket API with an API user, finds the Shiprocket order whose channel order id is
 *    EXACTLY this WooCommerce order number, and only inside the WooCommerce channel chosen in the settings.
 * 4. If that Shiprocket order has not been picked up yet, it is cancelled. If the courier already has it, nothing is
 *    cancelled automatically and the order gets a note asking the shop owner to handle it in Shiprocket.
 * 5. Every result is written as a private order note, and in WooCommerce > Status > Logs.
 */

defined( 'ABSPATH' ) || exit;

// Never declare a class twice (that would be a fatal error): if either name already exists, this file does nothing.
if ( ! class_exists( 'Mnjsx_OCS_Plugin', false ) && ! class_exists( 'Mnjsx_OCS_Shiprocket_API', false ) ) :

	/**
	 * Small client for the Shiprocket API (https://apiv2.shiprocket.in/v1/external/).
	 * Every method returns data on success or a WP_Error. The error data 'status' is the HTTP status (0 = network problem).
	 */
	class Mnjsx_OCS_Shiprocket_API {

		const BASE = 'https://apiv2.shiprocket.in/v1/external/';

		/** Option holding the current Shiprocket login token (never autoloaded). */
		const TOKEN_OPTION = 'mnjsx_ocs_token';

		/**
		 * API user email.
		 *
		 * @var string
		 */
		private $email;

		/**
		 * API user password.
		 *
		 * @var string
		 */
		private $password;

		/**
		 * Constructor.
		 *
		 * @param string $email    API user email.
		 * @param string $password API user password.
		 */
		public function __construct( $email, $password ) {
			$this->email    = (string) $email;
			$this->password = (string) $password;
		}

		/** Identifies the login the saved token belongs to. It changes when the email or password changes. */
		private function credentials_hash() {
			return md5( strtolower( $this->email ) . '|' . wp_hash( $this->password ) );
		}

		/**
		 * Login token. Shiprocket tokens are valid for 10 days; it is kept for 9.
		 *
		 * @param bool $force Ignore the saved token and log in again.
		 * @return string|WP_Error
		 */
		public function get_token( $force = false ) {
			$for = $this->credentials_hash();
			if ( ! $force ) {
				$saved = get_option( self::TOKEN_OPTION );
				if ( is_array( $saved ) && isset( $saved['for'], $saved['token'], $saved['expires'] ) && $for === $saved['for'] && is_string( $saved['token'] ) && '' !== $saved['token'] && (int) $saved['expires'] > time() ) {
					return $saved['token'];
				}
			}

			$res = $this->send(
				'POST',
				'auth/login',
				array(),
				array(
					'email'    => $this->email,
					'password' => $this->password,
				),
				''
			);
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'mnjsx_ocs_auth', $res->get_error_message(), $res->get_error_data() );
			}
			$token = ( isset( $res['json']['token'] ) && is_string( $res['json']['token'] ) ) ? $res['json']['token'] : '';
			if ( $res['code'] < 200 || $res['code'] >= 300 || '' === $token ) {
				return new WP_Error(
					'mnjsx_ocs_auth',
					sprintf(
						/* translators: %s: error returned by Shiprocket, e.g. "HTTP 400: Invalid email and password combination" */
						__( 'Shiprocket login failed: %s', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						self::error_text( $res )
					),
					array( 'status' => $res['code'] )
				);
			}
			update_option(
				self::TOKEN_OPTION,
				array(
					'for'     => $for,
					'token'   => $token,
					'expires' => time() + 9 * DAY_IN_SECONDS,
				),
				false
			);
			return $token;
		}

		/**
		 * Authenticated API call. Logs in again once if Shiprocket says the token expired (HTTP 401).
		 *
		 * @param string     $method HTTP method.
		 * @param string     $path   Path below the API base URL.
		 * @param array      $query  Query string parameters.
		 * @param array|null $body   JSON body, or null for none.
		 * @return array|WP_Error array( 'code' => int, 'json' => array, 'raw' => string )
		 */
		public function request( $method, $path, $query = array(), $body = null ) {
			$token = $this->get_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$res = $this->send( $method, $path, $query, $body, $token );
			if ( ! is_wp_error( $res ) && 401 === $res['code'] ) {
				$token = $this->get_token( true );
				if ( is_wp_error( $token ) ) {
					return $token;
				}
				$res = $this->send( $method, $path, $query, $body, $token );
			}
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( $res['code'] < 200 || $res['code'] >= 300 ) {
				return new WP_Error( 'mnjsx_ocs_api', self::error_text( $res ), array( 'status' => $res['code'] ) );
			}
			return $res;
		}

		/**
		 * One raw HTTP call. Never throws.
		 *
		 * @param string     $method HTTP method.
		 * @param string     $path   Path below the API base URL.
		 * @param array      $query  Query string parameters.
		 * @param array|null $body   JSON body, or null for none.
		 * @param string     $token  Bearer token, or '' for none.
		 * @return array|WP_Error
		 */
		private function send( $method, $path, $query, $body, $token ) {
			$url = self::BASE . ltrim( $path, '/' );
			if ( ! empty( $query ) ) {
				$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), $url );
			}
			$args = array(
				'method'  => $method,
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
			);
			if ( null !== $body ) {
				$args['headers']['Content-Type'] = 'application/json';
				$args['body']                    = wp_json_encode( $body );
			}
			if ( '' !== $token ) {
				$args['headers']['Authorization'] = 'Bearer ' . $token;
			}

			$response = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'mnjsx_ocs_http',
					sprintf(
						/* translators: %s: technical reason, e.g. "cURL error 28: Operation timed out" */
						__( 'Could not reach Shiprocket: %s', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						$response->get_error_message()
					),
					array( 'status' => 0 )
				);
			}
			$raw  = (string) wp_remote_retrieve_body( $response );
			$json = json_decode( $raw, true );
			return array(
				'code' => (int) wp_remote_retrieve_response_code( $response ),
				'json' => is_array( $json ) ? $json : array(),
				'raw'  => $raw,
			);
		}

		/**
		 * Readable error text from a Shiprocket answer, e.g. "HTTP 422: Required field missing The ids field is required."
		 *
		 * @param array $res Answer from send().
		 * @return string
		 */
		public static function error_text( $res ) {
			$parts = array();
			if ( ! empty( $res['json']['message'] ) && is_scalar( $res['json']['message'] ) ) {
				$parts[] = (string) $res['json']['message'];
			}
			if ( ! empty( $res['json']['errors'] ) && is_array( $res['json']['errors'] ) ) {
				foreach ( $res['json']['errors'] as $messages ) {
					foreach ( (array) $messages as $message ) {
						if ( is_scalar( $message ) ) {
							$parts[] = (string) $message;
						}
					}
				}
			}
			$text = 'HTTP ' . (int) $res['code'] . ( $parts ? ': ' . implode( ' ', $parts ) : '' );
			$text = wp_strip_all_tags( $text );
			return strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '...' : $text;
		}

		/**
		 * Channels connected to the Shiprocket account (GET /channels).
		 *
		 * @return array|WP_Error List of array( 'id', 'name', 'base', 'status' ).
		 */
		public function get_channels() {
			$res = $this->request( 'GET', 'channels' );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$rows = ( isset( $res['json']['data'] ) && is_array( $res['json']['data'] ) ) ? $res['json']['data'] : array();
			$list = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || empty( $row['id'] ) ) {
					continue;
				}
				$base = '';
				if ( isset( $row['base_channel'] ) && is_array( $row['base_channel'] ) && isset( $row['base_channel']['name'] ) && is_scalar( $row['base_channel']['name'] ) ) {
					$base = (string) $row['base_channel']['name'];
				} elseif ( isset( $row['base_channel_code'] ) && is_scalar( $row['base_channel_code'] ) ) {
					$base = (string) $row['base_channel_code'];
				}
				$list[] = array(
					'id'     => (int) $row['id'],
					'name'   => isset( $row['name'] ) && is_scalar( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '',
					'base'   => sanitize_text_field( $base ),
					'status' => isset( $row['status'] ) && is_scalar( $row['status'] ) ? sanitize_text_field( (string) $row['status'] ) : '',
				);
			}
			return $list;
		}

		/**
		 * Raw Shiprocket search (GET /orders?search=...): everything Shiprocket returns, NOT filtered.
		 *
		 * @param string $ref        WooCommerce order number.
		 * @param int    $channel_id Shiprocket channel ID.
		 * @param string $from       Optional start date (Y-m-d).
		 * @param string $to         Optional end date (Y-m-d).
		 * @return array|WP_Error Order rows.
		 */
		public function search_orders( $ref, $channel_id, $from = '', $to = '' ) {
			$query = array(
				'search'     => (string) $ref,
				'channel_id' => (int) $channel_id,
				'per_page'   => 50,
				'page'       => 1,
			);
			if ( '' !== $from && '' !== $to ) {
				$query['from'] = $from;
				$query['to']   = $to;
			}
			$res = $this->request( 'GET', 'orders', $query );
			if ( is_wp_error( $res ) ) {
				$data = $res->get_error_data();
				if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
					return array(); // "Nothing found" answered as 404.
				}
				return $res;
			}
			$rows = ( isset( $res['json']['data'] ) && is_array( $res['json']['data'] ) ) ? $res['json']['data'] : array();
			return array_values( array_filter( $rows, 'is_array' ) );
		}

		/**
		 * Shiprocket orders of ONE channel whose channel order id is exactly $ref.
		 * Shiprocket's search also matches partly (1052 finds 10521) and AWB numbers, so the result is filtered here.
		 *
		 * @param string $ref        WooCommerce order number.
		 * @param int    $channel_id Shiprocket channel ID.
		 * @param string $from       Optional start date (Y-m-d).
		 * @param string $to         Optional end date (Y-m-d).
		 * @return array|WP_Error Matching Shiprocket order rows.
		 */
		public function find_orders( $ref, $channel_id, $from = '', $to = '' ) {
			$rows = $this->search_orders( $ref, $channel_id, $from, $to );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$want = self::normalise_ref( $ref );
			$out  = array();
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || empty( $row['id'] ) ) {
					continue;
				}
				$row_ref     = isset( $row['channel_order_id'] ) && is_scalar( $row['channel_order_id'] ) ? $row['channel_order_id'] : '';
				$row_channel = isset( $row['channel_id'] ) && is_scalar( $row['channel_id'] ) ? (int) $row['channel_id'] : 0;
				if ( '' === $want || self::normalise_ref( $row_ref ) !== $want || (int) $channel_id !== $row_channel ) {
					continue;
				}
				$out[ (int) $row['id'] ] = $row; // Keyed by Shiprocket order id, so a row never appears twice.
			}
			return array_values( $out );
		}

		/**
		 * "#1052 " and "1052" are the same order number.
		 *
		 * @param string $ref Order number.
		 * @return string
		 */
		public static function normalise_ref( $ref ) {
			return strtolower( ltrim( trim( (string) $ref ), '#' ) );
		}

		/**
		 * Cancel Shiprocket orders (POST /orders/cancel with the Shiprocket order ids).
		 *
		 * @param array $ids Shiprocket order ids.
		 * @return true|WP_Error
		 */
		public function cancel_orders( array $ids ) {
			$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
			if ( ! $ids ) {
				return true;
			}
			$res = $this->request( 'POST', 'orders/cancel', array(), array( 'ids' => $ids ) );
			return is_wp_error( $res ) ? $res : true;
		}

		/**
		 * Current status of one Shiprocket order (GET /orders/show/{id}), e.g. "CANCELED".
		 *
		 * @param int $shiprocket_order_id Shiprocket order id.
		 * @return string|WP_Error
		 */
		public function get_order_status( $shiprocket_order_id ) {
			$res = $this->request( 'GET', 'orders/show/' . (int) $shiprocket_order_id );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return ( isset( $res['json']['data']['status'] ) && is_scalar( $res['json']['data']['status'] ) ) ? strtoupper( trim( (string) $res['json']['data']['status'] ) ) : '';
		}
	}

	/**
	 * The plugin: WooCommerce hooks, the background job and the settings page.
	 */
	final class Mnjsx_OCS_Plugin {

		const OPTION       = 'mnjsx_ocs_settings';
		const HOOK         = 'mnjsx_ocs_process_order';
		const GROUP        = 'manojsprinix-order-cancel-sync';
		const LOG_SOURCE   = 'manojsprinix-order-cancel-sync';
		const PAGE         = 'manojsprinix-order-cancel-sync';
		const ACTION_ID    = 'mnjsx_ocs_cancel_in_shiprocket';
		const POST_ACTION  = 'mnjsx_ocs_save_settings';
		const NONCE        = 'mnjsx_ocs_settings';
		const DISMISS      = 'mnjsx_ocs_dismiss_notice';
		const MAX_ATTEMPTS = 5;

		/**
		 * Shiprocket statuses meaning the courier already has the parcel (or is on the way to collect it).
		 * Those orders are NOT cancelled automatically: someone must decide (cancel / RTO) in Shiprocket.
		 * Matched as parts of the status text, e.g. "RTO" also matches "RTO INITIATED".
		 *
		 * @var string[]
		 */
		private static $past_pickup = array(
			'OUT FOR PICKUP',
			'PICKED UP',
			'SHIPPED',
			'IN TRANSIT',
			'IN FLIGHT',
			'REACHED',
			'OUT FOR DELIVERY',
			'DELIVERED',
			'RTO',
			'RETURN',
			'LOST',
			'DAMAGED',
			'DESTROYED',
			'DISPOSED',
			'MISROUTED',
			'CUSTOMS',
			'FULFILLED',
			'CONTACT CUSTOMER CARE',
		);

		/* ------------------------------------------------------------------ */
		/* Start-up                                                            */
		/* ------------------------------------------------------------------ */

		/** Registers the start-up hooks. */
		public static function boot() {
			add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
			add_action( 'plugins_loaded', array( __CLASS__, 'init' ), 20 );
			register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate' ) );
		}

		/** Works with WooCommerce's newer order storage (HPOS) as well as the classic one. */
		public static function declare_compatibility() {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}

		/** Hooks into WooCommerce, or only shows a notice when WooCommerce is not active. */
		public static function init() {
			if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_order' ) ) {
				add_action( 'admin_notices', array( __CLASS__, 'notice_no_woocommerce' ) );
				return;
			}
			add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
			add_action( self::HOOK, array( __CLASS__, 'process_order' ), 10, 1 );
			add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
			add_action( 'woocommerce_order_action_' . self::ACTION_ID, array( __CLASS__, 'order_action_run' ) );

			if ( is_admin() ) {
				add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 60 );
				add_action( 'admin_post_' . self::POST_ACTION, array( __CLASS__, 'handle_settings_post' ) );
				add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'handle_dismiss_notice' ) );
				add_action( 'admin_notices', array( __CLASS__, 'notice_not_set_up' ) );
				add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
			}
		}

		/** Deactivating removes the queued jobs (settings stay; they are removed only when the plugin is deleted). */
		public static function deactivate() {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK );
			}
			wp_unschedule_hook( self::HOOK );
		}

		/* ------------------------------------------------------------------ */
		/* Settings                                                            */
		/* ------------------------------------------------------------------ */

		/** Default settings. */
		public static function defaults() {
			return array(
				'enabled'      => 0,
				'email'        => '',
				'password'     => '',
				'channel_id'   => 0,
				'channel_name' => '',
				'channels'     => array(),
			);
		}

		/** Settings exactly as saved in the database. */
		public static function stored_settings() {
			$saved = get_option( self::OPTION, array() );
			return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}

		/** Settings in use. MNJSX_OCS_API_EMAIL / MNJSX_OCS_API_PASSWORD in wp-config.php win over the saved values. */
		public static function settings() {
			return self::with_constants( self::stored_settings() );
		}

		/**
		 * Applies the optional wp-config.php constants.
		 *
		 * @param array $s Settings.
		 * @return array
		 */
		private static function with_constants( array $s ) {
			if ( defined( 'MNJSX_OCS_API_EMAIL' ) ) {
				$s['email'] = (string) constant( 'MNJSX_OCS_API_EMAIL' );
			}
			if ( defined( 'MNJSX_OCS_API_PASSWORD' ) ) {
				$s['password'] = (string) constant( 'MNJSX_OCS_API_PASSWORD' );
			}
			return $s;
		}

		/**
		 * True when the API user and the channel are set.
		 *
		 * @param array $s Settings.
		 * @return bool
		 */
		public static function is_configured( array $s ) {
			return '' !== (string) $s['email'] && '' !== (string) $s['password'] && (int) $s['channel_id'] > 0;
		}

		/**
		 * API client for these settings.
		 *
		 * @param array $s Settings.
		 * @return Mnjsx_OCS_Shiprocket_API
		 */
		private static function api( array $s ) {
			return new Mnjsx_OCS_Shiprocket_API( $s['email'], $s['password'] );
		}

		/** URL of the settings screen. */
		public static function settings_url() {
			return admin_url( 'admin.php?page=' . self::PAGE );
		}

		/* ------------------------------------------------------------------ */
		/* WooCommerce side                                                    */
		/* ------------------------------------------------------------------ */

		/**
		 * An order became "Cancelled": queue the Shiprocket cancel. Nothing slow happens here.
		 *
		 * @param int           $order_id Order ID.
		 * @param string        $from     Old status.
		 * @param string        $to       New status.
		 * @param WC_Order|null $order    Order.
		 */
		public static function on_status_changed( $order_id, $from, $to, $order = null ) {
			if ( 'cancelled' !== $to && 'cancelled' !== $from ) {
				return;
			}
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order_id );
			}
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			if ( 'cancelled' === $from ) {
				self::on_reopened( $order, $to );
				return;
			}
			$s = self::stored_settings();
			if ( empty( $s['enabled'] ) || 'done' === $order->get_meta( '_mnjsx_ocs_state' ) ) {
				return;
			}
			$order->update_meta_data( '_mnjsx_ocs_state', 'queued' );
			$order->update_meta_data( '_mnjsx_ocs_attempts', 0 );
			$order->delete_meta_data( '_mnjsx_ocs_verify_ids' );
			$order->delete_meta_data( '_mnjsx_ocs_verify_round' );
			// An order cancelled straight from "Pending payment" / "Failed" was never paid, so normally it never reached
			// Shiprocket: it is looked up once, without the later re-checks and without a "not found" note.
			$order->update_meta_data( '_mnjsx_ocs_unpaid', in_array( $from, array( 'pending', 'failed', 'checkout-draft' ), true ) ? 'yes' : 'no' );
			$order->save_meta_data();
			self::schedule( $order->get_id(), 10 );
		}

		/**
		 * A cancelled order was changed back (e.g. to Processing). "Refunded" right after "Cancelled" is NOT a re-open:
		 * the queued job still runs. Otherwise the queued job is dropped, and if the order was already cancelled in
		 * Shiprocket the admin is warned, because changing it back here does not bring it back in Shiprocket.
		 *
		 * @param WC_Order $order Order.
		 * @param string   $to    New status.
		 */
		private static function on_reopened( WC_Order $order, $to ) {
			if ( in_array( $to, array( 'refunded', 'failed' ), true ) ) {
				return;
			}
			$state = (string) $order->get_meta( '_mnjsx_ocs_state' );
			if ( '' === $state ) {
				return;
			}
			if ( in_array( $state, array( 'done', 'verify_pending' ), true ) ) {
				$order->add_order_note( self::note_text( __( 'Careful: this order was already cancelled in Shiprocket. Changing it back here does NOT bring it back in Shiprocket. If you want to ship it, add it in Shiprocket again.', 'manojsprinix-order-cancel-sync-for-shiprocket' ) ) );
			}
			foreach ( array( '_mnjsx_ocs_state', '_mnjsx_ocs_attempts', '_mnjsx_ocs_unpaid', '_mnjsx_ocs_manual', '_mnjsx_ocs_verify_ids', '_mnjsx_ocs_verify_round' ) as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->save_meta_data();
			self::unschedule( $order->get_id() );
		}

		/**
		 * Remove every queued job of one order.
		 *
		 * @param int $order_id Order ID.
		 */
		private static function unschedule( $order_id ) {
			$args = array( (int) $order_id );
			if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
				as_unschedule_all_actions( self::HOOK, $args, self::GROUP );
			}
			wp_clear_scheduled_hook( self::HOOK, $args );
		}

		/**
		 * Queue (or re-queue) the background job for one order. Any older queued job for the same order is replaced.
		 *
		 * @param int $order_id      Order ID.
		 * @param int $delay_seconds Delay.
		 */
		public static function schedule( $order_id, $delay_seconds ) {
			$args = array( (int) $order_id );
			$when = time() + max( 1, (int) $delay_seconds );
			if ( function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' ) ) {
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( self::HOOK, $args, self::GROUP );
				}
				as_schedule_single_action( $when, self::HOOK, $args, self::GROUP );
				return;
			}
			wp_clear_scheduled_hook( self::HOOK, $args );
			wp_schedule_single_event( $when, self::HOOK, $args );
		}

		/**
		 * The background job.
		 *
		 * @param int $order_id Order ID.
		 */
		public static function process_order( $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$s      = self::settings();
			$manual = 'yes' === $order->get_meta( '_mnjsx_ocs_manual' );
			if ( empty( $s['enabled'] ) && ! $manual ) {
				return;
			}
			// "Refunded" counts too: an order cancelled and then refunded before this job ran must still be cancelled.
			if ( ! $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
				self::set_state( $order, 'skipped' );
				self::log( sprintf( 'Order %s is not cancelled any more - nothing done.', $order->get_order_number() ) );
				return;
			}
			if ( '' !== (string) $order->get_meta( '_mnjsx_ocs_verify_ids' ) && ! $manual && self::is_configured( $s ) ) {
				self::verify( $order, $s );
				return;
			}
			if ( 'done' === $order->get_meta( '_mnjsx_ocs_state' ) && ! $manual ) {
				return;
			}
			if ( ! self::is_configured( $s ) ) {
				self::finish( $order, 'not_set_up', self::note_text( __( 'NOT cancelled in Shiprocket because the plugin is not set up yet (WooCommerce > Shiprocket Cancel Sync). Please cancel this order in Shiprocket yourself.', 'manojsprinix-order-cancel-sync-for-shiprocket' ) ), 'warning' );
				return;
			}

			$lock = 'mnjsx_ocs_lock_' . $order->get_id();
			if ( get_transient( $lock ) ) {
				self::schedule( $order->get_id(), 2 * MINUTE_IN_SECONDS ); // Another run for this order is busy.
				return;
			}
			set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
			try {
				self::run( $order, $s );
			} finally {
				delete_transient( $lock );
			}
		}

		/**
		 * Finds the order in Shiprocket and cancels it when that is still allowed.
		 *
		 * @param WC_Order $order Order.
		 * @param array    $s     Settings.
		 */
		private static function run( WC_Order $order, array $s ) {
			$attempt = (int) $order->get_meta( '_mnjsx_ocs_attempts' ) + 1;
			$order->update_meta_data( '_mnjsx_ocs_attempts', $attempt );
			$order->save_meta_data();

			if ( $attempt > self::MAX_ATTEMPTS + 3 ) {
				$tries = $attempt - 1;
				self::finish(
					$order,
					'failed',
					self::note_text(
						sprintf(
							/* translators: %d: number of tries */
							_n(
								'Gave up after %d try. Please cancel this order in Shiprocket yourself, or try again with Order actions > "Cancel this order in Shiprocket".',
								'Gave up after %d tries. Please cancel this order in Shiprocket yourself, or try again with Order actions > "Cancel this order in Shiprocket".',
								$tries,
								'manojsprinix-order-cancel-sync-for-shiprocket'
							),
							$tries
						)
					),
					'error'
				);
				return;
			}
			if ( function_exists( 'wc_set_time_limit' ) ) {
				wc_set_time_limit( 180 );
			}
			// Safety net: if the server stops this run half-way (time limit, crash), this job picks the order up again.
			// Every normal ending below replaces or removes it.
			self::schedule( $order->get_id(), 30 * MINUTE_IN_SECONDS );

			$api     = self::api( $s );
			$created = $order->get_date_created();
			$matches = self::lookup( $api, self::order_refs( $order ), (int) $s['channel_id'], $created ? $created->getTimestamp() : 0 );
			if ( is_wp_error( $matches ) ) {
				self::handle_error( $order, $matches, $attempt );
				return;
			}
			if ( ! $matches ) {
				self::handle_not_found( $order, $attempt );
				return;
			}

			$to_cancel = array();
			$already   = array();
			$moved     = array();
			foreach ( $matches as $row ) {
				$sr_id  = (int) $row['id'];
				$status = ( isset( $row['status'] ) && is_scalar( $row['status'] ) ) ? strtoupper( trim( (string) $row['status'] ) ) : '';
				$label  = '#' . $sr_id . ( '' !== $status ? ' (' . $status . ')' : '' );
				if ( false !== strpos( $status, 'CANCEL' ) ) {
					$already[] = $label;
				} elseif ( self::is_past_pickup( $status ) ) {
					$moved[] = $label;
				} else {
					$to_cancel[ $sr_id ] = $label;
				}
			}

			$lines    = array();
			$accepted = array();
			if ( $to_cancel ) {
				$result = $api->cancel_orders( array_keys( $to_cancel ) );
				if ( is_wp_error( $result ) ) {
					self::handle_error( $order, $result, $attempt );
					return;
				}
				$cancelled = array();
				foreach ( array_keys( $to_cancel ) as $sr_id ) {
					$now = $api->get_order_status( $sr_id );
					if ( is_string( $now ) && false !== strpos( $now, 'CANCEL' ) ) {
						$cancelled[] = '#' . $sr_id;
					} elseif ( is_string( $now ) && '' !== $now ) {
						$accepted[ $sr_id ] = sprintf(
							/* translators: 1: Shiprocket order number like "#12345", 2: Shiprocket status like "NEW" */
							__( '%1$s (status right now: %2$s)', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
							'#' . $sr_id,
							$now
						);
					} else {
						$accepted[ $sr_id ] = '#' . $sr_id;
					}
				}
				if ( $cancelled ) {
					$lines[] = sprintf(
						/* translators: %s: Shiprocket order number(s) like "#12345" */
						__( 'Cancelled in Shiprocket: order %s.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						implode( ', ', $cancelled )
					);
				}
				if ( $accepted ) {
					$lines[] = sprintf(
						/* translators: %s: Shiprocket order number(s) like "#12345" */
						__( 'Shiprocket accepted the cancel request for order %s. It will be checked again in 10 minutes.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						implode( ', ', $accepted )
					);
				}
			}
			if ( $already ) {
				$lines[] = sprintf(
					/* translators: %s: Shiprocket order number(s) like "#12345 (CANCELED)" */
					__( 'Already cancelled in Shiprocket: order %s.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
					implode( ', ', $already )
				);
			}
			if ( $moved ) {
				$lines[] = sprintf(
					/* translators: %s: Shiprocket order number(s) like "#12345 (IN TRANSIT)" */
					__( 'NOT cancelled automatically, because the courier already has this shipment (or is on the way to pick it up): Shiprocket order %s. Please handle it in Shiprocket yourself (cancel / RTO).', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
					implode( ', ', $moved )
				);
			}
			$verify = array_keys( $accepted );
			if ( $moved ) {
				$state = 'needs_attention';
			} else {
				$state = $verify ? 'verify_pending' : 'done';
			}
			self::finish( $order, $state, self::note_text( implode( ' ', $lines ) ), $moved ? 'warning' : 'info' );
			if ( $verify ) {
				$order->update_meta_data( '_mnjsx_ocs_verify_ids', implode( ',', $verify ) );
				$order->update_meta_data( '_mnjsx_ocs_verify_round', 0 );
				$order->save_meta_data();
				self::schedule( $order->get_id(), 10 * MINUTE_IN_SECONDS );
			}
		}

		/**
		 * Follow-up check for cancels Shiprocket accepted but did not show as cancelled yet: looks again after 10, 30 and
		 * 30 more minutes, then either confirms it in a note or asks the admin to check.
		 *
		 * @param WC_Order $order Order.
		 * @param array    $s     Settings.
		 */
		private static function verify( WC_Order $order, array $s ) {
			$ids       = array_filter( array_map( 'intval', explode( ',', (string) $order->get_meta( '_mnjsx_ocs_verify_ids' ) ) ) );
			$round     = (int) $order->get_meta( '_mnjsx_ocs_verify_round' ) + 1;
			$api       = self::api( $s );
			$confirmed = array();
			$still     = array();
			foreach ( $ids as $sr_id ) {
				$now = $api->get_order_status( $sr_id );
				if ( is_string( $now ) && false !== strpos( $now, 'CANCEL' ) ) {
					$confirmed[] = '#' . $sr_id;
				} elseif ( is_string( $now ) && '' !== $now ) {
					$still[ $sr_id ] = '#' . $sr_id . ' (' . $now . ')';
				} else {
					$still[ $sr_id ] = '#' . $sr_id . ' (' . __( 'status not available', 'manojsprinix-order-cancel-sync-for-shiprocket' ) . ')';
				}
			}
			if ( $confirmed ) {
				$order->add_order_note(
					self::note_text(
						sprintf(
							/* translators: %s: Shiprocket order number(s) like "#12345" */
							__( 'Confirmed - cancelled in Shiprocket: order %s.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
							implode( ', ', $confirmed )
						)
					)
				);
			}
			if ( $still && $round < 3 ) {
				$order->update_meta_data( '_mnjsx_ocs_verify_ids', implode( ',', array_keys( $still ) ) );
				$order->update_meta_data( '_mnjsx_ocs_verify_round', $round );
				$order->save_meta_data();
				self::schedule( $order->get_id(), 30 * MINUTE_IN_SECONDS );
				return;
			}
			$order->delete_meta_data( '_mnjsx_ocs_verify_ids' );
			$order->delete_meta_data( '_mnjsx_ocs_verify_round' );
			if ( $still ) {
				self::finish(
					$order,
					'needs_attention',
					self::note_text(
						sprintf(
							/* translators: %s: Shiprocket order number(s) like "#12345 (NEW)" */
							__( 'Shiprocket still does NOT show order %s as cancelled. Please check it in Shiprocket and cancel it there yourself if needed.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
							implode( ', ', $still )
						)
					),
					'warning'
				);
				return;
			}
			self::finish( $order, 'needs_attention' === $order->get_meta( '_mnjsx_ocs_state' ) ? 'needs_attention' : 'done', '' );
		}

		/**
		 * The WooCommerce order number and order id (usually the same). Shiprocket stores one of them as the channel order id.
		 *
		 * @param WC_Order $order Order.
		 * @return string[]
		 */
		private static function order_refs( WC_Order $order ) {
			$refs = array( (string) $order->get_order_number(), (string) $order->get_id() );
			return array_values( array_unique( array_filter( $refs, 'strlen' ) ) );
		}

		/**
		 * Find the Shiprocket order(s) for these order references in one channel. If the normal search finds nothing it
		 * searches again with an explicit date range, in case Shiprocket only searches recent orders by default.
		 *
		 * @param Mnjsx_OCS_Shiprocket_API $api        API client.
		 * @param string[]                 $refs       Order references.
		 * @param int                      $channel_id Shiprocket channel ID.
		 * @param int                      $created_ts Order creation time (0 = unknown).
		 * @return array|WP_Error
		 */
		public static function lookup( Mnjsx_OCS_Shiprocket_API $api, array $refs, $channel_id, $created_ts = 0 ) {
			foreach ( $refs as $ref ) {
				$found = $api->find_orders( $ref, $channel_id );
				if ( is_wp_error( $found ) || $found ) {
					return $found;
				}
			}
			$from = gmdate( 'Y-m-d', $created_ts ? $created_ts - 2 * DAY_IN_SECONDS : time() - 90 * DAY_IN_SECONDS );
			$to   = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
			foreach ( $refs as $ref ) {
				$found = $api->find_orders( $ref, $channel_id, $from, $to );
				if ( is_wp_error( $found ) ) {
					self::log( 'Search with date range failed (' . $found->get_error_message() . ').', 'warning' );
					return array();
				}
				if ( $found ) {
					return $found;
				}
			}
			return array();
		}

		/**
		 * True when the courier already has the parcel (or is on the way to collect it).
		 *
		 * @param string $status Shiprocket status, upper case.
		 * @return bool
		 */
		private static function is_past_pickup( $status ) {
			foreach ( self::$past_pickup as $word ) {
				if ( false !== strpos( $status, $word ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Not in Shiprocket (yet). Look again after 20 and 60 minutes, in case Shiprocket had not imported it yet.
		 *
		 * @param WC_Order $order   Order.
		 * @param int      $attempt Attempt number.
		 */
		private static function handle_not_found( WC_Order $order, $attempt ) {
			if ( 'yes' === $order->get_meta( '_mnjsx_ocs_unpaid' ) ) {
				self::finish( $order, 'not_found', '' ); // Never paid, so it was never sent to Shiprocket: no note needed.
				return;
			}
			if ( $attempt < 3 ) {
				$delay = ( 1 === $attempt ) ? 20 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS;
				self::log( sprintf( 'Order %s not found in Shiprocket yet, looking again in %d minutes.', $order->get_order_number(), $delay / MINUTE_IN_SECONDS ) );
				self::schedule( $order->get_id(), $delay );
				return;
			}
			self::finish( $order, 'not_found', self::note_text( __( 'This order was not found in your Shiprocket channel, so there was nothing to cancel there (it was probably never sent to Shiprocket).', 'manojsprinix-order-cancel-sync-for-shiprocket' ) ) );
		}

		/**
		 * Network / server problems are retried after 5, 15, 60 and 180 minutes; anything else is reported at once.
		 *
		 * @param WC_Order $order   Order.
		 * @param WP_Error $error   Error.
		 * @param int      $attempt Attempt number.
		 */
		private static function handle_error( WC_Order $order, WP_Error $error, $attempt ) {
			$data      = $error->get_error_data();
			$status    = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;
			$temporary = ( 0 === $status || 429 === $status || $status >= 500 );

			if ( $temporary && $attempt < self::MAX_ATTEMPTS ) {
				$delays  = array(
					1 => 5,
					2 => 15,
					3 => 60,
					4 => 180,
				);
				$minutes = isset( $delays[ $attempt ] ) ? $delays[ $attempt ] : 180;
				self::log( sprintf( 'Order %s: temporary problem (%s), trying again in %d minutes.', $order->get_order_number(), $error->get_error_message(), $minutes ), 'warning' );
				self::schedule( $order->get_id(), $minutes * MINUTE_IN_SECONDS );
				return;
			}

			$text = sprintf(
				/* translators: %s: the reason, e.g. "HTTP 400: Order cannot be cancelled at this stage" */
				__( 'Could NOT cancel this order in Shiprocket (%s).', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				$error->get_error_message()
			);
			if ( 'mnjsx_ocs_auth' === $error->get_error_code() ) {
				$text .= ' ' . __( 'Check the API user email and password in WooCommerce > Shiprocket Cancel Sync.', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			}
			$text .= ' ' . __( 'Please cancel it in Shiprocket yourself, or try again with Order actions > "Cancel this order in Shiprocket".', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			self::finish( $order, 'failed', self::note_text( $text ), 'error' );
		}

		/**
		 * Saves the state of an order.
		 *
		 * @param WC_Order $order Order.
		 * @param string   $state State.
		 */
		private static function set_state( WC_Order $order, $state ) {
			$order->update_meta_data( '_mnjsx_ocs_state', $state );
			$order->delete_meta_data( '_mnjsx_ocs_manual' );
			$order->save_meta_data();
		}

		/**
		 * Final result: save the state, remove the safety-net job, add a private order note and write the log.
		 *
		 * @param WC_Order $order Order.
		 * @param string   $state State.
		 * @param string   $note  Order note ('' for none).
		 * @param string   $level Log level.
		 */
		private static function finish( WC_Order $order, $state, $note, $level = 'info' ) {
			$order->update_meta_data( '_mnjsx_ocs_updated', time() );
			self::set_state( $order, $state );
			self::unschedule( $order->get_id() );
			if ( '' !== $note ) {
				$order->add_order_note( $note );
			}
			self::log( sprintf( 'Order %s: %s. %s', $order->get_order_number(), $state, $note ), $level );
		}

		/**
		 * Every order note of this plugin starts with the same label, so it is easy to spot.
		 *
		 * @param string $text Note text.
		 * @return string
		 */
		private static function note_text( $text ) {
			/* translators: %s: what happened, e.g. "Cancelled in Shiprocket: order #12345." */
			return sprintf( __( 'Shiprocket Cancel Sync: %s', 'manojsprinix-order-cancel-sync-for-shiprocket' ), $text );
		}

		/**
		 * Writes to WooCommerce > Status > Logs.
		 *
		 * @param string $message Message.
		 * @param string $level   Log level.
		 */
		public static function log( $message, $level = 'info' ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->log( $level, $message, array( 'source' => self::LOG_SOURCE ) );
			}
		}

		/**
		 * Order actions box: "Cancel this order in Shiprocket" on cancelled / refunded orders (also to retry after a failure).
		 *
		 * @param array         $actions Order actions.
		 * @param WC_Order|null $order   Order.
		 * @return array
		 */
		public static function order_actions( $actions, $order = null ) {
			if ( ! $order instanceof WC_Order && isset( $GLOBALS['theorder'] ) ) {
				$order = $GLOBALS['theorder'];
			}
			if ( $order instanceof WC_Order && $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
				$actions[ self::ACTION_ID ] = __( 'Cancel this order in Shiprocket', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			}
			return $actions;
		}

		/**
		 * Runs the order action: queues the job right away, even when automatic cancelling is switched off.
		 *
		 * @param WC_Order $order Order.
		 */
		public static function order_action_run( $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$order->update_meta_data( '_mnjsx_ocs_state', 'queued' );
			$order->update_meta_data( '_mnjsx_ocs_attempts', 0 );
			$order->update_meta_data( '_mnjsx_ocs_unpaid', 'no' );
			$order->update_meta_data( '_mnjsx_ocs_manual', 'yes' );
			$order->delete_meta_data( '_mnjsx_ocs_verify_ids' );
			$order->delete_meta_data( '_mnjsx_ocs_verify_round' );
			$order->save_meta_data();
			$order->add_order_note( self::note_text( __( 'Queued. The result will appear here as a note in a minute or two.', 'manojsprinix-order-cancel-sync-for-shiprocket' ) ) );
			self::schedule( $order->get_id(), 5 );
		}

		/* ------------------------------------------------------------------ */
		/* Admin screens                                                       */
		/* ------------------------------------------------------------------ */

		/** Adds WooCommerce > Shiprocket Cancel Sync. */
		public static function admin_menu() {
			add_submenu_page(
				'woocommerce',
				__( 'Shiprocket Cancel Sync', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				__( 'Shiprocket Cancel Sync', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				'manage_woocommerce',
				self::PAGE,
				array( __CLASS__, 'render_settings' )
			);
		}

		/**
		 * "Settings" link on the Plugins screen.
		 *
		 * @param array $links Links.
		 * @return array
		 */
		public static function action_links( $links ) {
			array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'manojsprinix-order-cancel-sync-for-shiprocket' ) . '</a>' );
			return $links;
		}

		/** True on the Plugins screen, the only screen where this plugin shows notices. */
		private static function on_plugins_screen() {
			if ( ! function_exists( 'get_current_screen' ) ) {
				return false;
			}
			$screen = get_current_screen();
			return $screen && 'plugins' === $screen->id;
		}

		/** Shown on the Plugins screen only, while WooCommerce is not active. It goes away by itself once it is. */
		public static function notice_no_woocommerce() {
			if ( ! current_user_can( 'activate_plugins' ) || ! self::on_plugins_screen() ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Manojsprinix Order Cancel Sync for Shiprocket needs WooCommerce. Please install and activate WooCommerce.', 'manojsprinix-order-cancel-sync-for-shiprocket' )
			);
		}

		/**
		 * Setup reminder, on the Plugins screen only. It goes away by itself once the plugin is set up and switched on,
		 * and each user can dismiss it for good.
		 */
		public static function notice_not_set_up() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! self::on_plugins_screen() ) {
				return;
			}
			if ( get_user_meta( get_current_user_id(), self::DISMISS, true ) ) {
				return;
			}
			$s = self::settings();
			if ( self::is_configured( $s ) && ! empty( $s['enabled'] ) ) {
				return;
			}
			if ( self::is_configured( $s ) ) {
				$reason = __( 'it is switched off.', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			} else {
				$reason = __( 'connect your Shiprocket API user and choose your WooCommerce channel.', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			}
			$dismiss_url = add_query_arg(
				array(
					'action'   => self::DISMISS,
					'_wpnonce' => wp_create_nonce( self::DISMISS ),
				),
				admin_url( 'admin-post.php' )
			);
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a> | <a href="%5$s">%6$s</a></p></div>',
				esc_html__( 'Shiprocket Cancel Sync is not working yet:', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				esc_html( $reason ),
				esc_url( self::settings_url() ),
				esc_html__( 'Set it up', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				esc_url( $dismiss_url ),
				esc_html__( 'Dismiss', 'manojsprinix-order-cancel-sync-for-shiprocket' )
			);
		}

		/** "Dismiss" link of the setup reminder: hides it for the current user for good (admin-post.php). */
		public static function handle_dismiss_notice() {
			check_admin_referer( self::DISMISS );
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You are not allowed to do this.', 'manojsprinix-order-cancel-sync-for-shiprocket' ), '', array( 'response' => 403 ) );
			}
			update_user_meta( get_current_user_id(), self::DISMISS, 1 );
			wp_safe_redirect( admin_url( 'plugins.php' ) );
			exit;
		}

		/** Saves the settings form, connects to Shiprocket, or runs the read-only order check (admin-post.php). */
		public static function handle_settings_post() {
			check_admin_referer( self::NONCE );
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You are not allowed to change these settings.', 'manojsprinix-order-cancel-sync-for-shiprocket' ), '', array( 'response' => 403 ) );
			}

			$fields = array(
				'do'       => isset( $_POST['mnjsx_ocs_do'] ) ? sanitize_key( wp_unslash( $_POST['mnjsx_ocs_do'] ) ) : '',
				'lookup'   => isset( $_POST['mnjsx_ocs_lookup'] ) ? sanitize_text_field( wp_unslash( $_POST['mnjsx_ocs_lookup'] ) ) : '',
				'email'    => isset( $_POST['mnjsx_ocs_email'] ) ? sanitize_email( wp_unslash( $_POST['mnjsx_ocs_email'] ) ) : null,
				'password' => isset( $_POST['mnjsx_ocs_password'] ) ? sanitize_text_field( wp_unslash( $_POST['mnjsx_ocs_password'] ) ) : '',
				'channel'  => isset( $_POST['mnjsx_ocs_channel'] ) ? absint( wp_unslash( $_POST['mnjsx_ocs_channel'] ) ) : null,
				'enabled'  => ! empty( $_POST['mnjsx_ocs_enabled'] ),
			);
			// sanitize_text_field() changes a few rare passwords (with "<", "%" plus two hex digits, or spaces at either end).
			// Saving a changed password would make every later Shiprocket login fail, so the admin is told at once instead.
			$fields['password_changed'] = isset( $_POST['mnjsx_ocs_password'] ) && wp_slash( $fields['password'] ) !== $_POST['mnjsx_ocs_password'];

			$message = self::apply_settings_post( $fields );
			set_transient( 'mnjsx_ocs_msg_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
			wp_safe_redirect( self::settings_url() );
			exit;
		}

		/**
		 * The work behind the settings form (separate from the request handling so it can be tested).
		 *
		 * @param array $fields Already sanitized form fields: do, lookup, email, password, password_changed, channel, enabled.
		 * @return array array( 'type' => 'success'|'error', 'text' => string )
		 */
		public static function apply_settings_post( array $fields ) {
			$f = array_merge(
				array(
					'do'               => '',
					'lookup'           => '',
					'email'            => null,
					'password'         => '',
					'password_changed' => false,
					'channel'          => null,
					'enabled'          => false,
				),
				$fields
			);

			if ( 'lookup' === $f['do'] ) {
				return self::lookup_for_admin( sanitize_text_field( (string) $f['lookup'] ) );
			}

			$s            = self::stored_settings();
			$s['enabled'] = empty( $f['enabled'] ) ? 0 : 1;
			if ( ! defined( 'MNJSX_OCS_API_EMAIL' ) && null !== $f['email'] ) {
				$s['email'] = sanitize_email( (string) $f['email'] );
			}
			$password_refused = false;
			if ( ! defined( 'MNJSX_OCS_API_PASSWORD' ) ) {
				if ( ! empty( $f['password_changed'] ) ) {
					$password_refused = true; // The saved password stays as it was.
				} elseif ( '' !== (string) $f['password'] ) {
					$s['password'] = (string) $f['password'];
				}
			}
			if ( null !== $f['channel'] ) {
				$s['channel_id'] = absint( $f['channel'] );
			}

			$message = array(
				'type' => 'success',
				'text' => __( 'Settings saved.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
			);
			if ( $password_refused ) {
				$message = array(
					'type' => 'error',
					'text' => __( 'The password was NOT saved: it contains characters WordPress cannot store safely (for example "<", a percent sign followed by two letters or digits, or a space at the start or end). Please give the API user a different password in Shiprocket and enter that one here.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				);
			} elseif ( 'connect' === $f['do'] ) {
				$message = self::connect( $s );
			}

			// Remember the chosen channel's name for the screen.
			$s['channel_name'] = '';
			$s['channels']     = self::valid_channels( $s['channels'] );
			foreach ( $s['channels'] as $channel ) {
				if ( (int) $channel['id'] === (int) $s['channel_id'] ) {
					$s['channel_name'] = $channel['name'] . ( '' !== $channel['base'] ? ' (' . $channel['base'] . ')' : '' );
				}
			}
			if ( $s['enabled'] && ! self::is_configured( self::with_constants( $s ) ) && 'success' === $message['type'] ) {
				$message['text'] .= ' ' . __( 'Note: the plugin will only start working once the API user is connected and a channel is chosen.', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			}
			update_option( self::OPTION, $s, false );
			return $message;
		}

		/**
		 * Logs in with the API user, loads the channel list and chooses the WooCommerce channel when there is only one.
		 *
		 * @param array $s Settings (changed in place).
		 * @return array Message.
		 */
		private static function connect( array &$s ) {
			$use = self::with_constants( $s );
			if ( '' === $use['email'] || '' === $use['password'] ) {
				return array(
					'type' => 'error',
					'text' => __( 'Enter the API user email and password first.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				);
			}
			$api   = self::api( $use );
			$token = $api->get_token( true );
			$list  = is_wp_error( $token ) ? $token : $api->get_channels();
			if ( is_wp_error( $list ) ) {
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %s: the reason */
						__( 'Could not connect to Shiprocket: %s', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						$list->get_error_message()
					),
				);
			}
			$s['channels'] = $list;
			$woo           = array_values(
				array_filter(
					$list,
					function ( $channel ) {
						return false !== stripos( $channel['base'] . ' ' . $channel['name'], 'woo' );
					}
				)
			);
			if ( empty( $s['channel_id'] ) && 1 === count( $woo ) ) {
				$s['channel_id'] = (int) $woo[0]['id']; // The only WooCommerce channel: choose it.
			}
			$text = sprintf(
				/* translators: %d: number of Shiprocket channels */
				_n( 'Connected to Shiprocket. %d channel found.', 'Connected to Shiprocket. %d channels found.', count( $list ), 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				count( $list )
			);
			if ( empty( $s['channel_id'] ) ) {
				$text .= ' ' . __( 'Now choose your WooCommerce channel below and save.', 'manojsprinix-order-cancel-sync-for-shiprocket' );
			}
			return array(
				'type' => 'success',
				'text' => $text,
			);
		}

		/**
		 * The saved channel list, keeping only well-formed entries (so a damaged setting can never break the screen).
		 *
		 * @param mixed $channels Saved channels.
		 * @return array
		 */
		private static function valid_channels( $channels ) {
			$out = array();
			foreach ( (array) $channels as $channel ) {
				if ( is_array( $channel ) && isset( $channel['id'] ) && is_scalar( $channel['id'] ) && (int) $channel['id'] > 0 ) {
					$out[] = array(
						'id'     => (int) $channel['id'],
						'name'   => isset( $channel['name'] ) && is_scalar( $channel['name'] ) ? (string) $channel['name'] : '',
						'base'   => isset( $channel['base'] ) && is_scalar( $channel['base'] ) ? (string) $channel['base'] : '',
						'status' => isset( $channel['status'] ) && is_scalar( $channel['status'] ) ? (string) $channel['status'] : '',
					);
				}
			}
			return $out;
		}

		/**
		 * Read-only: shows what the plugin would find in Shiprocket for one WooCommerce order number. Cancels nothing.
		 *
		 * @param string $ref Order number typed by the admin.
		 * @return array Message.
		 */
		private static function lookup_for_admin( $ref ) {
			$s = self::settings();
			if ( '' === $ref ) {
				return array(
					'type' => 'error',
					'text' => __( 'Type a WooCommerce order number to check.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				);
			}
			if ( ! self::is_configured( $s ) ) {
				return array(
					'type' => 'error',
					'text' => __( 'Connect the API user and choose your channel first.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
				);
			}
			$refs       = array( $ref );
			$created_ts = 0;
			$order      = preg_match( '/^\d+$/', $ref ) ? wc_get_order( (int) $ref ) : false;
			if ( $order instanceof WC_Order ) {
				$refs       = array_values( array_unique( array_merge( $refs, self::order_refs( $order ) ) ) );
				$created_ts = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			}
			$api   = self::api( $s );
			$found = self::lookup( $api, $refs, (int) $s['channel_id'], $created_ts );
			if ( is_wp_error( $found ) ) {
				return array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: %s: the reason */
						__( 'Shiprocket could not be checked: %s', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						$found->get_error_message()
					),
				);
			}
			if ( ! $found ) {
				$text = sprintf(
					/* translators: 1: order number, 2: Shiprocket channel name, 3: Shiprocket channel ID */
					__( 'Order %1$s was NOT found in the channel "%2$s" (ID %3$d). If this order is in Shiprocket, check that the right channel is chosen.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
					$ref,
					$s['channel_name'],
					(int) $s['channel_id']
				);
				// Show what Shiprocket's search did return, so a different number format can be spotted before going live.
				$near = $api->search_orders( $ref, (int) $s['channel_id'] );
				if ( ! is_wp_error( $near ) && $near ) {
					$list = array();
					foreach ( array_slice( $near, 0, 5 ) as $row ) {
						$list[] = sprintf(
							'"%1$s" (channel %2$s, Shiprocket #%3$s, %4$s)',
							isset( $row['channel_order_id'] ) && is_scalar( $row['channel_order_id'] ) ? (string) $row['channel_order_id'] : '?',
							isset( $row['channel_id'] ) && is_scalar( $row['channel_id'] ) ? (string) $row['channel_id'] : '?',
							isset( $row['id'] ) && is_scalar( $row['id'] ) ? (string) $row['id'] : '?',
							isset( $row['status'] ) && is_scalar( $row['status'] ) ? (string) $row['status'] : '?'
						);
					}
					$text .= ' ' . sprintf(
						/* translators: %s: list of Shiprocket orders */
						__( 'Shiprocket\'s search did return these orders, which do NOT match exactly (so they would never be cancelled): %s. If one of them IS this order, Shiprocket stores the order number differently - do not switch the plugin on until that is sorted out.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						implode( '; ', $list )
					);
				}
				return array(
					'type' => 'error',
					'text' => $text,
				);
			}
			$rows = array();
			foreach ( $found as $row ) {
				$rows[] = sprintf(
					/* translators: 1: Shiprocket order ID, 2: Shiprocket status */
					__( 'Shiprocket order #%1$d (status: %2$s)', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
					(int) $row['id'],
					isset( $row['status'] ) && is_scalar( $row['status'] ) ? (string) $row['status'] : '?'
				);
			}
			return array(
				'type' => 'success',
				'text' => sprintf(
					/* translators: 1: order number, 2: list of Shiprocket orders */
					__( 'Order %1$s found: %2$s. Nothing was changed.', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
					$ref,
					implode( ', ', $rows )
				),
			);
		}

		/** The settings screen (WooCommerce > Shiprocket Cancel Sync). */
		public static function render_settings() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}
			$s             = self::settings();
			$s['channels'] = self::valid_channels( $s['channels'] );
			$stored        = self::stored_settings();
			$message       = get_transient( 'mnjsx_ocs_msg_' . get_current_user_id() );
			if ( false !== $message ) {
				delete_transient( 'mnjsx_ocs_msg_' . get_current_user_id() );
			}
			$logs_url = admin_url( 'admin.php?page=wc-status&tab=logs&source=' . self::LOG_SOURCE );
			$post_url = admin_url( 'admin-post.php' );
			$strong   = array( 'strong' => array() );
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Manojsprinix Order Cancel Sync for Shiprocket', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></h1>
				<p><?php echo wp_kses( __( 'When an order is cancelled in WooCommerce, this plugin cancels the same order in Shiprocket. It works with the <strong>Shiprocket WooCommerce channel integration</strong>. Orders the courier has already picked up are not cancelled automatically: they get an order note instead.', 'manojsprinix-order-cancel-sync-for-shiprocket' ), $strong ); ?></p>

				<?php if ( is_array( $message ) && isset( $message['type'], $message['text'] ) ) : ?>
					<div class="notice notice-<?php echo esc_attr( 'error' === $message['type'] ? 'error' : 'success' ); ?>"><p><?php echo esc_html( $message['text'] ); ?></p></div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::POST_ACTION ); ?>">
					<?php wp_nonce_field( self::NONCE ); ?>

					<h2><?php esc_html_e( '1. Shiprocket API user', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></h2>
					<p class="description"><?php echo wp_kses( __( 'In Shiprocket open <strong>Settings > API > Configure > Create an API User</strong>. Use a different email from your main Shiprocket login. Copy that email and the password here.', 'manojsprinix-order-cancel-sync-for-shiprocket' ), $strong ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="mnjsx_ocs_email"><?php esc_html_e( 'API user email', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></label></th>
							<td>
								<?php if ( defined( 'MNJSX_OCS_API_EMAIL' ) ) : ?>
									<code><?php echo esc_html( $s['email'] ); ?></code> <span class="description"><?php esc_html_e( '(set in wp-config.php)', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></span>
								<?php else : ?>
									<input type="email" class="regular-text" id="mnjsx_ocs_email" name="mnjsx_ocs_email" value="<?php echo esc_attr( $stored['email'] ); ?>" autocomplete="off">
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="mnjsx_ocs_password"><?php esc_html_e( 'API user password', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></label></th>
							<td>
								<?php if ( defined( 'MNJSX_OCS_API_PASSWORD' ) ) : ?>
									<span class="description"><?php esc_html_e( 'Set in wp-config.php', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></span>
								<?php else : ?>
									<input type="password" class="regular-text" id="mnjsx_ocs_password" name="mnjsx_ocs_password" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $stored['password'] ? __( 'Saved - leave empty to keep it', 'manojsprinix-order-cancel-sync-for-shiprocket' ) : '' ); ?>">
								<?php endif; ?>
							</td>
						</tr>
					</table>
					<p><button type="submit" name="mnjsx_ocs_do" value="connect" class="button"><?php esc_html_e( 'Save and connect to Shiprocket', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></button></p>

					<h2><?php esc_html_e( '2. Your WooCommerce channel in Shiprocket', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></h2>
					<?php if ( ! empty( $s['channels'] ) ) : ?>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="mnjsx_ocs_channel"><?php esc_html_e( 'Channel', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></label></th>
								<td>
									<select id="mnjsx_ocs_channel" name="mnjsx_ocs_channel">
										<option value="0"><?php esc_html_e( '- Choose your WooCommerce channel -', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></option>
										<?php foreach ( $s['channels'] as $channel ) : ?>
											<option value="<?php echo esc_attr( (string) (int) $channel['id'] ); ?>" <?php selected( (int) $s['channel_id'], (int) $channel['id'] ); ?>>
												<?php echo esc_html( $channel['name'] . ( '' !== $channel['base'] ? ' - ' . $channel['base'] : '' ) . ' (ID ' . (int) $channel['id'] . ')' . ( '' !== $channel['status'] ? ' - ' . $channel['status'] : '' ) ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description"><?php esc_html_e( 'Only orders of this channel are ever cancelled, so an order with the same number in another channel is never touched.', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></p>
								</td>
							</tr>
						</table>
					<?php else : ?>
						<p class="description"><?php echo wp_kses( __( 'Click <strong>Save and connect to Shiprocket</strong> first; your Shiprocket channels will then appear here.', 'manojsprinix-order-cancel-sync-for-shiprocket' ), $strong ); ?></p>
					<?php endif; ?>

					<h2><?php esc_html_e( '3. Switch on', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto cancel', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></th>
							<td>
								<label><input type="checkbox" name="mnjsx_ocs_enabled" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> <?php esc_html_e( 'Cancel the order in Shiprocket when it is cancelled in WooCommerce', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></label>
							</td>
						</tr>
					</table>
					<p class="submit"><button type="submit" name="mnjsx_ocs_do" value="save" class="button button-primary"><?php esc_html_e( 'Save settings', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></button></p>
				</form>

				<hr>
				<h2><?php esc_html_e( 'Check an order (read-only)', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Type a WooCommerce order number to see whether the plugin finds it in Shiprocket. Nothing is cancelled or changed.', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></p>
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::POST_ACTION ); ?>">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="text" name="mnjsx_ocs_lookup" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. 1052', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?>">
					<button type="submit" name="mnjsx_ocs_do" value="lookup" class="button"><?php esc_html_e( 'Check', 'manojsprinix-order-cancel-sync-for-shiprocket' ); ?></button>
				</form>

				<p style="margin-top:24px">
					<?php
					printf(
						/* translators: 1: link to the WooCommerce logs, 2: log source name */
						esc_html__( 'Every result is also written to the order notes and to the %1$s (source: %2$s).', 'manojsprinix-order-cancel-sync-for-shiprocket' ),
						'<a href="' . esc_url( $logs_url ) . '">' . esc_html__( 'WooCommerce logs', 'manojsprinix-order-cancel-sync-for-shiprocket' ) . '</a>',
						'<code>' . esc_html( self::LOG_SOURCE ) . '</code>'
					);
					?>
				</p>
			</div>
			<?php
		}
	}

	Mnjsx_OCS_Plugin::boot();

endif;
