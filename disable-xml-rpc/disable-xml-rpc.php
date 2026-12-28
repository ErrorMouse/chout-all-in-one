<?php
/**
 * Disable XML-RPC.
 *
 * @package Chout_All_In_One
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Chout_AIO_Disable_XML_RPC' ) ) {
	class Chout_AIO_Disable_XML_RPC {
		public static function init() {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'xmlrpc_methods', '__return_empty_array' );
			add_filter( 'pings_open', '__return_false', 999 );
			add_filter( 'wp_headers', array( __CLASS__, 'remove_x_pingback_header' ) );
		}

		public static function remove_x_pingback_header( $headers ) {
			if ( is_array( $headers ) && isset( $headers['X-Pingback'] ) ) {
				unset( $headers['X-Pingback'] );
			}
			return $headers;
		}
	}
}
