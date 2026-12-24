<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Chout_AIO_Block_IPs' ) ) {
	final class Chout_AIO_Block_IPs {
		const OPTION_CUSTOM_IPS    = 'chout_aio_custom_blocked_ips';
		const OPTION_USE_AIO_IPS   = 'chout_aio_use_aio_ips';
		const TRANSIENT_AIO_IPS    = 'chout_aio_github_blocked_ips';
		const AIO_IPS_URL          = 'https://raw.githubusercontent.com/ErrorMouse/chout-all-in-one/refs/heads/main/List-Block-IPs.txt'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
		const OPTION_BLOCK_HISTORY = 'chout_aio_block_history';
		const OPTION_MAX_HISTORY   = 'chout_aio_max_history_records';
		const MAX_HISTORY_RECORDS  = 1000;

		/**
		 * Official Cloudflare IPv4 proxy ranges (https://www.cloudflare.com/ips-v4).
		 */
		const CLOUDFLARE_IPV4_CIDRS = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
		);

		/**
		 * Official Cloudflare IPv6 proxy ranges (https://www.cloudflare.com/ips-v6).
		 */
		const CLOUDFLARE_IPV6_CIDRS = array(
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);

		public static function init() {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'wp_ajax_chout_aio_block_ips_action', array( __CLASS__, 'ajax_handler' ) );
			
			// Run after the parent plugin has loaded its text domain.
			add_action( 'init', array( __CLASS__, 'check_and_block_ip' ), 2 );
			
			// Register custom cron schedule: every 6 hours
			add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedules' ) );
			add_action( 'init', array( __CLASS__, 'setup_cron_schedules' ) );
			add_action( 'chout_aio_daily_ip_update', array( __CLASS__, 'force_fetch_aio_ips_cron' ) );
		}

		public static function setup_cron_schedules() {
			$use_aio = get_option( self::OPTION_USE_AIO_IPS, false );
			$next    = wp_next_scheduled( 'chout_aio_daily_ip_update' );

			if ( ! $use_aio ) {
				if ( $next ) {
					wp_clear_scheduled_hook( 'chout_aio_daily_ip_update' );
				}
				return;
			}

			if ( $next ) {
				$event = wp_get_scheduled_event( 'chout_aio_daily_ip_update' );
				if ( $event && isset( $event->schedule ) && $event->schedule !== 'sixhourly' ) {
					wp_clear_scheduled_hook( 'chout_aio_daily_ip_update' );
					wp_schedule_event( time(), 'sixhourly', 'chout_aio_daily_ip_update' );
				}
			} else {
				wp_schedule_event( time(), 'sixhourly', 'chout_aio_daily_ip_update' );
			}
		}

		public static function add_cron_schedules( $schedules ) {
			if ( ! isset( $schedules['sixhourly'] ) ) {
				$schedules['sixhourly'] = array(
					'interval' => 6 * HOUR_IN_SECONDS,
					'display'  => did_action( 'init' ) ? __( 'Every 6 Hours', 'chout-all-in-one' ) : 'Every 6 Hours',
				);
			}
			return $schedules;
		}

		public static function force_fetch_aio_ips_cron() {
			if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
				return;
			}
			self::fetch_aio_ips( true );
			self::update_blocklist_file();
		}

		public static function enqueue_assets( $hook_suffix ) {
			// Only enqueue on our specific settings page
			if ( strpos( $hook_suffix, 'chout-aio-block-ips' ) === false ) {
				return;
			}

			wp_enqueue_style( 'chout-aio-block-ips', plugin_dir_url( __FILE__ ) . 'block-ips.css', array(), Chout_AIO::VERSION, 'all' );
			wp_enqueue_script( 'chout-aio-block-ips-script', plugin_dir_url( __FILE__ ) . 'block-ips.js', array( 'jquery' ), Chout_AIO::VERSION, true );
			
			wp_localize_script(
				'chout-aio-block-ips-script',
				'choutAioBlockIps',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'chout_aio_block_ips_nonce' ),
					'texts'    => array(
						'confirm_delete'         => __( 'Are you sure you want to delete the selected IP(s)?', 'chout-all-in-one' ),
						'confirm_clear_history'  => __( 'Are you sure you want to clear all block history? This cannot be undone.', 'chout-all-in-one' ),
						'confirm_delete_history' => __( 'Are you sure you want to delete the selected history entries?', 'chout-all-in-one' ),
						'error'                  => __( 'An error occurred. Please try again.', 'chout-all-in-one' ),
						'empty_ip'               => __( 'Please enter an IP address.', 'chout-all-in-one' ),
						'empty_file'             => __( 'Please select a CSV file.', 'chout-all-in-one' ),
						'delete_label'           => __( 'Delete', 'chout-all-in-one' ),
						'clear_all'              => __( 'Clear All', 'chout-all-in-one' ),
						'show_user_agent'        => __( 'Show User Agent', 'chout-all-in-one' ),
						'url_label'              => __( 'URL:', 'chout-all-in-one' ),
						'user_agent_label'       => __( 'User Agent:', 'chout-all-in-one' ),
						'no_history'             => __( 'No block history yet.', 'chout-all-in-one' ),
						'no_matching_records'    => __( 'No matching records found.', 'chout-all-in-one' ),
						'no_export_data'         => __( 'No records available to export.', 'chout-all-in-one' ),
						/* translators: %d: number of exported records */
						'exported_csv'           => __( 'Exported %d record(s) to CSV.', 'chout-all-in-one' ),
						/* translators: %d: number of exported IP addresses */
						'exported_txt'           => __( 'Exported %d IP(s) to TXT.', 'chout-all-in-one' ),
						'csv_col_ip'             => __( 'Blocked IP', 'chout-all-in-one' ),
						'csv_col_date'           => __( 'Date & Time', 'chout-all-in-one' ),
						'csv_col_url'            => __( 'URL', 'chout-all-in-one' ),
						'csv_col_ua'             => __( 'User Agent', 'chout-all-in-one' ),
						'invalid_max_history'    => __( 'Please enter a valid number (0 or greater).', 'chout-all-in-one' ),
					),
				)
			);
		}

		// --- Ajax Handlers ---

		public static function ajax_handler() {
			check_ajax_referer( 'chout_aio_block_ips_nonce', 'nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized', 'chout-all-in-one' ) ) );
			}

			$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';

			switch ( $type ) {
				case 'save_aio_setting':
					$use_aio = isset( $_POST['use_aio'] ) ? filter_var( wp_unslash( $_POST['use_aio'] ), FILTER_VALIDATE_BOOLEAN ) : false;
					update_option( self::OPTION_USE_AIO_IPS, $use_aio, false );
					self::setup_cron_schedules();
					if ( $use_aio ) {
						self::fetch_aio_ips( true ); // force fetch
					}
					self::update_blocklist_file();
					wp_send_json_success( array( 'message' => __( 'Settings saved.', 'chout-all-in-one' ) ) );
					break;

				case 'add_ip':
					$ip   = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
					$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
					
					// Basic validation (allow partial like 206.189. or full IPv4/IPv6)
					$ip = trim( $ip );
					if ( empty( $ip ) ) {
						wp_send_json_error( array( 'message' => __( 'IP cannot be empty.', 'chout-all-in-one' ) ) );
					}

					if ( ! self::is_valid_ip_or_partial( $ip ) ) {
						wp_send_json_error( array( 'message' => __( 'Invalid IP format.', 'chout-all-in-one' ) ) );
					}

					$ip = self::format_ip_for_storage( $ip );

					$custom_ips = self::get_custom_ips();
					if ( isset( $custom_ips[ $ip ] ) ) {
						wp_send_json_error( array( 'message' => __( 'IP already exists.', 'chout-all-in-one' ) ) );
					}

					$custom_ips[ $ip ] = array(
						'date' => current_time( 'mysql' ),
						'note' => $note,
					);
					update_option( self::OPTION_CUSTOM_IPS, $custom_ips, false );
					self::update_blocklist_file();
					wp_send_json_success( array( 'message' => __( 'IP added successfully.', 'chout-all-in-one' ) ) );
					break;

				case 'delete_ips':
					$ips_to_delete = isset( $_POST['ips'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['ips'] ) ) : array();
					if ( empty( $ips_to_delete ) ) {
						wp_send_json_error( array( 'message' => __( 'No IPs selected.', 'chout-all-in-one' ) ) );
					}

					$custom_ips = self::get_custom_ips();
					$changed    = false;
					foreach ( $ips_to_delete as $ip ) {
						if ( isset( $custom_ips[ $ip ] ) ) {
							unset( $custom_ips[ $ip ] );
							$changed = true;
						}
					}

					if ( $changed ) {
						update_option( self::OPTION_CUSTOM_IPS, $custom_ips, false );
						self::update_blocklist_file();
					}
					wp_send_json_success( array( 'message' => __( 'IPs deleted successfully.', 'chout-all-in-one' ) ) );
					break;

				case 'upload_csv':
					if ( empty( $_FILES['csv_file'] ) || ! isset( $_FILES['csv_file']['error'] ) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK ) {
						wp_send_json_error( array( 'message' => __( 'File upload failed.', 'chout-all-in-one' ) ) );
					}
					
					$file_tmp = isset( $_FILES['csv_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['csv_file']['tmp_name'] ) ) : '';
					
					require_once ABSPATH . 'wp-admin/includes/file.php';
					WP_Filesystem();
					global $wp_filesystem;

					if ( empty( $file_tmp ) || ! $wp_filesystem->exists( $file_tmp ) ) {
						wp_send_json_error( array( 'message' => __( 'File upload failed.', 'chout-all-in-one' ) ) );
					}

					$content = $wp_filesystem->get_contents( $file_tmp );
					if ( false === $content ) {
						wp_send_json_error( array( 'message' => __( 'Could not read file.', 'chout-all-in-one' ) ) );
					}

					$custom_ips = self::get_custom_ips();
					$added      = 0;
					$lines      = explode( "\n", $content );

					foreach ( $lines as $line_str ) {
						$data = str_getcsv( trim( $line_str ) );
						if ( empty( $data ) || ! isset( $data[0] ) || empty( trim( $data[0] ) ) ) {
							continue;
						}
						
						$ip = trim( $data[0] );
						
						// Basic skip header if it says 'ip' or 'ip address'
						if ( strtolower( $ip ) === 'ip' || strtolower( $ip ) === 'ip address' ) {
							continue;
						}
						
						// Validate IP (prevent 500 errors from invalid .htaccess rules)
						if ( ! self::is_valid_ip_or_partial( $ip ) ) {
							continue;
						}
						
						$ip = self::format_ip_for_storage( $ip );

						if ( ! isset( $custom_ips[ $ip ] ) ) {
							$custom_ips[ $ip ] = array(
								'date' => current_time( 'mysql' ),
								'note' => isset( $data[1] ) ? sanitize_textarea_field( wp_unslash( trim( $data[1] ) ) ) : '',
							);
							$added++;
						}
					}

					if ( $added > 0 ) {
						update_option( self::OPTION_CUSTOM_IPS, $custom_ips, false );
						self::update_blocklist_file();
						/* translators: %d: number of IPs added */
						wp_send_json_success( array( 'message' => sprintf( __( 'Successfully added %d IPs from CSV.', 'chout-all-in-one' ), $added ) ) );
					} else {
						wp_send_json_error( array( 'message' => __( 'No new IPs found or added from the CSV file.', 'chout-all-in-one' ) ) );
					}
					break;

				case 'get_block_history':
					$history = self::get_block_history();
					wp_send_json_success( array( 'history' => $history ) );
					break;

				case 'save_max_history':
					$raw_limit = isset( $_POST['max_records'] ) ? sanitize_text_field( wp_unslash( $_POST['max_records'] ) ) : '';
					$raw_limit = trim( $raw_limit );

					if ( '' === $raw_limit || ! ctype_digit( $raw_limit ) ) {
						wp_send_json_error( array( 'message' => __( 'Please enter a valid number (0 or greater).', 'chout-all-in-one' ) ) );
					}

					$max_records = intval( $raw_limit );
					update_option( self::OPTION_MAX_HISTORY, $max_records, false );

					if ( $max_records > 0 ) {
						$history = self::get_block_history();
						if ( count( $history ) > $max_records ) {
							$history = array_slice( $history, 0, $max_records );
							update_option( self::OPTION_BLOCK_HISTORY, $history, false );
						}
					}

					wp_send_json_success(
						array(
							'message'     => __( 'Settings saved.', 'chout-all-in-one' ),
							'max_records' => $max_records,
						)
					);
					break;

				case 'clear_block_history':
					update_option( self::OPTION_BLOCK_HISTORY, array(), false );
					wp_send_json_success( array( 'message' => __( 'Block history cleared.', 'chout-all-in-one' ) ) );
					break;

				case 'delete_history_entries':
					$indexes = isset( $_POST['indexes'] ) ? array_map( 'intval', wp_unslash( $_POST['indexes'] ) ) : array();
					if ( empty( $indexes ) ) {
						wp_send_json_error( array( 'message' => __( 'No entries selected.', 'chout-all-in-one' ) ) );
					}

					$history = self::get_block_history();
					foreach ( $indexes as $index ) {
						if ( isset( $history[ $index ] ) ) {
							unset( $history[ $index ] );
						}
					}
					// Re-index
					$history = array_values( $history );
					update_option( self::OPTION_BLOCK_HISTORY, $history, false );
					wp_send_json_success( array( 'message' => __( 'History entries deleted.', 'chout-all-in-one' ) ) );
					break;

				default:
					wp_send_json_error( array( 'message' => __( 'Invalid action.', 'chout-all-in-one' ) ) );
			}
		}

		// --- Data Retrieval ---

		public static function get_custom_ips() {
			$ips = get_option( self::OPTION_CUSTOM_IPS, array() );
			return is_array( $ips ) ? $ips : array();
		}

		public static function get_block_history() {
			$history = get_option( self::OPTION_BLOCK_HISTORY, array() );
			return is_array( $history ) ? $history : array();
		}

		public static function get_max_history_records() {
			$val = get_option( self::OPTION_MAX_HISTORY, self::MAX_HISTORY_RECORDS );
			if ( '' === $val || false === $val || ! is_numeric( $val ) ) {
				return self::MAX_HISTORY_RECORDS;
			}
			$limit = intval( $val );
			return $limit >= 0 ? $limit : self::MAX_HISTORY_RECORDS;
		}

		public static function log_blocked_ip( $ip ) {
			$history = self::get_block_history();

			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$user_agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

			// Prepend new record so newest is first
			array_unshift(
				$history,
				array(
					'ip'         => $ip,
					'date'       => current_time( 'mysql' ),
					'url'        => $request_uri,
					'user_agent' => $user_agent,
				)
			);

			// Keep only the configured max records (0 = unlimited)
			$max_records = self::get_max_history_records();
			if ( $max_records > 0 && count( $history ) > $max_records ) {
				$history = array_slice( $history, 0, $max_records );
			}

			update_option( self::OPTION_BLOCK_HISTORY, $history, false );
		}

		public static function fetch_aio_ips( $force = false ) {
			if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
				return array();
			}

			$cached = get_transient( self::TRANSIENT_AIO_IPS );
			if ( ! $force && false !== $cached ) {
				return $cached;
			}

			$response = wp_remote_get( self::AIO_IPS_URL, array( 'timeout' => 15 ) );
			if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
				return is_array( $cached ) ? $cached : array(); // Fallback to cache if request fails
			}

			$body = wp_remote_retrieve_body( $response );
			// Normalize line endings to prevent hidden characters
			$body = str_replace( array( "\r\n", "\r" ), "\n", $body );
			$lines = explode( "\n", $body );
			$ips   = array();
			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( ! empty( $line ) && self::is_valid_ip_or_partial( $line ) ) {
					$ips[] = self::format_ip_for_storage( $line );
				}
			}

			$ips = array_unique( $ips );
			set_transient( self::TRANSIENT_AIO_IPS, $ips, 6 * HOUR_IN_SECONDS );
			return $ips;
		}

		public static function get_aio_ips() {
			if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
				return array();
			}
			
			static $runtime_ips = null;
			if ( $runtime_ips !== null ) {
				return $runtime_ips;
			}
			
			$ips = get_transient( self::TRANSIENT_AIO_IPS );
			if ( false === $ips ) {
				$ips = self::fetch_aio_ips();
				$runtime_ips = is_array( $ips ) ? $ips : array();
				self::update_blocklist_file(); // Update blocklist when transient expires and we fetch
				return $runtime_ips;
			}
			
			$runtime_ips = is_array( $ips ) ? $ips : array();
			return $runtime_ips;
		}

		public static function get_all_blocked_ips() {
			$custom_ips = array_keys( self::get_custom_ips() );
			$aio_ips    = self::get_aio_ips();
			return array_unique( array_merge( $custom_ips, $aio_ips ) );
		}

		public static function is_valid_ip_or_partial( $ip ) {
			$ip = rtrim( $ip, '.' ); // remove trailing dot for check
			
			if ( empty( $ip ) ) {
				return false;
			}
			
			// Full IP check
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return true;
			}
			
			// IPv4 partial check
			if ( strpos( $ip, '.' ) !== false || is_numeric( $ip ) ) {
				$parts = explode( '.', $ip );
				if ( count( $parts ) > 0 && count( $parts ) <= 4 ) {
					foreach ( $parts as $part ) {
						if ( $part === '' || ! is_numeric( $part ) || intval( $part ) < 0 || intval( $part ) > 255 ) {
							return false;
						}
					}
					return true;
				}
			}
			
			// IPv6 partial check (at least one colon, valid hex characters)
			if ( strpos( $ip, ':' ) !== false && preg_match( '/^[0-9a-fA-F:]+$/', $ip ) ) {
				$parts = explode( ':', $ip );
				if ( count( $parts ) <= 8 ) {
					return true;
				}
			}
			
			return false;
		}

		public static function format_ip_for_storage( $ip ) {
			$ip = trim( $ip );
			
			// IPv6
			if ( strpos( $ip, ':' ) !== false ) {
				$ip = rtrim( $ip, ':' ); // Remove trailing colon if any, just in case
				if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
					return $ip; // Full IP
				}
				return $ip . ':'; // Partial IP
			}
			
			// IPv4
			$ip = rtrim( $ip, '.' );
			if ( substr_count( $ip, '.' ) === 3 ) {
				return $ip; // Full IP
			}
			
			return $ip . '.'; // Partial IP
		}

		// --- Core Blocking Logic ---

		/**
		 * Normalize an IP address (strips IPv4-mapped IPv6 prefix and canonicalizes IPv6).
		 *
		 * @param string $ip Raw IP address.
		 * @return string Valid normalized IP or empty string if invalid.
		 */
		private static function normalize_ip( $ip ) {
			$ip = trim( (string) $ip );
			if ( empty( $ip ) ) {
				return '';
			}

			// Convert IPv4-mapped IPv6 (e.g. ::ffff:172.69.63.222) to standard IPv4.
			if ( stripos( $ip, '::ffff:' ) === 0 ) {
				$mapped_ipv4 = substr( $ip, 7 );
				if ( filter_var( $mapped_ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
					return $mapped_ipv4;
				}
			}

			if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return '';
			}

			if ( strpos( $ip, ':' ) !== false && function_exists( 'inet_pton' ) && function_exists( 'inet_ntop' ) ) {
				$packed = inet_pton( $ip );
				if ( false !== $packed ) {
					$unpacked = inet_ntop( $packed );
					if ( false !== $unpacked ) {
						return strtolower( $unpacked );
					}
				}
				return strtolower( $ip );
			}

			return $ip;
		}

		/**
		 * Check whether a binary-packed IP belongs to a given CIDR range.
		 *
		 * @param string $ip_bin Packed binary IP from inet_pton().
		 * @param string $cidr   CIDR range (e.g. 172.64.0.0/13 or 2a06:98c0::/29).
		 * @return bool
		 */
		private static function ip_bin_in_cidr( $ip_bin, $cidr ) {
			if ( ! is_string( $cidr ) || strpos( $cidr, '/' ) === false ) {
				return false;
			}

			list( $subnet, $prefix_len ) = explode( '/', $cidr, 2 );
			if ( ! filter_var( $subnet, FILTER_VALIDATE_IP ) || ! is_numeric( $prefix_len ) ) {
				return false;
			}

			$subnet_bin = inet_pton( $subnet );
			if ( false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
				return false;
			}

			$prefix_len = (int) $prefix_len;
			$max_bits   = strlen( $ip_bin ) * 8;
			if ( $prefix_len < 0 || $prefix_len > $max_bits ) {
				return false;
			}

			$full_bytes = intdiv( $prefix_len, 8 );
			$rem_bits   = $prefix_len % 8;

			if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
				return false;
			}

			if ( $rem_bits > 0 ) {
				$mask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
				if ( ( ord( $ip_bin[ $full_bytes ] ) & $mask ) !== ( ord( $subnet_bin[ $full_bytes ] ) & $mask ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Determine whether an IP address belongs to Cloudflare's trusted proxy ranges.
		 *
		 * @param string $ip Normalized IP address.
		 * @return bool
		 */
		public static function is_cloudflare_ip( $ip ) {
			if ( empty( $ip ) || ! function_exists( 'inet_pton' ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return false;
			}

			$ip_bin = inet_pton( $ip );
			if ( false === $ip_bin ) {
				return false;
			}

			$is_ipv6 = ( strlen( $ip_bin ) === 16 );
			$cidrs   = $is_ipv6 ? self::CLOUDFLARE_IPV6_CIDRS : self::CLOUDFLARE_IPV4_CIDRS;
			$cidrs   = apply_filters( 'chout_aio_cloudflare_ip_ranges', $cidrs, $is_ipv6 );

			if ( ! is_array( $cidrs ) ) {
				return false;
			}

			foreach ( $cidrs as $cidr ) {
				if ( self::ip_bin_in_cidr( $ip_bin, $cidr ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Resolve the real client IP address, trusting CF-Connecting-IP only when
		 * REMOTE_ADDR belongs to an official Cloudflare proxy range.
		 *
		 * @return string
		 */
		public static function get_client_ip() {
			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$remote_addr = self::normalize_ip( $remote_addr );

			if ( empty( $remote_addr ) ) {
				return '';
			}

			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_cloudflare_ip( $remote_addr ) ) {
				$cf_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
				if ( strpos( $cf_ip, ',' ) !== false ) {
					$cf_parts = explode( ',', $cf_ip );
					$cf_ip    = $cf_parts[0];
				}
				$cf_ip = self::normalize_ip( $cf_ip );
				if ( ! empty( $cf_ip ) ) {
					return $cf_ip;
				}
			}

			return $remote_addr;
		}

		public static function check_and_block_ip() {
			// Do not block in CLI
			if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_is_cli' ) && wp_is_cli() ) || php_sapi_name() === 'cli' ) {
				return;
			}

			$user_ip = self::get_client_ip();
			if ( empty( $user_ip ) ) {
				return;
			}

			$upload_dir = wp_upload_dir();
			$file_path  = $upload_dir['basedir'] . '/chout-aio-blocked-ips.php';

			if ( ! file_exists( $file_path ) ) {
				return;
			}

			$blocked_ips = require $file_path;

			if ( empty( $blocked_ips ) || ! is_array( $blocked_ips ) ) {
				return;
			}

			// 1. Check exact match
			if ( isset( $blocked_ips[ $user_ip ] ) ) {
				self::log_blocked_ip( $user_ip );
				wp_die( esc_html__( 'You have been blocked from accessing this website.', 'chout-all-in-one' ), esc_html__( 'Access Denied', 'chout-all-in-one' ), array( 'response' => 403 ) );
			}

			// 2. Check partial match (IPv4)
			if ( strpos( $user_ip, '.' ) !== false ) {
				$parts = explode( '.', $user_ip );
				$check_ip = '';
				foreach ( $parts as $part ) {
					$check_ip .= $part . '.';
					if ( isset( $blocked_ips[ $check_ip ] ) ) {
						self::log_blocked_ip( $user_ip );
						wp_die( esc_html__( 'You have been blocked from accessing this website.', 'chout-all-in-one' ), esc_html__( 'Access Denied', 'chout-all-in-one' ), array( 'response' => 403 ) );
					}
				}
			} 
			// 3. Check partial match (IPv6)
			elseif ( strpos( $user_ip, ':' ) !== false ) {
				$parts = explode( ':', $user_ip );
				$check_ip = '';
				foreach ( $parts as $part ) {
					$check_ip .= $part . ':';
					if ( isset( $blocked_ips[ $check_ip ] ) ) {
						self::log_blocked_ip( $user_ip );
						wp_die( esc_html__( 'You have been blocked from accessing this website.', 'chout-all-in-one' ), esc_html__( 'Access Denied', 'chout-all-in-one' ), array( 'response' => 403 ) );
					}
				}
			}
		}

		public static function update_blocklist_file() {
			$upload_dir = wp_upload_dir();
			$file_path  = $upload_dir['basedir'] . '/chout-aio-blocked-ips.php';
			$blocked_ips = self::get_all_blocked_ips();
			$export_data = array();

			foreach ( $blocked_ips as $ip ) {
				$export_data[ $ip ] = 1;
			}

			$file_content  = "<?php\n";
			$file_content .= "// Auto-generated by Chout All in One. Do not edit directly.\n";
			$file_content .= "if ( ! defined( 'ABSPATH' ) ) exit;\n";
			$file_content .= "return " . var_export( $export_data, true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

			file_put_contents( $file_path, $file_content, LOCK_EX );
		}

		// --- Settings Page ---

		public static function settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'chout-all-in-one' ) );
			}

			$use_aio_ips   = get_option( self::OPTION_USE_AIO_IPS, false );
			$aio_ips       = self::get_aio_ips();
			$custom_ips    = self::get_custom_ips();
			$block_history = self::get_block_history();
			$history_count = count( $block_history );
			$max_history   = self::get_max_history_records();
			?>
			
			<div class="chout-background-effect"></div>

			<div id="chout-aio-block-ips" class="chout-all-in-one">
				<div class="caio-wrap">
					<h1>Block IPs</h1>

					<div id="chout-donate">
						<span class="author">
							By 
							<a href="https://profiles.wordpress.org/nmtnguyen56/" target="_blank" rel="noopener noreferrer">
								Chout
							</a>
						</span>
						<span class="donate">
							<?php chout_caio_donate_link_html(); ?>
						</span>
					</div>
					
					<!-- AIO Blocklist -->
					<div class="caio-card">
						<h2>AIO Blocklist</h2>
						<hr class="hr-h2">

						<p><?php esc_html_e( 'Use the community-provided blacklist to block known malicious IPs automatically.', 'chout-all-in-one' ); ?></p>
						
						<label class="caio-switch">
							<input type="checkbox" id="caio_use_aio_ips" <?php checked( $use_aio_ips ); ?>>
							<?php esc_html_e( 'Use the IP address list detected by AIO.', 'chout-all-in-one' ); ?>
						</label>
						
						<div class="caio-aio-list-container" <?php echo $use_aio_ips ? '' : 'style="display:none;"'; ?>>
							<p><strong><?php esc_html_e( 'AIO Provided IPs (Read-only):', 'chout-all-in-one' ); ?></strong></p>
							<textarea name="list-block-ips" readonly class="large-text" rows="5"><?php echo esc_textarea( implode( "\n", $aio_ips ) ); ?></textarea>
						</div>
					</div>

					<!-- Custom IP Blocklist -->
					<div class="caio-card">
						<h2><?php esc_html_e( 'Custom IP Blocklist', 'chout-all-in-one' ); ?></h2>
						<hr class="hr-h2">

						<p><?php esc_html_e( 'Add specific IPs you want to block. You can use full IPs or partial IPs (e.g., 206.189.).', 'chout-all-in-one' ); ?></p>
						
						<div class="caio-add-ip-form">
							<input type="text" id="caio_new_ip" placeholder="<?php esc_attr_e( 'IP Address', 'chout-all-in-one' ); ?>" class="regular-text">
							<input type="text" id="caio_new_note" placeholder="<?php esc_attr_e( 'Note (Optional)', 'chout-all-in-one' ); ?>" class="regular-text">
							<button type="button" id="caio_add_ip_btn" class="button button-primary"><?php esc_html_e( 'Add IP', 'chout-all-in-one' ); ?></button>
							<button type="button" id="caio_upload_csv_btn" class="button button-secondary"><?php esc_html_e( 'Upload CSV', 'chout-all-in-one' ); ?></button>
							<input type="file" id="caio_csv_file" accept=".csv" style="display:none;">
						</div>
						<p class="description"><?php esc_html_e( 'Upload a CSV file containing IPs (Column 1: IP, Column 2: Note).', 'chout-all-in-one' ); ?></p>

						<hr>

						<div class="caio-table-toolbar">
							<button type="button" id="caio_bulk_delete_btn" class="button button-secondary action" style="display:none;"><?php esc_html_e( 'Delete Selected', 'chout-all-in-one' ); ?></button>
							<input type="text" id="caio_search_ip" placeholder="<?php esc_attr_e( 'Search IPs...', 'chout-all-in-one' ); ?>">
						</div>

						<div style="overflow-x: auto;">
							<table class="wp-list-table widefat fixed striped" id="caio_ips_table">
								<thead>
									<tr>
										<td id="cb" class="column-cb check-column">
											<input id="cb-select-all" type="checkbox">
										</td>
										<th scope="col" class="sortable desc" data-sort="ip"  style="width:200px;">
											<a href="#"><span><?php esc_html_e( 'IP Address', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" class="sortable desc" data-sort="date"  style="width:180px;">
											<a href="#"><span><?php esc_html_e( 'Date Added', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" style="width: 100%; min-width:300px;"><?php esc_html_e( 'Note', 'chout-all-in-one' ); ?></th>
										<th scope="col" style="width:100px;"><?php esc_html_e( 'Actions', 'chout-all-in-one' ); ?></th>
									</tr>
								</thead>
								<tbody id="the-list">
									<?php if ( empty( $custom_ips ) ) : ?>
										<tr class="no-items"><td class="colspanchange" colspan="5"><?php esc_html_e( 'No IPs added yet.', 'chout-all-in-one' ); ?></td></tr>
									<?php else : ?>
										<?php foreach ( $custom_ips as $ip => $data ) : ?>
											<tr data-ip="<?php echo esc_attr( $ip ); ?>">
												<th scope="row" class="check-column">
													<input type="checkbox" name="ip[]" value="<?php echo esc_attr( $ip ); ?>">
												</th>
												<td class="ip-col" title="<?php echo esc_html( $ip ); ?>"><?php echo esc_html( $ip ); ?></td>
												<td class="date-col"><?php echo esc_html( $data['date'] ); ?></td>
												<td class="note-col"><?php echo esc_html( $data['note'] ); ?></td>
												<td>
													<button type="button" class="button button-secondary caio-delete-btn" data-ip="<?php echo esc_attr( $ip ); ?>"><?php esc_html_e( 'Delete', 'chout-all-in-one' ); ?></button>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>
					</div>

					<!-- Block History -->
					<div class="caio-card" id="caio-history-card">
						<div class="caio-history-header">
							<h2>
								<?php esc_html_e( 'Block History', 'chout-all-in-one' ); ?>
							</h2>
						</div>
						<hr class="hr-h2">

						<p><?php esc_html_e( 'Records blocked access attempts. Set the maximum number of recent entries to store (enter 0 for unlimited).', 'chout-all-in-one' ); ?></p>

						<div class="caio-history-limit-bar">
							<label for="caio_max_history_records"><?php esc_html_e( 'Max records:', 'chout-all-in-one' ); ?></label>
							<div class="caio-number-stepper">
								<input type="number" id="caio_max_history_records" min="0" step="1" value="<?php echo esc_attr( $max_history ); ?>" class="small-text">
								<div class="caio-stepper-btns" aria-hidden="true">
									<button type="button" class="caio-step-btn caio-step-up" tabindex="-1">
										<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 4.5L5 1.5L8.5 4.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
									</button>
									<button type="button" class="caio-step-btn caio-step-down" tabindex="-1">
										<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 1.5L5 4.5L8.5 1.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
									</button>
								</div>
							</div>
							<button type="button" id="caio_save_max_history_btn" class="button button-primary"><?php esc_html_e( 'Save', 'chout-all-in-one' ); ?></button>
						</div>

						<div class="caio-table-toolbar caio-history-toolbar">
							<div class="caio-toolbar-actions">
								<button type="button" id="caio_history_bulk_delete_btn" class="button button-secondary action" style="display:none;"><?php esc_html_e( 'Delete Selected', 'chout-all-in-one' ); ?></button>
								<button type="button" id="caio_clear_history_btn" class="button button-secondary caio-clear-history-btn" <?php echo $history_count > 0 ? '' : 'style="display:none;"'; ?>>
									<?php esc_html_e( 'Clear All', 'chout-all-in-one' ); ?>
								</button>
								<button type="button" id="caio_toggle_advanced_filter_btn" class="button button-secondary caio-icon-btn" aria-expanded="false" aria-controls="caio_history_advanced_filter">
									<span class="dashicons dashicons-filter"></span>
									<span><?php esc_html_e( 'Advanced Filter', 'chout-all-in-one' ); ?></span>
									<span id="caio_active_filter_badge" class="caio-filter-badge" style="display:none;">0</span>
								</button>
								<div class="caio-export-dropdown">
									<button type="button" id="caio_export_history_btn" class="button button-secondary caio-icon-btn" aria-haspopup="true" aria-expanded="false">
										<span class="dashicons dashicons-download"></span>
										<span><?php esc_html_e( 'Export', 'chout-all-in-one' ); ?></span>
										<span class="dashicons dashicons-arrow-down-alt2 caio-caret"></span>
									</button>
									<div id="caio_export_history_menu" class="caio-export-menu" role="menu" style="display:none;">
										<button type="button" class="caio-export-option" data-format="csv" role="menuitem">
											<?php esc_html_e( 'Export CSV (.csv)', 'chout-all-in-one' ); ?>
										</button>
										<button type="button" class="caio-export-option" data-format="txt" role="menuitem">
											<?php esc_html_e( 'Export TXT - IPs only (.txt)', 'chout-all-in-one' ); ?>
										</button>
									</div>
								</div>
							</div>
							<input type="text" id="caio_search_history" placeholder="<?php esc_attr_e( 'Search history...', 'chout-all-in-one' ); ?>">
						</div>

						<div id="caio_history_advanced_filter" class="caio-advanced-filter-panel" style="display:none;">
							<div class="caio-filter-grid">
								<div class="caio-filter-field">
									<label for="caio_filter_history_ip"><?php esc_html_e( 'Blocked IP', 'chout-all-in-one' ); ?></label>
									<input type="text" id="caio_filter_history_ip" placeholder="<?php esc_attr_e( 'Filter by IP...', 'chout-all-in-one' ); ?>">
								</div>
								<div class="caio-filter-field">
									<label for="caio_filter_history_url"><?php esc_html_e( 'URL', 'chout-all-in-one' ); ?></label>
									<input type="text" id="caio_filter_history_url" placeholder="<?php esc_attr_e( 'Filter by URL...', 'chout-all-in-one' ); ?>">
								</div>
								<div class="caio-filter-field">
									<label for="caio_filter_history_ua"><?php esc_html_e( 'User Agent', 'chout-all-in-one' ); ?></label>
									<input type="text" id="caio_filter_history_ua" placeholder="<?php esc_attr_e( 'Filter by User Agent...', 'chout-all-in-one' ); ?>">
								</div>
								<div class="caio-filter-actions">
									<button type="button" id="caio_reset_history_filters_btn" class="button button-secondary">
										<?php esc_html_e( 'Reset Filters', 'chout-all-in-one' ); ?>
									</button>
								</div>
							</div>
						</div>

						<div style="overflow-x: auto;">
							<table class="wp-list-table widefat fixed striped" id="caio_history_table">
								<thead>
									<tr>
										<td class="column-cb check-column">
											<input id="cb-history-select-all" type="checkbox">
										</td>
										<th scope="col" class="sortable desc" data-sort="ip" style="width:200px;">
											<a href="#"><span><?php esc_html_e( 'Blocked IP', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" class="sortable desc sorted" data-sort="date" style="width:180px;">
											<a href="#"><span><?php esc_html_e( 'Date & Time', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" class="sortable desc" data-sort="accessed" style="width: 100%; min-width:300px;">
											<a href="#"><span><?php esc_html_e( 'Accessed', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" style="width:100px;"><?php esc_html_e( 'Actions', 'chout-all-in-one' ); ?></th>
									</tr>
								</thead>
								<tbody id="history-list">
									<?php if ( empty( $block_history ) ) : ?>
										<tr class="no-items"><td class="colspanchange" colspan="5"><?php esc_html_e( 'No block history yet.', 'chout-all-in-one' ); ?></td></tr>
									<?php else : ?>
										<?php foreach ( $block_history as $index => $entry ) :
											$entry_ip   = isset( $entry['ip'] ) ? (string) $entry['ip'] : '';
											$entry_date = isset( $entry['date'] ) ? (string) $entry['date'] : '';
											$entry_url  = isset( $entry['url'] ) ? (string) $entry['url'] : '';
											$entry_ua   = isset( $entry['user_agent'] ) ? (string) $entry['user_agent'] : '';
											?>
											<tr class="hide"
												data-index="<?php echo esc_attr( $index ); ?>"
												data-ip="<?php echo esc_attr( $entry_ip ); ?>"
												data-date="<?php echo esc_attr( $entry_date ); ?>"
												data-url="<?php echo esc_attr( $entry_url ); ?>"
												data-ua="<?php echo esc_attr( $entry_ua ); ?>">
												<th scope="row" class="check-column">
													<input type="checkbox" name="history_index[]" value="<?php echo esc_attr( $index ); ?>">
												</th>
												<td class="history-ip-col" title="<?php echo esc_attr( $entry_ip ); ?>"><?php echo esc_html( $entry_ip ); ?></td>
												<td class="history-date-col"><?php echo esc_html( $entry_date ); ?></td>
												<td class="history-url-col">
													<span class="hide-text" hidden>
														<button type="button" class="caio-ua-toggle" title="<?php esc_attr_e( 'Show User Agent', 'chout-all-in-one' ); ?>" aria-expanded="false">
															<span class="dashicons dashicons-visibility"></span>
														</button>
														<span class="caio-url-text hide" hidden title="<?php echo esc_attr( $entry_url ); ?>">
															<span><strong><?php esc_html_e( 'URL:', 'chout-all-in-one' ); ?></strong><br></span>
															<?php echo esc_html( $entry_url ); ?>
														</span>
														<span class="caio-ua-text hide" hidden>
															<strong><?php esc_html_e( 'User Agent:', 'chout-all-in-one' ); ?></strong><br>
															<?php echo esc_html( $entry_ua ); ?>
														</span>
													</span>
												</td>
												<td>
													<button type="button" class="button button-secondary caio-history-delete-btn" data-index="<?php echo esc_attr( $index ); ?>"><?php esc_html_e( 'Delete', 'chout-all-in-one' ); ?></button>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>

						<div id="caio_history_footer" class="caio-history-footer" <?php echo $history_count > 0 ? '' : 'style="display:none;"'; ?>>
							(<span id="caio_history_showing_wrap" style="display:none;"><?php esc_html_e( 'Showing:', 'chout-all-in-one' ); ?> <span class="caio-history-filtered-count"><?php echo esc_html( $history_count ); ?></span> / </span><?php esc_html_e( 'Total:', 'chout-all-in-one' ); ?> <span class="caio-history-badge"><?php echo esc_html( $history_count ); ?></span>.)
						</div>
					</div>

				</div>
			</div>
			<?php
		}
	}
}
