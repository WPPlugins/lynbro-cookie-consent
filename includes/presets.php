<?php
/**
 * Ready-made texts and honest category names.
 *
 * Text preset "lean": short texts that name only what the site really uses.
 * They apply where the owner has not written an own title or description, and
 * only while everything that needs consent is a chat and/or embedded video and
 * maps; a site with ad or statistics tags keeps the full default texts.
 *
 * Category names follow the purpose when it is known (auto mode or the lean
 * preset): "Preferences" becomes "Chat (Chatwoot)", "Marketing" becomes
 * "Content from others (YouTube, Google Maps)" when it holds only embeds.
 * The keys stay the same, so other plugins see no change.
 *
 * The texts are English msgids translated in the plugin's .po files (da, uk and
 * the other bundled languages), so the banner shows them in the page language.
 *
 * @package LynbroCookieConsent
 */

defined( 'ABSPATH' ) || exit;

/**
 * Which lean description fits the purposes: chat, media, both, or none (null =
 * something else needs consent, keep the default texts).
 *
 * Pure (testable).
 *
 * @param array<string,string[]> $purposes Purposes found.
 * @return string|null 'none'|'chat'|'media'|'both'|null
 */
function lynbro_cookie_consent_lean_variant( $purposes ) {
	$keys = array_keys( (array) $purposes );
	if ( array_diff( $keys, array( 'chat', 'media' ) ) ) {
		return null;
	}
	$chat  = in_array( 'chat', $keys, true );
	$media = in_array( 'media', $keys, true );
	if ( $chat && $media ) {
		return 'both';
	}
	if ( $chat ) {
		return 'chat';
	}
	return $media ? 'media' : 'none';
}

/**
 * The lean texts (English msgids; translated through the .po files).
 *
 * @param string $variant none|chat|media|both.
 * @return array<string,string>
 */
function lynbro_cookie_consent_lean_texts( $variant ) {
	$desc = array(
		'none'  => __( 'We only use cookies that the site needs to work and to remember your choices (such as language). Our visitor statistics are cookie-free and store nothing on your device. We do not use cookies for marketing or to follow you across other sites.', 'lynbro-cookie-consent' ),
		'chat'  => __( 'The site works without cookies beyond the necessary ones. If you want to use the chat, the provider sets its own cookies — only if you say yes. Our statistics are cookie-free.', 'lynbro-cookie-consent' ),
		'media' => __( 'The site works without cookies beyond the necessary ones. If you want to watch videos and maps, the provider sets its own cookies — only if you say yes. Our statistics are cookie-free.', 'lynbro-cookie-consent' ),
		'both'  => __( 'The site works without cookies beyond the necessary ones. If you want to use the chat or watch videos and maps, the provider sets its own cookies — only if you say yes. Our statistics are cookie-free.', 'lynbro-cookie-consent' ),
	);
	return array(
		'title'       => __( 'Cookies on this site', 'lynbro-cookie-consent' ),
		'description' => $desc[ $variant ] ?? $desc['none'],
		'accept'      => __( 'Allow', 'lynbro-cookie-consent' ),
		'reject'      => __( 'Decline', 'lynbro-cookie-consent' ),
		'prefs'       => __( 'Settings', 'lynbro-cookie-consent' ),
	);
}

/**
 * Category names and descriptions by purpose.
 *
 * @param array<string,string[]> $purposes Purposes found.
 * @return array<string,string> catalog key => English default.
 */
function lynbro_cookie_consent_purpose_category_texts( $purposes ) {
	$out = array();
	if ( ! empty( $purposes['chat'] ) ) {
		$out['cat_preferences_label'] = __( 'Chat', 'lynbro-cookie-consent' ) . ' (' . implode( ', ', $purposes['chat'] ) . ')';
		$out['cat_preferences_desc']  = __( 'The chat is run by an outside provider. It loads, and sets the provider\'s cookies, only when you allow it.', 'lynbro-cookie-consent' );
	}
	if ( ! empty( $purposes['media'] ) && empty( $purposes['ads'] ) ) {
		$out['cat_marketing_label'] = __( 'Content from others (video, maps)', 'lynbro-cookie-consent' ) . ' — ' . implode( ', ', $purposes['media'] );
		$out['cat_marketing_desc']  = __( 'Videos and maps come from their providers, who set their own cookies. They load only when you allow them; until then you see a placeholder.', 'lynbro-cookie-consent' );
	}
	return $out;
}

/**
 * A lean text for this site ('' when the preset is off or does not fit).
 *
 * @param string $key title|description|accept|reject|prefs.
 * @return string English text.
 */
function lynbro_cookie_consent_lean_text( $key ) {
	if ( 'lean' !== lynbro_cookie_consent_get_option( 'text_preset', '' ) ) {
		return '';
	}
	$variant = lynbro_cookie_consent_lean_variant( lynbro_cookie_consent_current_purposes() );
	if ( null === $variant ) {
		return '';
	}
	return (string) ( lynbro_cookie_consent_lean_texts( $variant )[ $key ] ?? '' );
}

/**
 * Put the lean texts and the purpose names into the string catalog (as the
 * English defaults, so per-language overrides and the .po files still apply).
 *
 * @param array $catalog Catalog.
 * @return array
 */
function lynbro_cookie_consent_presets_catalog( $catalog ) {
	$options  = lynbro_cookie_consent_get_options();
	$preset   = (string) ( $options['text_preset'] ?? '' );
	$auto     = 'auto' === ( $options['categories_mode'] ?? 'manual' );
	if ( '' === $preset && ! $auto ) {
		return $catalog;
	}
	$purposes = lynbro_cookie_consent_current_purposes();

	foreach ( lynbro_cookie_consent_purpose_category_texts( $purposes ) as $key => $text ) {
		if ( isset( $catalog[ $key ] ) ) {
			$catalog[ $key ]['default'] = $text;
		}
	}

	if ( 'lean' === $preset ) {
		$variant = lynbro_cookie_consent_lean_variant( $purposes );
		if ( null !== $variant ) {
			$texts = lynbro_cookie_consent_lean_texts( $variant );
			foreach ( $texts as $key => $text ) {
				if ( 'title' === $key || 'description' === $key ) {
					continue; // Come through get_title() / get_description(), where the owner's own text wins.
				}
				if ( isset( $catalog[ $key ] ) ) {
					$catalog[ $key ]['default'] = $text;
				}
			}
		}
	}
	return $catalog;
}
add_filter( 'lynbro_cookie_consent_string_catalog', 'lynbro_cookie_consent_presets_catalog' );

/**
 * A string in the page language, from the plugin's bundled .mo files (WordPress
 * loads only language packs from wordpress.org, not the files in the plugin, so
 * the banner reads them itself — see lynbro_cookie_consent_strings_for_locale()).
 *
 * @param string $text English text (already passed through __() for extraction).
 * @return string
 */
function lynbro_cookie_consent_tr( $text ) {
	static $mos = array();
	$locale = function_exists( 'lynbro_cookie_consent_current_locale' ) ? lynbro_cookie_consent_current_locale() : determine_locale();
	if ( 'en_US' === $locale || '' === $locale ) {
		return $text;
	}
	if ( ! array_key_exists( $locale, $mos ) ) {
		$mos[ $locale ] = null;
		$basename       = 'lynbro-cookie-consent-' . $locale . '.mo';
		$candidates     = array( LYNBRO_COOKIE_CONSENT_DIR . 'languages/' . $basename );
		if ( defined( 'WP_LANG_DIR' ) ) {
			$candidates[] = trailingslashit( WP_LANG_DIR ) . 'plugins/' . $basename;
		}
		foreach ( $candidates as $file ) {
			if ( is_readable( $file ) ) {
				if ( ! class_exists( 'MO' ) ) {
					require_once ABSPATH . WPINC . '/pomo/mo.php';
				}
				$mo = new MO();
				if ( $mo->import_from_file( $file ) ) {
					$mos[ $locale ] = $mo;
					break;
				}
			}
		}
	}
	return $mos[ $locale ] ? (string) $mos[ $locale ]->translate( $text ) : $text;
}

/**
 * [lynbro_cookie_declaration]: what the site stores on the visitor's device and
 * why, in the page language. With nothing that needs consent it is the short
 * "only necessary cookies" text; otherwise it lists the services found and adds
 * a button that opens the settings.
 *
 * @return string HTML.
 */
function lynbro_cookie_consent_declaration_shortcode() {
	$purposes = lynbro_cookie_consent_current_purposes();
	$scope    = lynbro_cookie_consent_cookie_scope();
	$variant  = lynbro_cookie_consent_lean_variant( $purposes );

	$html  = '<div class="lynbro-cc-declaration">';
	// Ad or statistics tags on the site: the "no marketing cookies" text would be
	// untrue, so a neutral introduction is used and the list below says what runs.
	$intro = null === $variant
		? __( 'This page lists what the site stores on your device and why. Cookies from outside services are set only after you allow them.', 'lynbro-cookie-consent' )
		: lynbro_cookie_consent_lean_texts( $variant )['description'];
	$html .= '<p>' . esc_html( lynbro_cookie_consent_tr( $intro ) ) . '</p>';

	$html .= '<h2>' . esc_html( lynbro_cookie_consent_tr( __( 'Necessary', 'lynbro-cookie-consent' ) ) ) . '</h2><ul>';
	$html .= '<li><code>' . esc_html( $scope['name'] ) . '</code> — ' . esc_html( lynbro_cookie_consent_tr( __( 'remembers your cookie choice; set only when you make one.', 'lynbro-cookie-consent' ) ) ) . '</li>';
	$html .= '<li><code>lynbro_lang</code> — ' . esc_html( lynbro_cookie_consent_tr( __( 'remembers the language you chose; set only when you pick one.', 'lynbro-cookie-consent' ) ) ) . '</li>';
	$html .= '</ul>';

	$names = array(
		'chat'       => lynbro_cookie_consent_tr( __( 'Chat', 'lynbro-cookie-consent' ) ),
		'media'      => lynbro_cookie_consent_tr( __( 'Content from others (video, maps)', 'lynbro-cookie-consent' ) ),
		'ads'        => lynbro_cookie_consent_tr( __( 'Marketing', 'lynbro-cookie-consent' ) ),
		'statistics' => lynbro_cookie_consent_tr( __( 'Statistics', 'lynbro-cookie-consent' ) ),
	);
	$any = false;
	foreach ( $names as $purpose => $name ) {
		if ( empty( $purposes[ $purpose ] ) ) {
			continue;
		}
		$any   = true;
		$html .= '<h2>' . esc_html( $name ) . '</h2><p>' . esc_html( implode( ', ', $purposes[ $purpose ] ) ) . ' — ' . esc_html( lynbro_cookie_consent_tr( __( 'only after you allow it.', 'lynbro-cookie-consent' ) ) ) . '</p>';
	}
	if ( $any ) {
		$html .= '<p><button type="button" class="lynbro-cc-settings-btn wp-element-button" data-lynbro-cc-open="1">' . esc_html( lynbro_cookie_consent_tr( __( 'Cookie settings', 'lynbro-cookie-consent' ) ) ) . '</button></p>';
	}
	$html .= '</div>';
	return $html;
}

/**
 * Register the declaration shortcode.
 *
 * @return void
 */
function lynbro_cookie_consent_register_declaration_shortcode() {
	add_shortcode( 'lynbro_cookie_declaration', 'lynbro_cookie_consent_declaration_shortcode' );
}
add_action( 'init', 'lynbro_cookie_consent_register_declaration_shortcode' );

/**
 * Create (or find) the declaration page on this site, one per language when
 * Lynbro Translate is active, link the copies, and store the page in the
 * site's settings. Existing pages are reused, never duplicated.
 *
 * @param string $title Page title (default language).
 * @return int Page ID in the default language, 0 on failure.
 */
function lynbro_cookie_consent_ensure_declaration_page( $title = 'Cookies' ) {
	$content = '<!-- wp:shortcode -->[lynbro_cookie_declaration]<!-- /wp:shortcode -->';
	$find    = static function ( $slug ) {
		$found = get_posts(
			array(
				'post_type'      => 'page',
				'name'           => $slug,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'suppress_filters' => true,
			)
		);
		foreach ( $found as $id ) {
			if ( false !== strpos( (string) get_post_field( 'post_content', $id ), 'lynbro_cookie_declaration' ) ) {
				return (int) $id;
			}
		}
		return 0;
	};
	$make = static function ( $page_title, $slug ) use ( $content ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $page_title,
				'post_name'    => $slug,
				'post_content' => $content,
			),
			true
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	};

	$main = (int) lynbro_cookie_consent_get_option( 'declaration_page', 0 );
	if ( ! $main || 'page' !== get_post_type( $main ) ) {
		$main = $find( 'cookies' );
	}
	if ( ! $main ) {
		$main = $make( $title, 'cookies' );
	}
	if ( ! $main ) {
		return 0;
	}

	// One copy per language (Lynbro Translate), linked as translations.
	if ( function_exists( 'lynbro_translate_languages' ) && function_exists( 'lynbro_translate_save_post_translations' ) && function_exists( 'lynbro_translate_is_multilingual' ) && lynbro_translate_is_multilingual() ) {
		$default      = lynbro_translate_default_language();
		$translations = function_exists( 'lynbro_translate_get_post_translations' ) ? (array) lynbro_translate_get_post_translations( $main ) : array();
		lynbro_translate_set_post_language( $main, $default );
		$translations[ $default ] = $main;
		$titles = array( 'uk' => 'Cookie' );
		foreach ( array_keys( lynbro_translate_languages() ) as $lang ) {
			if ( isset( $translations[ $lang ] ) ) {
				continue;
			}
			$copy = $make( $titles[ $lang ] ?? $title, 'cookies-' . $lang );
			if ( $copy ) {
				lynbro_translate_set_post_language( $copy, $lang );
				$translations[ $lang ] = $copy;
			}
		}
		lynbro_translate_save_post_translations( $translations );
	}

	// Site-only setting, stored in the site's own settings.
	$stored = get_option( LYNBRO_COOKIE_CONSENT_OPTION, array() );
	$stored = is_array( $stored ) ? $stored : array();
	if ( (int) ( $stored['declaration_page'] ?? 0 ) !== $main ) {
		$stored['declaration_page'] = $main;
		remove_filter( 'pre_update_option_' . LYNBRO_COOKIE_CONSENT_OPTION, 'lynbro_cookie_consent_network_strip_inherited', 20 );
		update_option( LYNBRO_COOKIE_CONSENT_OPTION, $stored );
		add_filter( 'pre_update_option_' . LYNBRO_COOKIE_CONSENT_OPTION, 'lynbro_cookie_consent_network_strip_inherited', 20 );
	}
	return $main;
}
