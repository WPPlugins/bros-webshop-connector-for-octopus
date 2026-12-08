<?php

namespace Bros\OctopusWooFree\Admin;

use Bros\OctopusWooFree\Config\InstallationState;
use Bros\OctopusWooFree\Config\Settings;
use Bros\OctopusWooFree\Logging\Logger;
use Bros\OctopusWooFree\Octopus\Connection\ConnectionService;
use Bros\OctopusWooFree\Octopus\Connection\OAuthService;
use Bros\OctopusWooFree\Octopus\Security\EphemeralTokenStore;
use Bros\OctopusWooFree\Octopus\Security\OAuthTokenStore;
use Bros\OctopusWooFree\Support\SupportCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth controller for the B.R.O.S. Octopus connector.
 *
 * Central OAuth architecture:
 * WordPress -> central B.R.O.S. authorize.php -> Octopus
 * -> WordPress callback with central bros1 state
 * -> central B.R.O.S. callback.php
 * -> WordPress callback with original local state -> token exchange.
 *
 * The WordPress -> central callback hop allows the central handoff to validate
 * the Octopus state and return to the originating WordPress installation.
 */
final class OAuthController {

	const STATE_PREFIX = 'bros_octopus_free_oauth_state_';
	const STATE_TTL    = 10 * MINUTE_IN_SECONDS;

	private $settings;
	private $state;
	private $oauth;
	private $tokens;
	private $ephemeral;
	private $connection;
	private $logger;

	public function __construct(
		Settings $settings,
		InstallationState $state,
		OAuthService $oauth,
		OAuthTokenStore $tokens,
		EphemeralTokenStore $ephemeral,
		ConnectionService $connection,
		Logger $logger
	) {
		$this->settings   = $settings;
		$this->state      = $state;
		$this->oauth      = $oauth;
		$this->tokens     = $tokens;
		$this->ephemeral  = $ephemeral;
		$this->connection = $connection;
		$this->logger     = $logger;
	}

	public function register() {
		add_action(
			'admin_post_bros_octopus_free_oauth_start',
			array( $this, 'start' )
		);

		add_action(
			'rest_api_init',
			array( $this, 'register_rest_route' )
		);
	}

	public function register_rest_route() {
		register_rest_route(
			'bros-octopus-free/v1',
			'/oauth/callback',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'callback' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function start() {
		if ( ! current_user_can( WizardController::CAPABILITY ) ) {
			wp_die(
				esc_html__(
					'Je hebt onvoldoende rechten om Octopus te verbinden.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		check_admin_referer(
			'bros_octopus_free_oauth_start',
			'bros_octopus_free_nonce'
		);

		/*
		 * OAuth hoort bij stap 2. De extra controle hieronder blijft alleen als veilige fallback wanneer een oude link de OAuth-start nog vanuit Welkom oproept.
		 */
		if ( 'welcome' === $this->state->current_step() ) {
			$this->state->mark_completed( 'welcome' );
			$this->state->set_current_step( 'octopus_connect' );
		}

		try {
			$state = bin2hex( random_bytes( 32 ) );
		} catch ( \Exception $e ) {
			$state = wp_generate_password( 64, false, false );
		}

		$record = array(
			'user_id'    => get_current_user_id(),
			'created_at' => time(),
		);

		$state_key = self::STATE_PREFIX . hash(
			'sha256',
			$state
		);

		set_transient(
			$state_key,
			$record,
			self::STATE_TTL
		);

		$this->state->set_meta(
			'octopus_oauth_redirect_uri',
			$this->oauth->redirect_uri()
		);

		$this->state->set_meta(
			'octopus_auth_method',
			'oauth_pending'
		);

		$this->logger->info(
			'Octopus OAuth authorization started via central B.R.O.S. handoff.',
			array(
				'redirect_uri_host' => wp_parse_url(
					$this->oauth->redirect_uri(),
					PHP_URL_HOST
				),
				'token_logged' => false,
			)
		);

		$central_start = $this->oauth->central_authorize_url( $state );

		if ( empty( $central_start['ok'] ) || empty( $central_start['authorize_url'] ) ) {
			delete_transient( $state_key );
			$this->state->set_meta( 'octopus_auth_method', '' );
			$this->state->set_meta( 'octopus_authenticated', false );
			$this->set_error(
				SupportCode::OAUTH_CONFIG_REQUIRED,
				__(
					'De B.R.O.S.-installatie kon niet veilig worden bevestigd voor de Octopus-verbinding. Probeer opnieuw of neem contact op met support als dit blijft gebeuren.',
					'bros-webshop-connector-for-octopus'
				)
			);
			$this->logger->warning(
				'Central B.R.O.S. OAuth start failed before browser redirect.',
				array(
					'status'       => isset( $central_start['status'] ) ? (int) $central_start['status'] : 0,
					'token_logged' => false,
				)
			);
			$this->redirect_to_wizard();
		}

		wp_redirect(
			esc_url_raw( (string) $central_start['authorize_url'] )
		);

		exit;
	}

	public function callback( \WP_REST_Request $request ) {
		$state_value = sanitize_text_field(
			(string) $request->get_param( 'state' )
		);

		if ( '' === $state_value ) {
			return $this->callback_failure(
				SupportCode::OAUTH_STATE_INVALID,
				__(
					'De veilige controle van de Octopus-verbinding ontbreekt of is niet meer geldig. Start de verbinding opnieuw vanuit WordPress.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		/*
		 * CENTRAL HANDOFF BRIDGE
		 *
		 * Een centrale bros1-state wordt eerst naar de centrale callback
		 * doorgestuurd. Die valideert de state en herstelt de oorspronkelijke
		 * lokale plugin-state voordat deze callback opnieuw wordt aangeroepen.
		 */
		if ( 0 === strpos( $state_value, 'bros1.' ) ) {
			$code = sanitize_text_field(
				(string) $request->get_param( 'code' )
			);

			$error = sanitize_text_field(
				(string) $request->get_param( 'error' )
			);

			$central_args = array(
				'state' => $state_value,
			);

			if ( '' !== $code ) {
				$central_args['code'] = $code;
			} elseif ( '' !== $error ) {
				$central_args['error'] = $error;
			}

			$central_callback_url = $this->oauth->central_callback_url( $central_args );

			$this->logger->info(
				'Central B.R.O.S. OAuth state received from Octopus; forwarding to central callback.',
				array(
					'has_code'     => '' !== $code,
					'has_error'    => '' !== $error,
					'token_logged' => false,
				)
			);

			return $this->rest_redirect(
				$central_callback_url
			);
		}

		/*
		 * Vanaf hier moet dit de oorspronkelijke lokale WordPress OAuth-state zijn.
		 */
		$state_key = self::STATE_PREFIX . hash(
			'sha256',
			$state_value
		);

		$state_data = get_transient(
			$state_key
		);

		/* Een lokale OAuth-state mag maar één keer gebruikt worden. */
		delete_transient(
			$state_key
		);

		if (
			! is_array( $state_data )
			|| empty( $state_data['user_id'] )
			|| empty( $state_data['created_at'] )
			|| (int) $state_data['created_at'] < time() - self::STATE_TTL
		) {
			return $this->callback_failure(
				SupportCode::OAUTH_STATE_INVALID,
				__(
					'De veilige controle van de Octopus-verbinding is verlopen of niet meer geldig. Start de verbinding opnieuw vanuit WordPress.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}


		/*
		 * De REST OAuth-callback is bewust publiek bereikbaar. WordPress cookie-
		 * authenticatie wordt op REST-verzoeken zonder REST-nonce niet als een
		 * ingelogde beheerder behandeld, ook wanneer dezelfde beheerder de flow in
		 * dezelfde browser startte. Een current_user-check hier zou daarom geldige
		 * OAuth-callbacks blokkeren.
		 *
		 * De binding gebeurt via de cryptografisch willekeurige lokale state die:
		 * - alleen na een capability + nonce gecontroleerde admin-start wordt gemaakt;
		 * - alleen server-side als SHA-256 transient-key wordt bewaard;
		 * - maximaal 10 minuten geldig is;
		 * - vóór verdere verwerking wordt verwijderd en dus one-time is;
		 * - samen met site + handoff server-to-server centraal wordt geclaimd.
		 *
		 * user_id blijft in het state-record als bewijs dat de flow vanuit een
		 * geauthenticeerde WordPress-beheeractie gestart werd, maar wordt hier niet
		 * opnieuw tegen de REST-current-user vergeleken.
		 */

		$error = sanitize_text_field(
			(string) $request->get_param( 'error' )
		);

		if ( '' !== $error ) {
			return $this->callback_failure(
				SupportCode::OAUTH_AUTHORIZATION_FAILED,
				__(
					'Octopus heeft de toestemming niet voltooid. Er zijn geen toegangstokens opgeslagen.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		$handoff = sanitize_text_field(
			(string) $request->get_param( 'bros_handoff' )
		);


		/*
		 * v0.5.19 FIX
		 * The normal clean-install path uses a one-time opaque handoff. The
		 * authorization code is exchanged centrally, so the customer plugin never
		 * needs the B.R.O.S. Software House ID. Tokens are claimed server-to-server
		 * and are never placed in the browser URL.
		 */
		if ( '' === $handoff ) {
			return $this->callback_failure(
				SupportCode::OAUTH_AUTHORIZATION_FAILED,
				__(
					'De centrale B.R.O.S.-Octopusverbinding stuurde geen geldige eenmalige overdracht terug. Start de verbinding opnieuw.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		$result = $this->oauth->claim_handoff(
			$handoff,
			$state_value,
			home_url( '/' )
		);

		if ( empty( $result['ok'] ) ) {
			return $this->callback_failure(
				SupportCode::OAUTH_TOKEN_EXCHANGE_FAILED,
				sprintf(
					/* translators: Placeholders are replaced with the IDs, labels, amounts, counts, dates or status values identified in this message. */
					__(
						'Octopus kon de veilige verbinding niet afronden (HTTP %d). Probeer opnieuw of gebruik de supportcode bij een blijvend probleem.',
						'bros-webshop-connector-for-octopus'
					),
					isset( $result['status'] )
						? (int) $result['status']
						: 0
				)
			);
		}

		if (
			! $this->tokens->save(
				$result['access_token'],
				$result['refresh_token'],
				$result['access_ttl'],
				$result['refresh_ttl']
			)
		) {
			return $this->callback_failure(
				SupportCode::OAUTH_TOKEN_STORAGE_FAILED,
				__(
					'De veilige Octopus-verbinding is gelukt, maar kon niet beveiligd worden opgeslagen. Probeer opnieuw of neem contact op met support.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		/*
		 * OAuth is stateless. Oude Basic-auth sessie- en dossierdata verwijderen.
		 */
		$this->ephemeral->clear_all();

		$this->ephemeral->put_auth_token(
			$result['access_token']
		);

		$dossiers = $this->connection->list_dossiers(
			$result['access_token']
		);

		if (
			empty( $dossiers['ok'] )
			|| empty( $dossiers['dossiers'] )
		) {
			$this->tokens->clear();
			$this->ephemeral->clear_all();

			return $this->callback_failure(
				SupportCode::DOSSIER_LIST_FAILED,
				__(
					'De verbinding met Octopus is gelukt, maar er werd geen bruikbare administratielijst teruggegeven.',
					'bros-webshop-connector-for-octopus'
				)
			);
		}

		$this->settings->set(
			'oauth_enabled',
			true
		);

		$this->state->set_meta(
			'octopus_authenticated',
			true
		);

		$this->state->set_meta(
			'octopus_auth_method',
			'oauth'
		);

		/*
		 * Octopus does not guarantee that the OAuth token response contains a
		 * recognizable account name. Store it only when returned; an empty value
		 * deliberately makes the customer UI say "Octopus-verbinding" instead of
		 * pretending that a specific account identity is known.
		 */
		$this->state->set_meta(
			'octopus_account_label',
			isset( $result['account_label'] ) ? sanitize_text_field( (string) $result['account_label'] ) : ''
		);

		$this->state->set_meta(
			'octopus_account_label_source',
			! empty( $result['account_label'] ) ? 'oauth' : ''
		);

		$this->state->set_meta(
			'octopus_dossiers',
			$dossiers['dossiers']
		);

		$this->state->set_meta(
			'octopus_authenticated_at',
			current_time( 'mysql', true )
		);

		$this->state->set_meta(
			'octopus_oauth_connected_at',
			current_time( 'mysql', true )
		);

		$this->state->set_meta(
			'octopus_connection_error',
			array()
		);

		/*
		 * A re-authentication can be launched from the current wizard step after
		 * automatic short-session recovery genuinely fails. Keep the step and the
		 * customer's choices, but remove the stale session error after OAuth succeeds.
		 */
		$installation_state = $this->state->get();
		$meta = isset( $installation_state['meta'] ) && is_array( $installation_state['meta'] ) ? $installation_state['meta'] : array();
		$config_error = isset( $meta['octopus_config_error'] ) && is_array( $meta['octopus_config_error'] ) ? $meta['octopus_config_error'] : array();
		$mapping_error = isset( $meta['octopus_mapping_error'] ) && is_array( $meta['octopus_mapping_error'] ) ? $meta['octopus_mapping_error'] : array();

		if ( isset( $config_error['code'] ) && SupportCode::DOSSIER_SESSION_EXPIRED === $config_error['code'] ) {
			$this->state->set_meta( 'octopus_config_error', array() );
		}
		if ( isset( $mapping_error['code'] ) && SupportCode::MAPPING_SESSION_EXPIRED === $mapping_error['code'] ) {
			$this->state->set_meta( 'octopus_mapping_error', array() );
		}

		$this->logger->info(
			'Octopus OAuth connection completed and dossier list retrieved.',
			array(
				'dossier_count'      => count( $dossiers['dossiers'] ),
				'token_logged'       => false,
				'credentials_stored' => false,
			)
		);

		return $this->rest_redirect(
			admin_url( 'admin.php?page=bros-octopus-free-settings' )
		);
	}

	private function callback_failure( $code, $message ) {
		$this->set_error(
			$code,
			$message
		);

		$this->state->set_meta(
			'octopus_authenticated',
			false
		);

		$this->state->set_meta(
			'octopus_auth_method',
			''
		);

		$this->logger->warning(
			'Octopus OAuth callback failed.',
			array(
				'support_code' => $code,
				'token_logged' => false,
			)
		);

		return $this->rest_redirect(
			admin_url( 'admin.php?page=bros-octopus-free-settings' )
		);
	}

	private function set_error( $code, $message ) {
		$this->state->set_meta(
			'octopus_connection_error',
			array(
				'code'    => sanitize_text_field( (string) $code ),
				'message' => sanitize_text_field( (string) $message ),
			)
		);
	}

	private function rest_redirect( $url ) {
		$response = new \WP_REST_Response(
			null,
			302
		);

		$response->header(
			'Location',
			esc_url_raw( $url )
		);

		$response->header(
			'Cache-Control',
			'no-store, no-cache, must-revalidate, max-age=0'
		);

		return $response;
	}

	private function redirect_to_wizard() {
		wp_safe_redirect(
			admin_url( 'admin.php?page=bros-octopus-free-settings' )
		);

		exit;
	}
}
