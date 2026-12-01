<?php
/**
 * API class for the doBoard setup wizard.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spotfix_API {
	const CLEANTALK_API_URL = 'https://api.cleantalk.org/';
	const DOBOARD_API_URL   = 'https://api.doboard.com/';
	const OPTION_NAME      = 'spotfix_api_data';

	/**
	 * Load wizard state, including options stored by earlier versions.
	 */
	public static function get_api_data() {
		return wp_parse_args( get_option( self::OPTION_NAME, array() ), array(
			'email'              => '',
			'user_token'         => '',
			'session_id'         => '',
			'session_account_id' => 0,
			'account_id'         => 0,
			'project_id'         => 0,
			'project_token'      => '',
			'registration_key'   => '',
			'organization_name'  => '',
		) );
	}

	/**
	 * Configure one doBoard organization and project for this site.
	 *
	 * @param string $password The password, when signing in to an existing account.
	 * @return true|WP_Error
	 */
	public static function setup( $password ) {
		global $wpdb;

		// Serialize setup across administrators and tabs, including after a browser timeout.
		$lock_name = 'spotfix_setup_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 40 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) ) {
			return new WP_Error( 'setup_busy', __( 'Setup is already in progress. Please try again in a moment.', 'spotfix-content-review' ) );
		}

		try {
			return self::provision( $password );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Run the wizard, preserving progress of a partially completed request.
	 */
	private static function provision( $password ) {
		if ( ! empty( get_option( 'spotfix_settings', array() )['code'] ) ) {
			return true;
		}

		$email = get_option( 'admin_email' );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'missing_email', __( 'Set a valid administration email in WordPress before running setup.', 'spotfix-content-review' ) );
		}

		$data = self::get_api_data();
		if ( 0 !== strcasecmp( $email, $data['email'] ) ) {
			$data = array( 'email' => $email );
		}
		if ( empty( $data['registration_key'] ) ) {
			$data['registration_key']   = wp_generate_uuid4();
			$data['organization_name'] = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: get_bloginfo( 'name' );
			$data['session_id']        = '';
			// The old wizard saved the first membership as account_id before creating an organization.
			if ( empty( $data['project_id'] ) ) {
				$data['account_id'] = 0;
			}
		}

		if ( empty( $data['session_id'] ) ) {
			$login = self::register_or_sign_in( $data, $email, $password );
			if ( is_wp_error( $login ) ) {
				return $login;
			}
			if ( empty( $login['session_id'] ) ) {
				return new WP_Error( 'missing_session', __( 'doBoard did not open a session. Please try again.', 'spotfix-content-review' ) );
			}

			$data['session_id']         = $login['session_id'];
			$data['session_account_id'] = (int) ( $login['accounts'][0]['account_id'] ?? 0 );
			if ( ! update_option( self::OPTION_NAME, $data, false ) ) {
				return new WP_Error( 'save_failed', __( 'Could not save your Spotfix setup progress. Please try again.', 'spotfix-content-review' ) );
			}
		}

		$result = self::configure( $data );
		if ( is_wp_error( $result ) && 'doboard_unauthorized' === $result->get_error_code() ) {
			$data['session_id'] = '';
			update_option( self::OPTION_NAME, $data, false );
			return new WP_Error( 'session_expired', __( 'The doBoard session expired. Please try setup again.', 'spotfix-content-review' ) );
		}

		return $result;
	}

	private static function register_or_sign_in( &$data, $email, $password ) {
		if ( '' !== $password ) {
			$login = self::request( 'user_authorize', array( 'email' => $email, 'password' => $password ) );
			return is_wp_error( $login ) && 'doboard_unauthorized' === $login->get_error_code()
				? new WP_Error( 'sign_in_failed', __( 'Check your CleanTalk or doBoard password and try again.', 'spotfix-content-review' ) )
				: $login;
		}

		if ( empty( $data['user_token'] ) ) {
			$result = self::request( '', array(
				'method_name'  => 'get_api_key',
				'email'        => $email,
				'product_name' => 'doboard',
				'lead_source'  => 'sfpl_wizard_auto',
			), self::CLEANTALK_API_URL );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! empty( $result['account_exists'] ) ) {
				return self::sign_in_required();
			}
			if ( empty( $result['user_token'] ) ) {
				return new WP_Error( 'missing_user_token', __( 'CleanTalk did not return a registration token. Please try again.', 'spotfix-content-review' ) );
			}

			// Save the token before authorization so a retry can continue after registration.
			$data['user_token'] = $result['user_token'];
			if ( ! update_option( self::OPTION_NAME, $data, false ) ) {
				return new WP_Error( 'save_failed', __( 'Could not save your Spotfix setup progress. Please try again.', 'spotfix-content-review' ) );
			}
		}

		$login = self::request( 'user_authorize', array( 'user_token' => $data['user_token'] ) );
		return is_wp_error( $login ) && 'doboard_unauthorized' === $login->get_error_code()
			? self::sign_in_required()
			: $login;
	}

	private static function sign_in_required() {
		return new WP_Error( 'sign_in_required', __( 'Sign in to your existing CleanTalk or doBoard account to continue.', 'spotfix-content-review' ) );
	}

	private static function configure( &$data ) {
		$session = array( 'session_id' => $data['session_id'] );
		if ( empty( $data['account_id'] ) ) {
			$account = self::request( 'account_add', array_merge( $session, array(
				'account_id'           => $data['session_account_id'],
				'org_name'             => $data['organization_name'],
				'registration_version' => 2,
				'idempotency_key'      => $data['registration_key'],
			) ) );
			if ( is_wp_error( $account ) && 'organization_incomplete' === $account->get_error_code() ) {
				$account_id = $account->get_error_data();
				$account = self::request( 'account_update', array_merge( $session, array(
					'account_id' => $account_id,
					'org_name'   => $data['organization_name'],
				) ) );
				if ( ! is_wp_error( $account ) ) {
					$account['account_id'] = $account_id;
				}
			}
			if ( is_wp_error( $account ) ) {
				return $account;
			}
			if ( (int) ( $account['account_id'] ?? 0 ) <= 0 ) {
				return new WP_Error( 'missing_account', __( 'doBoard did not return the new organization ID.', 'spotfix-content-review' ) );
			}
			$data['account_id'] = (int) $account['account_id'];
			update_option( self::OPTION_NAME, $data, false );
		}

		$project = self::get_or_create_project( $data, $session );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$data['project_token'] = $project['project_token'];
		$settings = get_option( 'spotfix_settings', array() );
		if ( empty( $settings['code'] ) ) {
			$settings['code'] = self::build_snippet( $data );
			if ( ! update_option( 'spotfix_settings', $settings ) ) {
				return new WP_Error( 'save_failed', __( 'Could not save your Spotfix widget code. Please try again.', 'spotfix-content-review' ) );
			}
		}

		$data['session_id'] = '';
		$data['user_token'] = '';
		update_option( self::OPTION_NAME, $data, false );
		return true;
	}

	private static function get_or_create_project( &$data, $session ) {
		$account_path = (int) $data['account_id'] . '/';
		$name         = 'Spotfix ' . $data['organization_name'];
		$params       = $session;
		if ( empty( $data['project_id'] ) ) {
			$params['name'] = $name;
		} else {
			$params['project_id'] = $data['project_id'];
		}

		$found = self::request( $account_path . 'project_get', $params );
		if ( is_wp_error( $found ) ) {
			return $found;
		}

		// Look for a project left by a previous request whose response may have timed out.
		foreach ( $found['projects'] ?? array() as $project ) {
			$project_id = (int) ( $project['project_id'] ?? 0 );
			$matches    = empty( $data['project_id'] ) ? $name === ( $project['name'] ?? '' ) : (int) $data['project_id'] === $project_id;
			if ( $matches && $project_id > 0 ) {
				$data['project_id'] = $project_id;
				return self::check_project_token( $project );
			}
		}

		$project = self::request( $account_path . 'project_add', array_merge( $session, array(
			'name'         => $name,
			'project_type' => 'PUBLIC',
		) ) );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		if ( empty( $project['project_id'] ) ) {
			return new WP_Error( 'missing_project', __( 'doBoard did not return the new project ID.', 'spotfix-content-review' ) );
		}

		$data['project_id'] = (int) $project['project_id'];
		update_option( self::OPTION_NAME, $data, false );
		$found = self::request( $account_path . 'project_get', array_merge( $session, array( 'project_id' => $data['project_id'] ) ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$project = $found['projects'][0] ?? array();
		return self::check_project_token( (int) ( $project['project_id'] ?? 0 ) === $data['project_id'] ? $project : array() );
	}

	private static function check_project_token( $project ) {
		return empty( $project['project_token'] )
			? new WP_Error( 'missing_project_token', __( 'doBoard did not return a widget token for the project. Please try again.', 'spotfix-content-review' ) )
			: $project;
	}

	private static function request( $endpoint, $body, $base_url = self::DOBOARD_API_URL ) {
		$response = wp_remote_post( $base_url . $endpoint, array(
			'timeout'     => 30,
			'redirection' => 0,
			'body'        => $body,
		) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$json    = json_decode( wp_remote_retrieve_body( $response ), true );
		$data    = $json['data'] ?? array();
		$error   = (int) ( $json['error_no'] ?? 0 );
		$message = $json['error_message'] ?? $json['error'] ?? $data['operation_message'] ?? '';
		if ( 'account_add' === $endpoint && 1405 === $error ) {
			return new WP_Error( 'organization_busy', __( 'doBoard is still creating the organization. Please try again in a moment.', 'spotfix-content-review' ) );
		}
		if ( $status === 401 || $error === 401 ) {
			return new WP_Error( 'doboard_unauthorized', __( 'doBoard did not accept the session.', 'spotfix-content-review' ) );
		}
		if ( 'account_add' === $endpoint && 'FAILED' === ( $data['operation_status'] ?? '' ) && 'Organization setup is incomplete' === ( $data['operation_message'] ?? '' ) && (int) ( $data['account_id'] ?? 0 ) > 0 ) {
			return new WP_Error( 'organization_incomplete', $data['operation_message'], (int) $data['account_id'] );
		}
		if ( ! is_array( $data ) || ! is_array( $json ) || $status < 200 || $status >= 300 || $error || ! empty( $json['error'] ) || ! empty( $json['error_message'] ) || 'FAILED' === ( $data['operation_status'] ?? '' ) ) {
			return new WP_Error( 'doboard_error', is_string( $message ) && '' !== $message ? $message : __( 'doBoard could not complete the request. Please try again.', 'spotfix-content-review' ) );
		}

		return $data;
	}

	private static function build_snippet( $data ) {
		$query = http_build_query( array(
			'projectToken' => $data['project_token'],
			'projectId'    => (int) $data['project_id'],
			'accountId'    => (int) $data['account_id'],
		), '', '&', PHP_QUERY_RFC3986 );

		return "(function () {\n"
			. "    window.SpotfixWidgetConfig = {verticalPosition: '0'};\n"
			. "    let apbctScript = document.createElement('script');\n"
			. "    apbctScript.type = 'text/javascript';\n"
			. "    apbctScript.async = 'true';\n"
			. "    apbctScript.src = 'https://spotfix.doboard.com/doboard-widget-bundle.min.js?" . $query . "';\n"
			. "    let firstScriptNode = document.getElementsByTagName('script')[0];\n"
			. "    firstScriptNode.parentNode.insertBefore(apbctScript, firstScriptNode);\n"
			. "})();";
	}
}
