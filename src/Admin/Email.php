<?php
/**
 * Pegwork Email screen.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Admin;

use Pegwork\Mail\Log;
use Pegwork\Mail\OAuth;
use Pegwork\Mail\Settings;
use WP_Error;

use const Pegwork\Api\ADMIN_MENU;

/**
 * Pegwork > Email: the sending method and sender, the Google or Microsoft account connection, a test email,
 * and the delivery log (docs/email-delivery-design.md). Every write is a POST to admin-post.php with a nonce
 * and `manage_options`. Secrets never reach the browser: password fields render empty and keep the stored
 * value when left empty.
 */
final class Email {

	/**
	 * Screen slug.
	 */
	public const SLUG = 'pegwork-email';

	/**
	 * `admin-post.php` actions (also the nonce actions).
	 */
	public const SAVE       = 'pegwork_mail_save';
	public const TEST       = 'pegwork_mail_test';
	public const CONNECT    = 'pegwork_mail_connect';
	public const DISCONNECT = 'pegwork_mail_disconnect';

	/**
	 * Log rows per page.
	 */
	public const PER_PAGE = 50;

	/**
	 * Transient prefix of the notice shown after an action; the user ID is appended.
	 */
	private const NOTICE = 'pegwork_mail_notice_';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Registers the hooks. Safe to call more than once.
	 */
	public static function register(): void {
		if ( has_action( 'admin_menu', array( self::class, 'add_menu' ) ) ) {
			return;
		}
		// After the default-priority screens (options pages, module screens), before Modules.
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 100 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'failure_notice' ) );
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'handle_save' ) );
		add_action( 'admin_post_' . self::TEST, array( self::class, 'handle_test' ) );
		add_action( 'admin_post_' . self::CONNECT, array( self::class, 'handle_connect' ) );
		add_action( 'admin_post_' . self::DISCONNECT, array( self::class, 'handle_disconnect' ) );
	}

	/**
	 * Adds the submenu. Hooked to admin_menu.
	 */
	public static function add_menu(): void {
		self::$hook = (string) add_submenu_page(
			ADMIN_MENU,
			__( 'Pegwork Email', 'pegwork' ),
			__( 'Email', 'pegwork' ),
			Menu::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' ),
			80
		);
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string, string|int> $args Query arguments, such as `tab` => `log`.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Stores a notice for the current user's next view of the screen.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message (plain text).
	 */
	public static function flash( string $type, string $message ): void {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Adds the screen's styles and the script that shows the fields of the chosen method. Without JavaScript
	 * every section shows. Hooked to admin_enqueue_scripts.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_register_style( 'pegwork-email', false, array(), PEGWORK_VERSION );
		wp_enqueue_style( 'pegwork-email' );
		wp_add_inline_style(
			'pegwork-email',
			'.pegwork-email .pegwork-log td,.pegwork-email .pegwork-log th{overflow-wrap:anywhere;}'
			. '.pegwork-email h2{margin-top:2em;}'
			. '.pegwork-email .pegwork-inline-form{display:inline-block;margin-inline-end:8px;}'
			. '.pegwork-email .pegwork-pages{margin:1em 0;display:flex;gap:1em;}'
			. '.pegwork-email .pegwork-result-failed{color:#b32d2e;font-weight:600;}'
			. '.pegwork-email .pegwork-setup-steps{max-width:800px;margin:1em 0;padding:.5em 1em;background:#fff;border:1px solid #c3c4c7;}'
			. '.pegwork-email .pegwork-setup-steps summary{cursor:pointer;font-weight:600;}'
			. '.pegwork-email .pegwork-setup-steps li{margin:.6em 0;}'
			. '.pegwork-email .pegwork-copy-status{margin-inline-start:8px;}'
		);
		wp_register_script( 'pegwork-email', false, array(), PEGWORK_VERSION, true );
		wp_enqueue_script( 'pegwork-email' );
		wp_add_inline_script(
			'pegwork-email',
			'(function(){var f=document.getElementById("pegwork-mail-settings");if(!f){return;}'
			. 'function s(){var t=f.querySelector("input[name=transport]:checked"),v=t?t.value:"",p=f.querySelector("select[name=\'smtp[preset]\']");'
			. 'f.querySelectorAll("[data-pegwork-transport]").forEach(function(e){e.hidden=e.getAttribute("data-pegwork-transport")!==v;});'
			. 'f.querySelectorAll("[data-pegwork-preset]").forEach(function(e){e.hidden=!p||e.getAttribute("data-pegwork-preset")!==p.value;});}'
			. 'f.querySelectorAll("[data-pegwork-copy]").forEach(function(i){var b=document.createElement("button"),m=document.createElement("span");'
			. 'b.type="button";b.className="button";b.textContent=i.getAttribute("data-pegwork-copy");'
			. 'm.className="pegwork-copy-status";m.setAttribute("role","status");m.setAttribute("aria-live","polite");'
			. 'function say(k){m.textContent=i.getAttribute(k);}'
			. 'b.addEventListener("click",function(){i.focus();i.select();m.textContent="";'
			. 'var ok=false;try{ok=document.execCommand("copy");}catch(e){}'
			. 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(i.value).then(function(){say("data-pegwork-copied");},function(){say(ok?"data-pegwork-copied":"data-pegwork-copy-failed");});}'
			. 'else{say(ok?"data-pegwork-copied":"data-pegwork-copy-failed");}});'
			. 'i.insertAdjacentElement("afterend",m);i.insertAdjacentElement("afterend",b);});'
			. 'f.addEventListener("change",s);s();})();'
		);
	}

	/**
	 * Prints the screen. Menu callback.
	 */
	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'pegwork' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) && 'log' === $_GET['tab'] ? 'log' : 'settings';

		echo '<div class="wrap pegwork-admin pegwork-email">';
		echo '<h1>' . esc_html__( 'Pegwork Email', 'pegwork' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Email screens', 'pegwork' ) . '">';
		foreach ( array(
			'settings' => __( 'Settings', 'pegwork' ),
			'log'      => __( 'Delivery log', 'pegwork' ),
		) as $key => $label ) {
			$current = $key === $tab;
			echo '<a class="nav-tab' . ( $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( 'log' === $key ? array( 'tab' => 'log' ) : array() ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		if ( 'log' === $tab ) {
			self::render_log();
		} else {
			self::render_settings();
		}
		echo '</div>';
	}

	/**
	 * Label of a transport.
	 *
	 * @param string $transport Transport.
	 */
	public static function transport_label( string $transport ): string {
		$labels = array(
			'default'   => __( 'WordPress default', 'pegwork' ),
			'smtp'      => __( 'SMTP', 'pegwork' ),
			'google'    => __( 'Google', 'pegwork' ),
			'microsoft' => __( 'Microsoft', 'pegwork' ),
		);
		return $labels[ $transport ] ?? $transport;
	}

	/**
	 * Prints the settings tab.
	 */
	private static function render_settings(): void {
		$settings = Settings::get();
		$problem  = Settings::problem( $settings );
		if ( '' !== $problem ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $problem ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="pegwork-mail-settings">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '">';
		self::nonce_field( self::SAVE );

		echo '<h2>' . esc_html__( 'Sending method', 'pegwork' ) . '</h2>';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Sending method', 'pegwork' ) . '</legend>';
		$methods = array(
			'default'   => __( 'The web server sends email, as WordPress does without Pegwork. It needs no setup, but the mail is not signed for your domain and often lands in spam.', 'pegwork' ),
			'smtp'      => __( 'Sign in to an SMTP server with a username and password, such as a Gmail app password or your host\'s mail server.', 'pegwork' ),
			'google'    => __( 'Send through a Google Workspace or Gmail account with Google sign-in (Gmail API). Needs a free Google Cloud OAuth client.', 'pegwork' ),
			'microsoft' => __( 'Send through a Microsoft 365 or Outlook.com account with Microsoft sign-in (Microsoft Graph). Needs a free Microsoft Entra app registration.', 'pegwork' ),
		);
		foreach ( $methods as $value => $description ) {
			$id = 'pegwork-transport-' . $value;
			echo '<p><label for="' . esc_attr( $id ) . '"><input type="radio" name="transport" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" aria-describedby="' . esc_attr( $id ) . '-description"' . checked( $settings['transport'], $value, false ) . '> <strong>' . esc_html( self::transport_label( $value ) ) . '</strong></label>';
			echo '<br><span class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</span></p>';
		}
		echo '</fieldset>';

		echo '<h2>' . esc_html__( 'Sender', 'pegwork' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::text_row( 'from_email', 'from_email', __( 'From address', 'pegwork' ), (string) $settings['from_email'], __( 'Leave empty to keep WordPress\'s default (or, with Google and Microsoft, the connected account). With Google and Microsoft this must be the connected account or a send-as address that account may use.', 'pegwork' ), 'email' );
		self::text_row( 'from_name', 'from_name', __( 'From name', 'pegwork' ), (string) $settings['from_name'], __( 'Leave empty to keep the name WordPress or the sending plugin uses.', 'pegwork' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Every email', 'pegwork' ) . '</th><td>';
		echo '<label for="pegwork-force-from"><input type="checkbox" name="force_from" id="pegwork-force-from" value="1" aria-describedby="pegwork-force-from-description"' . checked( (bool) $settings['force_from'], true, false ) . '> ' . esc_html__( 'Use this sender for every email', 'pegwork' ) . '</label>';
		echo '<p class="description" id="pegwork-force-from-description">' . esc_html__( 'When off, only WordPress\'s default sender is replaced and plugins that set their own keep it. Google and Microsoft always send from the address above.', 'pegwork' ) . '</p>';
		echo '</td></tr></tbody></table>';

		self::render_smtp( $settings );
		self::render_provider( 'google', $settings );
		self::render_provider( 'microsoft', $settings );

		submit_button( __( 'Save Changes', 'pegwork' ) );
		echo '</form>';

		self::render_connection( $settings );
		self::render_test();
	}

	/**
	 * Prints the SMTP section.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function render_smtp( array $settings ): void {
		$smtp = $settings['smtp'];
		echo '<div data-pegwork-transport="smtp">';
		echo '<h2>' . esc_html__( 'SMTP server', 'pegwork' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="pegwork-smtp-preset">' . esc_html__( 'Provider', 'pegwork' ) . '</label></th><td>';
		echo '<select name="smtp[preset]" id="pegwork-smtp-preset" aria-describedby="pegwork-smtp-preset-description">';
		foreach ( array(
			'gmail'     => __( 'Gmail or Google Workspace', 'pegwork' ),
			'microsoft' => __( 'Outlook.com or Microsoft 365', 'pegwork' ),
			'other'     => __( 'Other SMTP server', 'pegwork' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $smtp['preset'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<div id="pegwork-smtp-preset-description">';
		echo '<p class="description" data-pegwork-preset="gmail">' . esc_html__( 'Uses smtp.gmail.com, port 587, STARTTLS. The password is a Google app password (Google Account > Security > App passwords; needs 2-Step Verification), not your normal password.', 'pegwork' ) . '</p>';
		echo '<p class="description" data-pegwork-preset="microsoft">' . esc_html__( 'Uses smtp.office365.com, port 587, STARTTLS. Microsoft is retiring password sign-in for SMTP, and many Microsoft 365 organizations already have it turned off: choose Microsoft sign-in above instead when you can.', 'pegwork' ) . '</p>';
		echo '<p class="description" data-pegwork-preset="other">' . esc_html__( 'Enter the server details your email provider or host gives you.', 'pegwork' ) . '</p>';
		echo '</div></td></tr></tbody>';

		echo '<tbody data-pegwork-preset="other">';
		self::text_row( 'pegwork-smtp-host', 'smtp[host]', __( 'Host', 'pegwork' ), (string) $smtp['host'], __( 'Such as smtp.example.org.', 'pegwork' ) );
		self::text_row( 'pegwork-smtp-port', 'smtp[port]', __( 'Port', 'pegwork' ), (string) $smtp['port'], __( 'Usually 587 with STARTTLS or 465 with SSL.', 'pegwork' ), 'number' );
		echo '<tr><th scope="row"><label for="pegwork-smtp-encryption">' . esc_html__( 'Encryption', 'pegwork' ) . '</label></th><td><select name="smtp[encryption]" id="pegwork-smtp-encryption">';
		foreach ( array(
			'tls'  => __( 'STARTTLS', 'pegwork' ),
			'ssl'  => __( 'SSL/TLS', 'pegwork' ),
			'none' => __( 'None', 'pegwork' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $smtp['encryption'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Authentication', 'pegwork' ) . '</th><td><label for="pegwork-smtp-auth"><input type="checkbox" name="smtp[auth]" id="pegwork-smtp-auth" value="1"' . checked( (bool) $smtp['auth'], true, false ) . '> ' . esc_html__( 'Sign in with a username and password', 'pegwork' ) . '</label></td></tr>';
		echo '</tbody><tbody>';
		self::text_row( 'pegwork-smtp-username', 'smtp[username]', __( 'Username', 'pegwork' ), (string) $smtp['username'], __( 'Usually the full email address.', 'pegwork' ), 'text', 'username' );
		self::secret_row( 'smtp_password', 'pegwork-smtp-password', __( 'Password', 'pegwork' ) );
		echo '</tbody></table></div>';
	}

	/**
	 * Prints the Google or Microsoft section.
	 *
	 * @param string               $provider google or microsoft.
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function render_provider( string $provider, array $settings ): void {
		$google = 'google' === $provider;
		echo '<div data-pegwork-transport="' . esc_attr( $provider ) . '">';
		echo '<h2>' . esc_html( $google ? __( 'Google sign-in', 'pegwork' ) : __( 'Microsoft sign-in', 'pegwork' ) ) . '</h2>';
		echo '<p>' . esc_html(
			$google
				? __( 'Create an OAuth client (type Web application) in a Google Cloud project with the Gmail API enabled, add the redirect URI below, then paste its client ID and secret here. docs/email.md has the steps.', 'pegwork' )
				: __( 'Register an app in Microsoft Entra (App registrations) with a Web redirect URI set to the one below and a client secret, then paste its application (client) ID and secret here. docs/email.md has the steps.', 'pegwork' )
		) . '</p>';
		if ( $google ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Set the app\'s publishing status to "In production" (or its user type to "Internal" on Google Workspace). An app left in "Testing" stops working after 7 days and needs signing in again.', 'pegwork' ) . '</p></div>';
		}
		if ( $google ) {
			$connected = '' !== (string) $settings['google']['account'] && 'saved' === Settings::secret_state( 'google_refresh' );
			self::render_google_steps( ! $connected );
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="pegwork-' . esc_attr( $provider ) . '-redirect">' . esc_html__( 'Redirect URI', 'pegwork' ) . '</label></th><td>';
		echo '<input type="text" readonly class="large-text code" id="pegwork-' . esc_attr( $provider ) . '-redirect" data-pegwork-copy="' . esc_attr__( 'Copy', 'pegwork' ) . '" data-pegwork-copied="' . esc_attr__( 'Copied to the clipboard.', 'pegwork' ) . '" data-pegwork-copy-failed="' . esc_attr__( 'Could not copy. Select the address and copy it.', 'pegwork' ) . '" value="' . esc_attr( OAuth::redirect_uri() ) . '" aria-describedby="pegwork-' . esc_attr( $provider ) . '-redirect-description">';
		echo '<p class="description" id="pegwork-' . esc_attr( $provider ) . '-redirect-description">' . esc_html__( 'Copy this exactly into the app\'s redirect URIs. It must be https unless the site runs on localhost.', 'pegwork' ) . '</p></td></tr>';
		self::text_row( 'pegwork-' . $provider . '-client-id', $provider . '[client_id]', $google ? __( 'Client ID', 'pegwork' ) : __( 'Application (client) ID', 'pegwork' ), (string) $settings[ $provider ]['client_id'], '', 'text', 'off', 'large-text code' );
		if ( ! $google ) {
			self::text_row( 'pegwork-microsoft-tenant', 'microsoft[tenant]', __( 'Tenant', 'pegwork' ), (string) $settings['microsoft']['tenant'], __( 'common (any account), organizations (work or school accounts), consumers (Outlook.com accounts), or your directory (tenant) ID for a single-tenant app.', 'pegwork' ) );
		}
		self::secret_row( $provider . '_client_secret', 'pegwork-' . $provider . '-client-secret', __( 'Client secret', 'pegwork' ) );
		echo '</tbody></table></div>';
	}

	/**
	 * One link to a Google Cloud console page, opening in a new tab.
	 *
	 * @param string $url  Console URL.
	 * @param string $text Link text (already translated).
	 */
	private static function console_link( string $url, string $text ): string {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text )
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'pegwork' ) . '</span></a>';
	}

	/**
	 * Prints the collapsible Google Cloud setup checklist.
	 *
	 * @param bool $open Whether it starts open (no account connected yet).
	 */
	private static function render_google_steps( bool $open ): void {
		$base = 'https://console.cloud.google.com/';
		echo '<details class="pegwork-setup-steps"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Google setup steps', 'pegwork' ) . '</summary><ol>';
		$steps   = array(
			/* translators: 1: link "Create a project", 2: example project name. */
			sprintf( esc_html__( '%1$s and name it, for example, "%2$s". Make sure it is the selected project afterwards.', 'pegwork' ), self::console_link( $base . 'projectcreate', __( 'Create a project', 'pegwork' ) ), esc_html__( 'Website email', 'pegwork' ) ),
			/* translators: 1: link "Open the Gmail API page", 2: button name. */
			sprintf( esc_html__( '%1$s and press %2$s.', 'pegwork' ), self::console_link( $base . 'apis/library/gmail.googleapis.com', __( 'Open the Gmail API page', 'pegwork' ) ), '<strong>' . esc_html__( 'Enable', 'pegwork' ) . '</strong>' ),
			/* translators: 1: link "Set up sign-in", 2: button name, 3: link "Audience page", 4: status name. */
			sprintf( esc_html__( '%1$s and press %2$s. Choose Internal if the sending account is in Google Workspace. Otherwise choose External, then on the %3$s set the app to %4$s so the connection does not expire after 7 days. (For a quick test, staying in Testing with yourself added as a test user also works.)', 'pegwork' ), self::console_link( $base . 'auth/overview', __( 'Set up sign-in', 'pegwork' ) ), '<strong>' . esc_html__( 'Get started', 'pegwork' ) . '</strong>', self::console_link( $base . 'auth/audience', __( 'Audience page', 'pegwork' ) ), '<strong>' . esc_html__( 'In production', 'pegwork' ) . '</strong>' ),
			/* translators: 1: link "Create the client", 2: client type. */
			sprintf( esc_html__( '%1$s with type %2$s. Paste the Redirect URI shown below under Authorized redirect URIs, then copy the Client ID and Client secret into the fields below and press Save Changes.', 'pegwork' ), self::console_link( $base . 'auth/clients/create', __( 'Create the client', 'pegwork' ) ), '<strong>' . esc_html__( 'Web application', 'pegwork' ) . '</strong>' ),
			/* translators: %s: button name. */
			sprintf( esc_html__( 'Press %s.', 'pegwork' ), '<strong>' . esc_html__( 'Sign in with Google', 'pegwork' ) . '</strong>' ),
		);
		$allowed = array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span'   => array( 'class' => true ),
			'strong' => array(),
		);
		foreach ( $steps as $step ) {
			echo '<li>' . wp_kses( $step, $allowed ) . '</li>';
		}
		echo '</ol></details>';
	}

	/**
	 * Prints the account connection section for the saved Google or Microsoft method.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function render_connection( array $settings ): void {
		$provider = Settings::provider( (string) $settings['transport'] );
		if ( null === $provider ) {
			return;
		}
		$label   = self::transport_label( $provider );
		$account = (string) $settings[ $provider ]['account'];
		$state   = Settings::secret_state( $provider . '_refresh' );

		echo '<h2>' . esc_html__( 'Account connection', 'pegwork' ) . '</h2>';
		if ( ! empty( $settings['status']['needs_signin'] ) ) {
			/* translators: 1: email address, 2: Google or Microsoft. */
			$text = sprintf( __( '%1$s needs signing in again: %2$s no longer accepts the connection.', 'pegwork' ), '' !== $account ? $account : __( 'The account', 'pegwork' ), $label );
		} elseif ( '' !== $account && 'saved' === $state ) {
			/* translators: %s: email address. */
			$text = sprintf( __( 'Connected as %s.', 'pegwork' ), $account );
		} else {
			$text = __( 'No account is connected.', 'pegwork' );
		}
		echo '<p>' . esc_html( $text ) . '</p>';

		$ready = '' !== $settings[ $provider ]['client_id'] && null !== Settings::secret( $provider . '_client_secret' );
		if ( $ready ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pegwork-inline-form">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::CONNECT ) . '">';
			self::nonce_field( self::CONNECT );
			/* translators: %s: Google or Microsoft. */
			echo '<button type="submit" class="button button-primary">' . esc_html( sprintf( '' !== $account ? __( 'Sign in with %s again', 'pegwork' ) : __( 'Sign in with %s', 'pegwork' ), $label ) ) . '</button>';
			echo '</form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Save the client ID and client secret to sign in.', 'pegwork' ) . '</p>';
		}
		if ( '' !== $account || 'missing' !== $state ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pegwork-inline-form">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::DISCONNECT ) . '">';
			echo '<input type="hidden" name="provider" value="' . esc_attr( $provider ) . '">';
			self::nonce_field( self::DISCONNECT );
			echo '<button type="submit" class="button">' . esc_html__( 'Disconnect', 'pegwork' ) . '</button>';
			echo '</form>';
		}
		if ( 'microsoft' === $provider ) {
			echo '<p class="description">' . esc_html__( 'Disconnect deletes the connection from this site. Microsoft has no way for the site to revoke it, so also remove the app from the account\'s app permissions (account.microsoft.com, Privacy, or myapps.microsoft.com for work accounts).', 'pegwork' ) . '</p>';
		}
	}

	/**
	 * Prints the test email form.
	 */
	private static function render_test(): void {
		$user = wp_get_current_user();
		echo '<h2>' . esc_html__( 'Send a test email', 'pegwork' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::TEST ) . '">';
		self::nonce_field( self::TEST );
		echo '<p><label for="pegwork-test-to">' . esc_html__( 'Send to', 'pegwork' ) . '</label> ';
		echo '<input type="email" name="test_to" id="pegwork-test-to" class="regular-text" autocomplete="email" required value="' . esc_attr( (string) $user->user_email ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Send test email', 'pegwork' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Uses the saved settings. Save changes first.', 'pegwork' ) . '</p>';
		echo '</form>';
	}

	/**
	 * Prints a text input row.
	 *
	 * @param string $id           Input ID.
	 * @param string $name         Input name.
	 * @param string $label        Label.
	 * @param string $value        Value.
	 * @param string $description  Description, '' for none.
	 * @param string $type         Input type.
	 * @param string $autocomplete Autocomplete token.
	 * @param string $css          Input class.
	 */
	private static function text_row( string $id, string $name, string $label, string $value, string $description, string $type = 'text', string $autocomplete = 'off', string $css = 'regular-text' ): void {
		$described = '' !== $description ? ' aria-describedby="' . esc_attr( $id ) . '-description"' : '';
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" class="' . esc_attr( 'number' === $type ? 'small-text' : $css ) . '" autocomplete="' . esc_attr( $autocomplete ) . '" value="' . esc_attr( $value ) . '"' . $described . ( 'number' === $type ? ' min="1" max="65535"' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $described is escaped above.
		if ( '' !== $description ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Prints a secret row: empty password input, or "Set in wp-config.php" when a constant supplies it.
	 *
	 * @param string $name  Secret name (also the input name).
	 * @param string $id    Input ID.
	 * @param string $label Label.
	 */
	private static function secret_row( string $name, string $id, string $label ): void {
		$state = Settings::secret_state( $name );
		if ( 'constant' === $state ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><p>';
			/* translators: %s: constant name. */
			echo esc_html( sprintf( __( 'Set in wp-config.php (%s).', 'pegwork' ), (string) Settings::constant_name( $name ) ) );
			echo '</p></td></tr>';
			return;
		}
		$descriptions = array(
			'saved'      => __( 'Saved (replace): leave empty to keep the saved value, or type a new one.', 'pegwork' ),
			'unreadable' => __( 'The saved value can no longer be read because the site\'s secret keys changed. Enter it again.', 'pegwork' ),
			'missing'    => '',
		);
		$description  = $descriptions[ $state ] ?? '';
		$constant     = Settings::constant_name( $name );
		if ( null !== $constant ) {
			/* translators: %s: constant name. */
			$description = trim( $description . ' ' . sprintf( __( 'Or define %s in wp-config.php.', 'pegwork' ), $constant ) );
		}
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="password" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" class="regular-text" autocomplete="new-password" spellcheck="false" value="" aria-describedby="' . esc_attr( $id ) . '-description">';
		echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Prints the delivery log tab.
	 */
	private static function render_log(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter and paging.
		$status = isset( $_GET['status'] ) && 'failed' === $_GET['status'] ? 'failed' : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$days  = Log::days();
		$since = 0 === $days ? 0 : time() - $days * DAY_IN_SECONDS;

		if ( 0 === $days ) {
			echo '<p>' . esc_html__( 'Logging is turned off (the pegwork_mail_log_days filter returns 0).', 'pegwork' ) . '</p>';
		} else {
			/* translators: %d: number of days. */
			echo '<p>' . esc_html( sprintf( _n( 'Emails from the last %d day, newest first. The message text is not stored.', 'Emails from the last %d days, newest first. The message text is not stored.', $days, 'pegwork' ), $days ) ) . '</p>';
		}

		$all        = Log::count( '', $since );
		$failed     = Log::count( 'failed', $since );
		$failed_url = self::url(
			array(
				'tab'    => 'log',
				'status' => 'failed',
			)
		);
		echo '<ul class="subsubsub">';
		/* translators: %s: number of emails. */
		echo '<li><a href="' . esc_url( self::url( array( 'tab' => 'log' ) ) ) . '"' . ( '' === $status ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( sprintf( __( 'All (%s)', 'pegwork' ), number_format_i18n( $all ) ) ) . '</a> |</li> ';
		/* translators: %s: number of emails. */
		echo '<li><a href="' . esc_url( $failed_url ) . '"' . ( 'failed' === $status ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( sprintf( __( 'Failed (%s)', 'pegwork' ), number_format_i18n( $failed ) ) ) . '</a></li>';
		echo '</ul><br class="clear">';

		$rows = Log::query(
			array(
				'status' => $status,
				'since'  => $since,
				'limit'  => self::PER_PAGE,
				'offset' => ( $paged - 1 ) * self::PER_PAGE,
			)
		);

		// Not wp-list-table: its small-screen CSS stacks cells without their headers.
		echo '<table class="widefat striped pegwork-table pegwork-log">';
		echo '<caption class="screen-reader-text">' . esc_html( 'failed' === $status ? __( 'Failed emails', 'pegwork' ) : __( 'Emails', 'pegwork' ) ) . '</caption>';
		echo '<thead><tr>';
		foreach ( array( __( 'Time', 'pegwork' ), __( 'Recipients', 'pegwork' ), __( 'Subject', 'pegwork' ), __( 'Method', 'pegwork' ), __( 'Result', 'pegwork' ), __( 'Details', 'pegwork' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr class="no-items"><td colspan="6">' . esc_html( 'failed' === $status ? __( 'No failed emails.', 'pegwork' ) : __( 'No emails logged yet.', 'pegwork' ) ) . '</td></tr>';
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $rows as $row ) {
			$failed_row = 'failed' === $row['status'];
			$details    = $failed_row ? $row['error'] : '';
			if ( '' !== $row['source'] ) {
				/* translators: %s: source, such as forms. */
				$details = trim( $details . ' ' . sprintf( __( '(source: %s)', 'pegwork' ), $row['source'] ) );
			}
			echo '<tr>';
			echo '<th scope="row">' . esc_html( get_date_from_gmt( $row['created_at'], $format ) ) . '</th>';
			echo '<td>' . esc_html( implode( ', ', $row['to'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['subject'] ) . '</td>';
			echo '<td>' . esc_html( self::transport_label( $row['transport'] ) ) . '</td>';
			echo '<td' . ( $failed_row ? ' class="pegwork-result-failed"' : '' ) . '>' . esc_html( $failed_row ? __( 'Failed', 'pegwork' ) : __( 'Sent', 'pegwork' ) ) . '</td>';
			echo '<td>' . esc_html( $details ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$total = 'failed' === $status ? $failed : $all;
		if ( $total > self::PER_PAGE ) {
			$base = array_filter(
				array(
					'tab'    => 'log',
					'status' => $status,
				)
			);
			echo '<nav class="pegwork-pages" aria-label="' . esc_attr__( 'Log pages', 'pegwork' ) . '">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( self::url( array_merge( $base, array( 'paged' => $paged - 1 ) ) ) ) . '">' . esc_html__( 'Newer emails', 'pegwork' ) . '</a>';
			}
			if ( $paged * self::PER_PAGE < $total ) {
				echo '<a class="button" href="' . esc_url( self::url( array_merge( $base, array( 'paged' => $paged + 1 ) ) ) ) . '">' . esc_html__( 'Older emails', 'pegwork' ) . '</a>';
			}
			echo '</nav>';
		}
		echo '<p class="pegwork-cli-note">';
		/* translators: %s: CLI command. */
		printf( esc_html__( 'Also available as %s.', 'pegwork' ), '<code>wp pegwork mail log [--failed]</code>' );
		echo '</p>';
	}

	/**
	 * Saves the settings form. Hooked to admin_post_pegwork_mail_save.
	 */
	public static function handle_save(): void {
		self::guard( self::SAVE );
		$current = Settings::get();
		$input   = array();
		foreach ( array( 'transport', 'from_email', 'from_name', 'force_from', 'smtp', 'google', 'microsoft' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Sanitized field by field in Settings::sanitize().
				$input[ $key ] = wp_unslash( $_POST[ $key ] );
			}
		}
		list( $settings, $errors ) = Settings::sanitize( $input, $current );
		Settings::update( $settings );

		foreach ( array( 'smtp_password', 'google_client_secret', 'microsoft_client_secret' ) as $name ) {
			if ( 'constant' === Settings::secret_state( $name ) || ! isset( $_POST[ $name ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
				continue;
			}
			// Secrets are kept exactly as typed (an app password may contain spaces), minus control characters.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Verified in guard(); stripped of control characters, sealed, never echoed.
			$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) wp_unslash( $_POST[ $name ] ) ) );
			if ( '' !== $value && ! Settings::set_secret( $name, $value ) ) {
				$errors[] = __( 'Secrets cannot be saved because this server cannot encrypt them (libsodium is missing). Define them in wp-config.php instead.', 'pegwork' );
			}
		}

		// A different client invalidates the connection made with the old one.
		foreach ( array( 'google', 'microsoft' ) as $provider ) {
			if ( $settings[ $provider ]['client_id'] !== $current[ $provider ]['client_id'] && 'missing' !== Settings::secret_state( $provider . '_refresh' ) ) {
				Settings::set_secret( $provider . '_refresh', null );
				OAuth::forget_token( $provider );
			}
		}

		self::flash( $errors ? 'error' : 'success', $errors ? implode( ' ', $errors ) : __( 'Settings saved.', 'pegwork' ) );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Sends a test email. Hooked to admin_post_pegwork_mail_test.
	 */
	public static function handle_test(): void {
		self::guard( self::TEST );
		$to = isset( $_POST['test_to'] ) ? sanitize_email( wp_unslash( $_POST['test_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		if ( ! is_email( $to ) ) {
			self::flash( 'error', __( 'Enter a valid email address to send the test to.', 'pegwork' ) );
		} else {
			$result = self::send_test( $to );
			self::flash( $result instanceof WP_Error ? 'error' : 'success', $result instanceof WP_Error ? $result->get_error_message() : $result );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Sends a test email with the saved settings. Shared with `wp pegwork mail test`.
	 *
	 * @param string $to Address.
	 * @return string|WP_Error Success message, or the error with the provider's text.
	 */
	public static function send_test( string $to ) {
		$transport = Settings::transport();
		$label     = self::transport_label( $transport );
		$error     = null;
		$catch     = static function ( $failure ) use ( &$error ): void {
			$error = $failure instanceof WP_Error ? $failure->get_error_message() : '';
		};
		$source    = static fn() => 'test';
		add_action( 'wp_mail_failed', $catch );
		add_filter( 'pegwork_mail_source', $source );
		try {
			$sent = wp_mail(
				$to,
				/* translators: %s: site name. */
				sprintf( __( 'Test email from %s', 'pegwork' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				/* translators: 1: sending method, 2: site address. */
				sprintf( __( "This test email was sent by Pegwork with the %1\$s sending method on %2\$s.\n\nIf it arrived in your inbox (not spam), email delivery works.", 'pegwork' ), $label, home_url( '/' ) )
			);
		} finally {
			remove_action( 'wp_mail_failed', $catch );
			remove_filter( 'pegwork_mail_source', $source );
		}
		if ( $sent ) {
			/* translators: 1: email address, 2: sending method. */
			return sprintf( __( 'Test email sent to %1$s with %2$s. Check that it arrived, and not in spam.', 'pegwork' ), $to, $label );
		}
		/* translators: %s: error message. */
		return new WP_Error( 'pegwork_mail_test_failed', sprintf( __( 'The test email failed: %s', 'pegwork' ), null !== $error && '' !== $error ? $error : __( 'wp_mail() returned false.', 'pegwork' ) ) );
	}

	/**
	 * Starts a Google or Microsoft sign-in. Hooked to admin_post_pegwork_mail_connect.
	 */
	public static function handle_connect(): void {
		self::guard( self::CONNECT );
		$provider = Settings::provider();
		$url      = null === $provider ? new WP_Error( 'pegwork_mail_oauth_config', __( 'Choose Google or Microsoft sign-in and save first.', 'pegwork' ) ) : OAuth::start( $provider );
		if ( $url instanceof WP_Error ) {
			self::flash( 'error', $url->get_error_message() );
			wp_safe_redirect( self::url() );
			exit;
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The provider's fixed sign-in URL (OAuth constants).
		exit;
	}

	/**
	 * Disconnects the Google or Microsoft account. Hooked to admin_post_pegwork_mail_disconnect.
	 */
	public static function handle_disconnect(): void {
		self::guard( self::DISCONNECT );
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		if ( in_array( $provider, array( 'google', 'microsoft' ), true ) ) {
			OAuth::disconnect( $provider );
			/* translators: %s: Google or Microsoft. */
			self::flash( 'success', sprintf( __( 'The %s account was disconnected.', 'pegwork' ), self::transport_label( $provider ) ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Shows on every Pegwork screen when emails failed in the last 24 hours, or the selected method cannot
	 * send. Hooked to admin_notices.
	 */
	public static function failure_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}
		$id = (string) $screen->id;
		if ( 'toplevel_page_' . ADMIN_MENU !== $id && ! str_starts_with( $id, ADMIN_MENU . '_page_' ) ) {
			return;
		}
		$failed = Log::count( 'failed', time() - DAY_IN_SECONDS );
		if ( $failed > 0 ) {
			echo '<div class="notice notice-error"><p>';
			/* translators: %s: number of emails. */
			echo esc_html( sprintf( _n( '%s email failed to send in the last 24 hours.', '%s emails failed to send in the last 24 hours.', $failed, 'pegwork' ), number_format_i18n( $failed ) ) );
			echo ' <a href="' . esc_url(
				self::url(
					array(
						'tab'    => 'log',
						'status' => 'failed',
					)
				)
			) . '">' . esc_html__( 'View failed emails', 'pegwork' ) . '</a></p></div>';
		}
		$settings = Settings::get();
		// The Email screen shows the same problem inline.
		if ( ! empty( $settings['status']['needs_signin'] ) && ADMIN_MENU . '_page_' . self::SLUG !== $id ) {
			echo '<div class="notice notice-error"><p>' . esc_html( Settings::problem( $settings ) ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open Pegwork > Email', 'pegwork' ) . '</a></p></div>';
		}
	}

	/**
	 * Prints a nonce and referer field. wp_nonce_field() would repeat id="_wpnonce" in each of the screen's
	 * forms; the same fields without the id.
	 *
	 * @param string $action Nonce action.
	 */
	private static function nonce_field( string $action ): void {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
		wp_referer_field();
	}

	/**
	 * Checks the capability and nonce of an action, or dies.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage email settings.', 'pegwork' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Prints and clears the current user's notice from the last action, if any.
	 */
	private static function notice(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || ! isset( $notice['type'], $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );
		$class = 'success' === $notice['type'] ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
	}
}
