<?php
/**
 * The Tools -> Code Pulse screen: paste a key, choose what to scan, scan, read findings.
 *
 * Every action checks `manage_options` and a nonce. The key is written to an option and is
 * never rendered back into the page, not even partly.
 *
 * @package CodePulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CodePulse_Admin {

	const PAGE          = 'codepulse';
	const GROUP         = 'codepulse_settings';
	const OPT_KEY       = 'codepulse_key';
	const OPT_BASE_URL  = 'codepulse_base_url';
	const OPT_PROJECT   = 'codepulse_project';
	const OPT_SCOPE     = 'codepulse_scope';
	const OPT_EXCLUDE   = 'codepulse_exclude';
	const OPT_LAST_SCAN = 'codepulse_last_scan';
	const OPT_ACTIVATION = 'codepulse_activation';

	const DEFAULT_BASE_URL = 'https://project-estimate.code-pulse.ai';
	const SCOPES           = array( 'theme', 'plugins', 'mu-plugins' );

	/** Wire up the screen. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_codepulse_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_codepulse_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_codepulse_activate', array( __CLASS__, 'handle_activate' ) );
		add_action( 'admin_post_codepulse_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_post_codepulse_forget', array( __CLASS__, 'handle_forget' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/** Under Tools, because this is a maintenance task rather than a site setting. */
	public static function add_menu() {
		add_management_page(
			__( 'Code Pulse', 'code-pulse' ),
			__( 'Code Pulse', 'code-pulse' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::GROUP,
			self::OPT_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_key_option' ),
				'default'           => '',
				'show_in_rest'      => false, // a credential never belongs in the REST API
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_BASE_URL,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_base_url' ),
				'default'           => self::DEFAULT_BASE_URL,
				'show_in_rest'      => false,
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_PROJECT,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
				'show_in_rest'      => false,
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_SCOPE,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_scope' ),
				'default'           => self::SCOPES,
				'show_in_rest'      => false,
			)
		);
		register_setting(
			self::GROUP,
			self::OPT_EXCLUDE,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_exclude' ),
				'default'           => '',
				'show_in_rest'      => false,
			)
		);
	}

	// ---------------------------------------------------------------- sanitising

	/**
	 * An empty submission means "leave the saved key alone" — the field is always rendered
	 * blank, so saving other settings must not wipe the key.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public static function sanitize_key_option( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return (string) get_option( self::OPT_KEY, '' );
		}
		if ( ! preg_match( '/^cp_ext_[A-Za-z0-9_-]{43}$/', $value ) ) {
			add_settings_error(
				self::OPT_KEY,
				'codepulse_bad_key',
				__( 'That does not look like a Code Pulse key. A key is "cp_ext_" followed by 43 characters — copy it again from your portal. The saved key was left unchanged.', 'code-pulse' ),
				'error'
			);
			return (string) get_option( self::OPT_KEY, '' );
		}
		// A new key invalidates what we knew about the old one.
		delete_option( self::OPT_ACTIVATION );
		return $value;
	}

	/**
	 * @param string $value Submitted URL.
	 * @return string
	 */
	public static function sanitize_base_url( $value ) {
		$value = untrailingslashit( trim( (string) $value ) );
		if ( '' === $value ) {
			return self::DEFAULT_BASE_URL;
		}
		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		return $url ? $url : self::DEFAULT_BASE_URL;
	}

	/**
	 * @param mixed $value Submitted scope.
	 * @return array
	 */
	public static function sanitize_scope( $value ) {
		$value = is_array( $value ) ? $value : array();
		$clean = array();
		foreach ( $value as $scope ) {
			$scope = sanitize_key( $scope );
			if ( in_array( $scope, self::SCOPES, true ) ) {
				$clean[] = $scope;
			}
		}
		return $clean ? array_values( array_unique( $clean ) ) : array( 'theme' );
	}

	/**
	 * @param string $value One gitignore-syntax pattern per line.
	 * @return string
	 */
	public static function sanitize_exclude( $value ) {
		$lines = preg_split( '/\r?\n/', (string) $value );
		$clean = array();
		foreach ( $lines as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}
		return implode( "\n", array_slice( $clean, 0, 100 ) );
	}

	// ---------------------------------------------------------------- helpers

	/** @return string */
	public static function project_name() {
		$configured = trim( (string) get_option( self::OPT_PROJECT, '' ) );
		if ( '' !== $configured ) {
			return $configured;
		}
		$name = get_bloginfo( 'name' );
		return $name ? $name : wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** @return CodePulse_Client|WP_Error */
	protected static function client() {
		$key = (string) get_option( self::OPT_KEY, '' );
		if ( '' === $key ) {
			return new WP_Error( 'codepulse_no_key', __( 'No Code Pulse key saved yet. Paste one above and save.', 'code-pulse' ) );
		}
		return new CodePulse_Client( $key, (string) get_option( self::OPT_BASE_URL, self::DEFAULT_BASE_URL ), self::project_name() );
	}

	/**
	 * @param string $type    'success'|'error'|'warning'|'info'.
	 * @param string $message Already-translated message.
	 */
	protected static function notice( $type, $message ) {
		set_transient( 'codepulse_notice_' . get_current_user_id(), array( $type, $message ), 120 );
	}

	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'tools_page_' . self::PAGE !== $screen->id ) {
			return;
		}
		$key    = 'codepulse_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $notice[0] ),
			esc_html( $notice[1] )
		);
	}

	/** Back to our screen after an admin-post action. */
	protected static function redirect_back() {
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE ) );
		exit;
	}

	/** Every admin-post action goes through this first. */
	protected static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'code-pulse' ), 403 );
		}
		check_admin_referer( $action );
	}

	// ---------------------------------------------------------------- actions

	public static function handle_activate() {
		self::guard( 'codepulse_activate' );

		$client = self::client();
		if ( is_wp_error( $client ) ) {
			self::notice( 'error', $client->get_error_message() );
			self::redirect_back();
		}

		$data = $client->activate();
		if ( is_wp_error( $data ) ) {
			delete_option( self::OPT_ACTIVATION );
			// The server's own message, shown to the admin as written.
			self::notice( 'error', $data->get_error_message() );
			self::redirect_back();
		}

		$data['checked_at'] = time();
		update_option( self::OPT_ACTIVATION, $data, false );
		self::notice( 'success', __( 'Key accepted. Code Pulse is connected to this site.', 'code-pulse' ) );
		self::redirect_back();
	}

	/**
	 * Collect exactly what a scan would send, and show it — without sending it.
	 *
	 * Deliberately needs no key and makes no network request: the point is that anyone
	 * can check what would leave this server before deciding to connect the site at all.
	 */
	public static function handle_preview() {
		self::guard( 'codepulse_preview' );

		wp_raise_memory_limit( 'admin' );

		$scope     = (array) get_option( self::OPT_SCOPE, self::SCOPES );
		$exclude   = array_filter( preg_split( '/\r?\n/', (string) get_option( self::OPT_EXCLUDE, '' ) ) );
		$collected = CodePulse_Collector::collect(
			CodePulse_Collector::site_roots( $scope ),
			array(
				'exclude'  => $exclude,
				'on_limit' => 'truncate',
			)
		);
		if ( is_wp_error( $collected ) ) {
			self::notice( 'error', $collected->get_error_message() );
			self::redirect_back();
		}

		// Only the file list is kept. The contents are dropped here and never stored.
		$paths = array();
		foreach ( $collected['files'] as $file ) {
			$paths[] = $file['path'];
		}

		set_transient(
			self::preview_key(),
			array(
				'paths'      => $paths,
				'skipped'    => $collected['skipped'],
				'redactions' => $collected['redactions'],
				'stats'      => $collected['stats'],
				'made_at'    => time(),
			),
			10 * MINUTE_IN_SECONDS
		);

		self::notice(
			'success',
			sprintf(
				/* translators: 1: number of files, 2: size in MB */
				__( 'Preview only — nothing was uploaded. %1$d files (%2$s MB) would be sent.', 'code-pulse' ),
				(int) $collected['stats']['file_count'],
				number_format_i18n( $collected['stats']['total_bytes'] / 1048576, 2 )
			)
		);
		self::redirect_back();
	}

	/** Transient name for this user's preview result. */
	protected static function preview_key() {
		return 'codepulse_preview_' . get_current_user_id();
	}

	public static function handle_scan() {
		self::guard( 'codepulse_scan' );

		$client = self::client();
		if ( is_wp_error( $client ) ) {
			self::notice( 'error', $client->get_error_message() );
			self::redirect_back();
		}

		// Activation first, always: a lapsed subscription stops here, before we read a
		// single file from disk.
		$activation = $client->activate();
		if ( is_wp_error( $activation ) ) {
			delete_option( self::OPT_ACTIVATION );
			self::notice( 'error', $activation->get_error_message() );
			self::redirect_back();
		}
		$activation['checked_at'] = time();
		update_option( self::OPT_ACTIVATION, $activation, false );

		if ( empty( $activation['can_scan'] ) ) {
			self::notice( 'error', __( 'This key is valid but the account has no product that can run a scan. Subscribe to a product in your Code Pulse portal.', 'code-pulse' ) );
			self::redirect_back();
		}

		// Reading and uploading a whole theme takes longer than a normal admin request.
		// This runs once, only when an administrator presses "Scan now", and never on a
		// front-end request — so the raised limits cannot affect ordinary page loads.
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- deliberate: a scan of a large theme exceeds the default limit, and the alternative is a half-finished upload.
			@set_time_limit( 300 );
		}

		$scope     = (array) get_option( self::OPT_SCOPE, self::SCOPES );
		$exclude   = array_filter( preg_split( '/\r?\n/', (string) get_option( self::OPT_EXCLUDE, '' ) ) );
		$collected = CodePulse_Collector::collect(
			CodePulse_Collector::site_roots( $scope ),
			array(
				'exclude'  => $exclude,
				'on_limit' => 'truncate',
			)
		);
		if ( is_wp_error( $collected ) ) {
			self::notice( 'error', $collected->get_error_message() );
			self::redirect_back();
		}
		if ( 0 === $collected['stats']['file_count'] ) {
			self::notice( 'error', __( 'Nothing to scan: no source files were found in the selected scope.', 'code-pulse' ) );
			self::redirect_back();
		}

		$submitted = $client->scan( $collected['files'] );
		if ( is_wp_error( $submitted ) ) {
			self::notice( 'error', $submitted->get_error_message() );
			self::redirect_back();
		}

		update_option(
			self::OPT_LAST_SCAN,
			array(
				'id'          => isset( $submitted['scan_id'] ) ? (int) $submitted['scan_id'] : 0,
				'status'      => isset( $submitted['status'] ) ? sanitize_key( $submitted['status'] ) : 'received',
				'file_count'  => (int) $collected['stats']['file_count'],
				'total_bytes' => (int) $collected['stats']['total_bytes'],
				'skipped'     => (int) $collected['stats']['skipped'],
				'truncated'   => (bool) $collected['stats']['truncated'],
				'redactions'  => $collected['redactions'],
				'findings'    => array(),
				'started_at'  => time(),
				'checked_at'  => time(),
			),
			false
		);

		self::notice(
			'success',
			sprintf(
				/* translators: 1: number of files, 2: size in MB */
				__( 'Uploaded %1$d files (%2$s MB) to Code Pulse. The findings appear here once the analysis finishes.', 'code-pulse' ),
				(int) $collected['stats']['file_count'],
				number_format_i18n( $collected['stats']['total_bytes'] / 1048576, 2 )
			)
		);
		self::redirect_back();
	}

	public static function handle_refresh() {
		self::guard( 'codepulse_refresh' );
		$updated = self::refresh_last_scan( true );
		if ( is_wp_error( $updated ) ) {
			self::notice( 'error', $updated->get_error_message() );
		}
		self::redirect_back();
	}

	public static function handle_forget() {
		self::guard( 'codepulse_forget' );
		delete_option( self::OPT_KEY );
		delete_option( self::OPT_ACTIVATION );
		self::notice( 'success', __( 'The key was removed from this site. Revoke it in your Code Pulse portal as well if it may have been seen.', 'code-pulse' ) );
		self::redirect_back();
	}

	/**
	 * Fetch the current state of the last scan, if it has not finished.
	 *
	 * @param bool $force Refresh even if we checked a moment ago.
	 * @return true|WP_Error
	 */
	public static function refresh_last_scan( $force = false ) {
		$last = get_option( self::OPT_LAST_SCAN, array() );
		if ( ! is_array( $last ) || empty( $last['id'] ) ) {
			return true;
		}
		if ( in_array( isset( $last['status'] ) ? $last['status'] : '', array( 'done', 'failed' ), true ) && ! $force ) {
			return true;
		}
		// Keep well inside the server's 30-requests-a-minute budget.
		if ( ! $force && isset( $last['checked_at'] ) && ( time() - (int) $last['checked_at'] ) < 10 ) {
			return true;
		}

		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$scan = $client->get_scan( $last['id'] );
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}

		$last['status']     = isset( $scan['status'] ) ? sanitize_key( $scan['status'] ) : 'received';
		$last['file_count'] = isset( $scan['file_count'] ) ? (int) $scan['file_count'] : $last['file_count'];
		$last['findings']   = isset( $scan['findings'] ) && is_array( $scan['findings'] ) ? $scan['findings'] : array();
		$last['error']      = isset( $scan['error'] ) ? (string) $scan['error'] : '';
		$last['checked_at'] = time();
		update_option( self::OPT_LAST_SCAN, $last, false );
		return true;
	}

	// ---------------------------------------------------------------- the screen

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'code-pulse' ), 403 );
		}

		// Pick up findings for a scan that is still running, without hammering the server.
		self::refresh_last_scan( false );

		$has_key    = '' !== (string) get_option( self::OPT_KEY, '' );
		$activation = get_option( self::OPT_ACTIVATION, array() );
		$last       = get_option( self::OPT_LAST_SCAN, array() );
		$scope      = (array) get_option( self::OPT_SCOPE, self::SCOPES );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Code Pulse', 'code-pulse' ); ?></h1>
			<?php
			// This is a Tools page, not a Settings page, so WordPress does not render the
			// errors from our sanitise callbacks for us.
			settings_errors( self::OPT_KEY );
			?>
			<p>
				<?php esc_html_e( 'Send this site\'s theme and plugin source to Code Pulse for analysis. No Git credentials are involved — only a key from your Code Pulse portal.', 'code-pulse' ); ?>
			</p>

			<h2><?php esc_html_e( 'Connection', 'code-pulse' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="codepulse_key"><?php esc_html_e( 'Extension key', 'code-pulse' ); ?></label></th>
						<td>
							<input type="password" id="codepulse_key" name="<?php echo esc_attr( self::OPT_KEY ); ?>"
								value="" class="regular-text" autocomplete="off" spellcheck="false"
								placeholder="cp_ext_&hellip;" />
							<p class="description">
								<?php
								if ( $has_key ) {
									esc_html_e( 'A key is saved. It is never displayed again — leave this blank to keep it, or paste a new key to replace it.', 'code-pulse' );
								} else {
									esc_html_e( 'Create a key in your Code Pulse portal under Extensions and paste it here. It is shown only once.', 'code-pulse' );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codepulse_project"><?php esc_html_e( 'Project name', 'code-pulse' ); ?></label></th>
						<td>
							<input type="text" id="codepulse_project" name="<?php echo esc_attr( self::OPT_PROJECT ); ?>"
								value="<?php echo esc_attr( (string) get_option( self::OPT_PROJECT, '' ) ); ?>" class="regular-text"
								placeholder="<?php echo esc_attr( self::project_name() ); ?>" />
							<p class="description"><?php esc_html_e( 'How this site appears in Code Pulse. Defaults to the site title.', 'code-pulse' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codepulse_base_url"><?php esc_html_e( 'Code Pulse URL', 'code-pulse' ); ?></label></th>
						<td>
							<input type="url" id="codepulse_base_url" name="<?php echo esc_attr( self::OPT_BASE_URL ); ?>"
								value="<?php echo esc_attr( (string) get_option( self::OPT_BASE_URL, self::DEFAULT_BASE_URL ) ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Leave this alone unless Code Pulse told you otherwise.', 'code-pulse' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'What to scan', 'code-pulse' ); ?></th>
						<td>
							<fieldset>
								<?php
								$labels = array(
									'theme'      => __( 'Active theme (and its parent)', 'code-pulse' ),
									'plugins'    => __( 'Active plugins', 'code-pulse' ),
									'mu-plugins' => __( 'Must-use plugins', 'code-pulse' ),
								);
								foreach ( self::SCOPES as $value ) :
									?>
									<label style="display:block;margin-bottom:4px">
										<input type="checkbox" name="<?php echo esc_attr( self::OPT_SCOPE ); ?>[]"
											value="<?php echo esc_attr( $value ); ?>"
											<?php checked( in_array( $value, $scope, true ) ); ?> />
										<?php echo esc_html( $labels[ $value ] ); ?>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'WordPress core (wp-admin, wp-includes), wp-config.php and your uploads are never included.', 'code-pulse' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codepulse_exclude"><?php esc_html_e( 'Also exclude', 'code-pulse' ); ?></label></th>
						<td>
							<textarea id="codepulse_exclude" name="<?php echo esc_attr( self::OPT_EXCLUDE ); ?>" rows="4" class="large-text code"
								placeholder="docs/&#10;*.min.js"><?php echo esc_textarea( (string) get_option( self::OPT_EXCLUDE, '' ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One .gitignore-style pattern per line.', 'code-pulse' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'code-pulse' ) ); ?>
			</form>

			<?php self::render_status( $has_key, $activation ); ?>
			<?php self::render_preview(); ?>
			<?php self::render_last_scan( $last ); ?>
			<?php self::render_privacy_note(); ?>
		</div>
		<?php
	}

	/**
	 * @param bool  $has_key    Whether a key is saved.
	 * @param mixed $activation Cached activation payload.
	 */
	protected static function render_status( $has_key, $activation ) {
		?>
		<h2><?php esc_html_e( 'Status', 'code-pulse' ); ?></h2>
		<?php if ( ! $has_key ) : ?>
			<p><?php esc_html_e( 'No key saved yet. Paste one above to connect this site.', 'code-pulse' ); ?></p>
			<p>
				<?php esc_html_e( 'You do not need a key to look first. Preview reads this site and lists every file a scan would upload — and every file it would leave behind — without sending anything.', 'code-pulse' ); ?>
			</p>
			<p><?php self::action_form( 'codepulse_preview', __( 'Preview', 'code-pulse' ), 'button' ); ?></p>
			<?php return; ?>
		<?php endif; ?>

		<table class="widefat striped" style="max-width:48rem">
			<tbody>
				<tr>
					<th scope="row" style="width:12rem"><?php esc_html_e( 'Key', 'code-pulse' ); ?></th>
					<td><?php esc_html_e( 'Saved on this site (never shown again).', 'code-pulse' ); ?></td>
				</tr>
				<?php if ( is_array( $activation ) && ! empty( $activation['checked_at'] ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Account', 'code-pulse' ); ?></th>
						<td><?php echo esc_html( isset( $activation['project'] ) ? (string) $activation['project'] : '' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Products', 'code-pulse' ); ?></th>
						<td>
							<?php
							$products = isset( $activation['products'] ) ? (array) $activation['products'] : array();
							echo esc_html( $products ? implode( ', ', array_map( 'strval', $products ) ) : __( 'none', 'code-pulse' ) );
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Can scan', 'code-pulse' ); ?></th>
						<td><?php echo empty( $activation['can_scan'] ) ? esc_html__( 'No', 'code-pulse' ) : esc_html__( 'Yes', 'code-pulse' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last checked', 'code-pulse' ); ?></th>
						<td>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: human readable time difference */
									__( '%s ago', 'code-pulse' ),
									human_time_diff( (int) $activation['checked_at'] )
								)
							);
							?>
						</td>
					</tr>
				<?php else : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Account', 'code-pulse' ); ?></th>
						<td><?php esc_html_e( 'Not checked yet — use "Check key" below.', 'code-pulse' ); ?></td>
					</tr>
				<?php endif; ?>
			</tbody>
		</table>

		<p style="margin-top:1rem;display:flex;gap:.5rem;flex-wrap:wrap">
			<?php self::action_form( 'codepulse_preview', __( 'Preview', 'code-pulse' ), 'button' ); ?>
			<?php self::action_form( 'codepulse_activate', __( 'Check key', 'code-pulse' ), 'button' ); ?>
			<?php self::action_form( 'codepulse_scan', __( 'Scan now', 'code-pulse' ), 'button button-primary' ); ?>
			<?php self::action_form( 'codepulse_forget', __( 'Remove key from this site', 'code-pulse' ), 'button button-link-delete' ); ?>
		</p>
		<?php
	}

	/**
	 * @param string $action Action name, also the nonce name.
	 * @param string $label  Button label.
	 * @param string $class  Button classes.
	 */
	protected static function action_form( $action, $label, $class ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * The result of the last Preview, if one was run in the last ten minutes.
	 *
	 * Shows the exact file list that a scan would upload and every file that was left
	 * behind, with the reason. Nothing here was ever sent anywhere.
	 */
	protected static function render_preview() {
		$preview = get_transient( self::preview_key() );
		if ( ! is_array( $preview ) || empty( $preview['stats'] ) ) {
			return;
		}

		$reasons = array(
			'excluded-by-policy'       => __( 'never sent — dependencies, build output or a known credential file', 'code-pulse' ),
			'possible-credential-file' => __( 'never sent — the name looks like a credential file', 'code-pulse' ),
			'excluded-by-config'       => __( 'matched one of your exclude patterns', 'code-pulse' ),
			'gitignored'               => __( 'matched a .gitignore rule', 'code-pulse' ),
			'not-text'                 => __( 'not a text file', 'code-pulse' ),
			'over-file-size-limit'     => __( 'larger than the per-file limit', 'code-pulse' ),
			'over-scan-limit'          => __( 'over the per-scan limit', 'code-pulse' ),
			'symlink'                  => __( 'a symlink — never followed', 'code-pulse' ),
			'unreadable'               => __( 'could not be read', 'code-pulse' ),
			'missing'                  => __( 'folder does not exist', 'code-pulse' ),
		);


		echo '<h2>' . esc_html__( 'Preview — nothing was uploaded', 'code-pulse' ) . '</h2>';
		echo '<p>' . sprintf(
			/* translators: 1: number of files, 2: size in MB, 3: number of skipped files */
			esc_html__( 'A scan would upload %1$d files (%2$s MB) and leave %3$d behind.', 'code-pulse' ),
			(int) $preview['stats']['file_count'],
			esc_html( number_format_i18n( $preview['stats']['total_bytes'] / 1048576, 2 ) ),
			(int) $preview['stats']['skipped']
		) . '</p>';

		if ( ! empty( $preview['redactions'] ) ) {
			$parts = array();
			foreach ( $preview['redactions'] as $rule => $count ) {
				$parts[] = sprintf( '%s &times;%d', esc_html( $rule ), (int) $count );
			}
			echo '<p><strong>' . esc_html__( 'Replaced before upload:', 'code-pulse' ) . '</strong> '
				. wp_kses_post( implode( ', ', $parts ) ) . '</p>';
		}

		echo '<div style="display:flex;gap:2rem;flex-wrap:wrap">';

		echo '<div style="min-width:20rem"><h3>' . esc_html__( 'Would be uploaded', 'code-pulse' ) . '</h3>';
		echo '<ul style="max-height:18rem;overflow:auto;margin:0;font-family:monospace;font-size:12px">';
		foreach ( $preview['paths'] as $path ) {
			echo '<li>' . esc_html( $path ) . '</li>';
		}
		echo '</ul></div>';

		echo '<div style="min-width:20rem"><h3>' . esc_html__( 'Left behind', 'code-pulse' ) . '</h3>';
		if ( empty( $preview['skipped'] ) ) {
			echo '<p>' . esc_html__( 'Nothing was skipped.', 'code-pulse' ) . '</p>';
		} else {
			echo '<ul style="max-height:18rem;overflow:auto;margin:0;font-family:monospace;font-size:12px">';
			foreach ( $preview['skipped'] as $item ) {
				$reason = isset( $item['reason'] ) ? $item['reason'] : '';
				$label  = isset( $reasons[ $reason ] ) ? $reasons[ $reason ] : $reason;
				echo '<li>' . esc_html( $item['path'] ) . ' &mdash; <em>' . esc_html( $label ) . '</em></li>';
			}
			echo '</ul>';
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * @param mixed $last Stored last-scan record.
	 */
	protected static function render_last_scan( $last ) {
		echo '<h2>' . esc_html__( 'Last scan', 'code-pulse' ) . '</h2>';
		if ( ! is_array( $last ) || empty( $last['id'] ) ) {
			echo '<p>' . esc_html__( 'No scan has been run from this site yet.', 'code-pulse' ) . '</p>';
			return;
		}

		$status   = isset( $last['status'] ) ? $last['status'] : 'received';
		$findings = isset( $last['findings'] ) && is_array( $last['findings'] ) ? $last['findings'] : array();
		$labels   = array(
			'received'  => __( 'Received — queued for analysis', 'code-pulse' ),
			'analysing' => __( 'Analysing', 'code-pulse' ),
			'done'      => __( 'Done', 'code-pulse' ),
			'failed'    => __( 'Failed', 'code-pulse' ),
		);
		?>
		<table class="widefat striped" style="max-width:48rem">
			<tbody>
				<tr>
					<th scope="row" style="width:12rem"><?php esc_html_e( 'Scan', 'code-pulse' ); ?></th>
					<td>#<?php echo (int) $last['id']; ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'code-pulse' ); ?></th>
					<td><?php echo esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uploaded', 'code-pulse' ); ?></th>
					<td>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: file count, 2: size in MB */
								__( '%1$d files, %2$s MB', 'code-pulse' ),
								isset( $last['file_count'] ) ? (int) $last['file_count'] : 0,
								number_format_i18n( ( isset( $last['total_bytes'] ) ? (int) $last['total_bytes'] : 0 ) / 1048576, 2 )
							)
						);
						if ( ! empty( $last['truncated'] ) ) {
							echo ' — ' . esc_html__( 'truncated to fit the scan limits', 'code-pulse' );
						}
						?>
					</td>
				</tr>
				<?php if ( ! empty( $last['redactions'] ) && is_array( $last['redactions'] ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Redacted before upload', 'code-pulse' ); ?></th>
						<td>
							<?php
							$parts = array();
							foreach ( $last['redactions'] as $rule => $count ) {
								$parts[] = $rule . ' x' . (int) $count;
							}
							echo esc_html( implode( ', ', $parts ) );
							?>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Started', 'code-pulse' ); ?></th>
					<td>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: human readable time difference */
								__( '%s ago', 'code-pulse' ),
								human_time_diff( isset( $last['started_at'] ) ? (int) $last['started_at'] : time() )
							)
						);
						?>
					</td>
				</tr>
			</tbody>
		</table>

		<p style="margin-top:1rem"><?php self::action_form( 'codepulse_refresh', __( 'Refresh results', 'code-pulse' ), 'button' ); ?></p>

		<?php if ( 'failed' === $status ) : ?>
			<p><?php esc_html_e( 'The analysis failed on the Code Pulse side. Nothing was reported for this scan.', 'code-pulse' ); ?>
			<?php if ( ! empty( $last['error'] ) ) : ?>
				<br /><code><?php echo esc_html( CodePulse_Redactor::scrub( $last['error'] ) ); ?></code>
			<?php endif; ?>
			</p>
		<?php elseif ( 'done' !== $status ) : ?>
			<p><?php esc_html_e( 'Still running. Use "Refresh results" in a moment.', 'code-pulse' ); ?></p>
		<?php elseif ( ! $findings ) : ?>
			<p><?php esc_html_e( 'No findings. Nothing to fix from this scan.', 'code-pulse' ); ?></p>
		<?php else : ?>
			<h3><?php echo esc_html( sprintf( /* translators: %d: number of findings */ _n( '%d finding', '%d findings', count( $findings ), 'code-pulse' ), count( $findings ) ) ); ?></h3>
			<table class="widefat striped">
				<thead>
					<tr>
						<th style="width:7rem"><?php esc_html_e( 'Severity', 'code-pulse' ); ?></th>
						<th style="width:20rem"><?php esc_html_e( 'Where', 'code-pulse' ); ?></th>
						<th><?php esc_html_e( 'Finding', 'code-pulse' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $findings as $finding ) : ?>
						<?php
						$severity = isset( $finding['severity'] ) ? (string) $finding['severity'] : '';
						$where    = isset( $finding['file_path'] ) ? (string) $finding['file_path'] : '';
						if ( ! empty( $finding['line_start'] ) ) {
							$where .= ':' . (int) $finding['line_start'];
						}
						?>
						<tr>
							<td><strong><?php echo esc_html( strtoupper( $severity ) ); ?></strong>
								<?php if ( ! empty( $finding['kind'] ) ) : ?>
									<br /><span class="description"><?php echo esc_html( (string) $finding['kind'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><code><?php echo esc_html( $where ); ?></code></td>
							<td>
								<strong><?php echo esc_html( CodePulse_Redactor::scrub( isset( $finding['title'] ) ? $finding['title'] : '' ) ); ?></strong>
								<?php if ( ! empty( $finding['detail'] ) ) : ?>
									<br /><?php echo esc_html( CodePulse_Redactor::scrub( $finding['detail'] ) ); ?>
								<?php endif; ?>
								<?php if ( ! empty( $finding['suggestion'] ) ) : ?>
									<br /><em><?php echo esc_html( CodePulse_Redactor::scrub( $finding['suggestion'] ) ); ?></em>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	protected static function render_privacy_note() {
		?>
		<h2><?php esc_html_e( 'What is sent', 'code-pulse' ); ?></h2>
		<p><?php esc_html_e( 'Text source files from the scopes you ticked above, plus your project name and the plugin version. Nothing else.', 'code-pulse' ); ?></p>
		<p><strong><?php esc_html_e( 'Never sent:', 'code-pulse' ); ?></strong>
			<?php esc_html_e( 'wp-config.php, WordPress core, your uploads, your database, any .env file, private keys and certificates, lockfiles, dependency folders (node_modules, vendor), build output, images and other binaries, and anything your .gitignore excludes. Symlinks are never followed. Credential-shaped strings found inside the files that do go up are replaced before upload.', 'code-pulse' ); ?>
		</p>
		<?php
	}
}
