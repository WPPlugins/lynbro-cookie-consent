<?php
/**
 * WP-CLI: network settings, detection, declaration page.
 *
 *   wp lynbro-cookie network status
 *   wp lynbro-cookie network get [--site=<id>]
 *   wp lynbro-cookie network set <key=value>... [--site=<id>[,<id>]] [--dry-run]
 *   wp lynbro-cookie network unset <key>... --site=<id>[,<id>] [--dry-run]
 *   wp lynbro-cookie network reset <key>... [--site=<id>[,<id>]] [--dry-run]
 *   wp lynbro-cookie detect [--all-sites]
 *   wp lynbro-cookie declaration-page [--all-sites] [--title=<title>]
 *
 * Every change prints "before → after" for each site it changes; --dry-run stops there.
 *
 * @package LynbroCookieConsent
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Parse key=value arguments. Arrays as JSON (["a","b"]) or a comma list.
 *
 * @param string[] $args Arguments.
 * @return array<string,mixed>
 */
function lynbro_cookie_consent_cli_values( $args ) {
	$defaults = lynbro_cookie_consent_default_options();
	$out      = array();
	foreach ( (array) $args as $arg ) {
		$pos = strpos( (string) $arg, '=' );
		if ( false === $pos ) {
			WP_CLI::error( "Expected key=value, got: $arg" );
		}
		$key   = sanitize_key( substr( $arg, 0, $pos ) );
		$value = substr( $arg, $pos + 1 );
		if ( ! array_key_exists( $key, $defaults ) ) {
			WP_CLI::error( "Unknown setting: $key" );
		}
		if ( is_array( $defaults[ $key ] ) ) {
			$json  = json_decode( $value, true );
			$value = is_array( $json ) ? $json : array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
		}
		$out[ $key ] = $value;
	}
	return $out;
}

/**
 * Site IDs from --site (comma list); empty = every site.
 *
 * @param array $assoc Assoc args.
 * @return int[]
 */
function lynbro_cookie_consent_cli_sites( $assoc ) {
	if ( empty( $assoc['site'] ) || 'all' === $assoc['site'] ) {
		return array();
	}
	return array_values( array_filter( array_map( 'intval', explode( ',', (string) $assoc['site'] ) ) ) );
}

/**
 * Print a plan's changes.
 *
 * @param array $plan Plan.
 * @return void
 */
function lynbro_cookie_consent_cli_print_plan( $plan ) {
	$rows = array();
	foreach ( $plan['changes'] as $id => $diff ) {
		foreach ( $diff as $key => $pair ) {
			$rows[] = array(
				'site'   => $id . ' ' . wp_parse_url( get_home_url( $id ), PHP_URL_HOST ),
				'key'    => $key,
				'before' => is_scalar( $pair[0] ) ? (string) $pair[0] : wp_json_encode( $pair[0] ),
				'after'  => is_scalar( $pair[1] ) ? (string) $pair[1] : wp_json_encode( $pair[1] ),
			);
		}
	}
	if ( ! $rows ) {
		WP_CLI::log( 'No site changes.' );
		return;
	}
	WP_CLI\Utils\format_items( 'table', $rows, array( 'site', 'key', 'before', 'after' ) );
	WP_CLI::log( sprintf( '%d site(s) change.', count( $plan['changes'] ) ) );
}

/**
 * Lynbro Cookie Consent network settings.
 */
class Lynbro_Cookie_Consent_CLI_Network {

	/**
	 * Per site: banner or not, categories, what was found, preset, overrides.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function status( $args, $assoc ) {
		$net  = lynbro_cookie_consent_network_get();
		$rows = array();
		foreach ( get_sites( array( 'number' => 0 ) ) as $site ) {
			switch_to_blog( (int) $site->blog_id );
			$o        = lynbro_cookie_consent_get_options();
			$purposes = lynbro_cookie_consent_current_purposes();
			$p        = array();
			foreach ( $purposes as $purpose => $services ) {
				$p[] = $purpose . ':' . implode( '/', $services );
			}
			$rows[] = array(
				'id'         => (int) $site->blog_id,
				'host'       => $site->domain . rtrim( $site->path, '/' ),
				'mode'       => $o['categories_mode'],
				'banner'     => lynbro_cookie_consent_banner_needed() ? 'yes' : 'no',
				'categories' => implode( ',', (array) $o['categories'] ),
				'found'      => implode( ' ', $p ),
				'preset'     => '' === $o['text_preset'] ? '-' : $o['text_preset'],
				'override'   => implode( ',', array_keys( (array) ( $net['sites'][ (int) $site->blog_id ] ?? array() ) ) ),
			);
			restore_current_blog();
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array_keys( $rows[0] ?? array( 'id' => 0 ) ) );
	}

	/**
	 * Show network defaults, or one site's override and effective settings.
	 *
	 * ## OPTIONS
	 *
	 * [--site=<id>]
	 * : Site ID.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function get( $args, $assoc ) {
		$net = lynbro_cookie_consent_network_get();
		if ( empty( $assoc['site'] ) ) {
			WP_CLI::log( wp_json_encode( $net['defaults'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$id = (int) $assoc['site'];
		WP_CLI::log(
			wp_json_encode(
				array(
					'override'  => $net['sites'][ $id ] ?? array(),
					'effective' => lynbro_cookie_consent_site_effective( $id ),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/**
	 * Set values as network defaults, or as the override of the given sites.
	 *
	 * ## OPTIONS
	 *
	 * <setting>...
	 * : key=value pairs. Lists as JSON (["preferences"]) or comma separated.
	 *
	 * [--site=<ids>]
	 * : Comma-separated site IDs: set an override on these sites instead of the default.
	 *
	 * [--dry-run]
	 * : Show what changes, save nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lynbro-cookie network set categories_mode=auto text_preset=lean --dry-run
	 *     wp lynbro-cookie network set color_accept=#24478f color_reject=#24478f --site=12
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function set( $args, $assoc ) {
		$values = lynbro_cookie_consent_cli_values( $args );
		$sites  = lynbro_cookie_consent_cli_sites( $assoc );
		$plan   = lynbro_cookie_consent_network_plan( $sites ? 'set-site' : 'set-default', $values, $sites );
		$this->finish( $plan, $assoc );
	}

	/**
	 * Remove keys from the override of the given sites (they follow the network again).
	 *
	 * ## OPTIONS
	 *
	 * <key>...
	 * : Setting keys.
	 *
	 * --site=<ids>
	 * : Comma-separated site IDs, or "all".
	 *
	 * [--dry-run]
	 * : Show what changes, save nothing.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function unset( $args, $assoc ) {
		$plan = lynbro_cookie_consent_network_plan( 'unset-site', array_values( (array) $args ), lynbro_cookie_consent_cli_sites( $assoc ) );
		$this->finish( $plan, $assoc );
	}

	/**
	 * Make sites follow the network value: remove the keys from each site's own
	 * saved settings and override.
	 *
	 * ## OPTIONS
	 *
	 * <key>...
	 * : Setting keys.
	 *
	 * [--site=<ids>]
	 * : Comma-separated site IDs (default: every site).
	 *
	 * [--dry-run]
	 * : Show what changes, save nothing.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function reset( $args, $assoc ) {
		$plan = lynbro_cookie_consent_network_plan( 'reset-site', array_values( (array) $args ), lynbro_cookie_consent_cli_sites( $assoc ) );
		$this->finish( $plan, $assoc );
	}

	/**
	 * Print, then save unless --dry-run.
	 *
	 * @param array $plan  Plan.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	private function finish( $plan, $assoc ) {
		lynbro_cookie_consent_cli_print_plan( $plan );
		if ( ! empty( $assoc['dry-run'] ) ) {
			WP_CLI::log( 'Dry run: nothing saved.' );
			return;
		}
		lynbro_cookie_consent_network_apply( $plan );
		WP_CLI::success( 'Saved.' );
	}
}

/**
 * Lynbro Cookie Consent tools for one site or every site.
 */
class Lynbro_Cookie_Consent_CLI {

	/**
	 * Look at what the site uses (chat, embeds, tags) and store it.
	 *
	 * ## OPTIONS
	 *
	 * [--all-sites]
	 * : Every site of the network.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function detect( $args, $assoc ) {
		$ids = ! empty( $assoc['all-sites'] ) && is_multisite() ? array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) ) : array( get_current_blog_id() );
		foreach ( $ids as $id ) {
			$switched = is_multisite() && $id !== get_current_blog_id();
			if ( $switched ) {
				switch_to_blog( $id );
			}
			$d = lynbro_cookie_consent_detect_scan();
			$p = lynbro_cookie_consent_detect_purposes( $d );
			WP_CLI::log( sprintf( '%d %s: %s', $id, wp_parse_url( home_url(), PHP_URL_HOST ), $p ? wp_json_encode( $p, JSON_UNESCAPED_UNICODE ) : 'nothing that needs consent' ) );
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Create the cookie declaration page ([lynbro_cookie_declaration]) and link it,
	 * with a copy per language when Lynbro Translate is active.
	 *
	 * ## OPTIONS
	 *
	 * [--all-sites]
	 * : Every site of the network.
	 *
	 * [--title=<title>]
	 * : Page title.
	 * ---
	 * default: Cookies
	 * ---
	 *
	 * @subcommand declaration-page
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function declaration_page( $args, $assoc ) {
		$ids = ! empty( $assoc['all-sites'] ) && is_multisite() ? array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) ) : array( get_current_blog_id() );
		foreach ( $ids as $id ) {
			$switched = is_multisite() && $id !== get_current_blog_id();
			if ( $switched ) {
				switch_to_blog( $id );
			}
			$page = lynbro_cookie_consent_ensure_declaration_page( (string) ( $assoc['title'] ?? 'Cookies' ) );
			WP_CLI::log( sprintf( '%d %s: page %s', $id, wp_parse_url( home_url(), PHP_URL_HOST ), $page ? get_permalink( $page ) : 'not created' ) );
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}

WP_CLI::add_command( 'lynbro-cookie network', 'Lynbro_Cookie_Consent_CLI_Network' );
WP_CLI::add_command( 'lynbro-cookie', 'Lynbro_Cookie_Consent_CLI' );
