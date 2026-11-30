<?php
/**
 * WhatsApp number normalisation and template parameter tests.
 *
 * @package Poolhall\Integration\Tests
 */

declare(strict_types=1);

namespace Poolhall\Integration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Poolhall\Integration\Notifications\WhatsApp\Lead;
use Poolhall\Integration\Notifications\WhatsApp\PhoneNumber;
use Poolhall\Integration\Notifications\WhatsApp\Templates;

/**
 * Covers the pure parts of the WhatsApp alerts: numbers, templates, leads.
 */
final class WhatsAppTest extends TestCase {

	/**
	 * @return array<string,array{0:string,1:?string}>
	 */
	public static function numbers(): array {
		return array(
			'uk mobile spaced'     => array( '07700 900000', '447700900000' ),
			'uk mobile plus'       => array( '+44 7700 900000', '447700900000' ),
			'uk with (0)'          => array( '+44 (0)7700 900000', '447700900000' ),
			'uk 0044'              => array( '0044 7700 900000', '447700900000' ),
			'uk already intl'      => array( '447700900000', '447700900000' ),
			'uk missing zero'      => array( '7700 900000', '447700900000' ),
			'uk dashes and parens' => array( '(07700) 900-000', '447700900000' ),
			'irish plus'           => array( '+353 87 123 4567', '353871234567' ),
			'blank'                => array( '', null ),
			'words'                => array( 'call me', null ),
			'too short'            => array( '01234', null ),
			'too long'             => array( '+44 7700 900000 123456', null ),
		);
	}

	/**
	 * @dataProvider numbers
	 */
	public function test_numbers_normalise_to_international( string $raw, ?string $expected ): void {
		self::assertSame( $expected, PhoneNumber::to_international( $raw ) );
	}

	public function test_chat_link(): void {
		self::assertSame( 'https://wa.me/447700900000', PhoneNumber::chat_link( '447700900000' ) );
	}

	public function test_alert_params_fill_all_six_slots_in_order(): void {
		$lead   = new Lead( Lead::TYPE_APPLICATION, 42, 'Jane', 'Jane Smith', '07700 900000', 'Site Manager' );
		$params = Templates::alert_params( $lead, 'https://example.test/wp-admin/admin.php?page=poolhall-candidates&record=42' );

		self::assertSame(
			array(
				'job application',
				'Jane Smith',
				'Site Manager',
				'07700 900000',
				'https://wa.me/447700900000',
				'https://example.test/wp-admin/admin.php?page=poolhall-candidates&record=42',
			),
			$params
		);
	}

	public function test_alert_params_never_send_blanks_or_bad_links(): void {
		$lead   = new Lead( Lead::TYPE_ENQUIRY, 0, '', '', 'not a number', '' );
		$params = Templates::alert_params( $lead, '' );

		self::assertSame( 'website enquiry', $params[0] );
		self::assertSame( 'Not given', $params[1] );
		self::assertSame( 'Not given', $params[2] );
		self::assertSame( 'No mobile number given', $params[4] );
		self::assertSame( 'in your email inbox', $params[5] );
		foreach ( $params as $param ) {
			self::assertNotSame( '', $param );
		}
	}

	public function test_params_are_single_line_and_capped(): void {
		// Spam "names" are often whole sales pitches across several lines.
		$pitch = "Hey team,\n\nQuick one.\tWhat if 1,000 new businesses     heard about you " . str_repeat( 'this week ', 30 );
		$lead  = new Lead( Lead::TYPE_ENQUIRY, 0, '', $pitch, '', '' );
		$name  = Templates::alert_params( $lead, '' )[1];

		self::assertStringNotContainsString( "\n", $name );
		self::assertStringNotContainsString( "\t", $name );
		self::assertStringNotContainsString( '  ', $name );
		self::assertLessThanOrEqual( 60, mb_strlen( $name ) );
		self::assertStringEndsWith( '…', $name );
	}

	public function test_receipt_params_for_application_and_registration(): void {
		$application = new Lead( Lead::TYPE_APPLICATION, 1, 'Jane', 'Jane Smith', '07700 900000', 'Site Manager', true );
		self::assertSame(
			array( 'Jane', 'applying for the Site Manager role', 'https://wa.me/447700900001' ),
			Templates::receipt_params( $application, '447700900001' )
		);

		$registration = new Lead( Lead::TYPE_REGISTRATION, 2, '', 'Sam Lee', '07700 900000', 'Welder', true );
		self::assertSame(
			array( 'there', 'registering your CV', 'https://wa.me/447700900001' ),
			Templates::receipt_params( $registration, '447700900001' )
		);
	}

	public function test_template_definitions_match_the_parameter_counts(): void {
		$definitions = array();
		foreach ( Templates::definitions() as $definition ) {
			$definitions[ $definition['name'] ] = $definition;
			self::assertSame( 'UTILITY', $definition['category'] );
			self::assertSame( Templates::LANGUAGE, $definition['language'] );
		}

		$lead = new Lead( Lead::TYPE_APPLICATION, 1, 'Jane', 'Jane Smith', '07700 900000', 'Site Manager', true );
		$this->assert_slots( $definitions[ Templates::ALERT ], count( Templates::alert_params( $lead, 'https://x.test' ) ) );
		$this->assert_slots( $definitions[ Templates::RECEIPT ], count( Templates::receipt_params( $lead, '447700900001' ) ) );
	}

	public function test_lead_from_array_rejects_unknown_types_and_reads_opt_in_strictly(): void {
		self::assertNull( Lead::from_array( array( 'type' => 'spam' ) ) );

		$lead = Lead::from_array(
			array(
				'type'            => 'registration',
				'record_id'       => '7',
				'whatsapp_opt_in' => '1',
			)
		);
		self::assertNotNull( $lead );
		self::assertSame( 7, $lead->record_id );
		self::assertFalse( $lead->whatsapp_opt_in, 'Only a real boolean true counts as consent.' );
		self::assertTrue( $lead->is_candidate() );

		$enquiry = Lead::from_array( array( 'type' => 'enquiry' ) );
		self::assertNotNull( $enquiry );
		self::assertFalse( $enquiry->is_candidate() );
	}

	/**
	 * Meta rejects a send whose parameter count differs from the template's.
	 *
	 * @param array<string,mixed> $definition Template definition.
	 */
	private function assert_slots( array $definition, int $param_count ): void {
		$body = $definition['components'][0];
		preg_match_all( '/\{\{(\d+)\}\}/', $body['text'], $matches );
		self::assertSame( range( 1, $param_count ), array_map( 'intval', $matches[1] ) );
		self::assertCount( $param_count, $body['example']['body_text'][0] );
		self::assertDoesNotMatchRegularExpression( '/^\s*\{\{|\}\}\s*$/', $body['text'], 'Meta rejects templates that start or end with a variable.' );
	}
}
