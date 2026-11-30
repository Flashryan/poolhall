<?php
/**
 * A new lead worth telling the recruiter about.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

/**
 * What the submission flows hand to the `poolhall_lead_received` action.
 *
 * Deliberately thin: name, phone and what they came for. No email body, no
 * CV, nothing from the onboarding forms. That keeps the WhatsApp message a
 * prompt to go and look, not a second copy of the candidate's data.
 */
final class Lead {

	public const TYPE_REGISTRATION = 'registration';
	public const TYPE_APPLICATION  = 'application';
	public const TYPE_ENQUIRY      = 'enquiry';

	public function __construct(
		public readonly string $type,
		public readonly int $record_id,
		public readonly string $first_name,
		public readonly string $full_name,
		public readonly string $phone,
		public readonly string $subject,
		public readonly bool $whatsapp_opt_in = false
	) {
	}

	/**
	 * Rebuild from the array the action carries.
	 *
	 * @param array<string,mixed> $data Action payload.
	 */
	public static function from_array( array $data ): ?self {
		$type = (string) ( $data['type'] ?? '' );
		if ( ! in_array( $type, array( self::TYPE_REGISTRATION, self::TYPE_APPLICATION, self::TYPE_ENQUIRY ), true ) ) {
			return null;
		}
		return new self(
			$type,
			(int) ( $data['record_id'] ?? 0 ),
			(string) ( $data['first_name'] ?? '' ),
			(string) ( $data['full_name'] ?? '' ),
			(string) ( $data['phone'] ?? '' ),
			(string) ( $data['subject'] ?? '' ),
			true === ( $data['whatsapp_opt_in'] ?? false )
		);
	}

	/** Candidates get an automatic receipt; employer and contact enquiries do not. */
	public function is_candidate(): bool {
		return self::TYPE_ENQUIRY !== $this->type;
	}
}
