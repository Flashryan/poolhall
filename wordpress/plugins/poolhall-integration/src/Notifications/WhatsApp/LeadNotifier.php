<?php
/**
 * Sends WhatsApp alerts and receipts when a lead arrives.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

use Poolhall\Integration\Applications\ApplicationRecord;
use Poolhall\Integration\Support\Logger;

/**
 * Listens for `poolhall_lead_received` and does two things:
 *
 * 1. Pings the recruiter on WhatsApp with the lead's name, what it is for,
 *    a tap-to-chat link and a link to the full record in the admin.
 * 2. If a candidate ticked the WhatsApp opt-in, sends them an automatic
 *    "we've got it" receipt with a link to message the recruiter directly.
 *
 * Runs inside the form submission, so it is best-effort by design: it is
 * switched off unless configured, swallows every failure, and records the
 * outcome on the lead rather than surfacing it to the visitor. Logs carry
 * the record id and Meta's error text only, never names or numbers.
 */
final class LeadNotifier {

	public const ACTION = 'poolhall_lead_received';

	public function __construct(
		private readonly WhatsAppConfig $config,
		private readonly CloudApiClient $client,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * @param mixed $payload Lead fields from the submission flow.
	 */
	public function handle( $payload ): void {
		if ( ! is_array( $payload ) || ! $this->config->enabled() || ! $this->config->can_send() ) {
			return;
		}
		$lead = Lead::from_array( $payload );
		if ( null === $lead ) {
			return;
		}

		try {
			$this->alert( $lead );
			$this->receipt( $lead );
		} catch ( \Throwable $throwable ) {
			$this->logger->log(
				'whatsapp_unexpected_error',
				array(
					'record' => (string) $lead->record_id,
					'error'  => substr( $throwable->getMessage(), 0, 160 ),
				)
			);
		}
	}

	/**
	 * Send one test alert to every configured recruiter number.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public function send_test(): array {
		$lead   = new Lead( Lead::TYPE_REGISTRATION, 0, 'Test', 'Test Candidate', '07700 900000', 'Test role (ignore)' );
		$errors = array();
		$sent   = 0;
		foreach ( $this->config->recipients() as $to ) {
			$result = $this->client->send_template( $to, Templates::ALERT, Templates::alert_params( $lead, admin_url( 'admin.php?page=poolhall-whatsapp' ) ) );
			if ( $result['ok'] ) {
				++$sent;
			} else {
				$errors[] = $result['error'];
			}
		}
		if ( 0 === count( $this->config->recipients() ) ) {
			$errors[] = 'No recruiter WhatsApp number is set.';
		}
		$this->logger->log(
			'whatsapp_test',
			array(
				'sent'  => (string) $sent,
				'error' => substr( implode( '; ', $errors ), 0, 200 ),
			)
		);
		return array(
			'ok'    => $sent > 0 && array() === $errors,
			'error' => implode( '; ', array_unique( $errors ) ),
		);
	}

	private function alert( Lead $lead ): void {
		$recipients = $this->config->recipients();
		if ( array() === $recipients || $this->already_done( $lead, 'whatsapp_alert_status' ) ) {
			return;
		}

		$params = Templates::alert_params( $lead, $this->details_url( $lead ) );
		$failed = array();
		foreach ( $recipients as $to ) {
			$result = $this->client->send_template( $to, Templates::ALERT, $params );
			if ( ! $result['ok'] ) {
				$failed[] = $result['error'];
			}
		}

		$status = array() === $failed ? 'sent' : 'failed';
		$this->record( $lead, 'whatsapp_alert_status', $status );
		$this->logger->log(
			'whatsapp_alert_' . $status,
			array(
				'type'   => $lead->type,
				'record' => (string) $lead->record_id,
				'error'  => substr( implode( '; ', array_unique( $failed ) ), 0, 200 ),
			)
		);
	}

	private function receipt( Lead $lead ): void {
		if ( ! $lead->is_candidate() || $this->already_done( $lead, 'whatsapp_receipt_status' ) ) {
			return;
		}
		if ( ! $lead->whatsapp_opt_in ) {
			$this->record( $lead, 'whatsapp_receipt_status', 'not_opted_in' );
			return;
		}

		$candidate  = PhoneNumber::to_international( $lead->phone );
		$recruiters = $this->config->recipients();
		if ( null === $candidate || array() === $recruiters ) {
			$this->record( $lead, 'whatsapp_receipt_status', null === $candidate ? 'no_valid_number' : 'no_recruiter_number' );
			return;
		}

		$result = $this->client->send_template( $candidate, Templates::RECEIPT, Templates::receipt_params( $lead, $recruiters[0] ) );
		$status = $result['ok'] ? 'sent' : 'failed';
		$this->record( $lead, 'whatsapp_receipt_status', $status );
		$this->logger->log(
			'whatsapp_receipt_' . $status,
			array(
				'type'   => $lead->type,
				'record' => (string) $lead->record_id,
				'error'  => substr( $result['error'], 0, 200 ),
			)
		);
	}

	private function details_url( Lead $lead ): string {
		if ( $lead->record_id <= 0 ) {
			return '';
		}
		if ( Lead::TYPE_ENQUIRY === $lead->type ) {
			return admin_url( 'admin.php?page=poolhall-enquiries' );
		}
		return admin_url( 'admin.php?page=poolhall-candidates&record=' . $lead->record_id );
	}

	/** One alert and one receipt per record, even if the action fires twice. */
	private function already_done( Lead $lead, string $key ): bool {
		return $lead->record_id > 0 && '' !== (string) get_post_meta( $lead->record_id, $key, true );
	}

	private function record( Lead $lead, string $key, string $status ): void {
		if ( $lead->record_id > 0 ) {
			ApplicationRecord::update_meta( $lead->record_id, $key, $status );
			ApplicationRecord::update_meta( $lead->record_id, $key . '_at', gmdate( \DateTimeInterface::ATOM ) );
		}
	}
}
