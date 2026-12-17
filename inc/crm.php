<?php
/**
 * Send website inquiries to the ProjectAire CRM pipeline.
 *
 * When the Project Inquiry form (WPForms, on the Request a Consultation page) is submitted,
 * its fields are matched by type and label and posted to the CRM inquiry endpoint. The general
 * Contact form is email-only, so vendors, job seekers and other messages stay out of the
 * pipeline. WPForms still sends its usual email, so a CRM outage never loses a lead; failures
 * are written to the PHP error log.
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
 * WPForms form IDs whose entries go to the CRM: the form named "Project Inquiry".
 * Until that form exists, the Contact page form (317) keeps feeding the CRM.
 *
 * @return int[]
 */
function suburbancm_crm_form_ids() {
	$forms = post_type_exists( 'wpforms' ) ? get_posts(
		[
			'post_type'      => 'wpforms',
			'title'          => 'Project Inquiry',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		]
	) : [];
	return array_map( 'intval', (array) apply_filters( 'suburbancm_crm_form_ids', $forms ?: [ 317 ] ) );
}

/**
 * Where "Request a consultation" buttons go: the page with the Project Inquiry form,
 * or the Contact page until that page is published.
 *
 * @return string
 */
function suburbancm_consult_url() {
	$page = get_page_by_path( 'request-a-consultation' );
	$url  = $page && 'publish' === $page->post_status ? get_permalink( $page ) : home_url( '/contact/' );
	return (string) apply_filters( 'suburbancm_consult_url', $url );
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

	register_setting(
		'general',
		'suburbancm_form_bcc',
		[
			'type'              => 'string',
			'description'       => __( 'Addresses blind-copied on Project Inquiry form emails.', 'suburbancm' ),
			'sanitize_callback' => static function ( $value ) {
				return implode( ', ', array_filter( array_map( 'sanitize_email', explode( ',', (string) $value ) ) ) );
			},
			'show_in_rest'      => true,
			'default'           => '',
		]
	);

	// The field itself is admin-only: add_settings_field() doesn't exist on REST requests.
	if ( ! function_exists( 'add_settings_field' ) ) {
		return;
	}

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
					: esc_html__( 'Project Inquiry form submissions are posted here (ProjectAire › CRM › inquiry link). Leave blank to turn off.', 'suburbancm' )
			);

			$blocked = (array) get_option( 'suburbancm_crm_blocked', [] );
			if ( $blocked ) {
				echo '<details style="margin-top:8px"><summary>' . esc_html( sprintf( /* translators: %d: count */ _n( '%d recent submission kept out of the CRM as likely spam', '%d recent submissions kept out of the CRM as likely spam', count( $blocked ), 'suburbancm' ), count( $blocked ) ) ) . '</summary><ul style="margin:8px 0 0 1em;list-style:disc">';
				foreach ( $blocked as $row ) {
					printf(
						'<li><strong>%s</strong> · %s &lt;%s&gt; · <em>%s</em><br><span class="description">%s</span></li>',
						esc_html( wp_date( 'M j, g:ia', (int) $row['time'] ) ),
						esc_html( $row['name'] ),
						esc_html( $row['email'] ),
						esc_html( implode( ', ', (array) $row['reasons'] ) ),
						esc_html( $row['message'] )
					);
				}
				echo '</ul><p class="description">' . esc_html__( 'These still arrived by the normal form email.', 'suburbancm' ) . '</p></details>';
			}
		},
		'general'
	);

	add_settings_field(
		'suburbancm_form_bcc',
		__( 'Form email BCC', 'suburbancm' ),
		static function () {
			printf(
				'<input name="suburbancm_form_bcc" type="text" id="suburbancm_form_bcc" value="%s" class="regular-text"><p class="description">%s</p>',
				esc_attr( get_option( 'suburbancm_form_bcc', '' ) ),
				esc_html__( 'Blind-copied on Project Inquiry form emails. Separate addresses with commas. Who the emails go to is set on each form in WPForms.', 'suburbancm' )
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
 * Why a submission looks like spam. Empty when it looks like a real lead.
 *
 * Each sign adds points; 3 or more is spam. One weak sign (a single link, a short note)
 * never blocks a lead on its own.
 *
 * @param array  $payload CRM payload (name, email, message, ...).
 * @param string $ip      Submitter IP, for repeat-submission checks. '' to skip them.
 * @return string[]
 */
function suburbancm_crm_spam_reasons( array $payload, $ip = '' ) {
	$name    = (string) ( $payload['name'] ?? '' );
	$email   = strtolower( (string) ( $payload['email'] ?? '' ) );
	$message = (string) ( $payload['message'] ?? '' );
	$all     = implode( ' ', array_map( 'strval', $payload ) );
	$score   = 0;
	$reasons = [];
	$flag    = static function ( $points, $reason ) use ( &$score, &$reasons ) {
		$score    += $points;
		$reasons[] = $reason;
	};

	// Links: one can be legit (a plan room, a listing), several rarely are.
	$links = preg_match_all( '~https?://|www\.|\[url|<a\s~i', $all );
	if ( $links >= 3 ) {
		$flag( 3, "{$links} links" );
	} elseif ( $links ) {
		$flag( 2, 'link in message' );
	}

	// Sales pitches and the usual junk.
	$pitch = '~\b(seo|backlinks?|search engine|rank(ing)? (your|on)|first page of google|web ?design|website (design|redesign|traffic)|'
		. 'digital marketing|lead generation|guest post|domain authority|crypto|bitcoin|forex|casino|viagra|cialis|loan offer|'
		. 'business (funding|loan)|working capital|merchant cash|virtual assistant|outsourc\w*|appointment setting|'
		. 'unsubscribe|opt[- ]?out|reply (stop|no)|whatsapp|telegram|ai (chatbot|agent)|explainer video)\b~i';
	if ( preg_match( $pitch, $all, $m ) ) {
		$flag( 3, 'pitch: "' . strtolower( $m[0] ) . '"' );
	}

	// Mostly non-Latin text (Cyrillic, CJK, etc.) on an Idaho contractor's form.
	$letters = preg_match_all( '/\p{L}/u', $all );
	$latin   = preg_match_all( '/\p{Latin}/u', $all );
	if ( $letters >= 10 && $latin / $letters < 0.6 ) {
		$flag( 3, 'mostly non-Latin text' );
	}

	// Bot-style names: links or digits, or random strings like "fJkqLwPzTx".
	if ( preg_match( '~https?://|www\.|\d{3,}~i', $name ) ) {
		$flag( 3, 'link or number in name' );
	}
	foreach ( preg_split( '/\s+/', $name ) as $word ) {
		$case_flips = preg_match_all( '/(?<=\p{Ll})\p{Lu}/u', $word );
		if ( mb_strlen( $word ) >= 6 && ( $case_flips >= 2 || ( preg_match( '/^[a-z]+$/i', $word ) && ! preg_match( '/[aeiouy]/i', $word ) ) ) ) {
			$flag( 2, 'random-looking name' );
			break;
		}
	}
	if ( preg_match( '/^[\p{L}\d]{12,}$/u', trim( $message ) ) ) {
		$flag( 2, 'random-looking message' );
	}

	// Throwaway inboxes.
	$domain     = substr( strrchr( $email, '@' ) ?: '', 1 );
	$disposable = [ 'mailinator.com', 'guerrillamail.com', 'sharklasers.com', '10minutemail.com', 'temp-mail.org', 'tempmail.com', 'yopmail.com', 'trashmail.com', 'getnada.com', 'dispostable.com', 'maildrop.cc', 'mohmal.com', 'emailondeck.com', 'throwawaymail.com' ];
	if ( $domain && in_array( $domain, (array) apply_filters( 'suburbancm_crm_disposable_domains', $disposable ), true ) ) {
		$flag( 3, "disposable email ({$domain})" );
	}

	// Nothing to go on: no message and no phone.
	if ( strlen( trim( $message ) ) < 10 && empty( $payload['phone'] ) ) {
		$flag( 1, 'no real message' );
	}

	// Repeats: same email in the last 10 minutes, or 4+ from one IP in an hour.
	if ( $email ) {
		$key = 'scm_crm_e_' . md5( $email );
		if ( get_transient( $key ) ) {
			$flag( 3, 'repeat submission' );
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
	}
	if ( $ip ) {
		$key   = 'scm_crm_ip_' . md5( $ip );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, HOUR_IN_SECONDS );
		if ( $count > 3 ) {
			$flag( 3, "{$count} submissions from one IP this hour" );
		}
	}

	$reasons = $score >= 3 ? $reasons : [];
	return (array) apply_filters( 'suburbancm_crm_spam_reasons', $reasons, $payload, $score );
}

/**
 * Keep the last 25 blocked submissions (shown under Settings › General › CRM inquiry URL).
 *
 * @param array    $payload CRM payload.
 * @param string[] $reasons Why it was blocked.
 */
function suburbancm_crm_log_blocked( array $payload, array $reasons ) {
	$log = (array) get_option( 'suburbancm_crm_blocked', [] );
	array_unshift(
		$log,
		[
			'time'    => time(),
			'name'    => mb_substr( (string) ( $payload['name'] ?? '' ), 0, 60 ),
			'email'   => mb_substr( (string) ( $payload['email'] ?? '' ), 0, 80 ),
			'message' => mb_substr( (string) ( $payload['message'] ?? '' ), 0, 140 ),
			'reasons' => $reasons,
		]
	);
	update_option( 'suburbancm_crm_blocked', array_slice( $log, 0, 25 ), false );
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

	// Likely spam still arrives by the normal WPForms email; it just stays out of the pipeline.
	$ip      = function_exists( 'wpforms_get_ip' ) ? wpforms_get_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$reasons = suburbancm_crm_spam_reasons( $payload, (string) $ip );
	if ( $reasons ) {
		suburbancm_crm_log_blocked( $payload, $reasons );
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

/**
 * Blind-copy the addresses in Settings › General › "Form email BCC" on Project Inquiry
 * form emails. WPForms has no BCC setting, so the header is added to the mail it sends
 * while that form is being processed.
 *
 * @param array $fields    Processed fields.
 * @param array $entry     Raw entry.
 * @param array $form_data Form settings.
 */
function suburbancm_form_bcc_start( $fields, $entry, $form_data ) {
	$forms = (array) apply_filters( 'suburbancm_form_bcc_form_ids', suburbancm_crm_form_ids() );
	if ( get_option( 'suburbancm_form_bcc', '' ) && in_array( (int) ( $form_data['id'] ?? 0 ), array_map( 'intval', $forms ), true ) ) {
		add_filter( 'wp_mail', 'suburbancm_form_bcc_header' );
	}
}
add_action( 'wpforms_process', 'suburbancm_form_bcc_start', 10, 3 );

/**
 * Add the Bcc header to an outgoing email.
 *
 * @param array $mail wp_mail() arguments.
 * @return array
 */
function suburbancm_form_bcc_header( $mail ) {
	$bcc = 'Bcc: ' . get_option( 'suburbancm_form_bcc', '' );
	if ( is_array( $mail['headers'] ?? '' ) ) {
		$mail['headers'][] = $bcc;
	} else {
		$mail['headers'] = trim( (string) ( $mail['headers'] ?? '' ) . "\r\n" . $bcc );
	}
	return $mail;
}

add_action(
	'wpforms_process_complete',
	static function () {
		remove_filter( 'wp_mail', 'suburbancm_form_bcc_header' );
	},
	99
);
