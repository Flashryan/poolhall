<?php
/**
 * WhatsApp Cloud API settings.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

/**
 * Where the WhatsApp settings come from.
 *
 * A wp-config constant always wins over the option of the same name, the
 * same pattern as the POOLHALL_GIIG_* credentials. Options exist so the
 * owner can paste the values into the admin screen themselves, which keeps
 * the access token out of email and chat.
 */
final class WhatsAppConfig {

	public const OPT_TOKEN       = 'poolhall_whatsapp_token';
	public const OPT_PHONE_ID    = 'poolhall_whatsapp_phone_number_id';
	public const OPT_WABA_ID     = 'poolhall_whatsapp_waba_id';
	public const OPT_NOTIFY_TO   = 'poolhall_whatsapp_notify_to';
	public const OPT_ENABLED     = 'poolhall_whatsapp_enabled';
	public const OPT_API_VERSION = 'poolhall_whatsapp_api_version';

	private const DEFAULT_API_VERSION = 'v23.0';

	public function token(): string {
		return $this->value( 'POOLHALL_WHATSAPP_TOKEN', self::OPT_TOKEN );
	}

	public function phone_number_id(): string {
		return $this->value( 'POOLHALL_WHATSAPP_PHONE_NUMBER_ID', self::OPT_PHONE_ID );
	}

	public function waba_id(): string {
		return $this->value( 'POOLHALL_WHATSAPP_WABA_ID', self::OPT_WABA_ID );
	}

	public function token_from_constant(): bool {
		return defined( 'POOLHALL_WHATSAPP_TOKEN' ) && '' !== (string) constant( 'POOLHALL_WHATSAPP_TOKEN' );
	}

	public function api_version(): string {
		$version = trim( (string) get_option( self::OPT_API_VERSION, '' ) );
		return 1 === preg_match( '/^v\d+\.\d+$/', $version ) ? $version : self::DEFAULT_API_VERSION;
	}

	/** Raw recipients line as typed on the settings screen. */
	public function notify_to_raw(): string {
		return (string) get_option( self::OPT_NOTIFY_TO, '' );
	}

	/**
	 * Recruiter numbers to alert, in WhatsApp's international form.
	 *
	 * @return string[]
	 */
	public function recipients(): array {
		$out = array();
		foreach ( preg_split( '/[,;\n]+/', $this->notify_to_raw() ) ?: array() as $raw ) {
			$number = PhoneNumber::to_international( $raw );
			if ( null !== $number ) {
				$out[ $number ] = $number;
			}
		}
		return array_values( $out );
	}

	public function enabled(): bool {
		return '1' === (string) get_option( self::OPT_ENABLED, '0' );
	}

	/** Forms show the WhatsApp tick box only when ticking it would do something. */
	public static function offers_opt_in(): bool {
		$config = new self();
		return $config->enabled() && $config->can_send() && array() !== $config->recipients();
	}

	/** Enough is set to send a message (templates may still be pending at Meta). */
	public function can_send(): bool {
		return '' !== $this->token() && '' !== $this->phone_number_id();
	}

	private function value( string $constant, string $option ): string {
		if ( defined( $constant ) && '' !== trim( (string) constant( $constant ) ) ) {
			return trim( (string) constant( $constant ) );
		}
		return trim( (string) get_option( $option, '' ) );
	}
}
