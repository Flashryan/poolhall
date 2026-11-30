<?php
/**
 * WhatsApp message templates and their parameters.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

/**
 * The two Meta-approved templates the site sends, and the exact values that
 * fill them.
 *
 * Every message here starts a conversation, so WhatsApp only allows it as a
 * pre-approved template. The wording lives in one place so the copy Meta
 * reviews (definitions()) and the copy we fill (the param builders) can
 * never drift apart. Pure: no WordPress.
 */
final class Templates {

	public const ALERT    = 'poolhall_lead_alert';
	public const RECEIPT  = 'poolhall_candidate_receipt';
	public const LANGUAGE = 'en_GB';

	/** WhatsApp rejects template parameters with newlines, tabs or long runs of spaces. */
	private const MAX_PARAM = 200;
	private const MAX_NAME  = 60;
	private const NOT_GIVEN = 'Not given';

	private const ALERT_BODY = "New {{1}} on the Poolhall website.\n\nName: {{2}}\nFor: {{3}}\nPhone: {{4}}\n\nMessage them on WhatsApp: {{5}}\nFull details: {{6}}\n\nSent automatically by your website.";

	private const RECEIPT_BODY = "Hi {{1}}, thanks for {{2}} with Poolhall Recruitment. We've got your details and Matthew will be in touch shortly.\n\nWant to talk sooner? Message Matthew directly: {{3}}\n\nThis number only sends automatic updates, so replies here aren't read.";

	/**
	 * Template definitions in the shape Meta's message_templates endpoint takes.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function definitions(): array {
		return array(
			array(
				'name'       => self::ALERT,
				'language'   => self::LANGUAGE,
				'category'   => 'UTILITY',
				'components' => array(
					array(
						'type'    => 'BODY',
						'text'    => self::ALERT_BODY,
						'example' => array(
							'body_text' => array(
								array( 'CV registration', 'Jane Smith', 'Site Manager', '07700 900000', 'https://wa.me/447700900000', 'https://www.poolhallrecruitment.co.uk/wp-admin/admin.php?page=poolhall-candidates&record=123' ),
							),
						),
					),
				),
			),
			array(
				'name'       => self::RECEIPT,
				'language'   => self::LANGUAGE,
				'category'   => 'UTILITY',
				'components' => array(
					array(
						'type'    => 'BODY',
						'text'    => self::RECEIPT_BODY,
						'example' => array(
							'body_text' => array(
								array( 'Jane', 'applying for the Site Manager role', 'https://wa.me/447700900001' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Parameters for the recruiter alert.
	 *
	 * @return string[] Six values, in template order.
	 */
	public static function alert_params( Lead $lead, string $details_url ): array {
		$international = PhoneNumber::to_international( $lead->phone );
		return array(
			self::param( self::label( $lead->type ) ),
			self::param( $lead->full_name, self::MAX_NAME ),
			self::param( $lead->subject ),
			self::param( $lead->phone ),
			null !== $international ? PhoneNumber::chat_link( $international ) : 'No mobile number given',
			self::param( '' !== $details_url ? $details_url : 'in your email inbox' ),
		);
	}

	/**
	 * Parameters for the candidate's automatic receipt.
	 *
	 * @return string[] Three values, in template order.
	 */
	public static function receipt_params( Lead $lead, string $recruiter_international ): array {
		$what = Lead::TYPE_APPLICATION === $lead->type && '' !== trim( $lead->subject )
			? 'applying for the ' . trim( $lead->subject ) . ' role'
			: 'registering your CV';
		return array(
			self::param( '' !== trim( $lead->first_name ) ? $lead->first_name : 'there', self::MAX_NAME ),
			self::param( $what ),
			PhoneNumber::chat_link( $recruiter_international ),
		);
	}

	public static function label( string $type ): string {
		return match ( $type ) {
			Lead::TYPE_REGISTRATION => 'CV registration',
			Lead::TYPE_APPLICATION  => 'job application',
			default                 => 'website enquiry',
		};
	}

	/** One line, no runs of spaces, never empty, never over the limit. */
	public static function param( string $value, int $max = self::MAX_PARAM ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $value ) {
			return self::NOT_GIVEN;
		}
		if ( mb_strlen( $value ) > $max ) {
			$value = rtrim( mb_substr( $value, 0, $max - 1 ) ) . '…';
		}
		return $value;
	}
}
