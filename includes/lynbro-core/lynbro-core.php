<?php
/**
 * Lynbro shared admin shell — implementation.
 *
 * Loaded by lynbro-shell.php, and only ever from the ONE copy that won the
 * version election. Everything here may therefore change freely between
 * versions: unlike the registry in the bootstrap, no two versions of this file
 * are ever in memory at the same time.
 *
 * What it provides:
 *   - Lynbro_Admin_Menu: deferred registration of the shared "Lynbro" menu.
 *   - The suite home ("Our plugins") built from data, not from a hard-coded list.
 *   - The brand stylesheet.
 *   - The Tools (export / reset) panel each plugin can drop into its own screen.
 *
 * @package lynbro-core
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_CORE_VERSION' ) ) {
	define( 'LYNBRO_CORE_VERSION', '1.0.2' );
}

if ( ! function_exists( 'lynbro_core_file_version' ) ) {
	/**
	 * Cache-busting version for a shell asset: its modification time.
	 *
	 * The shell is vendored into every plugin, so a hard-coded version meant the
	 * winning copy's stylesheet stayed in browser caches after every edit.
	 *
	 * @param string $file Absolute path to the asset.
	 * @return string
	 */
	function lynbro_core_file_version( $file ) {
		$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
		return $mtime ? (string) $mtime : LYNBRO_CORE_VERSION;
	}
}

/* -------------------------------------------------------------------------
 * The shared "Lynbro" menu.
 * ---------------------------------------------------------------------- */

if ( ! class_exists( 'Lynbro_Admin_Menu', false ) ) {

	/**
	 * Deferred registration of the shared menu — buffer first, register once.
	 *
	 * The problem this solves: eleven plugins all calling add_submenu_page(
	 * 'lynbro', ... ) means eleven plugins racing to be loaded after whoever
	 * created the parent, and add_menu_page() does not deduplicate slugs, so
	 * losing that race produces a second identical "Lynbro" menu rather than an
	 * error. The shape below is Jetpack's (automattic/jetpack-admin-ui): add()
	 * only writes to a static array and hands back the hook name the page WILL
	 * have, so a caller can attach to load-{$hook} straight away. One single
	 * registration then happens late, at admin_menu priority 1000, with the
	 * buffer sorted first — because add_submenu_page ignores $position when the
	 * parent is a plugin menu (core trac #52035), the order has to be decided
	 * before the calls, not by them.
	 */
	class Lynbro_Admin_Menu {

		/**
		 * Slug of the shared parent menu.
		 */
		const PARENT = 'lynbro';

		/**
		 * Buffered items, slug => args.
		 *
		 * @var array<string,array<string,mixed>>
		 */
		private static $items = array();

		/**
		 * Whether the buffer has already been flushed into wp-admin.
		 *
		 * @var bool
		 */
		private static $registered = false;

		/**
		 * Capability the parent entry and the suite home were registered with.
		 *
		 * @var string
		 */
		private static $parent_cap = 'manage_options';

		/**
		 * Slugs registered but kept out of the menu listing.
		 *
		 * @var array<int,string>
		 */
		private static $hidden = array();

		/**
		 * Queue one page under the shared Lynbro menu.
		 *
		 * @param array<string,mixed> $args {
		 *     @type string   $slug       Page slug. Required.
		 *     @type string   $page_title <title> of the page.
		 *     @type string   $menu_title Menu label. WooCommerce's UX guidelines
		 *                                ask for <= 20 characters, functional
		 *                                rather than promotional.
		 *     @type string   $capability Capability required. Default manage_options.
		 *     @type callable $callback   Renderer.
		 *     @type int      $position   Sort key inside the Lynbro menu. Leave
		 *                                it out: the canonical order lives in
		 *                                lynbro-suite.json, so it can be changed
		 *                                by syncing the shell instead of by
		 *                                releasing fourteen plugins.
		 *     @type bool     $hidden     Register the page but keep it out of the
		 *                                menu — for a plugin's own inner screens,
		 *                                reached from its tab strip. With a dozen
		 *                                plugins in one menu, only the plugin's
		 *                                main screen belongs in the list.
		 * }
		 * @return string The hook suffix this page will have, e.g. lynbro_page_lynbro-antispam.
		 */
		public static function add( $args ) {
			$args = wp_parse_args(
				(array) $args,
				array(
					'slug'       => '',
					'page_title' => '',
					'menu_title' => '',
					'capability' => 'manage_options',
					'callback'   => null,
					'position'   => null,
					'hidden'     => false,
				)
			);

			$slug = sanitize_key( $args['slug'] );
			if ( '' === $slug ) {
				return '';
			}

			$args['slug']       = $slug;
			$args['position']   = null === $args['position'] ? lynbro_core_menu_position( $slug ) : (int) $args['position'];
			$args['hidden']     = (bool) $args['hidden'];
			$args['menu_title'] = '' !== $args['menu_title'] ? $args['menu_title'] : $args['page_title'];
			$args['page_title'] = '' !== $args['page_title'] ? $args['page_title'] : $args['menu_title'];
			// Stable tie-break so two pages sharing a position keep the order
			// they were added in rather than shuffling between requests.
			$args['seq'] = count( self::$items );

			self::$items[ $slug ] = $args;

			// Added after the flush (a plugin hooking admin_menu later than we
			// do): register it on the spot rather than dropping it.
			if ( self::$registered ) {
				self::add_page( $args );
			}

			return self::hook_suffix( $slug );
		}

		/**
		 * The capability the shared parent ended up requiring.
		 *
		 * It is the capability of whichever page sorts first, which is not
		 * always manage_options — Image Optimizer, for one, has its own. The
		 * suite home is registered with it, so the suite home has to check it:
		 * hard-coding manage_options there would put an item in the menu that
		 * refuses to open.
		 *
		 * @return string
		 */
		public static function parent_capability() {
			return self::$parent_cap;
		}

		/**
		 * The hook suffix a Lynbro page has, known before it is registered.
		 *
		 * @param string $slug Page slug.
		 * @return string
		 */
		public static function hook_suffix( $slug ) {
			return 'lynbro_page_' . sanitize_key( $slug );
		}

		/**
		 * Everything queued so far, sorted for display.
		 *
		 * @return array<int,array<string,mixed>>
		 */
		public static function get_items() {
			$items = array_values( self::$items );
			usort(
				$items,
				static function ( $a, $b ) {
					if ( $a['position'] === $b['position'] ) {
						return $a['seq'] <=> $b['seq'];
					}
					return $a['position'] <=> $b['position'];
				}
			);
			return $items;
		}

		/**
		 * Build the menu. One pass, late, after every plugin has had its say.
		 *
		 * @return void
		 */
		public static function register() {
			if ( self::$registered ) {
				return;
			}
			self::$registered = true;

			$items = array();
			foreach ( self::get_items() as $item ) {
				if ( current_user_can( $item['capability'] ) ) {
					$items[] = $item;
				}
			}

			if ( empty( $items ) ) {
				// Nothing this user may open. Do not leave an orphaned parent
				// behind — an editor should not see an empty "Lynbro" menu.
				if ( isset( $GLOBALS['admin_page_hooks'][ self::PARENT ] ) && empty( $GLOBALS['submenu'][ self::PARENT ] ) ) {
					remove_menu_page( self::PARENT );
				}
				return;
			}

			// The parent has to be visible to anyone who can open at least one
			// child; every item left in $items passed its own check, so the
			// first one's capability is a capability this user holds.
			self::$parent_cap = $items[0]['capability'];
			$parent_cap       = self::$parent_cap;
			$owned            = self::ensure_parent( $parent_cap );

			foreach ( $items as $item ) {
				self::add_page( $item );
			}

			if ( ! $owned ) {
				// An older vendored copy built the parent at admin_menu:9 and
				// owns the suite home that goes with it. Adding ours here would
				// register a second callback on the same hook and print the page
				// twice. Our submenus are attached; that is enough.
				return;
			}

			// Core inserts a back-link to the parent as the first submenu item
			// whenever the first child does not reuse the parent slug. Drop it
			// (and anything else claiming the parent slug) and put the suite
			// home at the end, where a cross-promo screen belongs.
			while ( remove_submenu_page( self::PARENT, self::PARENT ) ) {
				continue;
			}

			add_submenu_page(
				self::PARENT,
				__( 'Our plugins', 'lynbro-cookie-consent' ),
				__( 'Our plugins', 'lynbro-cookie-consent' ),
				$parent_cap,
				self::PARENT,
				'lynbro_core_render_suite_home'
			);
		}

		/**
		 * Create the shared parent menu unless something already did.
		 *
		 * @param string $capability Capability for the parent entry.
		 * @return bool True when this copy created it.
		 */
		private static function ensure_parent( $capability ) {
			if ( isset( $GLOBALS['admin_page_hooks'][ self::PARENT ] ) ) {
				return false;
			}

			add_menu_page(
				'Lynbro',
				'Lynbro',
				$capability,
				self::PARENT,
				'lynbro_core_render_suite_home',
				self::icon(),
				58
			);

			// Pin the hook prefix. Core derives it from sanitize_title() of the
			// MENU TITLE, so on a translated site load-{$hook} would fire under
			// a different name in every locale — a bug WooCommerce and Yoast
			// both carry this same line to avoid.
			$GLOBALS['admin_page_hooks'][ self::PARENT ] = self::PARENT;

			return true;
		}

		/**
		 * Register one queued page.
		 *
		 * @param array<string,mixed> $item Page args.
		 * @return void
		 */
		private static function add_page( $item ) {
			add_submenu_page(
				self::PARENT,
				$item['page_title'],
				$item['menu_title'],
				$item['capability'],
				$item['slug'],
				$item['callback']
			);

			if ( $item['hidden'] ) {
				// NOT removed here. wp-admin/includes/menu.php runs
				// user_can_access_admin_page() right after admin_menu, and that
				// function decides access by looking the slug up in $submenu —
				// so a page removed during admin_menu answers "you are not
				// allowed to access this page" when you open it. Verified on
				// test-plugins.lynbro.dk, 09.09.2026, on a whole suite of
				// hidden screens. The removal happens on admin_head instead:
				// after the access check, before menu-header.php draws the
				// sidebar.
				self::$hidden[] = $item['slug'];
			}
		}

		/**
		 * Take the inner screens out of the listing, once the access check that
		 * needs them has already run.
		 *
		 * @return void
		 */
		public static function hide_inner_pages() {
			foreach ( self::$hidden as $slug ) {
				remove_submenu_page( self::PARENT, $slug );
			}
		}

		/**
		 * The menu icon, inline so it needs no HTTP request and no asset URL.
		 *
		 * @return string data: URI.
		 */
		private static function icon() {
			$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="#a7aaad">'
				. '<path d="M10 2 L4 5 L4 11 C4 14.5 6.5 17 10 18 C13.5 17 16 14.5 16 11 L16 5 Z" /></svg>';

			return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- inline SVG icon, not obfuscation.
		}
	}

	add_action( 'admin_menu', array( 'Lynbro_Admin_Menu', 'register' ), 1000 );
	add_action( 'admin_head', array( 'Lynbro_Admin_Menu', 'hide_inner_pages' ) );
}

/* -------------------------------------------------------------------------
 * The suite list — data, not code.
 * ---------------------------------------------------------------------- */

if ( ! function_exists( 'lynbro_core_suite_data' ) ) {
	/**
	 * The bundled suite list.
	 *
	 * This used to be a PHP array in the middle of this file, and it went stale
	 * exactly the way a hard-coded list does: the winning copy's array was the
	 * one everybody saw, so a plugin published on wordpress.org kept being
	 * advertised as "coming soon" until every neighbour shipped a release. The
	 * list is now a JSON file — data the sync tool rewrites, not code someone
	 * has to remember to edit — and it is only the offline fallback for the
	 * live check below.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	function lynbro_core_suite_data() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$cache = array();
		$file  = __DIR__ . '/lynbro-suite.json';
		if ( is_readable( $file ) ) {
			$raw  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled file, not a remote request.
			$data = json_decode( (string) $raw, true );
			if ( isset( $data['plugins'] ) && is_array( $data['plugins'] ) ) {
				$cache = $data['plugins'];
			}
		}

		return $cache;
	}
}

if ( ! function_exists( 'lynbro_core_menu_position' ) ) {
	/**
	 * Where a plugin sits in the shared menu, according to the suite data.
	 *
	 * @param string $slug Plugin slug.
	 * @return int Sort key; anything unknown goes to the bottom.
	 */
	function lynbro_core_menu_position( $slug ) {
		foreach ( lynbro_core_suite_data() as $module ) {
			if ( ! isset( $module['menu_position'] ) ) {
				continue;
			}
			// Most plugins register a page under their own slug. Three do not
			// (soge-lookup, lynbro-reviews, lynbro-instagram), and rather than
			// change a page slug people have bookmarked, the data says so.
			$names = array( $module['slug'] ?? '', $module['menu_slug'] ?? '' );
			if ( in_array( $slug, array_filter( $names ), true ) ) {
				return (int) $module['menu_position'];
			}
		}
		return 500;
	}
}

if ( ! function_exists( 'lynbro_core_wporg_suite' ) ) {
	/**
	 * What wordpress.org currently lists under our author account.
	 *
	 * Asked once a day, through core's own plugins_api() — the same call the
	 * Add Plugins screen makes, to the same host that distributes the plugin
	 * asking. Only ever from our own screen, and only for a user who could
	 * install a plugin anyway.
	 *
	 * @return array<string,array<string,string>> slug => plugin data.
	 */
	function lynbro_core_wporg_suite() {
		$cached = get_transient( 'lynbro_core_wporg_suite' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}

		$response = plugins_api(
			'query_plugins',
			array(
				'author'   => 'lynbro',
				'per_page' => 100,
				'fields'   => array(
					'short_description' => true,
					'icons'             => false,
					'banners'           => false,
					'sections'          => false,
					'reviews'           => false,
					'ratings'           => false,
					'compatibility'     => false,
					'downloadlink'      => false,
				),
			)
		);

		if ( is_wp_error( $response ) || empty( $response->plugins ) ) {
			// Short retry window on failure; never cache "nothing is published"
			// for a day just because the network hiccuped.
			set_transient( 'lynbro_core_wporg_suite', array(), HOUR_IN_SECONDS );
			return array();
		}

		$out = array();
		foreach ( (array) $response->plugins as $plugin ) {
			$plugin = (array) $plugin;
			if ( empty( $plugin['slug'] ) ) {
				continue;
			}
			$out[ (string) $plugin['slug'] ] = array(
				'name'    => isset( $plugin['name'] ) ? wp_strip_all_tags( (string) $plugin['name'] ) : '',
				'tagline' => isset( $plugin['short_description'] ) ? wp_strip_all_tags( (string) $plugin['short_description'] ) : '',
			);
		}

		set_transient( 'lynbro_core_wporg_suite', $out, DAY_IN_SECONDS );

		return $out;
	}
}

if ( ! function_exists( 'lynbro_core_suite_modules' ) ) {
	/**
	 * The suite as it should be shown right now: the bundled list, corrected by
	 * what wordpress.org actually lists today, plus anything published since
	 * this copy was built.
	 *
	 * @param bool $live Whether to consult wordpress.org.
	 * @return array<int,array<string,mixed>>
	 */
	function lynbro_core_suite_modules( $live = true ) {
		$modules = lynbro_core_suite_data();
		$wporg   = $live ? lynbro_core_wporg_suite() : array();

		$known = array();
		foreach ( $modules as $i => $module ) {
			$slug           = isset( $module['slug'] ) ? (string) $module['slug'] : '';
			$known[ $slug ] = true;
			if ( ! empty( $wporg ) ) {
				// The live answer decides. A plugin listed today is listed even
				// if this copy predates its release, and one that is not listed
				// never gets a link to a catalogue page that would 301 to search.
				$modules[ $i ]['wporg'] = isset( $wporg[ $slug ] );
			}
		}

		foreach ( $wporg as $slug => $data ) {
			if ( isset( $known[ $slug ] ) ) {
				continue;
			}
			$modules[] = array(
				'slug'    => $slug,
				'name'    => '' !== $data['name'] ? $data['name'] : $slug,
				'icon'    => '',
				'tagline' => $data['tagline'],
				'wporg'   => true,
			);
		}

		return $modules;
	}
}

if ( ! function_exists( 'lynbro_core_installed_plugins' ) ) {
	/**
	 * Folder slug => plugin file, for everything installed on this site.
	 *
	 * @return array<string,string>
	 */
	function lynbro_core_installed_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$out = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$out[ strtok( (string) $file, '/' ) ] = (string) $file;
		}

		return $out;
	}
}

if ( ! function_exists( 'lynbro_core_render_suite_home' ) ) {
	/**
	 * The "Our plugins" screen: what else the suite contains, and where each
	 * item stands on this site.
	 *
	 * Cross-promotion between one author's plugins is explicitly allowed —
	 * wordpress.org published guidance for "plugin ecosystems" in September
	 * 2024 — under conditions this screen keeps to deliberately:
	 *   - nothing is pre-selected and nothing installs itself; every install is
	 *     one click, on one plugin, made by the person reading the page;
	 *   - every listed plugin links to its page in the directory;
	 *   - the buttons only appear for a user who holds install_plugins /
	 *     activate_plugins;
	 *   - installation goes through core's own installer, which downloads from
	 *     downloads.wordpress.org. Guideline 8 forbids serving plugin code from
	 *     our own servers, so nothing here ever points at one.
	 *
	 * @return void
	 */
	function lynbro_core_render_suite_home() {
		if ( ! current_user_can( Lynbro_Admin_Menu::parent_capability() ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'lynbro-cookie-consent' ) );
		}

		$can_install  = current_user_can( 'install_plugins' );
		$can_activate = current_user_can( 'activate_plugins' );
		$installed    = lynbro_core_installed_plugins();
		$modules      = lynbro_core_suite_modules( $can_install );
		?>
		<div class="wrap lynbro-wrap">
			<div class="lynbro-hero">
				<div>
					<h1><?php esc_html_e( 'Lynbro plugins', 'lynbro-cookie-consent' ); ?></h1>
					<p><?php esc_html_e( 'Generous, privacy-first WordPress plugins — built in Denmark. Free cores, no credits, your data stays on your site.', 'lynbro-cookie-consent' ); ?></p>
				</div>
			</div>

			<div class="lynbro-section">
				<h2><?php esc_html_e( 'More from Lynbro', 'lynbro-cookie-consent' ); ?></h2>
				<p class="desc"><?php esc_html_e( 'The rest of the suite. What is already on this site is marked; nothing installs without you asking for it.', 'lynbro-cookie-consent' ); ?></p>
				<div class="lynbro-grid">
					<?php
					foreach ( $modules as $module ) :
						$slug   = isset( $module['slug'] ) ? (string) $module['slug'] : '';
						$name   = isset( $module['name'] ) ? (string) $module['name'] : $slug;
						$icon   = isset( $module['icon'] ) ? (string) $module['icon'] : '';
						$pitch  = isset( $module['tagline'] ) ? (string) $module['tagline'] : '';
						$listed = ! empty( $module['wporg'] );
						$file   = isset( $installed[ $slug ] ) ? $installed[ $slug ] : '';
						$active = '' !== $file && is_plugin_active( $file );
						if ( '' === $slug ) {
							continue;
						}
						?>
						<div class="lynbro-card">
							<div class="head">
								<?php if ( '' !== $icon ) : ?>
									<span class="ic" aria-hidden="true"><?php echo esc_html( $icon ); ?></span>
								<?php endif; ?>
								<div>
									<h3><?php echo esc_html( $name ); ?></h3>
									<?php if ( $active ) : ?>
										<span class="lynbro-badge installed"><?php esc_html_e( 'Active', 'lynbro-cookie-consent' ); ?></span>
									<?php elseif ( '' !== $file ) : ?>
										<span class="lynbro-badge"><?php esc_html_e( 'Installed', 'lynbro-cookie-consent' ); ?></span>
									<?php elseif ( $listed ) : ?>
										<span class="lynbro-badge"><?php esc_html_e( 'On WordPress.org', 'lynbro-cookie-consent' ); ?></span>
									<?php else : ?>
										<span class="lynbro-badge soon"><?php esc_html_e( 'Coming soon', 'lynbro-cookie-consent' ); ?></span>
									<?php endif; ?>
								</div>
							</div>
							<p><?php echo esc_html( $pitch ); ?></p>
							<div class="actions">
								<?php if ( ! $active && '' !== $file && $can_activate ) : ?>
									<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $file ) ), 'activate-plugin_' . $file ) ); ?>"><?php esc_html_e( 'Activate', 'lynbro-cookie-consent' ); ?></a>
								<?php elseif ( '' === $file && $listed && $can_install ) : ?>
									<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=' . rawurlencode( $slug ) ), 'install-plugin_' . $slug ) ); ?>"><?php esc_html_e( 'Install now', 'lynbro-cookie-consent' ); ?></a>
								<?php endif; ?>
								<?php if ( $listed ) : ?>
									<a class="button" href="<?php echo esc_url( 'https://wordpress.org/plugins/' . $slug . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on WordPress.org', 'lynbro-cookie-consent' ); ?></a>
								<?php else : ?>
									<a class="button" href="<?php echo esc_url( 'https://plugins.lynbro.dk/' . $slug ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'lynbro-cookie-consent' ); ?></a>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="lynbro-section">
				<h2><?php esc_html_e( 'About Lynbro', 'lynbro-cookie-consent' ); ?></h2>
				<p class="desc"><?php esc_html_e( 'Lynbro builds genuinely free, privacy-first WordPress plugins with generous free cores — no credits, no paywalls on the essentials, your data on your own site. Made in Denmark.', 'lynbro-cookie-consent' ); ?></p>
				<p class="lynbro-tools-row">
					<a class="button button-primary" href="https://lynbro.dk" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit Lynbro', 'lynbro-cookie-consent' ); ?></a>
					<a class="button" href="https://plugins.lynbro.dk/roadmap" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Suggest a feature or report a bug', 'lynbro-cookie-consent' ); ?></a>
				</p>
				<p class="lynbro-muted"><?php esc_html_e( 'Feedback opens our public roadmap on plugins.lynbro.dk in a new tab — nothing is sent from your site.', 'lynbro-cookie-consent' ); ?></p>
				<p class="lynbro-muted lynbro-provenance"><?php echo esc_html( lynbro_core_provenance() ); ?></p>
			</div>
		</div>
		<?php
	}
}

if ( ! function_exists( 'lynbro_core_provenance' ) ) {
	/**
	 * One line naming which plugin is actually providing the shared components.
	 *
	 * Worth a line of screen real estate: when several plugins each carry a copy
	 * and the newest wins, "which copy am I looking at" is the first question a
	 * support answer needs, and guessing at it wastes a round trip.
	 *
	 * @return string
	 */
	function lynbro_core_provenance() {
		$registry = Lynbro_Core_Versions::instance();
		$file     = $registry->latest_version_file();
		$owner    = '' !== $file ? basename( dirname( dirname( dirname( $file ) ) ) ) : '';
		$count    = count( $registry->get_versions() );

		return sprintf(
			/* translators: 1: version number, 2: plugin folder name, 3: number of distinct versions found. */
			__( 'Shared Lynbro components v%1$s, provided by %2$s (newest of %3$d versions on this site).', 'lynbro-cookie-consent' ),
			LYNBRO_CORE_VERSION,
			'' !== $owner ? $owner : '?',
			$count
		);
	}
}

/* -------------------------------------------------------------------------
 * Brand stylesheet — enqueued on any Lynbro admin screen.
 * ---------------------------------------------------------------------- */

if ( ! function_exists( 'lynbro_core_enqueue_admin_assets' ) ) {
	/**
	 * Enqueue the shared brand CSS on Lynbro admin screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	function lynbro_core_enqueue_admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'lynbro' ) ) {
			return;
		}
		wp_enqueue_style(
			'lynbro-core-admin',
			plugin_dir_url( __FILE__ ) . 'lynbro-admin.css',
			array(),
			lynbro_core_file_version( __DIR__ . '/lynbro-admin.css' )
		);
		wp_enqueue_script(
			'lynbro-core-admin',
			plugin_dir_url( __FILE__ ) . 'lynbro-admin.js',
			array(),
			lynbro_core_file_version( __DIR__ . '/lynbro-admin.js' ),
			true
		);
	}
	add_action( 'admin_enqueue_scripts', 'lynbro_core_enqueue_admin_assets' );
}

/* -------------------------------------------------------------------------
 * Tools section — export / reset a plugin's own options (100% local).
 *
 * These keep the names they have always had. Plugins already shipped call them
 * through function_exists(), and an older vendored copy that wins the
 * class_exists() race for them behaves identically, so there is nothing to gain
 * from renaming and a transition to break.
 * ---------------------------------------------------------------------- */

if ( ! function_exists( 'lynbro_render_tools_section' ) ) {
	/**
	 * Render an Export / Reset settings panel for a plugin.
	 *
	 * @param array<int,string> $option_keys Option names to export/reset (lynbro*).
	 * @param string            $page_slug   Admin page slug to return to after reset.
	 * @return void
	 */
	function lynbro_render_tools_section( $option_keys, $page_slug ) {
		$page_slug = sanitize_key( $page_slug );
		$action    = admin_url( 'admin-post.php' );
		// Registered here as well as at load time, so the screen shows what it
		// will actually act on even if a plugin only declares its keys on render.
		lynbro_tools_register_keys( $page_slug, (array) $option_keys );
		?>
		<div class="lynbro-section">
			<h2><?php esc_html_e( 'Tools', 'lynbro-cookie-consent' ); ?></h2>
			<p class="desc"><?php esc_html_e( 'Export this plugin&#8217;s settings as a JSON backup, or reset them to defaults. 100% local — nothing leaves your site.', 'lynbro-cookie-consent' ); ?></p>
			<div class="lynbro-tools-row">
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php wp_nonce_field( 'lynbro_tools_export_' . $page_slug ); ?>
					<input type="hidden" name="action" value="lynbro_tools_export">
					<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
					<button type="submit" class="button"><?php esc_html_e( 'Export settings (JSON)', 'lynbro-cookie-consent' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( $action ); ?>" data-lynbro-confirm="<?php echo esc_attr__( 'Reset all settings to defaults?', 'lynbro-cookie-consent' ); ?>">
					<?php wp_nonce_field( 'lynbro_tools_reset_' . $page_slug ); ?>
					<input type="hidden" name="action" value="lynbro_tools_reset">
					<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
					<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Reset to defaults', 'lynbro-cookie-consent' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}
}

if ( ! function_exists( 'lynbro_is_safe_option_key' ) ) {
	/**
	 * Shape guard for an option name. Not an authorisation check on its own:
	 * every Lynbro plugin's options share this prefix, so matching it says
	 * nothing about who owns the option.
	 *
	 * @param string $key Option name.
	 * @return bool
	 */
	function lynbro_is_safe_option_key( $key ) {
		return (bool) preg_match( '/^lynbro[a-z0-9_]+$/', (string) $key );
	}
}

if ( ! function_exists( 'lynbro_tools_register_keys' ) ) {
	/**
	 * Declare which options a given screen owns.
	 *
	 * @param string            $page_slug Admin page slug.
	 * @param array<int,string> $keys      Option names owned by that screen.
	 * @return void
	 */
	function lynbro_tools_register_keys( $page_slug, $keys ) {
		$registry = lynbro_tools_registry();
		$slug     = sanitize_key( $page_slug );

		$registry[ $slug ] = array_values(
			array_unique(
				array_merge(
					isset( $registry[ $slug ] ) ? $registry[ $slug ] : array(),
					array_filter( (array) $keys, 'lynbro_is_safe_option_key' )
				)
			)
		);
		lynbro_tools_registry( $registry );
	}
}

if ( ! function_exists( 'lynbro_tools_registry' ) ) {
	/**
	 * Static store of page => owned option names.
	 *
	 * @param array<string,array<int,string>>|null $set Replacement registry.
	 * @return array<string,array<int,string>>
	 */
	function lynbro_tools_registry( $set = null ) {
		static $registry = array();
		if ( is_array( $set ) ) {
			$registry = $set;
		}
		return $registry;
	}
}

if ( ! function_exists( 'lynbro_tools_keys_for_page' ) ) {
	/**
	 * Options a screen is allowed to export or reset.
	 *
	 * The list is never taken from the request. A request can only ask *which
	 * screen* is acting, and it must carry that screen's own nonce to do so;
	 * what that screen owns is decided here, in code. Otherwise any Lynbro
	 * plugin's Tools form could be pointed at another Lynbro plugin's settings,
	 * since they all share the option prefix.
	 *
	 * @param string $page_slug Admin page slug.
	 * @return array<int,string>
	 */
	function lynbro_tools_keys_for_page( $page_slug ) {
		$slug     = sanitize_key( $page_slug );
		$registry = lynbro_tools_registry();
		$keys     = isset( $registry[ $slug ] ) ? $registry[ $slug ] : array();

		/**
		 * Filter the options owned by a Lynbro screen.
		 *
		 * @param array<int,string> $keys Option names.
		 * @param string            $slug Page slug being acted on.
		 */
		$keys = (array) apply_filters( 'lynbro_tools_option_keys', $keys, $slug );

		return array_values( array_unique( array_filter( $keys, 'lynbro_is_safe_option_key' ) ) );
	}
}

if ( ! function_exists( 'lynbro_tools_export_handler' ) ) {
	/**
	 * admin-post: stream the requested Lynbro options as a JSON download.
	 *
	 * @return void
	 */
	function lynbro_tools_export_handler() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'lynbro-cookie-consent' ) );
		}
		$page = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce for this exact page checked next.
		check_admin_referer( 'lynbro_tools_export_' . $page );

		$out = array();
		foreach ( lynbro_tools_keys_for_page( $page ) as $k ) {
			$out[ $k ] = get_option( $k );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=lynbro-settings-' . gmdate( 'Ymd' ) . '.json' );
		echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}
	add_action( 'admin_post_lynbro_tools_export', 'lynbro_tools_export_handler' );
}

if ( ! function_exists( 'lynbro_tools_reset_handler' ) ) {
	/**
	 * admin-post: delete the requested Lynbro options (reset to defaults).
	 *
	 * @return void
	 */
	function lynbro_tools_reset_handler() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'lynbro-cookie-consent' ) );
		}
		$page = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce for this exact page checked next.
		check_admin_referer( 'lynbro_tools_reset_' . $page );

		foreach ( lynbro_tools_keys_for_page( $page ) as $k ) {
			delete_option( $k );
		}
		$page = '' !== $page ? $page : 'lynbro';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => $page,
					'lynbro_reset' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
	add_action( 'admin_post_lynbro_tools_reset', 'lynbro_tools_reset_handler' );
}
