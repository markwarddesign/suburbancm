<?php
/**
 * Send website inquiries to the ProjectAire CRM pipeline.
 *
 * When the contact form (WPForms) is submitted, its fields are matched by type and label
 * and posted to the CRM inquiry endpoint. WPForms still sends its usual email, so a CRM
 * outage never loses a lead; failures are written to the PHP error log.
 *
 * The endpoint URL holds a write key, and this repo is public, so it lives in the database:
 * Settings › General › "CRM inquiry URL" (or the SUBURBANCM_CRM_INQUIRY_URL constant).
 *
 * @package suburbancm
 */

/**
 * The CRM inquiry endpoint, or '' when not set up.
 *
 * @return string
 */
function suburbancm_crm_url() {
	$url = defined( 'SUBURBANCM_CRM_INQUIRY_URL' ) ? SUBURBANCM_CRM_INQUIRY_URL : get_option( 'suburbancm_crm_inquiry_url', '' );
	return (string) apply_filters( 'suburbancm_crm_inquiry_url', $url );
}

/**
 * WPForms form IDs whose entries go to the CRM. 317 is the Contact page form.
 *
 * @return int[]
 */
function suburbancm_crm_form_ids() {
	return array_map( 'intval', (array) apply_filters( 'suburbancm_crm_form_ids', [ 317 ] ) );
}

/**
 * Settings › General field for the endpoint (also writable via /wp-json/wp/v2/settings).
 */
function suburbancm_crm_register_setting() {
	register_setting(
		'general',
		'suburbancm_crm_inquiry_url',
		[
			'type'              => 'string',
			'description'       => __( 'ProjectAire CRM inquiry URL for website form submissions.', 'suburbancm' ),
			'sanitize_callback' => 'esc_url_raw',
			'show_in_rest'      => true,
			'default'           => '',
		]
	);

	add_settings_field(
		'suburbancm_crm_inquiry_url',
		__( 'CRM inquiry URL', 'suburbancm' ),
		static function () {
			$constant = defined( 'SUBURBANCM_CRM_INQUIRY_URL' );
			printf(
				'<input name="suburbancm_crm_inquiry_url" type="url" id="suburbancm_crm_inquiry_url" value="%s" class="large-text code"%s><p class="description">%s</p>',
				esc_attr( get_option( 'suburbancm_crm_inquiry_url', '' ) ),
				$constant ? ' disabled' : '',
				$constant
					? esc_html__( 'Set in wp-config.php (SUBURBANCM_CRM_INQUIRY_URL).', 'suburbancm' )
					: esc_html__( 'Contact form submissions are posted here (ProjectAire › CRM › inquiry link). Leave blank to turn off.', 'suburbancm' )
			);
		},
		'general'
	);
}
add_action( 'admin_init', 'suburbancm_crm_register_setting' );
add_action( 'rest_api_init', 'suburbancm_crm_register_setting' );

/**
 * Turn WPForms fields into the CRM inquiry payload.
 *
 * Matches by field type first, then by label keywords, so fields added to the form later
 * (phone, company, city, project type) start flowing without code changes.
 *
 * @param array $fields Processed WPForms fields.
 * @return array
 */
function suburbancm_crm_payload( array $fields ) {
	$payload = [];
	$set     = static function ( $key, $value ) use ( &$payload ) {
		$value = trim( wp_strip_all_tags( (string) $value ) );
		if ( '' !== $value && empty( $payload[ $key ] ) ) {
			$payload[ $key ] = $value;
		}
	};

	$by_label = [
		'phone'   => '/phone|mobile|cell/',
		'company' => '/company|business|organi[sz]ation|employer/',
		'city'    => '/city|town|location|where/',
		'what'    => '/what|project type|type of|building|looking to build|service/',
		'message' => '/message|comment|details|tell us|question/',
		'email'   => '/e-?mail/',
		'name'    => '/name/',
	];

	foreach ( $fields as $field ) {
		$type  = $field['type'] ?? '';
		$label = strtolower( (string) ( $field['name'] ?? '' ) );
		$value = $field['value'] ?? '';

		if ( '' === trim( (string) $value ) ) {
			continue;
		}

		switch ( $type ) {
			case 'name':
				$set( 'name', $value );
				continue 2;
			case 'email':
				$set( 'email', $value );
				continue 2;
			case 'phone':
				$set( 'phone', $value );
				continue 2;
			case 'address':
				$set( 'city', $field['city'] ?? '' );
				continue 2;
		}

		foreach ( $by_label as $key => $pattern ) {
			if ( preg_match( $pattern, $label ) ) {
				$set( $key, $value );
				continue 2;
			}
		}

		// Anything else unmatched: a lone textarea is the message.
		if ( 'textarea' === $type ) {
			$set( 'message', $value );
		}
	}

	return $payload;
}

/**
 * Post a finished WPForms submission to the CRM.
 *
 * @param array $fields    Processed fields.
 * @param array $entry     Raw entry.
 * @param array $form_data Form settings.
 */
function suburbancm_crm_send_inquiry( $fields, $entry, $form_data ) {
	$url = suburbancm_crm_url();
	if ( ! $url || ! in_array( (int) ( $form_data['id'] ?? 0 ), suburbancm_crm_form_ids(), true ) ) {
		return;
	}

	$payload = apply_filters( 'suburbancm_crm_payload', suburbancm_crm_payload( (array) $fields ), $fields, $form_data );
	if ( empty( $payload['email'] ) && empty( $payload['phone'] ) ) {
		return;
	}

	$response = wp_remote_post(
		$url,
		[
			'timeout' => 8,
			'headers' => [
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			],
			'body'    => wp_json_encode( $payload ),
		]
	);

	$code = wp_remote_retrieve_response_code( $response );
	if ( is_wp_error( $response ) || $code < 200 || $code >= 300 ) {
		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			sprintf(
				'[suburbancm] CRM inquiry failed for form %d (%s): %s',
				(int) $form_data['id'],
				$payload['email'] ?? $payload['phone'],
				is_wp_error( $response ) ? $response->get_error_message() : $code . ' ' . wp_remote_retrieve_body( $response )
			)
		);
	}
}
add_action( 'wpforms_process_complete', 'suburbancm_crm_send_inquiry', 10, 3 );
