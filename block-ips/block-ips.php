<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Chout_AIO_Block_IPs' ) ) {
	final class Chout_AIO_Block_IPs {
		const OPTION_CUSTOM_IPS        = 'chout_aio_custom_blocked_ips';
		const OPTION_WHITELIST_IPS     = 'chout_aio_whitelisted_ips';
		const OPTION_USE_AIO_IPS       = 'chout_aio_use_aio_ips';
		const OPTION_LAST_SYNC         = 'chout_aio_last_sync_time';
		const OPTION_EARLY_MU_PLUGIN   = 'chout_aio_block_ips_early_mu';
		const TRANSIENT_AIO_IPS        = 'chout_aio_github_blocked_ips';
		const TRANSIENT_REBUILD_LOCK   = 'chout_aio_blocklist_rebuild_lock';
		const AIO_IPS_URL              = 'https://raw.githubusercontent.com/ErrorMouse/chout-all-in-one/refs/heads/main/List-Block-IPs.txt'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
		const OPTION_BLOCK_HISTORY     = 'chout_aio_block_history';
		const OPTION_MAX_HISTORY       = 'chout_aio_max_history_records';
		const OPTION_LOG_THROTTLE      = 'chout_aio_log_throttle_seconds';
		const OPTION_HISTORY_DB_VER    = 'chout_aio_block_history_db_version';
		const HISTORY_DB_VERSION       = '1.0';
		const HISTORY_TABLE_SUFFIX     = 'chout_aio_block_history';
		const MAX_HISTORY_RECORDS      = 1000;
		const LOG_THROTTLE_SECONDS     = 3;
		const BLOCKLIST_FORMAT_VERSION = 2;
		const STORAGE_DIR_NAME         = 'chout-aio-security';
		const MU_PLUGIN_FILENAME       = 'chout-aio-block-ips-early.php';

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
			// Run blocking immediately at plugins_loaded (-9998), right after Chout_AIO loads features (-9999),
			// before other plugins and the active theme initialize.
			add_action( 'plugins_loaded', array( __CLASS__, 'check_and_block_ip' ), -9998 );

			add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade_history_table' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'wp_ajax_chout_aio_block_ips_action', array( __CLASS__, 'ajax_handler' ) );

			// Register custom cron schedule: every 6 hours
			add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedules' ) );
			add_action( 'init', array( __CLASS__, 'setup_cron_schedules' ) );
			add_action( 'chout_aio_daily_ip_update', array( __CLASS__, 'force_fetch_aio_ips_cron' ) );
		}

		/**
		 * Clean up scheduled events and early MU-Plugin drop-in when the feature is disabled
		 * or the parent plugin is deactivated.
		 */
		public static function deactivate() {
			$next = wp_next_scheduled( 'chout_aio_daily_ip_update' );
			if ( $next ) {
				wp_clear_scheduled_hook( 'chout_aio_daily_ip_update' );
			}
			self::remove_mu_plugin();
		}

		/**
		 * Run when the feature is enabled from Chout AIO settings.
		 */
		public static function on_enable() {
			self::maybe_upgrade_history_table();
			self::setup_cron_schedules();
			self::update_blocklist_file();
			if ( get_option( self::OPTION_EARLY_MU_PLUGIN, false ) ) {
				self::install_mu_plugin();
			}
		}

		public static function get_storage_dir_path() {
			$upload_dir = wp_upload_dir();
			return trailingslashit( $upload_dir['basedir'] ) . self::STORAGE_DIR_NAME;
		}

		public static function get_legacy_blocklist_file_path() {
			$upload_dir = wp_upload_dir();
			return trailingslashit( $upload_dir['basedir'] ) . 'chout-aio-blocked-ips.php';
		}

		public static function get_blocklist_file_path() {
			global $wpdb;
			$prefix = ( isset( $wpdb ) && isset( $wpdb->prefix ) ) ? (string) $wpdb->prefix : 'wp_';
			$secret = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
				. '|' . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' )
				. '|' . ABSPATH
				. '|' . $prefix;
			$suffix = substr( hash( 'sha256', $secret ), 0, 16 );
			return trailingslashit( self::get_storage_dir_path() ) . 'blocked-ips-' . $suffix . '.php';
		}

		public static function get_mu_plugin_file_path() {
			$mu_dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
			return trailingslashit( $mu_dir ) . self::MU_PLUGIN_FILENAME;
		}

		public static function get_history_table_name() {
			global $wpdb;
			return $wpdb->prefix . self::HISTORY_TABLE_SUFFIX;
		}

		// --- Cron Schedules ---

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
			self::prune_history_table();
		}

		// --- Dedicated History Table & Migration ---

		public static function maybe_upgrade_history_table() {
			$installed = get_option( self::OPTION_HISTORY_DB_VER, '' );
			if ( $installed === self::HISTORY_DB_VERSION ) {
				return;
			}

			self::create_history_table();
			self::migrate_legacy_history();
			update_option( self::OPTION_HISTORY_DB_VER, self::HISTORY_DB_VERSION, false );
		}

		public static function create_history_table() {
			global $wpdb;

			$table_name      = self::get_history_table_name();
			$charset_collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE {$table_name} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ip varchar(45) NOT NULL,
				blocked_at datetime NOT NULL,
				url varchar(2048) NOT NULL DEFAULT '',
				user_agent varchar(1024) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY ip_blocked_at (ip, blocked_at),
				KEY blocked_at (blocked_at)
			) {$charset_collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );
		}

		private static function migrate_legacy_history() {
			global $wpdb;

			$legacy = get_option( self::OPTION_BLOCK_HISTORY, null );
			if ( ! is_array( $legacy ) || empty( $legacy ) ) {
				if ( null !== $legacy ) {
					delete_option( self::OPTION_BLOCK_HISTORY );
				}
				return;
			}

			$table_name = self::get_history_table_name();
			// Reverse so oldest rows get smaller IDs and newest stay on top when ordered by id DESC.
			$entries = array_reverse( $legacy );

			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['ip'] ) ) {
					continue;
				}
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$table_name,
					array(
						'ip'         => substr( sanitize_text_field( (string) $entry['ip'] ), 0, 45 ),
						'blocked_at' => ! empty( $entry['date'] ) ? sanitize_text_field( (string) $entry['date'] ) : current_time( 'mysql' ),
						'url'        => isset( $entry['url'] ) ? substr( (string) $entry['url'], 0, 2048 ) : '',
						'user_agent' => isset( $entry['user_agent'] ) ? substr( (string) $entry['user_agent'], 0, 1024 ) : '',
					),
					array( '%s', '%s', '%s', '%s' )
				);
			}

			delete_option( self::OPTION_BLOCK_HISTORY );
			self::prune_history_table();
		}

		private static function history_table_exists() {
			global $wpdb;
			static $exists = null;
			if ( null !== $exists ) {
				return $exists;
			}
			$table_name = self::get_history_table_name();
			$found      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists     = ( $found === $table_name );
			return $exists;
		}

		public static function prune_history_table( $max_records = null ) {
			global $wpdb;

			if ( null === $max_records ) {
				$max_records = self::get_max_history_records();
			} else {
				$max_records = intval( $max_records );
			}
			if ( $max_records <= 0 || ! self::history_table_exists() ) {
				return;
			}

			$table_name = self::get_history_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cutoff_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table_name} ORDER BY id DESC LIMIT 1 OFFSET %d", $max_records ) );
			if ( $cutoff_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE id <= %d", intval( $cutoff_id ) ) );
			}
		}

		// --- Assets ---

		public static function enqueue_assets( $hook_suffix ) {
			if ( strpos( $hook_suffix, 'chout-aio-block-ips' ) === false ) {
				return;
			}

			wp_enqueue_style( 'chout-aio-block-ips', plugin_dir_url( __FILE__ ) . 'block-ips.css', array(), Chout_AIO::VERSION, 'all' );
			wp_enqueue_script( 'chout-aio-block-ips-script', plugin_dir_url( __FILE__ ) . 'block-ips.js', array( 'jquery' ), Chout_AIO::VERSION, true );

			wp_localize_script(
				'chout-aio-block-ips-script',
				'choutAioBlockIps',
				array(
					'ajax_url'   => admin_url( 'admin-ajax.php' ),
					'nonce'      => wp_create_nonce( 'chout_aio_block_ips_nonce' ),
					'current_ip' => self::get_client_ip(),
					'texts'      => array(
						'confirm_delete'         => __( 'Are you sure you want to delete the selected IP(s)?', 'chout-all-in-one' ),
						'confirm_clear_history'  => __( 'Are you sure you want to clear all block history? This cannot be undone.', 'chout-all-in-one' ),
						'confirm_delete_history' => __( 'Are you sure you want to delete the selected history entries?', 'chout-all-in-one' ),
						'error'                  => __( 'An error occurred. Please try again.', 'chout-all-in-one' ),
						'empty_ip'               => __( 'Please enter an IP address, prefix, or CIDR range.', 'chout-all-in-one' ),
						'empty_bulk_ips'         => __( 'Please paste at least one IP address, prefix, or CIDR range.', 'chout-all-in-one' ),
						'empty_file'             => __( 'Please select a CSV file.', 'chout-all-in-one' ),
						'syncing'                => __( 'Syncing...', 'chout-all-in-one' ),
						'sync_now'               => __( 'Sync Now', 'chout-all-in-one' ),
						'adding'                 => __( 'Adding...', 'chout-all-in-one' ),
						'saving'                 => __( 'Saving...', 'chout-all-in-one' ),
						'ip_already_whitelisted' => __( 'Your current IP is already in the whitelist.', 'chout-all-in-one' ),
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
						self::fetch_aio_ips( true );
						self::maybe_protect_current_admin_ip();
					}
					self::update_blocklist_file();
					wp_send_json_success(
						array(
							'message'   => __( 'Settings saved.', 'chout-all-in-one' ),
							'count'     => $use_aio ? count( self::get_aio_ips() ) : 0,
							'last_sync' => get_option( self::OPTION_LAST_SYNC, '' ),
						)
					);
					break;

				case 'sync_aio_ips':
					if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
						wp_send_json_error( array( 'message' => __( 'Enable the AIO Blocklist first before syncing.', 'chout-all-in-one' ) ) );
					}

					$result = self::fetch_aio_ips( true, true );
					if ( is_wp_error( $result ) ) {
						wp_send_json_error( array( 'message' => $result->get_error_message() ) );
					}

					self::maybe_protect_current_admin_ip();
					self::update_blocklist_file();
					$last_sync = get_option( self::OPTION_LAST_SYNC, '' );

					wp_send_json_success(
						array(
							/* translators: %d: number of synced IP entries */
							'message'   => sprintf( __( 'Synced %d IP entries from AIO Blocklist.', 'chout-all-in-one' ), count( $result ) ),
							'count'     => count( $result ),
							'last_sync' => $last_sync,
							'ips_text'  => implode( "\n", $result ),
						)
					);
					break;

				case 'toggle_early_mu_plugin':
					$enable = isset( $_POST['enable'] ) ? filter_var( wp_unslash( $_POST['enable'] ), FILTER_VALIDATE_BOOLEAN ) : false;

					if ( $enable ) {
						self::update_blocklist_file();
						$installed = self::install_mu_plugin();
						if ( is_wp_error( $installed ) ) {
							wp_send_json_error( array( 'message' => $installed->get_error_message() ) );
						}
						update_option( self::OPTION_EARLY_MU_PLUGIN, true, false );
						wp_send_json_success(
							array(
								'message' => __( 'Early Blocking enabled.', 'chout-all-in-one' ),
								'enabled' => true,
							)
						);
					} else {
						self::remove_mu_plugin();
						update_option( self::OPTION_EARLY_MU_PLUGIN, false, false );
						wp_send_json_success(
							array(
								'message' => __( 'Early Blocking disabled.', 'chout-all-in-one' ),
								'enabled' => false,
							)
						);
					}
					break;

				case 'save_whitelist':
					$raw_text = isset( $_POST['whitelist'] ) ? sanitize_textarea_field( wp_unslash( $_POST['whitelist'] ) ) : '';
					$raw_text = str_replace( array( "\r\n", "\r" ), "\n", $raw_text );
					$lines    = explode( "\n", $raw_text );

					$valid   = array();
					$invalid = 0;

					foreach ( $lines as $line ) {
						$line = trim( $line );
						if ( '' === $line || 0 === strpos( $line, '#' ) ) {
							continue;
						}
						if ( ! self::is_valid_ip_or_partial( $line ) ) {
							$invalid++;
							continue;
						}
						$valid[] = self::format_ip_for_storage( $line );
					}

					$valid = array_values( array_unique( $valid ) );
					update_option( self::OPTION_WHITELIST_IPS, $valid, false );
					self::update_blocklist_file();

					$msg = sprintf(
						/* translators: %d: number of whitelisted entries */
						__( 'Whitelist saved (%d entries).', 'chout-all-in-one' ),
						count( $valid )
					);
					if ( $invalid > 0 ) {
						$msg .= ' ' . sprintf(
							/* translators: %d: number of skipped invalid entries */
							__( 'Skipped %d invalid line(s).', 'chout-all-in-one' ),
							$invalid
						);
					}

					wp_send_json_success(
						array(
							'message'        => $msg,
							'whitelist_text' => implode( "\n", $valid ),
							'count'          => count( $valid ),
						)
					);
					break;

				case 'add_ip':
					$ip   = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
					$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

					$ip = trim( $ip );
					if ( empty( $ip ) ) {
						wp_send_json_error( array( 'message' => __( 'IP cannot be empty.', 'chout-all-in-one' ) ) );
					}

					if ( ! self::is_valid_ip_or_partial( $ip ) ) {
						wp_send_json_error( array( 'message' => __( 'Invalid IP, prefix, or CIDR format.', 'chout-all-in-one' ) ) );
					}

					$ip = self::format_ip_for_storage( $ip );

					if ( self::rule_matches_protected_self( $ip ) ) {
						wp_send_json_error( array( 'message' => __( 'Cannot block your current IP, server IP, or localhost.', 'chout-all-in-one' ) ) );
					}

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

				case 'bulk_add_ips':
					$raw_ips      = isset( $_POST['ips_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ips_text'] ) ) : '';
					$default_note = isset( $_POST['default_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['default_note'] ) ) : '';

					$raw_ips = str_replace( array( "\r\n", "\r" ), "\n", $raw_ips );
					$lines   = explode( "\n", $raw_ips );

					$custom_ips        = self::get_custom_ips();
					$added             = 0;
					$skipped_duplicate = 0;
					$skipped_invalid   = 0;
					$skipped_protected = 0;
					$now               = current_time( 'mysql' );

					foreach ( $lines as $line_str ) {
						$line_str = trim( $line_str );
						if ( '' === $line_str || 0 === strpos( $line_str, '#' ) ) {
							continue;
						}

						// Allow optional "IP, note" syntax per line.
						$parts = explode( ',', $line_str, 2 );
						$ip    = trim( $parts[0] );
						$note  = isset( $parts[1] ) && '' !== trim( $parts[1] ) ? sanitize_textarea_field( trim( $parts[1] ) ) : $default_note;

						if ( '' === $ip ) {
							continue;
						}

						if ( ! self::is_valid_ip_or_partial( $ip ) ) {
							$skipped_invalid++;
							continue;
						}

						$ip = self::format_ip_for_storage( $ip );

						if ( self::rule_matches_protected_self( $ip ) ) {
							$skipped_protected++;
							continue;
						}

						if ( isset( $custom_ips[ $ip ] ) ) {
							$skipped_duplicate++;
							continue;
						}

						$custom_ips[ $ip ] = array(
							'date' => $now,
							'note' => $note,
						);
						$added++;
					}

					if ( $added > 0 ) {
						update_option( self::OPTION_CUSTOM_IPS, $custom_ips, false );
						self::update_blocklist_file();
					}

					$summary_parts = array();
					if ( $skipped_duplicate > 0 ) {
						/* translators: %d: duplicate IP count */
						$summary_parts[] = sprintf( __( '%d duplicate(s)', 'chout-all-in-one' ), $skipped_duplicate );
					}
					if ( $skipped_invalid > 0 ) {
						/* translators: %d: invalid IP count */
						$summary_parts[] = sprintf( __( '%d invalid', 'chout-all-in-one' ), $skipped_invalid );
					}
					if ( $skipped_protected > 0 ) {
						/* translators: %d: protected IP count */
						$summary_parts[] = sprintf( __( '%d protected self/server IP(s)', 'chout-all-in-one' ), $skipped_protected );
					}

					if ( $added > 0 ) {
						/* translators: %d: number of added IPs */
						$msg = sprintf( __( 'Added %d IP(s).', 'chout-all-in-one' ), $added );
						if ( ! empty( $summary_parts ) ) {
							/* translators: %s: comma-separated skipped counts */
							$msg .= ' ' . sprintf( __( 'Skipped: %s.', 'chout-all-in-one' ), implode( ', ', $summary_parts ) );
						}
						wp_send_json_success( array( 'message' => $msg, 'added' => $added ) );
					} else {
						$msg = __( 'No new IPs were added.', 'chout-all-in-one' );
						if ( ! empty( $summary_parts ) ) {
							/* translators: %s: comma-separated skipped counts */
							$msg .= ' ' . sprintf( __( 'Skipped: %s.', 'chout-all-in-one' ), implode( ', ', $summary_parts ) );
						}
						wp_send_json_error( array( 'message' => $msg ) );
					}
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
					if (
						empty( $_FILES['csv_file'] )
						|| ! isset( $_FILES['csv_file']['error'], $_FILES['csv_file']['tmp_name'] )
						|| UPLOAD_ERR_OK !== $_FILES['csv_file']['error']
					) {
						wp_send_json_error( array( 'message' => __( 'File upload failed.', 'chout-all-in-one' ) ) );
					}

					// Do not call wp_unslash() on tmp_name: WordPress does not slash $_FILES,
					// and wp_unslash() strips directory backslashes on Windows servers.
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
					$file_tmp = (string) $_FILES['csv_file']['tmp_name'];

					if ( '' === $file_tmp || ! is_uploaded_file( $file_tmp ) || ! is_readable( $file_tmp ) ) {
						wp_send_json_error( array( 'message' => __( 'File upload failed.', 'chout-all-in-one' ) ) );
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$content = file_get_contents( $file_tmp );
					if ( false === $content ) {
						wp_send_json_error( array( 'message' => __( 'Could not read file.', 'chout-all-in-one' ) ) );
					}

					// Strip UTF-8 BOM if present.
					$content    = preg_replace( '/^\xEF\xBB\xBF/', '', $content );
					$custom_ips = self::get_custom_ips();
					$added      = 0;
					$protected  = 0;
					$now        = current_time( 'mysql' );
					$lines      = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $content ) );

					foreach ( $lines as $line_str ) {
						$data = str_getcsv( trim( $line_str ) );
						if ( empty( $data ) || ! isset( $data[0] ) || empty( trim( $data[0] ) ) ) {
							continue;
						}

						$ip = trim( $data[0] );

						// Skip header row
						$ip_lower = strtolower( $ip );
						if ( 'ip' === $ip_lower || 'ip address' === $ip_lower || 'blocked ip' === $ip_lower ) {
							continue;
						}

						if ( ! self::is_valid_ip_or_partial( $ip ) ) {
							continue;
						}

						$ip = self::format_ip_for_storage( $ip );

						if ( self::rule_matches_protected_self( $ip ) ) {
							$protected++;
							continue;
						}

						if ( ! isset( $custom_ips[ $ip ] ) ) {
							$custom_ips[ $ip ] = array(
								'date' => $now,
								'note' => isset( $data[1] ) ? sanitize_textarea_field( wp_unslash( trim( $data[1] ) ) ) : '',
							);
							$added++;
						}
					}

					if ( $added > 0 ) {
						update_option( self::OPTION_CUSTOM_IPS, $custom_ips, false );
						self::update_blocklist_file();
						/* translators: %d: number of IPs added */
						$msg = sprintf( __( 'Successfully added %d IPs from CSV.', 'chout-all-in-one' ), $added );
						if ( $protected > 0 ) {
							/* translators: %d: number of skipped protected IPs */
							$msg .= ' ' . sprintf( __( 'Skipped %d protected self/server IP(s).', 'chout-all-in-one' ), $protected );
						}
						wp_send_json_success( array( 'message' => $msg ) );
					} else {
						wp_send_json_error( array( 'message' => __( 'No new IPs found or added from the CSV file.', 'chout-all-in-one' ) ) );
					}
					break;

				case 'get_block_history':
					$history = self::get_block_history();
					wp_send_json_success( array( 'history' => $history ) );
					break;

				case 'save_max_history':
					$raw_limit    = isset( $_POST['max_records'] ) ? sanitize_text_field( wp_unslash( $_POST['max_records'] ) ) : '';
					$raw_limit    = trim( $raw_limit );
					$has_throttle = isset( $_POST['log_throttle'] );
					$raw_throttle = $has_throttle ? trim( sanitize_text_field( wp_unslash( $_POST['log_throttle'] ) ) ) : '';

					if ( '' === $raw_limit || ! ctype_digit( $raw_limit ) ) {
						wp_send_json_error( array( 'message' => __( 'Please enter a valid number (0 or greater).', 'chout-all-in-one' ) ) );
					}

					if ( $has_throttle && ( '' === $raw_throttle || ! ctype_digit( $raw_throttle ) ) ) {
						wp_send_json_error( array( 'message' => __( 'Please enter a valid number (0 or greater).', 'chout-all-in-one' ) ) );
					}

					$max_records = intval( $raw_limit );
					update_option( self::OPTION_MAX_HISTORY, $max_records, false );

					$log_throttle = self::get_log_throttle_seconds();
					if ( $has_throttle ) {
						$log_throttle = intval( $raw_throttle );
						update_option( self::OPTION_LOG_THROTTLE, $log_throttle, false );
					}

					if ( $max_records > 0 ) {
						self::prune_history_table( $max_records );
					}
					self::update_blocklist_file();

					wp_send_json_success(
						array(
							'message'      => __( 'Settings saved.', 'chout-all-in-one' ),
							'max_records'  => $max_records,
							'log_throttle' => $log_throttle,
						)
					);
					break;

				case 'clear_block_history':
					self::clear_block_history();
					wp_send_json_success( array( 'message' => __( 'Block history cleared.', 'chout-all-in-one' ) ) );
					break;

				case 'delete_history_entries':
					$ids = isset( $_POST['indexes'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['indexes'] ) ) ) : array();
					if ( empty( $ids ) ) {
						wp_send_json_error( array( 'message' => __( 'No entries selected.', 'chout-all-in-one' ) ) );
					}

					self::delete_history_entries_by_ids( $ids );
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

		public static function get_whitelisted_ips() {
			$ips = get_option( self::OPTION_WHITELIST_IPS, array() );
			return is_array( $ips ) ? $ips : array();
		}

		public static function get_block_history() {
			global $wpdb;

			self::maybe_upgrade_history_table();

			if ( ! self::history_table_exists() ) {
				return array();
			}

			$table_name  = self::get_history_table_name();
			$max_records = self::get_max_history_records();

			if ( $max_records > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, ip, blocked_at, url, user_agent FROM {$table_name} ORDER BY id DESC LIMIT %d", $max_records ), ARRAY_A );
			} else {
				// Cap UI fetch at 5000 rows even if unlimited storage is enabled to prevent browser/PHP OOM.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( "SELECT id, ip, blocked_at, url, user_agent FROM {$table_name} ORDER BY id DESC LIMIT 5000", ARRAY_A );
			}

			if ( ! is_array( $rows ) ) {
				return array();
			}

			$history = array();
			foreach ( $rows as $row ) {
				$history[] = array(
					'id'         => intval( $row['id'] ),
					'ip'         => (string) $row['ip'],
					'date'       => (string) $row['blocked_at'],
					'url'        => (string) $row['url'],
					'user_agent' => (string) $row['user_agent'],
				);
			}

			return $history;
		}

		public static function clear_block_history() {
			global $wpdb;

			if ( self::history_table_exists() ) {
				$table_name = self::get_history_table_name();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "TRUNCATE TABLE {$table_name}" );
			}
			delete_option( self::OPTION_BLOCK_HISTORY );
		}

		public static function delete_history_entries_by_ids( $ids ) {
			global $wpdb;

			$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
			if ( empty( $ids ) || ! self::history_table_exists() ) {
				return;
			}

			$table_name   = self::get_history_table_name();
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE id IN ({$placeholders})", $ids ) );
		}

		public static function get_max_history_records() {
			$val = get_option( self::OPTION_MAX_HISTORY, self::MAX_HISTORY_RECORDS );
			if ( '' === $val || false === $val || ! is_numeric( $val ) ) {
				return self::MAX_HISTORY_RECORDS;
			}
			$limit = intval( $val );
			return $limit >= 0 ? $limit : self::MAX_HISTORY_RECORDS;
		}

		public static function get_log_throttle_seconds() {
			$val = get_option( self::OPTION_LOG_THROTTLE, self::LOG_THROTTLE_SECONDS );
			if ( '' === $val || false === $val || ! is_numeric( $val ) ) {
				return self::LOG_THROTTLE_SECONDS;
			}
			$seconds = intval( $val );
			return $seconds >= 0 ? $seconds : self::LOG_THROTTLE_SECONDS;
		}

		public static function log_blocked_ip( $ip, $compiled_meta = array() ) {
			global $wpdb;

			$has_compiled_meta = is_array( $compiled_meta ) && ! empty( $compiled_meta );
			$table_ready       = $has_compiled_meta && ! empty( $compiled_meta['history_db_ready'] );

			if ( ! $table_ready && ! self::history_table_exists() ) {
				self::create_history_table();
			}

			$table_name   = self::get_history_table_name();
			$now_mysql    = current_time( 'mysql' );
			$now_ts       = strtotime( $now_mysql );
			$raw_throttle = ( $has_compiled_meta && isset( $compiled_meta['log_throttle'] ) )
				? intval( $compiled_meta['log_throttle'] )
				: self::get_log_throttle_seconds();
			$throttle     = intval( apply_filters( 'chout_aio_block_log_throttle_seconds', $raw_throttle ) );

			// Throttle duplicate log writes from the same IP within the cooldown window (default 3s).
			if ( $throttle > 0 && false !== $now_ts ) {
				$cutoff = date( 'Y-m-d H:i:s', $now_ts - $throttle ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$recent = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table_name} WHERE ip = %s AND blocked_at >= %s LIMIT 1", $ip, $cutoff ) );
				if ( $recent ) {
					return;
				}
			}

			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 2048 ) : '';
			$user_agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 1024 ) : '';

			$row_data = array(
				'ip'         => substr( $ip, 0, 45 ),
				'blocked_at' => $now_mysql,
				'url'        => $request_uri,
				'user_agent' => $user_agent,
			);

			$inserted = $wpdb->insert( $table_name, $row_data, array( '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( false === $inserted ) {
				self::create_history_table();
				$wpdb->insert( $table_name, $row_data, array( '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			}

			// Prune probabilistically (~1 in 50 inserts) during live traffic to avoid heavy OFFSET queries under DDoS.
			$max_records = ( $has_compiled_meta && isset( $compiled_meta['max_history'] ) )
				? intval( $compiled_meta['max_history'] )
				: self::get_max_history_records();
			if ( $max_records > 0 && 1 === mt_rand( 1, 50 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
				self::prune_history_table( $max_records );
			}
		}

		public static function fetch_aio_ips( $force = false, $return_wp_error = false ) {
			if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
				return array();
			}

			$cached = get_transient( self::TRANSIENT_AIO_IPS );
			if ( ! $force && false !== $cached ) {
				return $cached;
			}

			$response = wp_remote_get( self::AIO_IPS_URL, array( 'timeout' => 15 ) );
			if ( is_wp_error( $response ) ) {
				if ( $return_wp_error ) {
					return $response;
				}
				return is_array( $cached ) ? $cached : array();
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				if ( $return_wp_error ) {
					return new WP_Error(
						'aio_sync_http_error',
						/* translators: %d: HTTP status code */
						sprintf( __( 'Failed to fetch AIO Blocklist (HTTP %d).', 'chout-all-in-one' ), $code )
					);
				}
				return is_array( $cached ) ? $cached : array();
			}

			$body  = wp_remote_retrieve_body( $response );
			$body  = str_replace( array( "\r\n", "\r" ), "\n", $body );
			$lines = explode( "\n", $body );
			$ips   = array();

			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( '' !== $line && 0 !== strpos( $line, '#' ) && self::is_valid_ip_or_partial( $line ) ) {
					$ips[] = self::format_ip_for_storage( $line );
				}
			}

			$ips = array_values( array_unique( $ips ) );
			set_transient( self::TRANSIENT_AIO_IPS, $ips, 6 * HOUR_IN_SECONDS );
			update_option( self::OPTION_LAST_SYNC, current_time( 'mysql' ), false );

			return $ips;
		}

		public static function get_aio_ips() {
			if ( ! get_option( self::OPTION_USE_AIO_IPS, false ) ) {
				return array();
			}

			static $runtime_ips = null;
			if ( null !== $runtime_ips ) {
				return $runtime_ips;
			}

			$ips = get_transient( self::TRANSIENT_AIO_IPS );
			if ( false === $ips ) {
				$ips         = self::fetch_aio_ips();
				$runtime_ips = is_array( $ips ) ? $ips : array();
				self::update_blocklist_file();
				return $runtime_ips;
			}

			$runtime_ips = is_array( $ips ) ? $ips : array();
			return $runtime_ips;
		}

		public static function get_all_blocked_ips() {
			$custom_ips = array_keys( self::get_custom_ips() );
			$aio_ips    = self::get_aio_ips();
			return array_values( array_unique( array_merge( $custom_ips, $aio_ips ) ) );
		}

		// --- Validation & Normalization (IPv4, IPv6, Partial Prefixes, CIDR) ---

		public static function is_valid_cidr( $cidr ) {
			if ( ! is_string( $cidr ) || substr_count( $cidr, '/' ) !== 1 ) {
				return false;
			}

			list( $subnet, $prefix_str ) = explode( '/', trim( $cidr ), 2 );
			$subnet                      = trim( $subnet );
			$prefix_str                  = trim( $prefix_str );

			if ( '' === $prefix_str || ! ctype_digit( $prefix_str ) ) {
				return false;
			}

			$prefix_len = intval( $prefix_str );

			if ( filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				// Disallow /0 to prevent accidentally blocking the entire IPv4 space.
				return ( $prefix_len >= 1 && $prefix_len <= 32 );
			}

			if ( filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				// Disallow /0 to prevent accidentally blocking the entire IPv6 space.
				return ( $prefix_len >= 1 && $prefix_len <= 128 );
			}

			return false;
		}

		public static function normalize_cidr( $cidr ) {
			list( $subnet, $prefix_str ) = explode( '/', trim( $cidr ), 2 );
			$subnet                      = self::normalize_ip( $subnet );
			$prefix_len                  = intval( trim( $prefix_str ) );

			if ( '' === $subnet || ! function_exists( 'inet_pton' ) || ! function_exists( 'inet_ntop' ) ) {
				return strtolower( trim( $cidr ) );
			}

			$bin = inet_pton( $subnet );
			if ( false === $bin ) {
				return $subnet . '/' . $prefix_len;
			}

			$len        = strlen( $bin );
			$full_bytes = intdiv( $prefix_len, 8 );
			$rem_bits   = $prefix_len % 8;
			$masked     = '';

			for ( $i = 0; $i < $len; $i++ ) {
				if ( $i < $full_bytes ) {
					$masked .= $bin[ $i ];
				} elseif ( $i === $full_bytes && $rem_bits > 0 ) {
					$mask    = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
					$masked .= chr( ord( $bin[ $i ] ) & $mask );
				} else {
					$masked .= "\0";
				}
			}

			$canonical_subnet = inet_ntop( $masked );
			if ( false === $canonical_subnet ) {
				return $subnet . '/' . $prefix_len;
			}

			return strtolower( $canonical_subnet ) . '/' . $prefix_len;
		}

		public static function is_valid_ip_or_partial( $ip ) {
			$ip = trim( (string) $ip );
			if ( '' === $ip ) {
				return false;
			}

			// 1. CIDR range check (e.g. 145.223.128.0/18 or 2a0e:d604:1::/48)
			if ( strpos( $ip, '/' ) !== false ) {
				return self::is_valid_cidr( $ip );
			}

			// 2. Full IPv4 or IPv6 check BEFORE trimming trailing colons/dots!
			//    This preserves valid IPv6 addresses ending with '::' (e.g. 2001:41d0:2:8aa0::).
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return true;
			}

			// 3. Partial IPv6 prefix check (e.g. 2001:41d0:2: or 2a0e:d604)
			if ( strpos( $ip, ':' ) !== false ) {
				// Reject double-colon in partial (if it were a valid full IPv6, step 2 already returned true).
				if ( strpos( $ip, '::' ) !== false ) {
					return false;
				}
				$trimmed = rtrim( $ip, ':' );
				if ( '' === $trimmed || ! preg_match( '/^[0-9a-fA-F:]+$/', $trimmed ) ) {
					return false;
				}
				$parts = explode( ':', $trimmed );
				if ( count( $parts ) < 1 || count( $parts ) > 7 ) {
					return false;
				}
				foreach ( $parts as $part ) {
					if ( '' === $part || strlen( $part ) > 4 || ! ctype_xdigit( $part ) ) {
						return false;
					}
				}
				return true;
			}

			// 4. Partial IPv4 prefix check (e.g. 206.189. or 206.189)
			$trimmed = rtrim( $ip, '.' );
			if ( '' === $trimmed ) {
				return false;
			}
			if ( strpos( $trimmed, '.' ) !== false || ctype_digit( $trimmed ) ) {
				$parts = explode( '.', $trimmed );
				if ( count( $parts ) > 0 && count( $parts ) <= 4 ) {
					foreach ( $parts as $part ) {
						if ( '' === $part || ! ctype_digit( $part ) || intval( $part ) < 0 || intval( $part ) > 255 ) {
							return false;
						}
					}
					return true;
				}
			}

			return false;
		}

		public static function format_ip_for_storage( $ip ) {
			$ip = trim( (string) $ip );

			// 1. CIDR range
			if ( strpos( $ip, '/' ) !== false && self::is_valid_cidr( $ip ) ) {
				return self::normalize_cidr( $ip );
			}

			// 2. Full IPv4 or IPv6 FIRST (before any rtrim) and canonicalize via normalize_ip().
			//    Fixes both '2001:41d0:2:8aa0::' corruption and un-normalized uppercase/zero-padded IPv6 mismatch.
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return self::normalize_ip( $ip );
			}

			// 3. Partial IPv6 prefix: lowercase and strip leading zeros per hextet so it matches canonical IPv6.
			if ( strpos( $ip, ':' ) !== false ) {
				$trimmed = rtrim( $ip, ':' );
				$parts   = explode( ':', strtolower( $trimmed ) );
				$norm    = array();
				foreach ( $parts as $part ) {
					$stripped = ltrim( $part, '0' );
					$norm[]   = ( '' === $stripped ) ? '0' : $stripped;
				}
				return implode( ':', $norm ) . ':';
			}

			// 4. Partial IPv4 prefix
			$trimmed = rtrim( $ip, '.' );
			$parts   = explode( '.', $trimmed );
			$norm    = array();
			foreach ( $parts as $part ) {
				$norm[] = strval( intval( $part ) );
			}
			if ( count( $norm ) === 4 ) {
				return implode( '.', $norm );
			}

			return implode( '.', $norm ) . '.';
		}

		// --- Core IP Matching & Blocking Logic ---

		/**
		 * Normalize an IP address (strips IPv4-mapped IPv6 prefix and canonicalizes IPv6).
		 *
		 * @param string $ip Raw IP address.
		 * @return string Valid normalized IP or empty string if invalid.
		 */
		public static function normalize_ip( $ip ) {
			$ip = trim( (string) $ip );
			if ( '' === $ip ) {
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
		public static function ip_bin_in_cidr( $ip_bin, $cidr ) {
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

			if ( '' === $remote_addr ) {
				return '';
			}

			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_cloudflare_ip( $remote_addr ) ) {
				$cf_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
				if ( strpos( $cf_ip, ',' ) !== false ) {
					$cf_parts = explode( ',', $cf_ip );
					$cf_ip    = $cf_parts[0];
				}
				$cf_ip = self::normalize_ip( $cf_ip );
				if ( '' !== $cf_ip ) {
					return $cf_ip;
				}
			}

			return $remote_addr;
		}

		/**
		 * Built-in server & loopback IPs that must never be blocked.
		 *
		 * @return array
		 */
		public static function get_runtime_protected_ips() {
			$protected = array( '127.0.0.1', '::1' );

			if ( ! empty( $_SERVER['SERVER_ADDR'] ) ) {
				$server_addr = self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) );
				if ( '' !== $server_addr ) {
					$protected[] = $server_addr;
				}
			}

			$protected = apply_filters( 'chout_aio_protected_ips', $protected );
			return is_array( $protected ) ? array_values( array_unique( $protected ) ) : array( '127.0.0.1', '::1' );
		}

		/**
		 * Check if a normalized IP matches a single stored rule (exact, partial prefix, or CIDR).
		 *
		 * @param string $ip   Normalized IPv4 or IPv6 address.
		 * @param string $rule Stored rule from format_ip_for_storage().
		 * @return bool
		 */
		public static function ip_matches_rule( $ip, $rule ) {
			if ( '' === $ip || '' === $rule ) {
				return false;
			}

			if ( $ip === $rule ) {
				return true;
			}

			if ( strpos( $rule, '/' ) !== false ) {
				if ( ! function_exists( 'inet_pton' ) ) {
					return false;
				}
				$ip_bin = inet_pton( $ip );
				return ( false !== $ip_bin ) && self::ip_bin_in_cidr( $ip_bin, $rule );
			}

			$last_char = substr( $rule, -1 );
			if ( '.' === $last_char && strpos( $ip, '.' ) !== false ) {
				return ( strpos( $ip, $rule ) === 0 );
			}

			if ( ':' === $last_char && '::' !== substr( $rule, -2 ) && strpos( $ip, ':' ) !== false ) {
				$expanded = self::expand_ipv6_hextets( $ip );
				if ( ! empty( $expanded ) ) {
					$check = '';
					foreach ( $expanded as $hextet ) {
						$check .= $hextet . ':';
						if ( $check === $rule ) {
							return true;
						}
					}
				}
				return false;
			}

			return false;
		}

		/**
		 * Prevent admin from accidentally blocking their own current IP, server IP, or localhost.
		 *
		 * @param string $rule Formatted IP/prefix/CIDR rule.
		 * @return bool True if the rule would match a protected IP or current admin IP.
		 */
		public static function rule_matches_protected_self( $rule ) {
			$targets    = self::get_runtime_protected_ips();
			$current_ip = self::get_client_ip();
			if ( '' !== $current_ip ) {
				$targets[] = $current_ip;
			}

			foreach ( array_unique( $targets ) as $target_ip ) {
				if ( self::ip_matches_rule( $target_ip, $rule ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Expand a normalized IPv6 address into 8 unpadded lowercase hex hextets
		 * so prefix matching works reliably even across '::' zero-compressed segments.
		 *
		 * @param string $ipv6 Normalized IPv6 address.
		 * @return array
		 */
		private static function expand_ipv6_hextets( $ipv6 ) {
			if ( ! function_exists( 'inet_pton' ) ) {
				return array();
			}
			$bin = inet_pton( $ipv6 );
			if ( false === $bin || strlen( $bin ) !== 16 ) {
				return array();
			}
			$unpacked = unpack( 'n8', $bin );
			if ( ! is_array( $unpacked ) ) {
				return array();
			}
			$hextets = array();
			foreach ( $unpacked as $val ) {
				$hextets[] = dechex( $val );
			}
			return $hextets;
		}

		/**
		 * Match a normalized IP against a compiled structure {exact, cidrs_v4, cidrs_v6}.
		 *
		 * @param string $user_ip  Normalized IPv4 or IPv6.
		 * @param array  $exact    Hash map of exact IPs and partial prefixes => 1.
		 * @param array  $cidrs_v4 List of IPv4 CIDRs.
		 * @param array  $cidrs_v6 List of IPv6 CIDRs.
		 * @return bool
		 */
		public static function ip_matches_compiled_list( $user_ip, $exact, $cidrs_v4, $cidrs_v6 ) {
			// 1. Exact O(1) hash lookup
			if ( isset( $exact[ $user_ip ] ) ) {
				return true;
			}

			$is_ipv4 = ( strpos( $user_ip, '.' ) !== false );

			// 2. Partial prefix O(1) hash lookups
			if ( $is_ipv4 ) {
				$parts    = explode( '.', $user_ip );
				$check_ip = '';
				// Only check 1..3 octet prefixes (4 octets already checked as exact above)
				$limit = min( 3, count( $parts ) );
				for ( $i = 0; $i < $limit; $i++ ) {
					$check_ip .= $parts[ $i ] . '.';
					if ( isset( $exact[ $check_ip ] ) ) {
						return true;
					}
				}
			} elseif ( strpos( $user_ip, ':' ) !== false ) {
				$hextets  = self::expand_ipv6_hextets( $user_ip );
				$check_ip = '';
				$limit    = min( 7, count( $hextets ) );
				for ( $i = 0; $i < $limit; $i++ ) {
					$check_ip .= $hextets[ $i ] . ':';
					if ( isset( $exact[ $check_ip ] ) ) {
						return true;
					}
				}
			}

			// 3. CIDR range checks (only for the matching IP family)
			$cidrs = $is_ipv4 ? $cidrs_v4 : $cidrs_v6;
			if ( ! empty( $cidrs ) && function_exists( 'inet_pton' ) ) {
				$ip_bin = inet_pton( $user_ip );
				if ( false !== $ip_bin ) {
					foreach ( $cidrs as $cidr ) {
						if ( self::ip_bin_in_cidr( $ip_bin, $cidr ) ) {
							return true;
						}
					}
				}
			}

			return false;
		}

		/**
		 * Auto-whitelist the current admin IP if enabling/syncing AIO Blocklist would otherwise block them.
		 *
		 * @return bool True if the current IP was added to the whitelist.
		 */
		private static function maybe_protect_current_admin_ip() {
			$current_ip = self::get_client_ip();
			if ( '' === $current_ip ) {
				return false;
			}

			if ( in_array( $current_ip, self::get_runtime_protected_ips(), true ) ) {
				return false;
			}

			$whitelisted = self::get_whitelisted_ips();
			foreach ( $whitelisted as $wl_rule ) {
				if ( self::ip_matches_rule( $current_ip, $wl_rule ) ) {
					return false;
				}
			}

			$blocked_rules = self::get_all_blocked_ips();
			foreach ( $blocked_rules as $block_rule ) {
				if ( self::ip_matches_rule( $current_ip, $block_rule ) ) {
					$whitelisted[] = $current_ip;
					$whitelisted   = array_values( array_unique( $whitelisted ) );
					update_option( self::OPTION_WHITELIST_IPS, $whitelisted, false );
					return true;
				}
			}

			return false;
		}

		/**
		 * Verify whether Early Blocking MU-Plugin should run for the current site request.
		 *
		 * @return bool
		 */
		public static function is_early_blocking_active() {
			if ( ! get_option( self::OPTION_EARLY_MU_PLUGIN, false ) ) {
				return false;
			}

			$features = get_option( 'chout_aio_features', array() );
			if ( ! is_array( $features ) || empty( $features['block-ips'] ) ) {
				return false;
			}

			$main_plugin_file = dirname( __DIR__ ) . '/chout-all-in-one.php';
			$plugin_basename  = function_exists( 'plugin_basename' ) ? plugin_basename( $main_plugin_file ) : 'chout-all-in-one/chout-all-in-one.php';
			$active_plugins   = (array) get_option( 'active_plugins', array() );
			if ( in_array( $plugin_basename, $active_plugins, true ) ) {
				return true;
			}

			if ( function_exists( 'is_multisite' ) && is_multisite() ) {
				$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
				if ( isset( $network_plugins[ $plugin_basename ] ) ) {
					return true;
				}
			}

			return false;
		}

		public static function check_and_block_ip() {
			// Skip if already checked earlier by the MU-Plugin drop-in.
			if ( defined( 'CHOUT_AIO_IP_CHECKED' ) ) {
				return;
			}

			// Do not block in CLI
			if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_is_cli' ) && wp_is_cli() ) || php_sapi_name() === 'cli' ) {
				return;
			}

			$user_ip = self::get_client_ip();
			if ( '' === $user_ip ) {
				return;
			}

			// Always allow server IP and loopback (protects wp-cron, Wordfence scans, localhost).
			if ( in_array( $user_ip, self::get_runtime_protected_ips(), true ) ) {
				define( 'CHOUT_AIO_IP_CHECKED', true );
				return;
			}

			$file_path = self::get_blocklist_file_path();

			// Auto-rebuild blocklist file if missing (e.g., after site migration or fresh enable).
			if ( ! file_exists( $file_path ) ) {
				$has_data = get_option( self::OPTION_USE_AIO_IPS, false ) || ! empty( self::get_custom_ips() ) || ! empty( self::get_whitelisted_ips() );
				if ( $has_data && ! get_transient( self::TRANSIENT_REBUILD_LOCK ) ) {
					set_transient( self::TRANSIENT_REBUILD_LOCK, 1, 60 );
					self::update_blocklist_file();
				}
				if ( ! file_exists( $file_path ) ) {
					return;
				}
			}

			$data = require $file_path;

			if ( empty( $data ) || ! is_array( $data ) ) {
				return;
			}

			// Support both compiled v2 format and legacy v1 flat associative array.
			if ( isset( $data['version'] ) && intval( $data['version'] ) >= 2 ) {
				$wl = isset( $data['whitelist'] ) && is_array( $data['whitelist'] ) ? $data['whitelist'] : array();
				if (
					self::ip_matches_compiled_list(
						$user_ip,
						isset( $wl['exact'] ) ? $wl['exact'] : array(),
						isset( $wl['cidrs_v4'] ) ? $wl['cidrs_v4'] : array(),
						isset( $wl['cidrs_v6'] ) ? $wl['cidrs_v6'] : array()
					)
				) {
					define( 'CHOUT_AIO_IP_CHECKED', true );
					return;
				}

				$is_blocked = self::ip_matches_compiled_list(
					$user_ip,
					isset( $data['exact'] ) ? $data['exact'] : array(),
					isset( $data['cidrs_v4'] ) ? $data['cidrs_v4'] : array(),
					isset( $data['cidrs_v6'] ) ? $data['cidrs_v6'] : array()
				);
			} else {
				// Legacy v1 flat array: check exact/partial and trigger async upgrade on next compile.
				$is_blocked = self::ip_matches_compiled_list( $user_ip, $data, array(), array() );
			}

			define( 'CHOUT_AIO_IP_CHECKED', true );

			if ( $is_blocked ) {
				self::log_blocked_ip( $user_ip, $data );
				self::send_blocked_response();
			}
		}

		/**
		 * Send a fast, uncached HTTP 403 Forbidden response without requiring init/textdomain.
		 */
		public static function send_blocked_response() {
			if ( function_exists( 'status_header' ) ) {
				status_header( 403 );
			} else {
				http_response_code( 403 );
			}

			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}

			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>403 Forbidden - Access Denied</title><style>body{margin:0;padding:40px 20px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0e0e0e;color:#e5e5e5;display:flex;align-items:center;justify-content:center;min-height:100vh;box-sizing:border-box}.box{max-width:460px;padding:32px;background:#161616;border:1px solid #2b2b2b;border-radius:10px;text-align:center}h1{margin:0 0 12px;font-size:22px;color:#fff}p{margin:0;font-size:14px;line-height:1.6;color:#a3a3a3}</style></head><body><div class="box"><h1>403 - Access Denied</h1><p>You have been blocked from accessing this website.</p></div></body></html>';
			exit;
		}

		// --- Compiling Blocklist File (Atomic Write + OPcache Invalidation) ---

		private static function compile_rule_list( $rules ) {
			$exact    = array();
			$cidrs_v4 = array();
			$cidrs_v6 = array();

			foreach ( $rules as $raw ) {
				$raw = trim( (string) $raw );
				if ( '' === $raw || ! self::is_valid_ip_or_partial( $raw ) ) {
					continue;
				}
				$formatted = self::format_ip_for_storage( $raw );
				if ( strpos( $formatted, '/' ) !== false ) {
					list( $subnet, $prefix ) = explode( '/', $formatted, 2 );
					$prefix_int              = intval( $prefix );
					// Promote single-host CIDRs (/32 IPv4 or /128 IPv6) to O(1) exact hash map.
					if ( strpos( $subnet, ':' ) !== false ) {
						if ( 128 === $prefix_int ) {
							$exact[ $subnet ] = 1;
						} else {
							$cidrs_v6[ $formatted ] = $formatted;
						}
					} else {
						if ( 32 === $prefix_int ) {
							$exact[ $subnet ] = 1;
						} else {
							$cidrs_v4[ $formatted ] = $formatted;
						}
					}
				} else {
					$exact[ $formatted ] = 1;
				}
			}

			return array(
				'exact'    => $exact,
				'cidrs_v4' => array_values( $cidrs_v4 ),
				'cidrs_v6' => array_values( $cidrs_v6 ),
			);
		}

		private static function write_file_atomically( $file_path, $content ) {
			$dir = dirname( $file_path );
			if ( ! is_dir( $dir ) && function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $dir );
			}

			$pid      = function_exists( 'getmypid' ) ? getmypid() : 0;
			$tmp_path = $file_path . '.tmp.' . $pid . '.' . uniqid( '', true );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = @file_put_contents( $tmp_path, $content, LOCK_EX );
			if ( false === $written ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $tmp_path );
				return false;
			}

			// Atomic swap on POSIX/Linux; fallback unlink+rename for Windows/WAMP.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$renamed = @rename( $tmp_path, $file_path );
			if ( ! $renamed ) {
				if ( file_exists( $file_path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					@unlink( $file_path );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$renamed = @rename( $tmp_path, $file_path );
				if ( ! $renamed ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					@unlink( $tmp_path );
					return false;
				}
			}

			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $file_path, true );
			}

			return true;
		}

		private static function ensure_protected_storage_dir() {
			$dir = self::get_storage_dir_path();
			if ( ! is_dir( $dir ) && function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $dir );
			}

			if ( is_dir( $dir ) ) {
				$index_file = trailingslashit( $dir ) . 'index.php';
				if ( ! file_exists( $index_file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					@file_put_contents( $index_file, "<?php\n// Silence is golden.\n", LOCK_EX );
				}

				$htaccess_file = trailingslashit( $dir ) . '.htaccess';
				if ( ! file_exists( $htaccess_file ) ) {
					$rules = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					@file_put_contents( $htaccess_file, $rules, LOCK_EX );
				}
			}

			// Clean up legacy predictable file path in uploads root if present.
			$legacy_path = self::get_legacy_blocklist_file_path();
			if ( file_exists( $legacy_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $legacy_path );
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $legacy_path, true );
				}
			}
		}

		public static function update_blocklist_file() {
			self::ensure_protected_storage_dir();

			$file_path      = self::get_blocklist_file_path();
			$blocked_rules  = self::get_all_blocked_ips();
			$wl_rules       = array_merge( self::get_runtime_protected_ips(), self::get_whitelisted_ips() );
			$compiled_block = self::compile_rule_list( $blocked_rules );
			$compiled_wl    = self::compile_rule_list( $wl_rules );

			$export_data = array(
				'version'          => self::BLOCKLIST_FORMAT_VERSION,
				'whitelist'        => $compiled_wl,
				'exact'            => $compiled_block['exact'],
				'cidrs_v4'         => $compiled_block['cidrs_v4'],
				'cidrs_v6'         => $compiled_block['cidrs_v6'],
				'max_history'      => self::get_max_history_records(),
				'log_throttle'     => self::get_log_throttle_seconds(),
				'history_db_ready' => self::history_table_exists(),
			);

			$file_content  = "<?php\n";
			$file_content .= "// Auto-generated by Chout All in One. Do not edit directly.\n";
			$file_content .= "if ( ! defined( 'ABSPATH' ) ) exit;\n";
			$file_content .= 'return ' . var_export( $export_data, true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

			return self::write_file_atomically( $file_path, $file_content );
		}

		// --- Optional Early MU-Plugin Drop-In ---

		public static function is_mu_plugin_installed() {
			return file_exists( self::get_mu_plugin_file_path() );
		}

		public static function install_mu_plugin() {
			$mu_path = self::get_mu_plugin_file_path();
			$mu_dir  = dirname( $mu_path );

			if ( ! is_dir( $mu_dir ) ) {
				if ( ! wp_mkdir_p( $mu_dir ) ) {
					return new WP_Error( 'mu_dir_failed', __( 'Could not create wp-content/mu-plugins directory. Check file permissions.', 'chout-all-in-one' ) );
				}
			}

			if ( ! wp_is_writable( $mu_dir ) ) {
				return new WP_Error( 'mu_dir_not_writable', __( 'wp-content/mu-plugins is not writable. Check file permissions.', 'chout-all-in-one' ) );
			}

			$block_ips_file = __FILE__;

			$stub = "<?php\n"
				. "/**\n"
				. " * Plugin Name: Chout AIO - Early IP Blocker (MU Drop-in)\n"
				. " * Description: Auto-generated by Chout All in One to block malicious IPs before regular plugins and themes load.\n"
				. " */\n"
				. "if ( ! defined( 'ABSPATH' ) ) {\n"
				. "\texit;\n"
				. "}\n\n"
				. "\$chout_aio_block_ips_file = " . var_export( $block_ips_file, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				. "if ( is_readable( \$chout_aio_block_ips_file ) ) {\n"
				. "\trequire_once \$chout_aio_block_ips_file;\n"
				. "\tif ( class_exists( 'Chout_AIO_Block_IPs' ) && Chout_AIO_Block_IPs::is_early_blocking_active() ) {\n"
				. "\t\tChout_AIO_Block_IPs::check_and_block_ip();\n"
				. "\t}\n"
				. "}\n";

			if ( ! self::write_file_atomically( $mu_path, $stub ) ) {
				return new WP_Error( 'mu_write_failed', __( 'Failed to write MU-Plugin file.', 'chout-all-in-one' ) );
			}

			return true;
		}

		public static function remove_mu_plugin() {
			$mu_path = self::get_mu_plugin_file_path();
			if ( file_exists( $mu_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $mu_path );
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $mu_path, true );
				}
			}
		}

		// --- Settings Page ---

		public static function settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'chout-all-in-one' ) );
			}

			self::maybe_upgrade_history_table();

			$use_aio_ips    = get_option( self::OPTION_USE_AIO_IPS, false );
			$aio_ips        = self::get_aio_ips();
			$aio_count      = count( $aio_ips );
			$last_sync      = get_option( self::OPTION_LAST_SYNC, '' );
			$early_mu       = self::is_mu_plugin_installed();
			$whitelisted    = self::get_whitelisted_ips();
			$current_ip     = self::get_client_ip();
			$protected_ips  = self::get_runtime_protected_ips();
			$custom_ips     = self::get_custom_ips();
			$block_history  = self::get_block_history();
			$history_count  = count( $block_history );
			$max_history    = self::get_max_history_records();
			$log_throttle   = self::get_log_throttle_seconds();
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

					<!-- Horizontal Tab Navigation -->
					<nav class="caio-tabs-nav" role="tablist" aria-label="<?php esc_attr_e( 'Block IPs sections', 'chout-all-in-one' ); ?>">
						<button type="button" class="caio-tab-btn is-active" id="caio-tab-btn-aio-blocklist" role="tab" aria-selected="true" aria-controls="caio-tab-aio-blocklist" data-tab="aio-blocklist">
							<span class="dashicons dashicons-shield"></span>
							<span><?php esc_html_e( 'AIO Blocklist', 'chout-all-in-one' ); ?></span>
						</button>
						<button type="button" class="caio-tab-btn" id="caio-tab-btn-custom-lists" role="tab" aria-selected="false" aria-controls="caio-tab-custom-lists" data-tab="custom-lists">
							<span class="dashicons dashicons-list-view"></span>
							<span><?php esc_html_e( 'Custom Lists', 'chout-all-in-one' ); ?></span>
						</button>
						<button type="button" class="caio-tab-btn" id="caio-tab-btn-block-history" role="tab" aria-selected="false" aria-controls="caio-tab-block-history" data-tab="block-history">
							<span class="dashicons dashicons-backup"></span>
							<span><?php esc_html_e( 'Block History', 'chout-all-in-one' ); ?></span>
							<span id="caio_tab_history_count" class="caio-tab-badge" <?php echo $history_count > 0 ? '' : 'style="display:none;"'; ?>><?php echo esc_html( $history_count ); ?></span>
						</button>
					</nav>

					<!-- Tab 1: AIO Blocklist -->
					<div id="caio-tab-aio-blocklist" class="caio-tab-panel is-active" role="tabpanel" aria-labelledby="caio-tab-btn-aio-blocklist" data-tab-panel="aio-blocklist">
					<!-- AIO Blocklist & Protection Mode -->
					<div class="caio-card">
						<h2>AIO Blocklist</h2>

						<p><?php esc_html_e( 'Use the community-provided blacklist to block known malicious IPs automatically (auto-syncs every 6 hours).', 'chout-all-in-one' ); ?></p>

						<div class="caio-switch-stack">
							<label class="caio-switch">
								<input type="checkbox" id="caio_use_aio_ips" <?php checked( $use_aio_ips ); ?>>
								<?php esc_html_e( 'Use the IP address list detected by AIO.', 'chout-all-in-one' ); ?>
							</label>

							<label class="caio-switch caio-switch-secondary" title="<?php esc_attr_e( 'Installs a lightweight MU-Plugin drop-in so blocked IPs are rejected before other plugins and themes load.', 'chout-all-in-one' ); ?>">
								<input type="checkbox" id="caio_early_mu_plugin" <?php checked( $early_mu ); ?>>
								<?php esc_html_e( 'Early Blocking (Runs before other plugins & theme)', 'chout-all-in-one' ); ?>
							</label>
						</div>

						<div class="caio-aio-list-container" <?php echo $use_aio_ips ? '' : 'style="display:none;"'; ?>>
							<div class="caio-aio-header">
								<p>
									<strong><?php esc_html_e( 'AIO Provided IPs:', 'chout-all-in-one' ); ?></strong>
									<span id="caio_aio_count_badge" class="caio-meta-pill"><?php echo esc_html( number_format_i18n( $aio_count ) ); ?></span>
								</p>
								<button type="button" id="caio_sync_aio_btn" class="button button-secondary caio-icon-btn">
									<span class="dashicons dashicons-update"></span>
									<span><?php esc_html_e( 'Sync Now', 'chout-all-in-one' ); ?></span>
								</button>
							</div>
							<p class="caio-sync-meta">
								<?php esc_html_e( 'Last synced:', 'chout-all-in-one' ); ?>
								<span id="caio_last_sync_text"><?php echo $last_sync ? esc_html( $last_sync ) : esc_html__( 'Never', 'chout-all-in-one' ); ?></span>
							</p>
							<textarea id="caio_aio_ips_textarea" name="list-block-ips" readonly class="large-text" rows="5"><?php echo esc_textarea( implode( "\n", $aio_ips ) ); ?></textarea>
						</div>
					</div>
					</div><!-- /#caio-tab-aio-blocklist -->

					<!-- Tab 2: Custom Lists (Whitelist + Custom Blocklist) -->
					<div id="caio-tab-custom-lists" class="caio-tab-panel" role="tabpanel" aria-labelledby="caio-tab-btn-custom-lists" data-tab-panel="custom-lists" hidden>
					<!-- Whitelist IPs (Self-Lockout Protection) -->
					<div class="caio-card">
						<h2><?php esc_html_e( 'Whitelist IPs', 'chout-all-in-one' ); ?></h2>
						

						<p><?php esc_html_e( 'IPs, prefixes, or CIDR ranges listed here will never be blocked (overrides both AIO Blocklist and Custom Blocklist).', 'chout-all-in-one' ); ?></p>

						<div class="caio-whitelist-box">
							<div class="caio-whitelist-meta">
								<span>
									<?php esc_html_e( 'Auto-protected:', 'chout-all-in-one' ); ?>
									<code><?php echo esc_html( implode( ', ', $protected_ips ) ); ?></code>
								</span>
								<?php if ( ! empty( $current_ip ) ) : ?>
									<span>
										<?php esc_html_e( 'Your current IP:', 'chout-all-in-one' ); ?>
										<code id="caio_current_ip_display"><?php echo esc_html( $current_ip ); ?></code>
									</span>
								<?php endif; ?>
							</div>

							<textarea id="caio_whitelist_textarea" class="large-text" rows="4" placeholder="<?php esc_attr_e( "One IP, prefix, or CIDR per line, e.g.\n203.0.113.10\n198.51.100.25\n192.168.1.0/24", 'chout-all-in-one' ); ?>"><?php echo esc_textarea( implode( "\n", $whitelisted ) ); ?></textarea>

							<div class="caio-whitelist-actions">
								<?php if ( ! empty( $current_ip ) ) : ?>
									<button type="button" id="caio_add_my_ip_whitelist_btn" class="button button-secondary">
										<?php esc_html_e( 'Add My Current IP', 'chout-all-in-one' ); ?>
									</button>
								<?php endif; ?>
								<button type="button" id="caio_save_whitelist_btn" class="button button-primary">
									<?php esc_html_e( 'Save Whitelist', 'chout-all-in-one' ); ?>
								</button>
							</div>
						</div>
					</div>

					<hr class="hr-150">

					<!-- Custom IP Blocklist -->
					<div class="caio-card">
						<h2><?php esc_html_e( 'Custom IP Blocklist', 'chout-all-in-one' ); ?></h2>

						<p><?php esc_html_e( 'Add specific IPs, partial prefixes (e.g., 206.189.), or CIDR ranges (e.g., 145.223.128.0/18, 2a0e:d604:1::/48) you want to block.', 'chout-all-in-one' ); ?></p>

						<div class="caio-add-ip-form">
							<input type="text" id="caio_new_ip" placeholder="<?php esc_attr_e( 'IP, Prefix, or CIDR', 'chout-all-in-one' ); ?>" class="regular-text">
							<input type="text" id="caio_new_note" placeholder="<?php esc_attr_e( 'Note (Optional)', 'chout-all-in-one' ); ?>" class="regular-text">
							<button type="button" id="caio_add_ip_btn" class="button button-primary"><?php esc_html_e( 'Add IP', 'chout-all-in-one' ); ?></button>
							<button type="button" id="caio_toggle_bulk_add_btn" class="button button-secondary caio-icon-btn" aria-expanded="false" aria-controls="caio_bulk_add_panel">
								<span class="dashicons dashicons-editor-ul"></span>
								<span><?php esc_html_e( 'Bulk Add', 'chout-all-in-one' ); ?></span>
							</button>
							<button type="button" id="caio_upload_csv_btn" class="button button-secondary"><?php esc_html_e( 'Upload CSV', 'chout-all-in-one' ); ?></button>
							<input type="file" id="caio_csv_file" accept=".csv" style="display:none;">
						</div>
						<p class="description"><?php esc_html_e( 'Upload a CSV file containing IPs/CIDRs (Column 1: IP, Column 2: Note), or use Bulk Add to paste a list.', 'chout-all-in-one' ); ?></p>

						<div id="caio_bulk_add_panel" class="caio-bulk-add-panel" style="display:none;">
							<label for="caio_bulk_ips_textarea"><?php esc_html_e( 'Paste IPs, prefixes, or CIDRs (one per line; optional inline note after comma):', 'chout-all-in-one' ); ?></label>
							<textarea id="caio_bulk_ips_textarea" class="large-text" rows="6" placeholder="<?php esc_attr_e( "198.51.100.0/24, Scraper subnet\n203.0.113.45\n2001:db8:1::2", 'chout-all-in-one' ); ?>"></textarea>
							<div class="caio-bulk-add-actions">
								<input type="text" id="caio_bulk_default_note" placeholder="<?php esc_attr_e( 'Default Note for all lines (Optional)', 'chout-all-in-one' ); ?>" class="regular-text">
								<button type="button" id="caio_bulk_add_submit_btn" class="button button-primary"><?php esc_html_e( 'Add All IPs', 'chout-all-in-one' ); ?></button>
							</div>
						</div>

						<div class="caio-table-toolbar">
							<button type="button" id="caio_bulk_delete_btn" class="button button-secondary action" style="display:none;"><?php esc_html_e( 'Delete Selected', 'chout-all-in-one' ); ?></button>
							<input type="text" id="caio_search_ip" placeholder="<?php esc_attr_e( 'Search IPs...', 'chout-all-in-one' ); ?>">
						</div>

						<div style="overflow-x: auto;">
							<table class="wp-list-table widefat fixed striped" id="caio_ips_table">
								<thead>
									<tr>
										<td id="cb" class="column-cb check-column col-1">
											<input id="cb-select-all" type="checkbox">
										</td>
										<th scope="col" class="sortable desc col-2" data-sort="ip">
											<a href="#"><span><?php esc_html_e( 'IP Address', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" class="sortable desc col-3" data-sort="date">
											<a href="#"><span><?php esc_html_e( 'Date Added', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" class="col-4"><?php esc_html_e( 'Note', 'chout-all-in-one' ); ?></th>
										<th scope="col" class="col-5"><?php esc_html_e( 'Actions', 'chout-all-in-one' ); ?></th>
									</tr>
								</thead>
								<tbody id="the-list">
									<?php if ( empty( $custom_ips ) ) : ?>
										<tr class="no-items"><td class="colspanchange" colspan="5"><?php esc_html_e( 'No IPs added yet.', 'chout-all-in-one' ); ?></td></tr>
									<?php else : ?>
										<?php foreach ( $custom_ips as $ip => $data ) : ?>
											<tr data-ip="<?php echo esc_attr( $ip ); ?>">
												<th scope="row" class="check-column col-1">
													<input type="checkbox" name="ip[]" value="<?php echo esc_attr( $ip ); ?>">
												</th>
												<td class="ip-col col-2" title="<?php echo esc_attr( $ip ); ?>"><?php echo esc_html( $ip ); ?></td>
												<td class="date-col col-3"><?php echo esc_html( isset( $data['date'] ) ? $data['date'] : '' ); ?></td>
												<td class="note-col col-4"><?php echo esc_html( isset( $data['note'] ) ? $data['note'] : '' ); ?></td>
												<td class="col-5">
													<button type="button" class="button button-secondary caio-delete-btn" data-ip="<?php echo esc_attr( $ip ); ?>"><?php esc_html_e( 'Delete', 'chout-all-in-one' ); ?></button>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>
					</div>
					</div><!-- /#caio-tab-custom-lists -->

					<!-- Tab 3: Block History -->
					<div id="caio-tab-block-history" class="caio-tab-panel" role="tabpanel" aria-labelledby="caio-tab-btn-block-history" data-tab-panel="block-history" hidden>
					<!-- Block History -->
					<div class="caio-card" id="caio-history-card">
						<div class="caio-history-header">
							<h2>
								<?php esc_html_e( 'Block History', 'chout-all-in-one' ); ?>
							</h2>
						</div>

						<p>
							<?php esc_html_e( 'Records blocked access attempts in a dedicated database table.', 'chout-all-in-one' ); ?>
							<br>
							<?php esc_html_e( 'Set max records (0 = unlimited) and same-IP interval in seconds (0 = log every hit).', 'chout-all-in-one' ); ?>
						</p>

						<div class="caio-history-limit-bar">
							<div class="caio-history-setting-group">
								<label for="caio_max_history_records"><?php esc_html_e( 'Max records:', 'chout-all-in-one' ); ?></label>
								<div class="caio-number-stepper">
									<input type="number" id="caio_max_history_records" min="0" step="1" data-shift-step="100" value="<?php echo esc_attr( $max_history ); ?>" class="small-text">
									<div class="caio-stepper-btns" aria-hidden="true">
										<button type="button" class="caio-step-btn caio-step-up" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 4.5L5 1.5L8.5 4.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
										<button type="button" class="caio-step-btn caio-step-down" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 1.5L5 4.5L8.5 1.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
									</div>
								</div>
							</div>

							<div class="caio-history-setting-group">
								<label for="caio_log_throttle_seconds"><?php esc_html_e( 'Same-IP interval (s):', 'chout-all-in-one' ); ?></label>
								<div class="caio-number-stepper">
									<input type="number" id="caio_log_throttle_seconds" min="0" step="1" data-shift-step="10" value="<?php echo esc_attr( $log_throttle ); ?>" class="small-text">
									<div class="caio-stepper-btns" aria-hidden="true">
										<button type="button" class="caio-step-btn caio-step-up" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 4.5L5 1.5L8.5 4.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
										<button type="button" class="caio-step-btn caio-step-down" tabindex="-1">
											<svg viewBox="0 0 10 6" width="9" height="6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.5 1.5L5 4.5L8.5 1.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
										</button>
									</div>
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
										<th scope="col" class="sortable desc" data-sort="accessed" style="min-width:285px;">
											<a href="#"><span><?php esc_html_e( 'Accessed', 'chout-all-in-one' ); ?></span><span class="sorting-indicator"></span></a>
										</th>
										<th scope="col" style="width:100px;"><?php esc_html_e( 'Actions', 'chout-all-in-one' ); ?></th>
									</tr>
								</thead>
								<tbody id="history-list">
									<?php if ( empty( $block_history ) ) : ?>
										<tr class="no-items"><td class="colspanchange" colspan="5"><?php esc_html_e( 'No block history yet.', 'chout-all-in-one' ); ?></td></tr>
									<?php else : ?>
										<?php foreach ( $block_history as $entry ) :
											$entry_id   = isset( $entry['id'] ) ? intval( $entry['id'] ) : 0;
											$entry_ip   = isset( $entry['ip'] ) ? (string) $entry['ip'] : '';
											$entry_date = isset( $entry['date'] ) ? (string) $entry['date'] : '';
											$entry_url  = isset( $entry['url'] ) ? (string) $entry['url'] : '';
											$entry_ua   = isset( $entry['user_agent'] ) ? (string) $entry['user_agent'] : '';
											?>
											<tr class="hide"
												data-index="<?php echo esc_attr( $entry_id ); ?>"
												data-ip="<?php echo esc_attr( $entry_ip ); ?>"
												data-date="<?php echo esc_attr( $entry_date ); ?>"
												data-url="<?php echo esc_attr( $entry_url ); ?>"
												data-ua="<?php echo esc_attr( $entry_ua ); ?>">
												<th scope="row" class="check-column col-1">
													<input type="checkbox" name="history_index[]" value="<?php echo esc_attr( $entry_id ); ?>">
												</th>
												<td class="history-ip-col col-2" title="<?php echo esc_attr( $entry_ip ); ?>"><?php echo esc_html( $entry_ip ); ?></td>
												<td class="history-date-col col-3"><?php echo esc_html( $entry_date ); ?></td>
												<td class="history-url-col col-4">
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
												<td class="history-delete col-5">
													<button type="button" class="button button-secondary caio-history-delete-btn" data-index="<?php echo esc_attr( $entry_id ); ?>"><?php esc_html_e( 'Delete', 'chout-all-in-one' ); ?></button>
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
					</div><!-- /#caio-tab-block-history -->

				</div>
			</div>
			<?php
		}
	}
}
