<?php
/**
 * Minimal Meta WhatsApp Cloud API client.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Notifications\WhatsApp;

/**
 * Talks to graph.facebook.com directly: no SDK, no third party in between.
 *
 * Every call returns a plain result array rather than throwing, because the
 * callers sit inside form submissions that must never fail on WhatsApp's
 * account. Error text is Meta's, which never echoes message content back.
 */
final class CloudApiClient {

	private const BASE    = 'https://graph.facebook.com/';
	private const TIMEOUT = 8;

	public function __construct( private readonly WhatsAppConfig $config ) {}

	/**
	 * Send an approved template to one number.
	 *
	 * @param string   $to     Recipient, digits only with country code.
	 * @param string   $name   Template name.
	 * @param string[] $params Body parameters in order.
	 * @return array{ok:bool,id:string,error:string,code:int}
	 */
	public function send_template( string $to, string $name, array $params ): array {
		$body = array(
			'messaging_product' => 'whatsapp',
			'recipient_type'    => 'individual',
			'to'                => $to,
			'type'              => 'template',
			'template'          => array(
				'name'       => $name,
				'language'   => array( 'code' => Templates::LANGUAGE ),
				'components' => array(
					array(
						'type'       => 'body',
						'parameters' => array_map(
							static fn ( string $text ): array => array(
								'type' => 'text',
								'text' => $text,
							),
							array_values( $params )
						),
					),
				),
			),
		);

		$result       = $this->request( 'POST', $this->config->phone_number_id() . '/messages', $body );
		$result['id'] = (string) ( $result['data']['messages'][0]['id'] ?? '' );
		if ( $result['ok'] && '' === $result['id'] ) {
			$result['ok']    = false;
			$result['error'] = 'No message id returned';
		}
		unset( $result['data'] );
		return $result;
	}

	/**
	 * Submit one template definition to Meta for review.
	 *
	 * @param array<string,mixed> $definition From Templates::definitions().
	 * @return array{ok:bool,error:string,code:int,data:array<string,mixed>}
	 */
	public function create_template( array $definition ): array {
		return $this->request( 'POST', $this->config->waba_id() . '/message_templates', $definition );
	}

	/**
	 * Review status of our templates, keyed by name (APPROVED, PENDING, REJECTED…).
	 *
	 * @return array{ok:bool,error:string,statuses:array<string,string>}
	 */
	public function template_statuses(): array {
		$result   = $this->request( 'GET', $this->config->waba_id() . '/message_templates?fields=name,status,language&limit=100' );
		$statuses = array();
		foreach ( (array) ( $result['data']['data'] ?? array() ) as $row ) {
			if ( is_array( $row ) && Templates::LANGUAGE === ( $row['language'] ?? '' ) ) {
				$statuses[ (string) ( $row['name'] ?? '' ) ] = (string) ( $row['status'] ?? '' );
			}
		}
		return array(
			'ok'       => $result['ok'],
			'error'    => $result['error'],
			'statuses' => $statuses,
		);
	}

	/**
	 * @param array<string,mixed>|null $body JSON body.
	 * @return array{ok:bool,error:string,code:int,data:array<string,mixed>}
	 */
	private function request( string $method, string $path, ?array $body = null ): array {
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->config->token(),
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		$response = wp_remote_request( self::BASE . $this->config->api_version() . '/' . ltrim( $path, '/' ), $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => $response->get_error_message(),
				'code'  => 0,
				'data'  => array(),
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$error   = '';
		if ( $code < 200 || $code >= 300 ) {
			$error = (string) ( $decoded['error']['error_user_msg'] ?? $decoded['error']['message'] ?? ( 'HTTP ' . $code ) );
		}
		return array(
			'ok'    => '' === $error,
			'error' => $error,
			'code'  => $code,
			'data'  => $decoded,
		);
	}
}
