<?php
/**
 * PHPMailer subclass for the Google and Microsoft transports.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.DuplicateClassName.Found -- One of two declarations, by WordPress version.

// WordPress 6.8 added WP_PHPMailer (translated error strings); 6.7 uses PHPMailer directly. Delivery::swap()
// loads both before this file is autoloaded.
if ( class_exists( \WP_PHPMailer::class, false ) ) {
	/**
	 * WP_PHPMailer with the `pegworkapi` mailer (ApiSend).
	 */
	class Mailer extends \WP_PHPMailer {
		use ApiSend;
	}
} else {
	/**
	 * PHPMailer with the `pegworkapi` mailer (ApiSend).
	 */
	class Mailer extends \PHPMailer\PHPMailer\PHPMailer {
		use ApiSend;
	}
}
