<?php
/**
 * WhatsApp notifications settings screen.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Admin;

use Poolhall\Integration\Notifications\WhatsApp\CloudApiClient;
use Poolhall\Integration\Notifications\WhatsApp\LeadNotifier;
use Poolhall\Integration\Notifications\WhatsApp\Templates;
use Poolhall\Integration\Notifications\WhatsApp\WhatsAppConfig;
use Poolhall\Integration\Support\Logger;

/**
 * Candidates → WhatsApp: everything needed to switch the alerts on.
 *
 * Built so the owner can finish setup alone: paste three values from Meta,
 * press one button to submit the message wording for approval, press
 * another to send himself a test. The access token is write-only here; it
 * is never printed back into the page.
 */
final class WhatsAppPage {

	private const CAPABILITY = 'manage_options';
	private const SLUG       = 'poolhall-whatsapp';
	private const SAVE       = 'poolhall_whatsapp_save';
	private const TEMPLATES  = 'poolhall_whatsapp_templates';
	private const TEST       = 'poolhall_whatsapp_test';
	private const STATUS_TTL = 300;

	public function __construct(
		private readonly WhatsAppConfig $config,
		private readonly CloudApiClient $client,
		private readonly LeadNotifier $notifier,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::TEMPLATES, array( $this, 'handle_templates' ) );
		add_action( 'admin_post_' . self::TEST, array( $this, 'handle_test' ) );
	}

	public function add_menu(): void {
		add_submenu_page(
			'poolhall-candidates',
			__( 'WhatsApp alerts', 'poolhall-integration' ),
			__( 'WhatsApp alerts', 'poolhall-integration' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_save(): void {
		$this->guard( self::SAVE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		update_option( WhatsAppConfig::OPT_ENABLED, isset( $_POST['enabled'] ) ? '1' : '0', false );
		update_option( WhatsAppConfig::OPT_NOTIFY_TO, isset( $_POST['notify_to'] ) ? sanitize_text_field( wp_unslash( $_POST['notify_to'] ) ) : '', false );
		update_option( WhatsAppConfig::OPT_PHONE_ID, isset( $_POST['phone_number_id'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['phone_number_id'] ) ) ) : '', false );
		update_option( WhatsAppConfig::OPT_WABA_ID, isset( $_POST['waba_id'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['waba_id'] ) ) ) : '', false );
		$token = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
		// phpcs:enable
		if ( '' !== $token ) {
			// Blank means "keep what is saved"; the field is never pre-filled.
			update_option( WhatsAppConfig::OPT_TOKEN, $token, false );
		}
		delete_transient( 'poolhall_whatsapp_template_status' );
		$this->back( 'saved' );
	}

	public function handle_templates(): void {
		$this->guard( self::TEMPLATES );
		$errors = array();
		foreach ( Templates::definitions() as $definition ) {
			$result = $this->client->create_template( $definition );
			// Re-submitting an existing template is harmless; Meta says so and we move on.
			if ( ! $result['ok'] && false === stripos( $result['error'], 'already' ) ) {
				$errors[] = $definition['name'] . ': ' . $result['error'];
			}
		}
		delete_transient( 'poolhall_whatsapp_template_status' );
		$this->logger->log( 'whatsapp_templates_submitted', array( 'error' => substr( implode( '; ', $errors ), 0, 200 ) ) );
		$this->back( array() === $errors ? 'templates' : 'templates_failed', implode( ' | ', $errors ) );
	}

	public function handle_test(): void {
		$this->guard( self::TEST );
		$result = $this->notifier->send_test();
		$this->back( $result['ok'] ? 'tested' : 'test_failed', $result['error'] );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only notices.
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$detail = isset( $_GET['detail'] ) ? sanitize_text_field( wp_unslash( $_GET['detail'] ) ) : '';
		// phpcs:enable

		echo '<div class="wrap"><h1>' . esc_html__( 'WhatsApp alerts', 'poolhall-integration' ) . '</h1>';
		echo '<p class="description" style="max-width:72ch">'
			. esc_html__( 'Pings you on WhatsApp the moment someone registers a CV, applies for a role or sends an enquiry. Candidates who tick the WhatsApp box also get an automatic "we\'ve got it" message with a link to chat to you directly. Messages go straight from your website to Meta\'s official WhatsApp service; no other company sees them.', 'poolhall-integration' )
			. '</p>';

		$this->render_notice( $notice, $detail );
		$this->render_checklist();
		$this->render_settings();
		$this->render_actions();
		$this->render_setup_help();
		$this->render_activity();
		echo '</div>';
	}

	private function render_notice( string $notice, string $detail ): void {
		$map = array(
			'saved'            => array( 'success', __( 'Settings saved.', 'poolhall-integration' ) ),
			'templates'        => array( 'success', __( 'Message wording sent to Meta for approval. This usually takes minutes, occasionally up to a day.', 'poolhall-integration' ) ),
			'templates_failed' => array( 'error', __( 'Meta did not accept the message wording:', 'poolhall-integration' ) ),
			'tested'           => array( 'success', __( 'Test sent. Check WhatsApp.', 'poolhall-integration' ) ),
			'test_failed'      => array( 'error', __( 'The test did not send:', 'poolhall-integration' ) ),
		);
		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $map[ $notice ][0] ) . '"><p>' . esc_html( $map[ $notice ][1] . ( '' !== $detail ? ' ' . $detail : '' ) ) . '</p></div>';
	}

	private function render_checklist(): void {
		$statuses = $this->template_statuses();
		$rows     = array(
			array( '' !== $this->config->token(), __( 'Access token saved', 'poolhall-integration' ) ),
			array( '' !== $this->config->phone_number_id(), __( 'Phone number ID saved', 'poolhall-integration' ) ),
			array( '' !== $this->config->waba_id(), __( 'WhatsApp Business Account ID saved', 'poolhall-integration' ) ),
			array( array() !== $this->config->recipients(), __( 'Your WhatsApp number saved', 'poolhall-integration' ) ),
			array( 'APPROVED' === ( $statuses[ Templates::ALERT ] ?? '' ), sprintf( /* translators: %s: review status. */ __( 'Alert wording approved by Meta (%s)', 'poolhall-integration' ), $statuses[ Templates::ALERT ] ?? __( 'not submitted', 'poolhall-integration' ) ) ),
			array( 'APPROVED' === ( $statuses[ Templates::RECEIPT ] ?? '' ), sprintf( /* translators: %s: review status. */ __( 'Candidate receipt wording approved by Meta (%s)', 'poolhall-integration' ), $statuses[ Templates::RECEIPT ] ?? __( 'not submitted', 'poolhall-integration' ) ) ),
			array( $this->config->enabled(), __( 'Alerts switched on', 'poolhall-integration' ) ),
		);
		echo '<h2>' . esc_html__( 'Status', 'poolhall-integration' ) . '</h2><ul style="list-style:none;margin-left:0">';
		foreach ( $rows as $row ) {
			echo '<li><span style="display:inline-block;width:1.4em;color:' . ( $row[0] ? '#00a32a' : '#d63638' ) . '">' . ( $row[0] ? '&#10003;' : '&#10007;' ) . '</span>' . esc_html( $row[1] ) . '</li>';
		}
		echo '</ul>';
	}

	private function render_settings(): void {
		$token_note = $this->config->token_from_constant()
			? __( 'Set in wp-config.php; this field is ignored.', 'poolhall-integration' )
			: ( '' !== $this->config->token()
				? sprintf( /* translators: %s: last four characters. */ __( 'Saved (ends …%s). Leave blank to keep it.', 'poolhall-integration' ), substr( $this->config->token(), -4 ) )
				: __( 'Not saved yet.', 'poolhall-integration' ) );

		echo '<h2>' . esc_html__( 'Settings', 'poolhall-integration' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::SAVE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Send alerts', 'poolhall-integration' ) . '</th><td><label><input type="checkbox" name="enabled" value="1"' . checked( $this->config->enabled(), true, false ) . '> ' . esc_html__( 'Switched on', 'poolhall-integration' ) . '</label></td></tr>';
		$this->text_row( 'notify_to', __( 'Your WhatsApp number', 'poolhall-integration' ), $this->config->notify_to_raw(), __( 'The phone that receives the alerts, e.g. 07700 900000. Separate several with commas.', 'poolhall-integration' ) );
		$this->text_row( 'phone_number_id', __( 'Phone number ID', 'poolhall-integration' ), $this->config->phone_number_id(), __( 'Meta → WhatsApp → API Setup. A long number, not the phone number itself.', 'poolhall-integration' ) );
		$this->text_row( 'waba_id', __( 'WhatsApp Business Account ID', 'poolhall-integration' ), $this->config->waba_id(), __( 'Shown on the same API Setup page.', 'poolhall-integration' ) );
		echo '<tr><th scope="row"><label for="ph-wa-token">' . esc_html__( 'Access token', 'poolhall-integration' ) . '</label></th><td>'
			. '<input type="password" id="ph-wa-token" name="token" class="regular-text" autocomplete="off" value="">'
			. '<p class="description">' . esc_html( $token_note ) . ' ' . esc_html__( 'Use a permanent System User token, not the 24-hour temporary one.', 'poolhall-integration' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Save settings', 'poolhall-integration' ) );
		echo '</form>';
	}

	private function render_actions(): void {
		echo '<h2>' . esc_html__( 'Finish setup', 'poolhall-integration' ) . '</h2><p>';
		$this->action_button( self::TEMPLATES, __( '1. Send message wording to Meta for approval', 'poolhall-integration' ), '' !== $this->config->waba_id() && '' !== $this->config->token() );
		echo ' ';
		$this->action_button( self::TEST, __( '2. Send me a test alert', 'poolhall-integration' ), $this->config->can_send() && array() !== $this->config->recipients() );
		echo '</p>';
	}

	private function render_setup_help(): void {
		$steps = array(
			__( 'Go to business.facebook.com and create (or open) the Poolhall business portfolio.', 'poolhall-integration' ),
			__( 'At developers.facebook.com create an app of type "Business" and add the WhatsApp product.', 'poolhall-integration' ),
			__( 'Under WhatsApp → API Setup, add the phone number the alerts will come FROM. It must not already be registered on WhatsApp. Copy the Phone number ID and WhatsApp Business Account ID into the settings above.', 'poolhall-integration' ),
			__( 'In Business Settings → System Users, create a system user, give it the app and the WhatsApp account, and generate a token with whatsapp_business_messaging and whatsapp_business_management. Paste it above.', 'poolhall-integration' ),
			__( 'Add a payment method in WhatsApp Manager. Each message costs a few pence.', 'poolhall-integration' ),
			__( 'Save, then press button 1. When both wording rows above turn green, press button 2.', 'poolhall-integration' ),
		);
		echo '<details style="max-width:72ch"><summary><strong>' . esc_html__( 'How to get these values from Meta', 'poolhall-integration' ) . '</strong></summary><ol>';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol></details>';
	}

	private function render_activity(): void {
		$rows = array_filter(
			$this->logger->recent( 200 ),
			static fn ( $row ): bool => is_object( $row ) && str_starts_with( (string) $row->event, 'whatsapp_' )
		);
		echo '<h2>' . esc_html__( 'Recent activity', 'poolhall-integration' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'Nothing sent yet.', 'poolhall-integration' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'When (UTC)', 'poolhall-integration' ) . '</th><th>' . esc_html__( 'What', 'poolhall-integration' ) . '</th><th>' . esc_html__( 'Detail', 'poolhall-integration' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 15 ) as $row ) {
			$context = json_decode( (string) $row->context, true );
			$context = is_array( $context ) ? $context : array();
			$detail  = trim( ( isset( $context['record'] ) && '0' !== $context['record'] ? '#' . $context['record'] . ' ' : '' ) . (string) ( $context['error'] ?? '' ) );
			echo '<tr><td>' . esc_html( (string) $row->created_at ) . '</td><td>' . esc_html( str_replace( '_', ' ', substr( (string) $row->event, 9 ) ) ) . '</td><td>' . esc_html( $detail ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** @return array<string,string> */
	private function template_statuses(): array {
		if ( '' === $this->config->waba_id() || '' === $this->config->token() ) {
			return array();
		}
		$cached = get_transient( 'poolhall_whatsapp_template_status' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result   = $this->client->template_statuses();
		$statuses = $result['ok'] ? $result['statuses'] : array();
		set_transient( 'poolhall_whatsapp_template_status', $statuses, self::STATUS_TTL );
		return $statuses;
	}

	private function text_row( string $name, string $label, string $value, string $help ): void {
		echo '<tr><th scope="row"><label for="ph-wa-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>'
			. '<input type="text" id="ph-wa-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( $value ) . '">'
			. '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	private function action_button( string $action, string $label, bool $enabled ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<button type="submit" class="button button-secondary"' . disabled( $enabled, false, false ) . '>' . esc_html( $label ) . '</button></form>';
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'poolhall-integration' ), '', 403 );
		}
		check_admin_referer( $action );
	}

	private function back( string $notice, string $detail = '' ): never {
		$args = array(
			'page'   => self::SLUG,
			'notice' => $notice,
		);
		if ( '' !== $detail ) {
			$args['detail'] = rawurlencode( substr( $detail, 0, 300 ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
