<?php
/**
 * Status checker for Spotfix connection.
 */
class Spotfix_Status_Checker {

	/**
	 * Check if Spotfix is online by validating the code.
	 *
	 * @param string $code Widget code.
	 * @param bool   $check_home_page Whether the widget should already appear on the public homepage.
	 */
	public static function check_status( $code, $check_home_page = true ) {
		if ( empty( $code ) ) {
			return array(
				'status' => 'offline',
				'error' => 'Spotfix code is not configured.'
			);
		}

		// Extract query
        $spotfix_script_query = self::extractSanitizedQuery($code, ['projectToken', 'projectId', 'accountId']);

		if ( empty( $spotfix_script_query )  ) {
			return array(
				'status' => 'offline',
				'error' => 'Invalid Spotfix code. Missing or invalid required parameters (projectToken, projectId, or accountId).'
			);
		}

		// Try to validate by checking if the script URL is accessible
		$script_url = sprintf( 'https://spotfix.doboard.com/doboard-widget-bundle.min.js?%s', http_build_query($spotfix_script_query));
		$response = wp_remote_get( $script_url, array(
			'timeout' => 5,
			'sslverify' => true
		) );

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'offline',
				'error' => __( 'Cannot connect to doboard.com: ', 'spotfix-content-review' ) . esc_html( $response->get_error_message() )
			);
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( $response_code !== 200 ) {
			return array(
				'status' => 'offline',
				'error' => __( 'Spotfix service returned error code: ', 'spotfix-content-review' ) . esc_html( $response_code )
			);
		}

		if ( $check_home_page && self::is_script_missing_from_home_page( $script_url ) ) {
			return array(
				'status' => 'offline',
				'error' => __( 'Spotfix script not found on home page.', 'spotfix-content-review' )
			);
		}

		// Additional validation: try to verify project/account exists
		// This is a simplified check - in production you might want to call an API endpoint
		return array(
			'status' => 'online',
			'error' => ''
		);
	}

	/**
	 * Report a missing script only after retrieving the homepage successfully.
	 */
	private static function is_script_missing_from_home_page( $script_url ) {
		$response = wp_remote_get( home_url( '/' ), array(
			'timeout'     => 30,
			'redirection' => 5,
			'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
			'sslverify'   => false,
		) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$html = wp_remote_retrieve_body( $response );
		return is_string( $html ) && false === strpos( html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ), $script_url );
	}

    /**
     * Extract and sanitize query from provided code. Apply esc_js for every required param.
     * @param string $code Code string
     * @param array $required_params Required parameters array
     * @return array Extracted query array or empty array on errors
     */
    public static function extractSanitizedQuery($code, $required_params = array()) {
        if (empty($required_params)) {
            return array();
        }

        if (!preg_match('/apbctScript\.src\s*=\s*["\'](https:\/\/spotfix\.doboard\.com\/[^"\']+)["\']/', $code, $matches)) {
            return array();
        }

        $query_string = wp_parse_url($matches[1], PHP_URL_QUERY);
        if (!$query_string) {
            return array();
        }

        parse_str($query_string, $params);

        foreach ($required_params as $key) {
            if (empty($params[$key])) {
                return array();
            }
            $params[$key] = esc_js($params[$key]);
        }

        return $params;
    }
}

