<?php
/**
 * Phone number normalisation for WhatsApp.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

/**
 * Turns whatever a candidate typed into the digits-only international form
 * WhatsApp addresses people by ("447700900000"), or null when it cannot.
 *
 * Forms here are UK-first, so a national number ("07700 900000") is read as
 * British. Anything already carrying a country code ("+353…", "00353…") is
 * kept as typed. Pure: no WordPress.
 */
final class PhoneNumber {

	private const DEFAULT_COUNTRY = '44';
	private const MIN_DIGITS      = 10;
	private const MAX_DIGITS      = 15;

	public static function to_international( string $raw, string $default_country = self::DEFAULT_COUNTRY ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		// Drop a UK-style "(0)" that people put after the country code.
		$raw    = str_replace( '(0)', '', $raw );
		$plus   = str_starts_with( ltrim( $raw ), '+' );
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		if ( '' === $digits ) {
			return null;
		}

		if ( $plus ) {
			$number = $digits;
		} elseif ( str_starts_with( $digits, '00' ) ) {
			$number = substr( $digits, 2 );
		} elseif ( str_starts_with( $digits, '0' ) ) {
			$number = $default_country . substr( $digits, 1 );
		} elseif ( str_starts_with( $digits, $default_country ) && strlen( $digits ) >= 12 ) {
			$number = $digits;
		} else {
			// A bare national number without its leading zero ("7700 900000").
			$number = $default_country . $digits;
		}

		$length = strlen( $number );
		if ( $length < self::MIN_DIGITS || $length > self::MAX_DIGITS || str_starts_with( $number, '0' ) ) {
			return null;
		}
		return $number;
	}

	/** Tap-to-chat link that opens a WhatsApp conversation with the number. */
	public static function chat_link( string $international ): string {
		return 'https://wa.me/' . $international;
	}
}
