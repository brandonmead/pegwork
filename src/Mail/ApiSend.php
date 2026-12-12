<?php
/**
 * Sending through the Gmail API and Microsoft Graph.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

use PHPMailer\PHPMailer\Exception;
use WP_Error;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties ($LE, Subject, Body, From...).

/**
 * The `pegworkapi` mailer of Pegwork\Mail\Mailer. Delivery sets `$phpmailer->Mailer = 'pegworkapi'` on
 * phpmailer_init, so PHPMailer's postSend() calls pegworkapiSend() with the MIME header and body it built.
 *
 * - Gmail: `users.messages.send` with the whole MIME message (base64url) as `raw`. PHPMailer leaves Bcc out
 *   of the header for custom mailers, so it is added here; Gmail delivers to it and strips it.
 * - Microsoft Graph: `sendMail` with the MIME message (base64, `Content-Type: text/plain`). Graph's MIME
 *   send is not documented to deliver to a Bcc header (and a header sent as is would be visible), so a
 *   message with Bcc recipients is sent in Graph's JSON form with `bccRecipients` instead.
 *
 * A 401 forgets the cached access token, refreshes it and tries once more. Errors throw PHPMailer's
 * Exception with the provider's message, so wp_mail() returns false and fires wp_mail_failed.
 */
trait ApiSend {

	/**
	 * Sends the message through the selected provider. Called by PHPMailer::postSend().
	 *
	 * @param string $header MIME header.
	 * @param string $body   MIME body.
	 * @return bool True when the provider accepted the message.
	 * @throws Exception When the provider refuses it or cannot be reached.
	 */
	public function pegworkapiSend( $header, $body ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPMailer calls `{$Mailer}Send`.
		$provider = Settings::provider();
		if ( null === $provider ) {
			throw new Exception( __( 'Pegwork email: no Google or Microsoft sign-in is selected.', 'pegwork' ), self::STOP_CRITICAL ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: wp_mail_failed's message, escaped where shown.
		}

		// PHPMailer uses PHP_EOL for custom mailers; RFC 5322 messages use CRLF.
		$head = static::stripTrailingWSP( (string) $header );
		$bcc  = $this->getBccAddresses();
		if ( 'google' === $provider && $bcc ) {
			$head .= static::$LE . static::stripTrailingWSP( $this->addrAppend( 'Bcc', $bcc ) );
		}
		$mime = static::normalizeBreaks( $head . static::$LE . static::$LE . $body, "\r\n" );
		if ( 'google' === $provider ) {
			$request = array(
				'url'     => 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
				'type'    => 'application/json',
				'body'    => (string) wp_json_encode( array( 'raw' => rtrim( strtr( base64_encode( $mime ), '+/', '-_' ), '=' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Gmail API raw message.
				'success' => 200,
			);
		} elseif ( $bcc ) {
			$request = array(
				'url'     => 'https://graph.microsoft.com/v1.0/me/sendMail',
				'type'    => 'application/json',
				'body'    => (string) wp_json_encode( $this->pegwork_graph_message() ),
				'success' => 202,
			);
		} else {
			$request = array(
				'url'     => 'https://graph.microsoft.com/v1.0/me/sendMail',
				'type'    => 'text/plain',
				'body'    => base64_encode( $mime ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Graph MIME send.
				'success' => 202,
			);
		}

		$label  = 'google' === $provider ? __( 'Google', 'pegwork' ) : __( 'Microsoft', 'pegwork' );
		$result = $this->pegwork_post( $provider, $request, false );
		if ( true === $result ) {
			return true;
		}
		/* translators: 1: Google or Microsoft, 2: provider's error message. */
		throw new Exception( sprintf( __( '%1$s refused the email: %2$s', 'pegwork' ), $label, $result->get_error_message() ), self::STOP_CRITICAL ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: wp_mail_failed's message, escaped where shown.
	}

	/**
	 * Posts a send request with a valid access token; on 401 refreshes the token and tries once more.
	 *
	 * @param string               $provider google or microsoft.
	 * @param array<string, mixed> $request  url, type, body, success.
	 * @param bool                 $retried  Whether this is the retry.
	 * @return true|WP_Error
	 */
	private function pegwork_post( string $provider, array $request, bool $retried ) {
		$token = OAuth::access_token( $provider, $retried );
		if ( $token instanceof WP_Error ) {
			return $token;
		}
		$response = wp_remote_post(
			$request['url'],
			array(
				'timeout' => OAuth::TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => $request['type'],
				),
				'body'    => $request['body'],
			)
		);
		if ( $response instanceof WP_Error ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code === $request['success'] || ( $code >= 200 && $code < 300 ) ) {
			return true;
		}
		if ( 401 === $code && ! $retried ) {
			OAuth::forget_token( $provider );
			return $this->pegwork_post( $provider, $request, true );
		}
		return new WP_Error( 'pegwork_mail_send', OAuth::error_text( (string) wp_remote_retrieve_body( $response ), $code ) );
	}

	/**
	 * The message in Microsoft Graph's JSON form, for messages with Bcc recipients.
	 *
	 * @return array<string, mixed>
	 */
	private function pegwork_graph_message(): array {
		$recipients = static function ( array $addresses ): array {
			$out = array();
			foreach ( $addresses as $address ) {
				$entry = array( 'address' => (string) $address[0] );
				if ( '' !== (string) ( $address[1] ?? '' ) ) {
					$entry['name'] = (string) $address[1];
				}
				$out[] = array( 'emailAddress' => $entry );
			}
			return $out;
		};

		$message = array(
			'subject'       => $this->Subject, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			'body'          => array(
				// preSend() turns text/html with an AltBody into multipart/alternative; Body is the HTML part.
				'contentType' => in_array( $this->ContentType, array( 'text/html', 'multipart/alternative' ), true ) ? 'HTML' : 'Text', // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
				'content'     => $this->Body, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			),
			'from'          => array(
				'emailAddress' => array_filter(
					array(
						'address' => $this->From, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
						'name'    => $this->FromName, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
					)
				),
			),
			'toRecipients'  => $recipients( $this->getToAddresses() ),
			'ccRecipients'  => $recipients( $this->getCcAddresses() ),
			'bccRecipients' => $recipients( $this->getBccAddresses() ),
			'replyTo'       => $recipients( array_values( $this->getReplyToAddresses() ) ),
		);

		$attachments = array();
		foreach ( $this->getAttachments() as $attachment ) {
			$bytes = $attachment[5] ? (string) $attachment[0] : (string) file_get_contents( (string) $attachment[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment path, as PHPMailer reads it.
			$item  = array(
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => (string) $attachment[2],
				'contentType'  => (string) $attachment[4],
				'contentBytes' => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Graph fileAttachment.
			);
			if ( 'inline' === $attachment[6] ) {
				$item['isInline']  = true;
				$item['contentId'] = (string) $attachment[7];
			}
			$attachments[] = $item;
		}
		if ( $attachments ) {
			$message['attachments'] = $attachments;
		}

		// Graph accepts only custom `x-` headers here.
		$headers = array();
		foreach ( $this->getCustomHeaders() as $custom ) {
			if ( 0 === stripos( (string) $custom[0], 'x-' ) ) {
				$headers[] = array(
					'name'  => (string) $custom[0],
					'value' => (string) $custom[1],
				);
			}
		}
		if ( $headers ) {
			$message['internetMessageHeaders'] = $headers;
		}

		return array(
			'message'         => $message,
			'saveToSentItems' => true,
		);
	}
}
