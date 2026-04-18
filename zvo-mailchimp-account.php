<?php
/**
 * Plugin Name: ZVO - Mailchimp Account
 * Plugin URI: https://www.zv-oosterplas.nl/
 * Description: Adds [zvo_mailchimp_account] so logged-in members can review and manage newsletter subscription state from their Mijn ZVO area.
 * Version: 0.1.1
 * Author: ZVO
 * Author URI: https://www.zv-oosterplas.nl/
 * Text Domain: zvo-mailchimp-account
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * GitHub Plugin URI: https://github.com/zvoosterplas/zvo-mailchimp-account
 * Primary Branch: main
 * Release Asset: true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZVO_MAILCHIMP_ACCOUNT_VERSION', '0.1.1' );
define( 'ZVO_MAILCHIMP_ACCOUNT_SLUG', 'zvo-mailchimp-account' );
define( 'ZVO_MAILCHIMP_ACCOUNT_FILE', __FILE__ );
define( 'ZVO_MAILCHIMP_ACCOUNT_DIR', plugin_dir_path( __FILE__ ) );

final class ZVO_Mailchimp_Account {

	const OPTION_MAILCHIMP_SETTINGS = 'gravityformsaddon_gravityformsmailchimp_settings';
	const SHORTCODE                 = 'zvo_mailchimp_account';

	/**
	 * @var array<int,array<string,string>>
	 */
	private static $request_notices = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_frontend_action_request' ) );
		add_filter( 'um_account_tabs_sanitize_tab', array( __CLASS__, 'maybe_disable_account_tab_sanitization' ), 10, 2 );
		add_filter( 'zvo_tools_items', array( __CLASS__, 'register_tools_hub_item' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_docs_page' ), 20 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );
	}

	public static function register_shortcode() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_shortcode' ) );
	}

	public static function maybe_disable_account_tab_sanitization( $sanitize_tab, $tab_slug ) {
		if ( ! $sanitize_tab ) {
			return $sanitize_tab;
		}

		$tab_slug = sanitize_title( (string) $tab_slug );
		if ( $tab_slug === '' ) {
			return $sanitize_tab;
		}

		$tab = get_page_by_path( $tab_slug, OBJECT, 'um_account_tabs' );
		if ( ! $tab instanceof WP_Post ) {
			return $sanitize_tab;
		}

		$content = (string) $tab->post_content;
		if ( $content === '' ) {
			return $sanitize_tab;
		}

		// Gravity Forms relies on inline scripts which UM account tabs strip by default.
		if ( has_shortcode( $content, self::SHORTCODE ) || stripos( $content, '[' . self::SHORTCODE ) !== false ) {
			return false;
		}

		return $sanitize_tab;
	}

	public static function render_shortcode( $atts = array() ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'form_id'            => (string) self::get_default_form_id(),
				'signup_title'       => 'false',
				'signup_description' => 'false',
				'signup_ajax'        => 'true',
			),
			(array) $atts,
			self::SHORTCODE
		);

		$form_id = max( 0, absint( $atts['form_id'] ) );

		if ( ! is_user_logged_in() ) {
			return self::render_panel_wrapper(
				'<p>' . esc_html__( 'Log in om je nieuwsbriefinschrijving te beheren.', 'zvo-mailchimp-account' ) . '</p>'
			);
		}

		$user  = wp_get_current_user();
		$email = sanitize_email( (string) $user->user_email );

		if ( $email === '' ) {
			return self::render_panel_wrapper(
				'<p>' . esc_html__( 'Er is geen e-mailadres gekoppeld aan dit account.', 'zvo-mailchimp-account' ) . '</p>'
			);
		}

		$config = self::get_mailchimp_config( $form_id );

		if ( ! isset( self::$request_notices[ $form_id ] ) ) {
			self::$request_notices[ $form_id ] = self::consume_frontend_notice( $form_id );
		}

		if ( is_wp_error( $config ) ) {
			return self::render_panel( self::get_config_error_snapshot( $config ), $form_id, $email, '' );
		}

		$snapshot        = self::get_member_snapshot( $config, $email, true );
		$signup_form_url = self::get_signup_form_url( $config );

		return self::render_panel( $snapshot, $form_id, $email, $signup_form_url );
	}

	private static function render_panel( array $snapshot, int $form_id, string $email, string $signup_form_url ) : string {
		$status      = isset( $snapshot['state'] ) ? (string) $snapshot['state'] : 'error';
		$message     = isset( $snapshot['message'] ) ? (string) $snapshot['message'] : '';
		$member      = isset( $snapshot['member'] ) && is_array( $snapshot['member'] ) ? $snapshot['member'] : array();
		$last_change = isset( $member['last_changed'] ) ? trim( (string) $member['last_changed'] ) : '';
		$notice      = isset( self::$request_notices[ $form_id ] ) && is_array( self::$request_notices[ $form_id ] ) ? self::$request_notices[ $form_id ] : array();

		ob_start();
		?>
		<div class="zvo-mailchimp-account-panel">
			<p><?php echo esc_html__( 'We gebruiken het e-mailadres uit je Mijn ZVO-account voor deze controle:', 'zvo-mailchimp-account' ); ?> <strong><?php echo esc_html( $email ); ?></strong></p>

			<?php echo self::render_notice_html( $notice ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

				<?php if ( $status === 'subscribed' ) : ?>
					<p><?php echo esc_html__( 'Je ontvangt de nieuwsbrief momenteel op dit e-mailadres.', 'zvo-mailchimp-account' ); ?></p>
					<?php if ( $last_change !== '' ) : ?>
						<p><small><?php echo esc_html__( 'Laatst bijgewerkt in Mailchimp:', 'zvo-mailchimp-account' ); ?> <?php echo esc_html( $last_change ); ?></small></p>
					<?php endif; ?>
					<?php echo self::render_action_button( 'unsubscribe', $form_id, __( 'Afmelden voor nieuwsbrief', 'zvo-mailchimp-account' ), 'button button-secondary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( $status === 'pending' ) : ?>
					<p><?php echo esc_html__( 'Je aanmelding staat nog op bevestiging. Controleer je inbox of spammap en klik op de bevestigingslink in de Mailchimp-mail.', 'zvo-mailchimp-account' ); ?></p>
					<p><?php echo esc_html__( 'Als je geen bericht meer hebt, kun je hieronder het Mailchimp-inschrijfformulier openen.', 'zvo-mailchimp-account' ); ?></p>
					<?php echo self::render_signup_link( $signup_form_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( $status === 'not_found' ) : ?>
					<p><?php echo esc_html__( 'Voor dit e-mailadres is nog geen nieuwsbriefinschrijving gevonden.', 'zvo-mailchimp-account' ); ?></p>
					<p><?php echo esc_html__( 'Je kunt hieronder meteen een nieuwe aanmelding starten. Omdat double opt-in aan staat, verstuurt Mailchimp daarna nog een bevestigingsmail.', 'zvo-mailchimp-account' ); ?></p>
					<?php echo self::render_action_button( 'subscribe', $form_id, __( 'Aanmelden voor nieuwsbrief', 'zvo-mailchimp-account' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( $status === 'cleaned' ) : ?>
					<p><?php echo esc_html__( 'Mailchimp markeert dit e-mailadres als onbestelbaar.', 'zvo-mailchimp-account' ); ?></p>
					<p><?php echo esc_html__( 'Dat gebeurt meestal na een harde bounce of herhaalde zachte bounces. Deze status kun je niet vanuit Mijn ZVO herstellen.', 'zvo-mailchimp-account' ); ?></p>
					<p><?php echo esc_html__( 'Werk eerst je e-mailadres bij in Mijn ZVO Gegevens. Ga daarna terug naar het tabblad Nieuwsbrief en meld je opnieuw aan.', 'zvo-mailchimp-account' ); ?></p>
					<?php echo self::render_account_tab_link( 'general', __( 'Wijzig e-mailadres', 'zvo-mailchimp-account' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( in_array( $status, array( 'unsubscribed', 'inactive' ), true ) ) : ?>
					<?php if ( $status === 'unsubscribed' ) : ?>
						<p><?php echo esc_html__( 'Je bent momenteel afgemeld voor de nieuwsbrief.', 'zvo-mailchimp-account' ); ?></p>
						<p><?php echo esc_html__( 'Mailchimp vraagt in dat geval om opnieuw aan te melden via het eigen inschrijfformulier.', 'zvo-mailchimp-account' ); ?></p>
					<?php else : ?>
						<p><?php echo esc_html__( 'Je e-mailadres staat niet actief op de verzendlijst.', 'zvo-mailchimp-account' ); ?></p>
						<p><?php echo esc_html__( 'Gebruik hieronder het Mailchimp-inschrijfformulier om dit adres opnieuw te bevestigen.', 'zvo-mailchimp-account' ); ?></p>
					<?php endif; ?>
					<?php echo self::render_signup_link( $signup_form_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php else : ?>
				<p><?php echo esc_html( $message !== '' ? $message : __( 'De nieuwsbriefstatus kon niet worden opgehaald.', 'zvo-mailchimp-account' ) ); ?></p>
				<p><?php echo esc_html__( 'Probeer het later opnieuw. Een beheerder kan desnoods de Mailchimp-koppeling in Gravity Forms controleren.', 'zvo-mailchimp-account' ); ?></p>
			<?php endif; ?>
		</div>
		<?php

		return self::render_panel_wrapper( (string) ob_get_clean() );
	}

	private static function render_panel_wrapper( string $html ) : string {
		return '<div class="zvo-mailchimp-account">' . $html . '</div>';
	}

	private static function render_notice_html( array $notice ) : string {
		if ( empty( $notice['message'] ) ) {
			return '';
		}

		$type = isset( $notice['type'] ) && $notice['type'] === 'success' ? 'success' : 'error';
		$style = $type === 'success'
			? 'margin:0 0 16px;padding:12px 16px;border-left:4px solid #46b450;background:#f6ffed;'
			: 'margin:0 0 16px;padding:12px 16px;border-left:4px solid #d63638;background:#fcf0f1;';

		return sprintf(
			'<div class="zvo-mailchimp-account-notice zvo-mailchimp-account-notice-%1$s" style="%2$s"><p style="margin:0;">%3$s</p></div>',
			esc_attr( $type ),
			esc_attr( $style ),
			esc_html( (string) $notice['message'] )
		);
	}

	private static function render_action_button( string $action, int $form_id, string $label, string $button_class = 'button button-primary' ) : string {
		$url = self::get_frontend_action_url( $action, $form_id );
		if ( $url === '' ) {
			return '';
		}

		return sprintf(
			'<p><a class="%1$s" href="%2$s">%3$s</a></p>',
			esc_attr( $button_class ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	private static function render_signup_link( string $signup_form_url ) : string {
		if ( $signup_form_url === '' ) {
			return '<p>' . esc_html__( 'Het Mailchimp-inschrijfformulier is momenteel niet beschikbaar. Vraag een beheerder om de audience-instellingen te controleren.', 'zvo-mailchimp-account' ) . '</p>';
		}

		return sprintf(
			'<p><a class="button button-secondary" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $signup_form_url ),
			esc_html__( 'Open Mailchimp-inschrijfformulier', 'zvo-mailchimp-account' )
		);
	}

	private static function render_account_tab_link( string $tab_slug, string $label, string $button_class = 'button button-secondary' ) : string {
		$url = self::get_account_tab_url( $tab_slug );
		if ( $url === '' ) {
			return '';
		}

		return sprintf(
			'<p><a class="%1$s" href="%2$s">%3$s</a></p>',
			esc_attr( $button_class ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	public static function handle_frontend_action_request() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		$action = isset( $_GET['zvo_mailchimp_account_action'] ) ? sanitize_key( wp_unslash( $_GET['zvo_mailchimp_account_action'] ) ) : '';
		if ( ! in_array( $action, array( 'subscribe', 'unsubscribe' ), true ) ) {
			return;
		}

		$form_id = isset( $_GET['zvo_mailchimp_account_form_id'] )
			? max( 0, absint( wp_unslash( $_GET['zvo_mailchimp_account_form_id'] ) ) )
			: self::get_default_form_id();

		$redirect_url = self::get_frontend_redirect_url( $form_id );

		if ( ! is_user_logged_in() ) {
			self::store_frontend_notice(
				$form_id,
				array(
					'type'    => 'error',
					'message' => __( 'Log in om je nieuwsbriefinschrijving te beheren.', 'zvo-mailchimp-account' ),
				)
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$nonce = isset( $_GET['zvo_mailchimp_account_nonce'] ) ? (string) wp_unslash( $_GET['zvo_mailchimp_account_nonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, 'zvo_mailchimp_account_' . $action . '_' . $form_id ) ) {
			self::store_frontend_notice(
				$form_id,
				array(
					'type'    => 'error',
					'message' => __( 'De beveiligingscontrole is mislukt. Vernieuw de pagina en probeer het opnieuw.', 'zvo-mailchimp-account' ),
				)
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$user  = wp_get_current_user();
		$email = sanitize_email( (string) $user->user_email );
		if ( $email === '' ) {
			self::store_frontend_notice(
				$form_id,
				array(
					'type'    => 'error',
					'message' => __( 'Er is geen e-mailadres gekoppeld aan dit account.', 'zvo-mailchimp-account' ),
				)
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$config = self::get_mailchimp_config( $form_id );
		if ( is_wp_error( $config ) ) {
			self::store_frontend_notice(
				$form_id,
				array(
					'type'    => 'error',
					'message' => self::get_public_config_error_message( $config ),
				)
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$snapshot = self::get_member_snapshot( $config, $email, false );
		$notice   = $action === 'subscribe'
			? self::handle_subscribe_action( $config, $form_id, $email, $snapshot )
			: self::handle_unsubscribe_action( $config, $form_id, $email, $snapshot );

		self::store_frontend_notice( $form_id, $notice );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	private static function handle_subscribe_action( array $config, int $form_id, string $email, array $snapshot ) : array {
		$state = isset( $snapshot['state'] ) ? (string) $snapshot['state'] : 'error';

		if ( $state === 'subscribed' ) {
			return array(
				'type'    => 'success',
				'message' => __( 'Dit e-mailadres staat al ingeschreven voor de nieuwsbrief.', 'zvo-mailchimp-account' ),
			);
		}

		if ( $state === 'pending' ) {
			return array(
				'type'    => 'success',
				'message' => __( 'De bevestigingsmail is al onderweg. Controleer je inbox of spammap.', 'zvo-mailchimp-account' ),
			);
		}

		if ( in_array( $state, array( 'unsubscribed', 'inactive' ), true ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'Voor dit e-mailadres is een nieuw opt-in moment via het Mailchimp-inschrijfformulier nodig.', 'zvo-mailchimp-account' ),
			);
		}

		$result = self::subscribe_member( $config, $email );
		if ( is_wp_error( $result ) ) {
			return array(
				'type'    => 'error',
				'message' => $result->get_error_message(),
			);
		}

		self::delete_member_snapshot_cache( $config, $email );

		return array(
			'type'    => 'success',
			'message' => __( 'De aanmelding is gestart. Controleer je inbox of spammap en bevestig daarna de Mailchimp-mail.', 'zvo-mailchimp-account' ),
		);
	}

	private static function handle_unsubscribe_action( array $config, int $form_id, string $email, array $snapshot ) : array {
		if ( ! apply_filters( 'zvo_mailchimp_account_allow_unsubscribe', true, $form_id ) ) {
			return array();
		}

		$state = isset( $snapshot['state'] ) ? (string) $snapshot['state'] : 'error';
		if ( $state === 'unsubscribed' ) {
			return array(
				'type'    => 'success',
				'message' => __( 'Dit e-mailadres stond al afgemeld voor de nieuwsbrief.', 'zvo-mailchimp-account' ),
			);
		}

		if ( $state !== 'subscribed' ) {
			return array(
				'type'    => 'error',
				'message' => __( 'Alleen een actieve nieuwsbriefinschrijving kan hier worden afgemeld.', 'zvo-mailchimp-account' ),
			);
		}

		$result = self::unsubscribe_member( $config, $email );
		if ( is_wp_error( $result ) ) {
			return array(
				'type'    => 'error',
				'message' => $result->get_error_message(),
			);
		}

		self::delete_member_snapshot_cache( $config, $email );

		return array(
			'type'    => 'success',
			'message' => __( 'Je bent afgemeld voor de nieuwsbrief. Opnieuw aanmelden verloopt via het Mailchimp-inschrijfformulier.', 'zvo-mailchimp-account' ),
		);
	}

	private static function unsubscribe_member( array $config, string $email ) {
		$path = self::get_member_path( $config['audience_id'], $email );
		$response = self::api_request(
			'PATCH',
			$path,
			$config,
			array(
				'status' => 'unsubscribed',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( (int) $response['code'] !== 200 ) {
			return new WP_Error(
				'zvo_mailchimp_account_unsubscribe_failed',
				self::extract_api_error_message( $response, __( 'Mailchimp kon de afmelding niet verwerken.', 'zvo-mailchimp-account' ) )
			);
		}

		return true;
	}

	private static function subscribe_member( array $config, string $email ) {
		$path = self::get_member_path( $config['audience_id'], $email );
		$response = self::api_request(
			'PUT',
			$path,
			$config,
			array(
				'email_address' => $email,
				'status_if_new' => 'pending',
				'status'        => 'pending',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! in_array( (int) $response['code'], array( 200, 201 ), true ) ) {
			return new WP_Error(
				'zvo_mailchimp_account_subscribe_failed',
				self::extract_api_error_message( $response, __( 'Mailchimp kon de aanmelding niet starten.', 'zvo-mailchimp-account' ) )
			);
		}

		return true;
	}

	private static function get_member_snapshot( array $config, string $email, bool $use_cache = true ) : array {
		$cache_key = self::get_member_snapshot_cache_key( $config, $email );

		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['state'] ) ) {
				return $cached;
			}
		}

		$response = self::api_request( 'GET', self::get_member_path( $config['audience_id'], $email ), $config );

		if ( is_wp_error( $response ) ) {
			return self::build_snapshot(
				'error',
				array(),
				$response->get_error_message()
			);
		}

		$code = (int) $response['code'];
		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

		if ( $code === 404 ) {
			$snapshot = self::build_snapshot( 'not_found' );
			set_transient( $cache_key, $snapshot, self::get_cache_ttl() );
			return $snapshot;
		}

		if ( $code !== 200 ) {
			return self::build_snapshot(
				'error',
				array(),
				self::extract_api_error_message( $response, __( 'Mailchimp gaf een onverwachte fout terug.', 'zvo-mailchimp-account' ) )
			);
		}

		$status = self::normalize_mailchimp_status( isset( $data['status'] ) ? (string) $data['status'] : '' );
		$snapshot = self::build_snapshot( $status, $data );

		set_transient( $cache_key, $snapshot, self::get_cache_ttl() );

		return $snapshot;
	}

	private static function build_snapshot( string $state, array $member = array(), string $message = '' ) : array {
		return array(
			'state'   => $state,
			'member'  => $member,
			'message' => $message,
		);
	}

	private static function normalize_mailchimp_status( string $status ) : string {
		$status = strtolower( trim( $status ) );

		if ( in_array( $status, array( 'subscribed', 'unsubscribed', 'pending', 'cleaned' ), true ) ) {
			return $status;
		}

		if ( in_array( $status, array( 'archived', 'transactional' ), true ) ) {
			return 'inactive';
		}

		return 'error';
	}

	private static function api_request( string $method, string $path, array $config, array $body = array() ) {
		$base_url = sprintf( 'https://%s.api.mailchimp.com/3.0/', rawurlencode( (string) $config['server_prefix'] ) );
		$url      = $base_url . ltrim( $path, '/' );
		$args     = array(
			'method'  => strtoupper( $method ),
			'timeout' => (int) apply_filters( 'zvo_mailchimp_account_http_timeout', 15 ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $config['access_token'],
				'Accept'        => 'application/json',
				'User-Agent'    => 'ZVO Mailchimp Account/' . ZVO_MAILCHIMP_ACCOUNT_VERSION . '; ' . home_url( '/' ),
			),
		);

		if ( ! empty( $body ) ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'zvo_mailchimp_account_http_error',
				sprintf(
					/* translators: %s: HTTP error message. */
					__( 'Mailchimp kon niet worden bereikt: %s', 'zvo-mailchimp-account' ),
					$response->get_error_message()
				)
			);
		}

		$raw_body = (string) wp_remote_retrieve_body( $response );
		$data     = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'data' => $data,
			'body' => $raw_body,
		);
	}

	private static function extract_api_error_message( array $response, string $fallback ) : string {
		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

		if ( ! empty( $data['detail'] ) && is_string( $data['detail'] ) ) {
			return $data['detail'];
		}

		if ( ! empty( $data['title'] ) && is_string( $data['title'] ) ) {
			return $data['title'];
		}

		return $fallback;
	}

	private static function get_mailchimp_config( int $form_id ) {
		$settings = get_option( self::OPTION_MAILCHIMP_SETTINGS, array() );
		if ( is_string( $settings ) ) {
			$settings = maybe_unserialize( $settings );
		}

		if ( ! is_array( $settings ) ) {
			return new WP_Error(
				'zvo_mailchimp_account_missing_settings',
				__( 'De Gravity Forms Mailchimp-instellingen konden niet worden gelezen.', 'zvo-mailchimp-account' )
			);
		}

		$access_token = trim( (string) ( $settings['access_token'] ?? '' ) );
		$server_prefix = trim( (string) ( $settings['server_prefix'] ?? '' ) );
		$audience_id   = self::get_audience_id( $form_id );

		if ( $access_token === '' || $server_prefix === '' ) {
			return new WP_Error(
				'zvo_mailchimp_account_missing_credentials',
				__( 'De Mailchimp-koppeling in Gravity Forms bevat geen bruikbare toegangstoken of server prefix.', 'zvo-mailchimp-account' )
			);
		}

		if ( $audience_id === '' ) {
			return new WP_Error(
				'zvo_mailchimp_account_missing_audience',
				__( 'Er is geen actieve Mailchimp-feed gevonden voor het nieuwsbriefformulier.', 'zvo-mailchimp-account' )
			);
		}

		return array(
			'access_token' => $access_token,
			'server_prefix' => $server_prefix,
			'audience_id'   => $audience_id,
		);
	}

	private static function get_audience_id( int $form_id ) : string {
		$override = apply_filters( 'zvo_mailchimp_account_audience_id', '', $form_id );
		if ( is_string( $override ) && trim( $override ) !== '' ) {
			return trim( $override );
		}

		$feed = self::get_mailchimp_feed( $form_id );
		if ( ! empty( $feed['mailchimpList'] ) ) {
			return trim( (string) $feed['mailchimpList'] );
		}

		return '';
	}

	private static function get_mailchimp_feed( int $form_id ) : array {
		global $wpdb;

		$table = $wpdb->prefix . 'gf_addon_feed';

		if ( ! self::table_exists( $table ) ) {
			return array();
		}

		$row = null;
		if ( $form_id > 0 ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT meta FROM {$table} WHERE addon_slug = %s AND form_id = %d AND is_active = 1 ORDER BY feed_order ASC, id ASC LIMIT 1",
					'gravityformsmailchimp',
					$form_id
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $row ) ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT meta FROM {$table} WHERE addon_slug = %s AND is_active = 1 ORDER BY feed_order ASC, id ASC LIMIT 1",
					'gravityformsmailchimp'
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $row ) || empty( $row['meta'] ) ) {
			return array();
		}

		return self::decode_feed_meta( $row['meta'] );
	}

	private static function decode_feed_meta( $raw ) : array {
		if ( is_array( $raw ) ) {
			return $raw;
		}

		if ( is_string( $raw ) ) {
			$unserialized = maybe_unserialize( $raw );
			if ( is_array( $unserialized ) ) {
				return $unserialized;
			}

			$json = json_decode( $raw, true );
			if ( is_array( $json ) ) {
				return $json;
			}
		}

		return array();
	}

	private static function table_exists( string $table ) : bool {
		global $wpdb;

		$table_like = $wpdb->esc_like( $table );
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$table_like
			)
		);

		return is_string( $found ) && $found === $table;
	}

	private static function get_member_path( string $audience_id, string $email ) : string {
		return sprintf(
			'lists/%1$s/members/%2$s',
			rawurlencode( $audience_id ),
			md5( strtolower( trim( $email ) ) )
		);
	}

	private static function get_default_form_id() : int {
		return max( 0, absint( apply_filters( 'zvo_mailchimp_account_form_id', 2 ) ) );
	}

	private static function get_cache_ttl() : int {
		$ttl = (int) apply_filters( 'zvo_mailchimp_account_cache_ttl', 300 );
		return $ttl > 0 ? $ttl : 300;
	}

	private static function get_member_snapshot_cache_key( array $config, string $email ) : string {
		return 'zvo_mc_account_v2_' . md5( $config['audience_id'] . '|' . strtolower( trim( $email ) ) );
	}

	private static function delete_member_snapshot_cache( array $config, string $email ) : void {
		delete_transient( self::get_member_snapshot_cache_key( $config, $email ) );
	}

	private static function get_signup_form_url( array $config ) : string {
		$cache_key = 'zvo_mc_signup_form_' . md5( $config['audience_id'] );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && $cached !== '' ) {
			return $cached;
		}

		$response = self::api_request(
			'GET',
			sprintf( 'lists/%s/signup-forms', rawurlencode( $config['audience_id'] ) ),
			$config
		);

		if ( is_wp_error( $response ) || (int) $response['code'] !== 200 ) {
			return '';
		}

		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		$forms = isset( $data['signup_forms'] ) && is_array( $data['signup_forms'] ) ? $data['signup_forms'] : array();
		$url   = '';

		if ( isset( $forms[0]['signup_form_url'] ) && is_string( $forms[0]['signup_form_url'] ) ) {
			$url = trim( $forms[0]['signup_form_url'] );
		}

		if ( $url !== '' ) {
			set_transient( $cache_key, $url, DAY_IN_SECONDS );
		}

		return $url;
	}

	private static function get_frontend_action_url( string $action, int $form_id ) : string {
		$action = sanitize_key( $action );
		if ( ! in_array( $action, array( 'subscribe', 'unsubscribe' ), true ) || $form_id <= 0 ) {
			return '';
		}

		return add_query_arg(
			array(
				'zvo_mailchimp_account_action'   => $action,
				'zvo_mailchimp_account_form_id'  => $form_id,
				'zvo_mailchimp_account_nonce'    => wp_create_nonce( 'zvo_mailchimp_account_' . $action . '_' . $form_id ),
				'zvo_mailchimp_account_return'   => self::get_clean_current_url(),
			),
			self::get_clean_current_url()
		);
	}

	private static function get_frontend_redirect_url( int $form_id ) : string {
		$base_url = '';
		if ( isset( $_GET['zvo_mailchimp_account_return'] ) ) {
			$base_url = self::sanitize_frontend_return_url( (string) wp_unslash( $_GET['zvo_mailchimp_account_return'] ) );
		}

		if ( $base_url === '' ) {
			$base_url = self::get_clean_current_url();
		}

		return add_query_arg(
			array(
				'zvo_mailchimp_account_notice'   => '1',
				'zvo_mailchimp_account_form_id'  => $form_id,
			),
			$base_url
		);
	}

	private static function get_clean_current_url() : string {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$parts       = wp_parse_url( $request_uri );
		$request_path = isset( $parts['path'] ) && is_string( $parts['path'] ) ? $parts['path'] : '/';

		if ( ! is_string( $request_path ) || $request_path === '' ) {
			$request_path = '/';
		}

		$url        = home_url( $request_path );
		$query_args = array();

		if ( ! empty( $parts['query'] ) && is_string( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_args );
			$query_args = self::remove_frontend_internal_query_args( $query_args );
		}

		if ( ! empty( $query_args ) ) {
			$url = add_query_arg( $query_args, $url );
		}

		return $url;
	}

	private static function get_account_tab_url( string $tab_slug ) : string {
		$tab_slug = sanitize_title( $tab_slug );
		if ( $tab_slug === '' ) {
			return '';
		}

		$base_url = function_exists( 'um_get_core_page' ) ? (string) um_get_core_page( 'account', false ) : '';
		if ( $base_url === '' ) {
			$base_url = home_url( '/account/' );
		}

		return trailingslashit( $base_url ) . $tab_slug . '/';
	}

	private static function sanitize_frontend_return_url( string $url ) : string {
		$url = trim( $url );
		if ( $url === '' ) {
			return '';
		}

		$validated = wp_validate_redirect( $url, '' );
		if ( ! is_string( $validated ) || $validated === '' ) {
			return '';
		}

		return remove_query_arg(
			array(
				'zvo_mailchimp_account_action',
				'zvo_mailchimp_account_form_id',
				'zvo_mailchimp_account_nonce',
				'zvo_mailchimp_account_notice',
				'zvo_mailchimp_account_return',
			),
			$validated
		);
	}

	private static function remove_frontend_internal_query_args( array $query_args ) : array {
		unset(
			$query_args['zvo_mailchimp_account_action'],
			$query_args['zvo_mailchimp_account_form_id'],
			$query_args['zvo_mailchimp_account_nonce'],
			$query_args['zvo_mailchimp_account_notice'],
			$query_args['zvo_mailchimp_account_return']
		);

		return $query_args;
	}

	private static function get_frontend_notice_cache_key( int $form_id, int $user_id ) : string {
		return 'zvo_mc_notice_' . $user_id . '_' . max( 0, $form_id );
	}

	private static function store_frontend_notice( int $form_id, array $notice ) : void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		set_transient(
			self::get_frontend_notice_cache_key( $form_id, get_current_user_id() ),
			$notice,
			MINUTE_IN_SECONDS * 5
		);
	}

	private static function consume_frontend_notice( int $form_id ) : array {
		if ( ! is_user_logged_in() ) {
			return array();
		}

		$has_notice = isset( $_GET['zvo_mailchimp_account_notice'] ) && wp_unslash( $_GET['zvo_mailchimp_account_notice'] ) === '1';
		$notice_form_id = isset( $_GET['zvo_mailchimp_account_form_id'] ) ? absint( wp_unslash( $_GET['zvo_mailchimp_account_form_id'] ) ) : 0;
		if ( ! $has_notice || $notice_form_id !== $form_id ) {
			return array();
		}

		$key    = self::get_frontend_notice_cache_key( $form_id, get_current_user_id() );
		$notice = get_transient( $key );
		delete_transient( $key );

		return is_array( $notice ) ? $notice : array();
	}

	private static function get_config_error_snapshot( WP_Error $error ) : array {
		return self::build_snapshot(
			'error',
			array(),
			self::get_public_config_error_message( $error )
		);
	}

	private static function get_public_config_error_message( WP_Error $error ) : string {
		if ( current_user_can( 'manage_options' ) ) {
			return $error->get_error_message();
		}

		return __( 'De nieuwsbriefkoppeling is momenteel niet beschikbaar.', 'zvo-mailchimp-account' );
	}

	public static function register_tools_hub_item( $items ) {
		$items[ ZVO_MAILCHIMP_ACCOUNT_SLUG ] = array(
			'title'       => __( 'ZVO - Mailchimp Account', 'zvo-mailchimp-account' ),
			'description' => __( 'Beheer de nieuwsbriefstatus van ingelogde leden via [zvo_mailchimp_account].', 'zvo-mailchimp-account' ),
			'url'         => admin_url( 'admin.php?page=' . ZVO_MAILCHIMP_ACCOUNT_SLUG ),
		);

		return $items;
	}

	public static function register_docs_page() {
		add_submenu_page(
			null,
			__( 'ZVO - Mailchimp Account — Documentation', 'zvo-mailchimp-account' ),
			__( 'ZVO - Mailchimp Account', 'zvo-mailchimp-account' ),
			'manage_options',
			ZVO_MAILCHIMP_ACCOUNT_SLUG,
			array( __CLASS__, 'render_docs_page' )
		);
	}

	public static function plugin_row_meta( $links, $file ) {
		if ( plugin_basename( ZVO_MAILCHIMP_ACCOUNT_FILE ) !== $file ) {
			return $links;
		}

		$url = admin_url( 'admin.php?page=' . ZVO_MAILCHIMP_ACCOUNT_SLUG );
		if ( defined( 'ZVO_TOOLS_HUB_VERSION' ) ) {
			$url = admin_url( 'admin.php?page=zvo-tools' );
		}

		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Documentation', 'zvo-mailchimp-account' ) . '</a>';

		return $links;
	}

	public static function render_docs_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'zvo-mailchimp-account' ) );
		}

		$readme = file_exists( ZVO_MAILCHIMP_ACCOUNT_DIR . 'README.md' )
			? (string) file_get_contents( ZVO_MAILCHIMP_ACCOUNT_DIR . 'README.md' )
			: '';
		$readme_txt = file_exists( ZVO_MAILCHIMP_ACCOUNT_DIR . 'readme.txt' )
			? (string) file_get_contents( ZVO_MAILCHIMP_ACCOUNT_DIR . 'readme.txt' )
			: '';
		?>
		<div class="wrap">
			<p style="margin: 6px 0 14px;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=zvo-tools' ) ); ?>">&larr; <?php echo esc_html__( 'Back to ZVO Tools', 'zvo-mailchimp-account' ); ?></a>
			</p>

			<h1><?php echo esc_html__( 'ZVO - Mailchimp Account', 'zvo-mailchimp-account' ); ?></h1>

			<div style="max-width: 980px; background: #fff; border: 1px solid #ccd0d4; padding: 20px; margin-bottom: 20px;">
				<h2><?php echo esc_html__( 'Quick setup', 'zvo-mailchimp-account' ); ?></h2>
				<ol>
					<li><code>[zvo_mailchimp_account]</code></li>
					<li><?php echo esc_html__( 'Maak in Ultimate Member een nieuwe account-tab aan, bijvoorbeeld Nieuwsbrief.', 'zvo-mailchimp-account' ); ?></li>
					<li><?php echo esc_html__( 'Zet het tabtype op shortcode of content en plaats daarin de shortcode hierboven.', 'zvo-mailchimp-account' ); ?></li>
					<li><?php echo esc_html__( 'De plugin leest daarna automatisch de bestaande Gravity Forms Mailchimp-koppeling uit en gebruikt formulier 2 standaard als bron voor audience-configuratie.', 'zvo-mailchimp-account' ); ?></li>
				</ol>
			</div>

			<h2>README.md</h2>
			<pre style="max-width: 980px; white-space: pre-wrap; background: #fff; border: 1px solid #ccd0d4; padding: 20px;"><?php echo esc_html( $readme ); ?></pre>

			<h2>readme.txt</h2>
			<pre style="max-width: 980px; white-space: pre-wrap; background: #fff; border: 1px solid #ccd0d4; padding: 20px;"><?php echo esc_html( $readme_txt ); ?></pre>
		</div>
		<?php
	}
}

ZVO_Mailchimp_Account::init();
