<?php
/**
 * Google and Microsoft account connections.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

use Pegwork\Admin\Email;
use Pegwork\Api\Secrets;
use WP_Error;

/**
 * OAuth 2.0 authorization code flow with PKCE for the Google and Microsoft transports
 * (docs/email-delivery-design.md section 4), access token refresh and caching (section 3), and disconnect.
 *
 * Provider URLs are fixed constants; only the Microsoft tenant (validated by Settings::valid_tenant()) is
 * part of one. The redirect URI is `wp-admin/admin-post.php` with no query string: Microsoft refuses query
 * parameters in redirect URIs of apps that sign in personal accounts, so the callback is hooked to
 * `admin_post` (admin-post.php with no action) and acts only on a request carrying `state`.
 */
final class OAuth {

	/**
	 * Request timeout in seconds.
	 */
	public const TIMEOUT = 15;

	/**
	 * Seconds a sign-in may take.
	 */
	public const PENDING_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * User transient prefix of a pending sign-in (state, PKCE verifier, provider); the user ID is appended.
	 */
	private const PENDING = 'pegwork_mail_oauth_';

	/**
	 * Transient prefix of a cached access token (sealed); the provider is appended.
	 */
	private const TOKEN = 'pegwork_mail_token_';

	/**
	 * Google endpoints and scope.
	 */
	public const GOOGLE_AUTHORIZE = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const GOOGLE_TOKEN     = 'https://oauth2.googleapis.com/token';
	public const GOOGLE_REVOKE    = 'https://oauth2.googleapis.com/revoke';
	public const GOOGLE_SCOPE     = 'openid email https://www.googleapis.com/auth/gmail.send';

	/**
	 * Microsoft identity platform (v2) base URL; the tenant and `/oauth2/v2.0/authorize` or `/token` follow.
	 */
	public const MICROSOFT_LOGIN = 'https://login.microsoftonline.com/';
	public const MICROSOFT_SCOPE = 'offline_access https://graph.microsoft.com/Mail.Send openid email';

	/**
	 * Hooks the callback.
	 */
	public static function register(): void {
		if ( ! has_action( 'admin_post', array( self::class, 'callback' ) ) ) {
			add_action( 'admin_post', array( self::class, 'callback' ) );
		}
	}

	/**
	 * The redirect URI to register with Google and Microsoft.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php' );
	}

	/**
	 * Token endpoint of a provider.
	 *
	 * @param string $provider google or microsoft.
	 */
	public static function token_url( string $provider ): string {
		if ( 'google' === $provider ) {
			return self::GOOGLE_TOKEN;
		}
		return self::MICROSOFT_LOGIN . rawurlencode( self::tenant() ) . '/oauth2/v2.0/token';
	}

	/**
	 * Starts a sign-in for the current user: stores the state and PKCE verifier and returns the provider's
	 * sign-in URL.
	 *
	 * @param string $provider google or microsoft.
	 * @return string|WP_Error
	 */
	public static function start( string $provider ) {
		$settings = Settings::get();
		if ( ! in_array( $provider, array( 'google', 'microsoft' ), true ) || '' === $settings[ $provider ]['client_id'] || null === Settings::secret( $provider . '_client_secret' ) ) {
			return new WP_Error( 'pegwork_mail_oauth_config', __( 'Save the client ID and client secret first.', 'pegwork' ) );
		}

		$state    = self::base64url( random_bytes( 32 ) );
		$verifier = self::base64url( random_bytes( 32 ) );
		set_transient(
			self::PENDING . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'provider' => $provider,
			),
			self::PENDING_TTL
		);

		$params = array(
			'client_id'             => $settings[ $provider ]['client_id'],
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => 'google' === $provider ? self::GOOGLE_SCOPE : self::MICROSOFT_SCOPE,
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		);
		if ( 'google' === $provider ) {
			// A refresh token on every sign-in, not only the first.
			$params['access_type'] = 'offline';
			$params['prompt']      = 'consent';
			return self::GOOGLE_AUTHORIZE . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		}
		$params['response_mode'] = 'query';
		$params['prompt']        = 'select_account';
		return self::MICROSOFT_LOGIN . rawurlencode( self::tenant() ) . '/oauth2/v2.0/authorize?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Handles the provider's redirect back. Hooked to admin_post (admin-post.php with no action); ignores
	 * requests without `state`.
	 */
	public static function callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth redirect: `state` (one-time, per user) is the CSRF check, verified in finish().
		if ( ! isset( $_GET['state'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage email settings.', 'pegwork' ), '', array( 'response' => 403 ) );
		}
		$query = array();
		foreach ( array( 'state', 'code', 'error', 'error_description' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$query[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result = self::finish( $query );
		Email::flash( $result instanceof WP_Error ? 'error' : 'success', $result instanceof WP_Error ? $result->get_error_message() : $result );
		wp_safe_redirect( Email::url() );
		exit;
	}

	/**
	 * Completes a sign-in: checks the state against the current user's pending sign-in (one use only),
	 * exchanges the code, reads the account address from the ID token and stores the refresh token sealed.
	 *
	 * @param array<string, string> $query Callback query: state, code, error, error_description.
	 * @return string|WP_Error Success message naming the account, or the error.
	 */
	public static function finish( array $query ) {
		$key     = self::PENDING . get_current_user_id();
		$pending = get_transient( $key );
		if ( ! is_array( $pending ) || ! isset( $pending['state'], $pending['verifier'], $pending['provider'] ) || ! hash_equals( (string) $pending['state'], (string) ( $query['state'] ?? '' ) ) ) {
			return new WP_Error( 'pegwork_mail_oauth_state', __( 'The sign-in could not be verified: it expired, was already used or was started by another user. Start it again from Pegwork > Email.', 'pegwork' ) );
		}
		// One use only, whatever happens next.
		delete_transient( $key );
		$provider = (string) $pending['provider'];

		if ( isset( $query['error'] ) ) {
			$text = '' !== ( $query['error_description'] ?? '' ) ? $query['error_description'] : $query['error'];
			/* translators: %s: provider's error message. */
			return new WP_Error( 'pegwork_mail_oauth_denied', sprintf( __( 'Sign-in did not complete: %s', 'pegwork' ), self::first_line( $text ) ) );
		}
		if ( '' === ( $query['code'] ?? '' ) ) {
			return new WP_Error( 'pegwork_mail_oauth_code', __( 'Sign-in did not complete: the provider returned no authorization code.', 'pegwork' ) );
		}

		$settings = Settings::get();
		$body     = array(
			'grant_type'    => 'authorization_code',
			'code'          => $query['code'],
			'redirect_uri'  => self::redirect_uri(),
			'client_id'     => $settings[ $provider ]['client_id'],
			'client_secret' => (string) Settings::secret( $provider . '_client_secret' ),
			'code_verifier' => (string) $pending['verifier'],
		);
		if ( 'microsoft' === $provider ) {
			$body['scope'] = self::MICROSOFT_SCOPE;
		}
		$tokens = self::post_token( $provider, $body );
		if ( $tokens instanceof WP_Error ) {
			return $tokens;
		}
		if ( empty( $tokens['refresh_token'] ) || ! is_string( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'pegwork_mail_oauth_refresh', __( 'Sign-in did not complete: the provider returned no refresh token, so Pegwork could not stay connected. Check that the app requests offline access and try again.', 'pegwork' ) );
		}
		$account = self::account( (string) ( $tokens['id_token'] ?? '' ) );
		if ( '' === $account ) {
			return new WP_Error( 'pegwork_mail_oauth_account', __( 'Sign-in did not complete: the provider did not return the account\'s email address.', 'pegwork' ) );
		}
		if ( ! Settings::set_secret( $provider . '_refresh', $tokens['refresh_token'] ) ) {
			return new WP_Error( 'pegwork_mail_oauth_seal', __( 'The connection could not be stored because this server cannot encrypt secrets (libsodium is missing).', 'pegwork' ) );
		}

		$settings                         = Settings::get();
		$settings[ $provider ]['account'] = $account;
		$settings['status']               = Settings::defaults()['status'];
		Settings::update( $settings );
		self::cache( $provider, $tokens );

		/* translators: %s: email address. */
		return sprintf( __( 'Connected to %s. Emails will be sent through this account while its sign-in method is selected.', 'pegwork' ), $account );
	}

	/**
	 * A valid access token for a provider: the cached one, else refreshed with the refresh token.
	 * `invalid_grant` marks the connection "needs signing in again".
	 *
	 * @param string $provider google or microsoft.
	 * @param bool   $fresh    Skip the cache (after a 401).
	 * @return string|WP_Error
	 */
	public static function access_token( string $provider, bool $fresh = false ) {
		$cached = $fresh ? false : get_transient( self::TOKEN . $provider );
		if ( is_string( $cached ) ) {
			$token = Secrets::open( $cached, 'pegwork_mail:access_' . $provider );
			if ( null !== $token && '' !== $token ) {
				return $token;
			}
		}
		delete_transient( self::TOKEN . $provider );

		$refresh = Settings::secret( $provider . '_refresh' );
		if ( null === $refresh ) {
			return new WP_Error( 'pegwork_mail_not_connected', __( 'No account is connected. Sign in on Pegwork > Email.', 'pegwork' ) );
		}
		$settings = Settings::get();
		$body     = array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh,
			'client_id'     => $settings[ $provider ]['client_id'],
			'client_secret' => (string) Settings::secret( $provider . '_client_secret' ),
		);
		if ( 'microsoft' === $provider ) {
			$body['scope'] = self::MICROSOFT_SCOPE;
		}
		$tokens = self::post_token( $provider, $body );
		if ( $tokens instanceof WP_Error ) {
			if ( 'invalid_grant' === $tokens->get_error_code() ) {
				Settings::set_status( true, $tokens->get_error_message() );
			}
			return $tokens;
		}
		if ( ! empty( $tokens['refresh_token'] ) && is_string( $tokens['refresh_token'] ) && $tokens['refresh_token'] !== $refresh ) {
			// Microsoft may rotate the refresh token.
			Settings::set_secret( $provider . '_refresh', $tokens['refresh_token'] );
		}
		return self::cache( $provider, $tokens );
	}

	/**
	 * Forgets a provider's connection: revokes the token at Google (Microsoft has no per-token revoke), deletes
	 * the refresh token and cached access token, and clears the account.
	 *
	 * @param string $provider google or microsoft.
	 */
	public static function disconnect( string $provider ): void {
		$refresh = Settings::secret( $provider . '_refresh' );
		if ( 'google' === $provider && null !== $refresh ) {
			wp_remote_post(
				self::GOOGLE_REVOKE,
				array(
					'timeout' => self::TIMEOUT,
					'body'    => array( 'token' => $refresh ),
				)
			);
		}
		Settings::set_secret( $provider . '_refresh', null );
		delete_transient( self::TOKEN . $provider );
		$settings                         = Settings::get();
		$settings[ $provider ]['account'] = '';
		$settings['status']               = Settings::defaults()['status'];
		Settings::update( $settings );
	}

	/**
	 * Forgets a cached access token (after a 401, or when the client changes).
	 *
	 * @param string $provider google or microsoft.
	 */
	public static function forget_token( string $provider ): void {
		delete_transient( self::TOKEN . $provider );
	}

	/**
	 * The account email address from an ID token's payload. The token comes straight from the provider's
	 * token endpoint over TLS, so its signature is not checked (OpenID Connect Core 3.1.3.7).
	 *
	 * @param string $id_token ID token (JWT).
	 */
	public static function account( string $id_token ): string {
		$parts = explode( '.', $id_token );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$payload = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWT payload.
		if ( ! is_array( $payload ) ) {
			return '';
		}
		foreach ( array( 'email', 'preferred_username' ) as $claim ) {
			if ( isset( $payload[ $claim ] ) && is_string( $payload[ $claim ] ) && is_email( $payload[ $claim ] ) ) {
				return sanitize_email( $payload[ $claim ] );
			}
		}
		return '';
	}

	/**
	 * The provider's error text from a response body: `error_description` (token endpoints) or
	 * `error.message` (Gmail and Graph), first line only, never the body itself (it may echo a token).
	 *
	 * @param string $body     Response body.
	 * @param int    $code     HTTP status.
	 */
	public static function error_text( string $body, int $code ): string {
		$json = json_decode( $body, true );
		if ( is_array( $json ) ) {
			if ( isset( $json['error_description'] ) && is_string( $json['error_description'] ) ) {
				return self::first_line( $json['error_description'] );
			}
			if ( isset( $json['error']['message'] ) && is_string( $json['error']['message'] ) ) {
				return self::first_line( $json['error']['message'] );
			}
			if ( isset( $json['error'] ) && is_string( $json['error'] ) ) {
				return self::first_line( $json['error'] );
			}
		}
		/* translators: %d: HTTP status code. */
		return sprintf( __( 'HTTP status %d', 'pegwork' ), $code );
	}

	/**
	 * Posts to a token endpoint.
	 *
	 * @param string               $provider google or microsoft.
	 * @param array<string, mixed> $body     Form fields.
	 * @return array<string, mixed>|WP_Error Decoded tokens; the error code is the provider's (`invalid_grant`) or
	 *                                       `pegwork_mail_http`.
	 */
	private static function post_token( string $provider, array $body ) {
		$response = wp_remote_post(
			self::token_url( $provider ),
			array(
				'timeout' => self::TIMEOUT,
				'body'    => $body,
			)
		);
		if ( $response instanceof WP_Error ) {
			return new WP_Error( 'pegwork_mail_http', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$text = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $text, true );
		if ( 200 !== $code || ! is_array( $json ) || empty( $json['access_token'] ) ) {
			$error = is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] ) ? $json['error'] : 'pegwork_mail_http';
			$label = 'google' === $provider ? __( 'Google', 'pegwork' ) : __( 'Microsoft', 'pegwork' );
			/* translators: 1: Google or Microsoft, 2: provider's error message. */
			return new WP_Error( 'invalid_grant' === $error ? 'invalid_grant' : 'pegwork_mail_http', sprintf( __( '%1$s sign-in failed: %2$s', 'pegwork' ), $label, self::error_text( $text, $code ) ) );
		}
		return $json;
	}

	/**
	 * Caches an access token, sealed, for `expires_in - 60` seconds.
	 *
	 * @param string               $provider google or microsoft.
	 * @param array<string, mixed> $tokens   Token response.
	 * @return string The access token.
	 */
	private static function cache( string $provider, array $tokens ): string {
		$token   = (string) $tokens['access_token'];
		$expires = (int) ( $tokens['expires_in'] ?? 3600 ) - 60;
		if ( $expires > 0 ) {
			set_transient( self::TOKEN . $provider, Secrets::seal( $token, 'pegwork_mail:access_' . $provider ), $expires );
		}
		return $token;
	}

	/**
	 * The Microsoft tenant setting.
	 */
	private static function tenant(): string {
		$tenant = (string) Settings::get()['microsoft']['tenant'];
		return Settings::valid_tenant( $tenant ) ? $tenant : 'common';
	}

	/**
	 * First line of a message, at most 300 characters.
	 *
	 * @param string $text Text.
	 */
	private static function first_line( string $text ): string {
		$line = trim( explode( "\n", str_replace( "\r", '', $text ) )[0] );
		return mb_substr( sanitize_text_field( $line ), 0, 300 );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 */
	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- OAuth state and PKCE values.
	}
}
