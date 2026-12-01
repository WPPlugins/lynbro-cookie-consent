<?php
/**
 * What the site really uses that needs consent (categories mode "auto").
 *
 * Sources:
 *  - chat: an enabled chat channel in Lynbro Floating Buttons (Chatwoot, cbot, n8n);
 *  - media: an embedded video or map in published content (YouTube, Vimeo, Google Maps …);
 *  - tags: an ad or statistics tag set in Lynbro Tags;
 *  - seen: a tracker the automatic blocker met while rendering a page.
 *
 * The result maps onto the plugin's consent categories, whose keys other plugins
 * rely on (WP Consent API, Floating Buttons):
 *   chat -> preferences, video and maps -> marketing (the embed category),
 *   ad tags -> marketing, statistics tags -> statistics.
 * In auto mode only those categories are offered; with none, no banner is shown
 * and trackers met later stay blocked until the banner appears for them.
 *
 * @package LynbroCookieConsent
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_COOKIE_CONSENT_DETECTED_OPTION' ) ) {
	define( 'LYNBRO_COOKIE_CONSENT_DETECTED_OPTION', 'lynbro_cookie_consent_detected' );
}

/**
 * Hosts of embeds that set cookies of their own, by service.
 *
 * @return array<string,string[]> service => URL fragments.
 */
function lynbro_cookie_consent_detect_media_hosts() {
	return array(
		'YouTube'     => array( 'youtube.com/embed', 'youtube-nocookie.com/embed', 'youtu.be/', 'youtube.com/watch' ),
		'Vimeo'       => array( 'player.vimeo.com', 'vimeo.com/' ),
		'Google Maps' => array( 'google.com/maps', 'maps.google.', 'goo.gl/maps' ),
		'Spotify'     => array( 'open.spotify.com/embed' ),
	);
}

/**
 * Stored detection result.
 *
 * @return array{sources:array<string,string[]>,seen:array<string,string[]>,scanned:int}
 */
function lynbro_cookie_consent_detected() {
	$raw = get_option( LYNBRO_COOKIE_CONSENT_DETECTED_OPTION, array() );
	$raw = is_array( $raw ) ? $raw : array();
	return array(
		'sources' => isset( $raw['sources'] ) && is_array( $raw['sources'] ) ? $raw['sources'] : array(),
		'seen'    => isset( $raw['seen'] ) && is_array( $raw['seen'] ) ? $raw['seen'] : array(),
		'scanned' => (int) ( $raw['scanned'] ?? 0 ),
	);
}

/**
 * Purposes found, from a detection result: chat, media, ads, statistics → services.
 *
 * Pure (testable).
 *
 * @param array $detected Detection result (sources + seen).
 * @return array<string,string[]> purpose => service names.
 */
function lynbro_cookie_consent_detect_purposes( $detected ) {
	$out = array();
	foreach ( array( (array) ( $detected['sources'] ?? array() ), (array) ( $detected['seen'] ?? array() ) ) as $group ) {
		foreach ( $group as $purpose => $services ) {
			$purpose = sanitize_key( $purpose );
			if ( ! in_array( $purpose, array( 'chat', 'media', 'ads', 'statistics' ), true ) ) {
				continue;
			}
			$out[ $purpose ] = array_values( array_unique( array_merge( $out[ $purpose ] ?? array(), array_map( 'strval', (array) $services ) ) ) );
		}
	}
	ksort( $out );
	return $out;
}

/**
 * Consent categories for a set of purposes.
 *
 * Pure (testable).
 *
 * @param array<string,string[]> $purposes Purposes.
 * @return string[] Category keys, in the plugin's order.
 */
function lynbro_cookie_consent_detect_categories( $purposes ) {
	$map  = array(
		'chat'       => 'preferences',
		'statistics' => 'statistics',
		'media'      => 'marketing',
		'ads'        => 'marketing',
	);
	$cats = array();
	foreach ( array_keys( (array) $purposes ) as $purpose ) {
		if ( isset( $map[ $purpose ] ) ) {
			$cats[] = $map[ $purpose ];
		}
	}
	return array_values( array_intersect( array( 'preferences', 'statistics', 'marketing' ), array_unique( $cats ) ) );
}

/**
 * Look at the site now: chat channels, embeds in content, tags.
 *
 * @return array<string,string[]> purpose => services.
 */
function lynbro_cookie_consent_detect_scan_sources() {
	$found = array();

	// Chat in Lynbro Floating Buttons (only enabled chat channels in an enabled widget).
	if ( function_exists( 'lynbro_floating_buttons_settings' ) ) {
		if ( function_exists( 'lynbro_floating_buttons_settings_flush' ) ) {
			lynbro_floating_buttons_settings_flush(); // Its per-request cache would carry another site's settings across switch_to_blog().
		}
		$settings = (array) lynbro_floating_buttons_settings();
		$in_use   = array();
		foreach ( (array) ( $settings['widgets'] ?? array() ) as $w ) {
			if ( ! empty( $w['enabled'] ) ) {
				$in_use = array_merge( $in_use, (array) ( $w['channels'] ?? array() ) );
			}
		}
		$chat_types = array( 'chatwoot' => 'Chatwoot', 'cbotdk' => 'cbot.dk', 'n8n' => 'n8n chat' );
		foreach ( (array) ( $settings['channels'] ?? array() ) as $ch ) {
			$type = (string) ( $ch['type'] ?? '' );
			if ( isset( $chat_types[ $type ] ) && ! empty( $ch['enabled'] ) && in_array( $ch['id'] ?? '', $in_use, true ) ) {
				$found['chat'][] = $chat_types[ $type ];
			}
		}
	}

	// Embedded video and maps in published content (posts, pages, template parts, widgets).
	global $wpdb;
	foreach ( lynbro_cookie_consent_detect_media_hosts() as $service => $fragments ) {
		$like = array();
		$args = array();
		foreach ( $fragments as $fragment ) {
			$like[] = 'post_content LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $fragment ) . '%';
		}
		$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision','nav_menu_item','attachment') AND (" . implode( ' OR ', $like ) . ') LIMIT 1';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built above; one-off scan, no cache wanted.
		if ( $wpdb->get_var( $wpdb->prepare( $sql, $args ) ) ) {
			$found['media'][] = $service;
		}
	}

	// Tags set in Lynbro Tags (an ID filled in = the tag is in use).
	$tags = get_option( 'lynbro_tags_settings', array() );
	if ( is_array( $tags ) && class_exists( 'Lynbro_Tags_Registry' ) ) {
		foreach ( Lynbro_Tags_Registry::tags() as $tag => $spec ) {
			if ( '' === trim( (string) ( $tags[ $tag . '_id' ] ?? '' ) ) ) {
				continue;
			}
			$cat             = (string) ( $tags[ $tag . '_category' ] ?? ( $spec['category'] ?? 'marketing' ) );
			$purpose         = 'statistics' === $cat ? 'statistics' : 'ads';
			$found[ $purpose ][] = (string) ( $spec['label'] ?? $spec['name'] ?? $tag );
		}
	}

	/**
	 * Purposes found on the site (add your own source: chat, media, ads, statistics).
	 *
	 * @param array<string,string[]> $found purpose => services.
	 */
	return (array) apply_filters( 'lynbro_cookie_consent_detected_sources', $found );
}

/**
 * Scan now and store the result (keeps what the blocker has seen).
 *
 * @return array Detection result.
 */
function lynbro_cookie_consent_detect_scan() {
	$detected            = lynbro_cookie_consent_detected();
	$detected['sources'] = lynbro_cookie_consent_detect_scan_sources();
	$detected['scanned'] = time();
	update_option( LYNBRO_COOKIE_CONSENT_DETECTED_OPTION, $detected, true );
	return $detected;
}

/**
 * The blocker met a tracker while rendering a page: remember its purpose.
 * Written only when something new appears (at most once per purpose and service).
 *
 * @param string $category Consent category of the tracker (statistics|marketing|preferences).
 * @param string $service  Service name.
 * @return void
 */
function lynbro_cookie_consent_detect_observe( $category, $service ) {
	$purpose  = 'statistics' === $category ? 'statistics' : ( 'preferences' === $category ? 'chat' : 'ads' );
	$detected = lynbro_cookie_consent_detected();
	if ( in_array( $service, (array) ( $detected['seen'][ $purpose ] ?? array() ), true ) ) {
		return;
	}
	$detected['seen'][ $purpose ][] = (string) $service;
	update_option( LYNBRO_COOKIE_CONSENT_DETECTED_OPTION, $detected, true );
}

/**
 * An embed was met while rendering (outside what the content scan finds, e.g. a
 * template or a widget): remember it in auto mode.
 *
 * @param string $service Service name.
 * @return void
 */
function lynbro_cookie_consent_detect_seen_media( $service ) {
	if ( 'auto' !== lynbro_cookie_consent_get_option( 'categories_mode', 'manual' ) ) {
		return;
	}
	$detected = lynbro_cookie_consent_detected();
	if ( in_array( $service, (array) ( $detected['seen']['media'] ?? array() ), true ) || in_array( $service, (array) ( $detected['sources']['media'] ?? array() ), true ) ) {
		return;
	}
	$detected['seen']['media'][] = $service;
	update_option( LYNBRO_COOKIE_CONSENT_DETECTED_OPTION, $detected, true );
}

/**
 * In auto mode the offered categories are the ones found.
 *
 * @param array $options Effective settings.
 * @return array
 */
function lynbro_cookie_consent_detect_options_filter( $options ) {
	if ( 'auto' !== ( $options['categories_mode'] ?? 'manual' ) ) {
		return $options;
	}
	$purposes                  = lynbro_cookie_consent_detect_purposes( lynbro_cookie_consent_detected() );
	$options['categories']     = lynbro_cookie_consent_detect_categories( $purposes );
	$options['embed_category'] = 'marketing';
	return $options;
}
add_filter( 'lynbro_cookie_consent_options', 'lynbro_cookie_consent_detect_options_filter', 10 );

/**
 * Does this site show a banner at all? Not in auto mode when nothing needs consent.
 *
 * @return bool
 */
function lynbro_cookie_consent_banner_needed() {
	$options = lynbro_cookie_consent_get_options();
	if ( 'auto' !== ( $options['categories_mode'] ?? 'manual' ) ) {
		return true;
	}
	return ! empty( $options['categories'] );
}

/**
 * Purposes for the category names and the lean texts.
 *
 * @return array<string,string[]>
 */
function lynbro_cookie_consent_current_purposes() {
	return lynbro_cookie_consent_detect_purposes( lynbro_cookie_consent_detected() );
}

/**
 * Scan again when content changes (cheap: a handful of LIKE queries).
 *
 * @param int     $post_id Post.
 * @param WP_Post $post    Post.
 * @return void
 */
function lynbro_cookie_consent_detect_on_save( $post_id, $post ) {
	if ( wp_is_post_revision( $post_id ) || 'publish' !== ( $post->post_status ?? '' ) ) {
		return;
	}
	if ( 'auto' === lynbro_cookie_consent_get_option( 'categories_mode', 'manual' ) ) {
		lynbro_cookie_consent_detect_scan();
	}
}
add_action( 'save_post', 'lynbro_cookie_consent_detect_on_save', 30, 2 );
add_action( 'update_option_lynbro_floating_buttons_settings', 'lynbro_cookie_consent_detect_scan' );
add_action( 'update_option_lynbro_tags_settings', 'lynbro_cookie_consent_detect_scan' );
