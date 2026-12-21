<?php
/******************
COMMON FUNCTIONS
 ******************/
/**
 * Log errors to debug file
 *
 * @since 1.0
 * @param mixed $message String or array to be written to log file
 * @return void
 */
function sunshine_log( $message = '', $pre = '' ) {
	if ( WP_DEBUG === true ) {
		if ( $pre ) {
			error_log( sunshine_mask_emails( $pre ) );
		}
		if ( empty( $message ) ) {
			$message = 'EMPTY';
		}
		if ( is_array( $message ) || is_object( $message ) ) {
			error_log( sunshine_mask_emails( print_r( $message, true ) ) );
		} else {
			error_log( sunshine_mask_emails( $message ) );
		}
	}
}

/**
 * Hide most of an email address, keeping a few letters as a hint of whose it is.
 *
 * Keeps the first letter before the @ (and the last one when there are 5 or more), the
 * first letter of the domain and the ending: derek@wpsunshine.com becomes
 * d***k@w***.com and bob@x.io becomes b***@x***.io. Always three stars, so the length is
 * hidden too. A web-encoded address (derek%40wpsunshine.com) is handled the same way.
 *
 * @param string $email Email address.
 * @return string
 */
function sunshine_mask_email( $email ) {
	$parts = preg_split( '/@|%40/i', $email );
	if ( count( $parts ) < 2 ) {
		return $email;
	}
	$domain = array_pop( $parts );
	$local  = implode( '@', $parts );

	$masked_local = mb_substr( $local, 0, 1 ) . '***' . ( mb_strlen( $local ) >= 5 ? mb_substr( $local, -1 ) : '' );

	$labels        = explode( '.', $domain );
	$ending        = count( $labels ) > 1 ? '.' . end( $labels ) : '';
	$masked_domain = mb_substr( $domain, 0, 1 ) . '***' . $ending;

	return $masked_local . '@' . $masked_domain;
}

/**
 * Hide every email address in a piece of text with sunshine_mask_email().
 *
 * Used on every log entry right before it is written, so customer emails never sit in a
 * log file in full. Retina file names like photo@2x.jpg are left alone.
 *
 * @param string $text Text that may hold email addresses.
 * @return string
 */
function sunshine_mask_emails( $text ) {
	if ( ! is_string( $text ) || ( false === strpos( $text, '@' ) && false === stripos( $text, '%40' ) ) ) {
		return $text;
	}
	$mask = function ( $found ) {
		return sunshine_mask_email( $found[0] );
	};

	// Before an @, the name allows every character WordPress's is_email() does. Before a
	// web-encoded %40, those characters would be encoded too, so a smaller set keeps the
	// rest of the link (like ?email=) readable.
	$pattern = '/(?:[{L}{N}!#$%&\'*+\/=?^_`{|}~.\-]+@|[{L}{N}._%+\-]+%40)(?!\d+x\.)[{L}{N}\-]+(?:\.[{L}{N}\-]+)*\.[{L}]{2,}/i';

	// Letters in any language first. That fails on text that isn't valid UTF-8, such as a
	// dump of binary data, so it falls back to plain English letters.
	$masked = preg_replace_callback( str_replace( array( '{L}', '{N}' ), array( '\p{L}', '\p{N}' ), $pattern ) . 'u', $mask, $text );
	if ( null === $masked ) {
		$masked = preg_replace_callback( str_replace( array( '{L}', '{N}' ), array( 'A-Za-z', '0-9' ), $pattern ), $mask, $text );
	}
	return $masked;
}

/**
 * Display variables nicely formatted
 *
 * @since 1.0
 * @param mixed $var String or array
 * @return void
 */
function sunshine_dump_var( $var, $echo = true ) {
	// Escape the dump before it is shown.
	$content = '<pre>' . esc_html( print_r( $var, true ) ) . '</pre>';
	if ( $echo ) {
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	} else {
		return $content;
	}
}

/******************************
	SUNSHINE PAGES
 ******************************/
function is_sunshine_page( $page ) {
	global $post;

	$is_page = false;

	if ( ! empty( $post ) && ! empty( $page ) && SPC()->get_page( $page ) == $post->ID ) {
		$is_page = true;
		if ( $page === 'checkout' && isset( $_GET['order_key'] ) ) {
			// Special situation for checkout as the receipt page is technically still checkout page but with endpoint.
			$is_page = false;
		}
	}

	return apply_filters( 'is_sunshine_page', $is_page, $page, $post );

}

function is_sunshine( $from = '' ) {
	global $post;
	$return = '';

	if ( empty( $post ) ) {
		return false;
	}

	if ( defined( 'IS_SUNSHINE' ) ) {
		return IS_SUNSHINE;
	}

	if ( ( $GLOBALS['pagenow'] === 'wp-login.php' && isset( $_GET['sunshine-photo-cart'] ) && $_GET['sunshine-photo-cart'] == 1 ) || ( isset( $_POST['sunshine-photo-cart'] ) && $_POST['sunshine-photo-cart'] == 1 ) ) {
		$return = 'sunshine-photo-cart';
	}

	if ( SPC()->get_page( $post->ID ) ) {
		$return = 'SUNSHINE-PAGE';
	}
	if ( get_post_type( $post ) == 'sunshine-gallery' ) {
		$return = 'SUNSHINE-GALLERY';
	}
	if ( is_post_type_archive( 'sunshine-gallery' ) ) {
		$return = 'SUNSHINE-GALLERY-ARCHIVE';
	}
	if ( ! empty( $post ) && $post->post_parent > 0 && get_post_type( $post->post_parent ) == 'sunshine-gallery' ) {
		$return = 'SUNSHINE-IMAGE';
	}
	if ( get_post_type( $post ) == 'sunshine-order' ) {
		$return = 'SUNSHINE-ORDER';
	}

	// Check for default Sunshine shortcodes
	$default_shortcodes = array( 'sunshine_galleries', 'sunshine_gallery', 'sunshine_gallery_password', 'sunshine_search' );

	// Allow plugins to register additional shortcodes that should be considered Sunshine pages
	$sunshine_shortcodes = apply_filters( 'sunshine_shortcodes', $default_shortcodes );

	// Check if any Sunshine shortcode is present
	$has_shortcode = false;
	foreach ( $sunshine_shortcodes as $shortcode ) {
		if ( has_shortcode( $post->post_content, $shortcode ) ) {
			$has_shortcode = true;
			break;
		}
	}

	if ( $has_shortcode ) {
		$return = 'SUNSHINE-SHORTCODE';
	}

	$return = apply_filters( 'is_sunshine', $return );

	if ( $return ) {
		if ( ! defined( 'IS_SUNSHINE' ) ) {
			define( 'IS_SUNSHINE', $return );
		}
		return $return;
	} else {
		return false;
	}
}

function sunshine_get_page_url( $page ) {
	return get_permalink( SPC()->get_page( $page ) );
}

/**
 * Change letter to number for file size
 *
 * @since 1.0
 * @param string $v string value
 * @return string
 */
function sunshine_let_to_num( $v ) {
	$l   = substr( $v, -1 );
	$ret = substr( $v, 0, -1 );
	switch ( strtoupper( $l ) ) {
		case 'P':
			$ret *= 1024;
		case 'T':
			$ret *= 1024;
		case 'G':
			$ret *= 1024;
		case 'M':
			$ret *= 1024;
		case 'K':
			$ret *= 1024;
			break;
	}
	return $ret;
}

/**
 * Change letter to number for file size
 *
 * @since 2.4
 * @param string $needle string value
 * @param string $haystack array
 * @return boolean
 */
function sunshine_in_array_r( $needle, $haystack, $strict = false ) {
	foreach ( $haystack as $item ) {
		if ( ( $strict ? $item === $needle : $item == $needle ) || ( is_array( $item ) && sunshine_in_array_r( $needle, $item, $strict ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Test a postcode against a comma-separated list of patterns.
 *
 * Each pattern can be an exact code (90210), a wildcard prefix (902* matches
 * anything starting with 902, including zip+4 and alphanumeric codes like CB23*),
 * or a numeric range (90210...99000 matches any code between the two numbers). A US
 * ZIP+4 such as 90250-1234 belongs to its 5 digit ZIP, so it matches 90250 and ranges too.
 * Both the postcode and patterns are uppercased and space-stripped before comparing.
 *
 * @since 3.6.12
 * @param string $postcode The customer postcode to test.
 * @param string $patterns Comma-separated list of postcode patterns.
 * @return boolean
 */
function sunshine_postcode_matches( $postcode, $patterns ) {

	$postcode = strtoupper( str_replace( ' ', '', trim( $postcode ) ) );
	if ( '' === $postcode || '' === trim( (string) $patterns ) ) {
		return false;
	}

	$patterns = explode( ',', strtoupper( str_replace( ' ', '', $patterns ) ) );

	// A US ZIP+4 (80250-1234) belongs to its 5 digit ZIP, so exact codes and ranges also try
	// those 5 digits.
	$range_postcode = preg_match( '/^(\d{5})-?\d{4}$/', $postcode, $zip ) ? $zip[1] : $postcode;

	foreach ( $patterns as $pattern ) {

		if ( '' === $pattern ) {
			continue;
		}

		// Range: 90210...99000 (numeric only).
		if ( false !== strpos( $pattern, '...' ) ) {
			$range = explode( '...', $pattern );
			if ( 2 === count( $range ) && is_numeric( $range[0] ) && is_numeric( $range[1] ) && is_numeric( $range_postcode )
				&& (int) $range_postcode >= (int) $range[0] && (int) $range_postcode <= (int) $range[1] ) {
				return true;
			}
			continue;
		}

		// Wildcard: 902* or CB23*.
		if ( false !== strpos( $pattern, '*' ) ) {
			$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/';
			if ( preg_match( $regex, $postcode ) ) {
				return true;
			}
			continue;
		}

		// Exact match: 80250 matches 80250 and 80250-1234.
		if ( $postcode === $pattern || $range_postcode === $pattern ) {
			return true;
		}
	}

	return false;
}

/**
 * Sort an array by a specific key/column
 *
 * @since 1.8
 * @return array
 */
function sunshine_array_sort_by_column( &$arr, $col, $dir = SORT_ASC ) {
	$sort_col = array();
	if ( empty( $arr ) ) {
		return;
	}
	foreach ( $arr as $key => $row ) {
		$sort_col[ $key ] = $row[ $col ];
	}
	array_multisort( $sort_col, $dir, $arr );
}

function sunshine_get_currencies() {
	return apply_filters(
		'sunshine_currencies',
		array(
			'AED' => __( 'United Arab Emirates dirham', 'sunshine-photo-cart' ),
			'AFN' => __( 'Afghan afghani', 'sunshine-photo-cart' ),
			'ALL' => __( 'Albanian lek', 'sunshine-photo-cart' ),
			'AMD' => __( 'Armenian dram', 'sunshine-photo-cart' ),
			'ANG' => __( 'Netherlands Antillean guilder', 'sunshine-photo-cart' ),
			'AOA' => __( 'Angolan kwanza', 'sunshine-photo-cart' ),
			'ARS' => __( 'Argentine peso', 'sunshine-photo-cart' ),
			'AUD' => __( 'Australian dollar', 'sunshine-photo-cart' ),
			'AWG' => __( 'Aruban florin', 'sunshine-photo-cart' ),
			'AZN' => __( 'Azerbaijani manat', 'sunshine-photo-cart' ),
			'BAM' => __( 'Bosnia and Herzegovina convertible mark', 'sunshine-photo-cart' ),
			'BBD' => __( 'Barbadian dollar', 'sunshine-photo-cart' ),
			'BDT' => __( 'Bangladeshi taka', 'sunshine-photo-cart' ),
			'BGN' => __( 'Bulgarian lev', 'sunshine-photo-cart' ),
			'BHD' => __( 'Bahraini dinar', 'sunshine-photo-cart' ),
			'BIF' => __( 'Burundian franc', 'sunshine-photo-cart' ),
			'BMD' => __( 'Bermudian dollar', 'sunshine-photo-cart' ),
			'BND' => __( 'Brunei dollar', 'sunshine-photo-cart' ),
			'BOB' => __( 'Bolivian boliviano', 'sunshine-photo-cart' ),
			'BRL' => __( 'Brazilian real', 'sunshine-photo-cart' ),
			'BSD' => __( 'Bahamian dollar', 'sunshine-photo-cart' ),
			'BTC' => __( 'Bitcoin', 'sunshine-photo-cart' ),
			'BTN' => __( 'Bhutanese ngultrum', 'sunshine-photo-cart' ),
			'BWP' => __( 'Botswana pula', 'sunshine-photo-cart' ),
			'BYR' => __( 'Belarusian ruble (old)', 'sunshine-photo-cart' ),
			'BYN' => __( 'Belarusian ruble', 'sunshine-photo-cart' ),
			'BZD' => __( 'Belize dollar', 'sunshine-photo-cart' ),
			'CAD' => __( 'Canadian dollar', 'sunshine-photo-cart' ),
			'CDF' => __( 'Congolese franc', 'sunshine-photo-cart' ),
			'CHF' => __( 'Swiss franc', 'sunshine-photo-cart' ),
			'CLP' => __( 'Chilean peso', 'sunshine-photo-cart' ),
			'CNY' => __( 'Chinese yuan', 'sunshine-photo-cart' ),
			'COP' => __( 'Colombian peso', 'sunshine-photo-cart' ),
			'CRC' => __( 'Costa Rican col&oacute;n', 'sunshine-photo-cart' ),
			'CUC' => __( 'Cuban convertible peso', 'sunshine-photo-cart' ),
			'CUP' => __( 'Cuban peso', 'sunshine-photo-cart' ),
			'CVE' => __( 'Cape Verdean escudo', 'sunshine-photo-cart' ),
			'CZK' => __( 'Czech koruna', 'sunshine-photo-cart' ),
			'DJF' => __( 'Djiboutian franc', 'sunshine-photo-cart' ),
			'DKK' => __( 'Danish krone', 'sunshine-photo-cart' ),
			'DOP' => __( 'Dominican peso', 'sunshine-photo-cart' ),
			'DZD' => __( 'Algerian dinar', 'sunshine-photo-cart' ),
			'EGP' => __( 'Egyptian pound', 'sunshine-photo-cart' ),
			'ERN' => __( 'Eritrean nakfa', 'sunshine-photo-cart' ),
			'ETB' => __( 'Ethiopian birr', 'sunshine-photo-cart' ),
			'EUR' => __( 'Euro', 'sunshine-photo-cart' ),
			'FJD' => __( 'Fijian dollar', 'sunshine-photo-cart' ),
			'FKP' => __( 'Falkland Islands pound', 'sunshine-photo-cart' ),
			'GBP' => __( 'Pound sterling', 'sunshine-photo-cart' ),
			'GEL' => __( 'Georgian lari', 'sunshine-photo-cart' ),
			'GGP' => __( 'Guernsey pound', 'sunshine-photo-cart' ),
			'GHS' => __( 'Ghana cedi', 'sunshine-photo-cart' ),
			'GIP' => __( 'Gibraltar pound', 'sunshine-photo-cart' ),
			'GMD' => __( 'Gambian dalasi', 'sunshine-photo-cart' ),
			'GNF' => __( 'Guinean franc', 'sunshine-photo-cart' ),
			'GTQ' => __( 'Guatemalan quetzal', 'sunshine-photo-cart' ),
			'GYD' => __( 'Guyanese dollar', 'sunshine-photo-cart' ),
			'HKD' => __( 'Hong Kong dollar', 'sunshine-photo-cart' ),
			'HNL' => __( 'Honduran lempira', 'sunshine-photo-cart' ),
			'HRK' => __( 'Croatian kuna', 'sunshine-photo-cart' ),
			'HTG' => __( 'Haitian gourde', 'sunshine-photo-cart' ),
			'HUF' => __( 'Hungarian forint', 'sunshine-photo-cart' ),
			'IDR' => __( 'Indonesian rupiah', 'sunshine-photo-cart' ),
			'ILS' => __( 'Israeli new shekel', 'sunshine-photo-cart' ),
			'IMP' => __( 'Manx pound', 'sunshine-photo-cart' ),
			'INR' => __( 'Indian rupee', 'sunshine-photo-cart' ),
			'IQD' => __( 'Iraqi dinar', 'sunshine-photo-cart' ),
			'IRR' => __( 'Iranian rial', 'sunshine-photo-cart' ),
			'IRT' => __( 'Iranian toman', 'sunshine-photo-cart' ),
			'ISK' => __( 'Icelandic kr&oacute;na', 'sunshine-photo-cart' ),
			'JEP' => __( 'Jersey pound', 'sunshine-photo-cart' ),
			'JMD' => __( 'Jamaican dollar', 'sunshine-photo-cart' ),
			'JOD' => __( 'Jordanian dinar', 'sunshine-photo-cart' ),
			'JPY' => __( 'Japanese yen', 'sunshine-photo-cart' ),
			'KES' => __( 'Kenyan shilling', 'sunshine-photo-cart' ),
			'KGS' => __( 'Kyrgyzstani som', 'sunshine-photo-cart' ),
			'KHR' => __( 'Cambodian riel', 'sunshine-photo-cart' ),
			'KMF' => __( 'Comorian franc', 'sunshine-photo-cart' ),
			'KPW' => __( 'North Korean won', 'sunshine-photo-cart' ),
			'KRW' => __( 'South Korean won', 'sunshine-photo-cart' ),
			'KWD' => __( 'Kuwaiti dinar', 'sunshine-photo-cart' ),
			'KYD' => __( 'Cayman Islands dollar', 'sunshine-photo-cart' ),
			'KZT' => __( 'Kazakhstani tenge', 'sunshine-photo-cart' ),
			'LAK' => __( 'Lao kip', 'sunshine-photo-cart' ),
			'LBP' => __( 'Lebanese pound', 'sunshine-photo-cart' ),
			'LKR' => __( 'Sri Lankan rupee', 'sunshine-photo-cart' ),
			'LRD' => __( 'Liberian dollar', 'sunshine-photo-cart' ),
			'LSL' => __( 'Lesotho loti', 'sunshine-photo-cart' ),
			'LYD' => __( 'Libyan dinar', 'sunshine-photo-cart' ),
			'MAD' => __( 'Moroccan dirham', 'sunshine-photo-cart' ),
			'MDL' => __( 'Moldovan leu', 'sunshine-photo-cart' ),
			'MGA' => __( 'Malagasy ariary', 'sunshine-photo-cart' ),
			'MKD' => __( 'Macedonian denar', 'sunshine-photo-cart' ),
			'MMK' => __( 'Burmese kyat', 'sunshine-photo-cart' ),
			'MNT' => __( 'Mongolian t&ouml;gr&ouml;g', 'sunshine-photo-cart' ),
			'MOP' => __( 'Macanese pataca', 'sunshine-photo-cart' ),
			'MRU' => __( 'Mauritanian ouguiya', 'sunshine-photo-cart' ),
			'MUR' => __( 'Mauritian rupee', 'sunshine-photo-cart' ),
			'MVR' => __( 'Maldivian rufiyaa', 'sunshine-photo-cart' ),
			'MWK' => __( 'Malawian kwacha', 'sunshine-photo-cart' ),
			'MXN' => __( 'Mexican peso', 'sunshine-photo-cart' ),
			'MYR' => __( 'Malaysian ringgit', 'sunshine-photo-cart' ),
			'MZN' => __( 'Mozambican metical', 'sunshine-photo-cart' ),
			'NAD' => __( 'Namibian dollar', 'sunshine-photo-cart' ),
			'NGN' => __( 'Nigerian naira', 'sunshine-photo-cart' ),
			'NIO' => __( 'Nicaraguan c&oacute;rdoba', 'sunshine-photo-cart' ),
			'NOK' => __( 'Norwegian krone', 'sunshine-photo-cart' ),
			'NPR' => __( 'Nepalese rupee', 'sunshine-photo-cart' ),
			'NZD' => __( 'New Zealand dollar', 'sunshine-photo-cart' ),
			'OMR' => __( 'Omani rial', 'sunshine-photo-cart' ),
			'PAB' => __( 'Panamanian balboa', 'sunshine-photo-cart' ),
			'PEN' => __( 'Sol', 'sunshine-photo-cart' ),
			'PGK' => __( 'Papua New Guinean kina', 'sunshine-photo-cart' ),
			'PHP' => __( 'Philippine peso', 'sunshine-photo-cart' ),
			'PKR' => __( 'Pakistani rupee', 'sunshine-photo-cart' ),
			'PLN' => __( 'Polish z&#x142;oty', 'sunshine-photo-cart' ),
			'PRB' => __( 'Transnistrian ruble', 'sunshine-photo-cart' ),
			'PYG' => __( 'Paraguayan guaran&iacute;', 'sunshine-photo-cart' ),
			'QAR' => __( 'Qatari riyal', 'sunshine-photo-cart' ),
			'RON' => __( 'Romanian leu', 'sunshine-photo-cart' ),
			'RSD' => __( 'Serbian dinar', 'sunshine-photo-cart' ),
			'RUB' => __( 'Russian ruble', 'sunshine-photo-cart' ),
			'RWF' => __( 'Rwandan franc', 'sunshine-photo-cart' ),
			'SAR' => __( 'Saudi riyal', 'sunshine-photo-cart' ),
			'SBD' => __( 'Solomon Islands dollar', 'sunshine-photo-cart' ),
			'SCR' => __( 'Seychellois rupee', 'sunshine-photo-cart' ),
			'SDG' => __( 'Sudanese pound', 'sunshine-photo-cart' ),
			'SEK' => __( 'Swedish krona', 'sunshine-photo-cart' ),
			'SGD' => __( 'Singapore dollar', 'sunshine-photo-cart' ),
			'SHP' => __( 'Saint Helena pound', 'sunshine-photo-cart' ),
			'SLL' => __( 'Sierra Leonean leone', 'sunshine-photo-cart' ),
			'SOS' => __( 'Somali shilling', 'sunshine-photo-cart' ),
			'SRD' => __( 'Surinamese dollar', 'sunshine-photo-cart' ),
			'SSP' => __( 'South Sudanese pound', 'sunshine-photo-cart' ),
			'STN' => __( 'S&atilde;o Tom&eacute; and Pr&iacute;ncipe dobra', 'sunshine-photo-cart' ),
			'SYP' => __( 'Syrian pound', 'sunshine-photo-cart' ),
			'SZL' => __( 'Swazi lilangeni', 'sunshine-photo-cart' ),
			'THB' => __( 'Thai baht', 'sunshine-photo-cart' ),
			'TJS' => __( 'Tajikistani somoni', 'sunshine-photo-cart' ),
			'TMT' => __( 'Turkmenistan manat', 'sunshine-photo-cart' ),
			'TND' => __( 'Tunisian dinar', 'sunshine-photo-cart' ),
			'TOP' => __( 'Tongan pa&#x2bb;anga', 'sunshine-photo-cart' ),
			'TRY' => __( 'Turkish lira', 'sunshine-photo-cart' ),
			'TTD' => __( 'Trinidad and Tobago dollar', 'sunshine-photo-cart' ),
			'TWD' => __( 'New Taiwan dollar', 'sunshine-photo-cart' ),
			'TZS' => __( 'Tanzanian shilling', 'sunshine-photo-cart' ),
			'UAH' => __( 'Ukrainian hryvnia', 'sunshine-photo-cart' ),
			'UGX' => __( 'Ugandan shilling', 'sunshine-photo-cart' ),
			'USD' => __( 'United States (US) dollar', 'sunshine-photo-cart' ),
			'UYU' => __( 'Uruguayan peso', 'sunshine-photo-cart' ),
			'UZS' => __( 'Uzbekistani som', 'sunshine-photo-cart' ),
			'VEF' => __( 'Venezuelan bol&iacute;var (2008–2018)', 'sunshine-photo-cart' ),
			'VES' => __( 'Venezuelan bol&iacute;var', 'sunshine-photo-cart' ),
			'VND' => __( 'Vietnamese &#x111;&#x1ed3;ng', 'sunshine-photo-cart' ),
			'VUV' => __( 'Vanuatu vatu', 'sunshine-photo-cart' ),
			'WST' => __( 'Samoan t&#x101;l&#x101;', 'sunshine-photo-cart' ),
			'XAF' => __( 'Central African CFA franc', 'sunshine-photo-cart' ),
			'XCD' => __( 'East Caribbean dollar', 'sunshine-photo-cart' ),
			'XOF' => __( 'West African CFA franc', 'sunshine-photo-cart' ),
			'XPF' => __( 'CFP franc', 'sunshine-photo-cart' ),
			'YER' => __( 'Yemeni rial', 'sunshine-photo-cart' ),
			'ZAR' => __( 'South African rand', 'sunshine-photo-cart' ),
			'ZMW' => __( 'Zambian kwacha', 'sunshine-photo-cart' ),
		)
	);
}

/**
 * Get all images from a folder
 *
 * @since 1.0
 * @return array of file names
 */
function sunshine_get_images_in_folder( $folder ) {
	$names  = @scandir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a folder removed between checks is expected.
	$images = array();

	foreach ( (array) $names as $name ) {
		// Hidden files include the ._ copies Macs leave next to every photo. ProPhoto saves
		// its Featured Image in our folder every time a new PP Theme is activated.
		if ( ! $name || '.' === $name[0] || false !== strpos( $name, '(pp_' ) ) {
			continue;
		}
		if ( in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'jpg', 'jpeg', 'png' ), true ) ) {
			$images[] = $folder . '/' . $name;
		}
	}

	return apply_filters( 'sunshine_images_in_folder', $images, $folder );
}

/**
 * Count how many images are in a folder
 *
 * @since 1.0
 * @return number
 */
function sunshine_image_folder_count( $folder ) {
	return count( sunshine_get_images_in_folder( $folder ) );
}

/**********************
IMAGE PAGE
 ***********************/

/**
 * Allow file extensions
 *
 * @since 1.8
 * @return array
 */
function sunshine_allowed_file_extensions() {
	$extensions = array( 'jpg', 'jpeg', 'png' );
	return apply_filters( 'sunshine_allowed_file_extensions', $extensions );
}



/**********************
ADMIN TOOLBAR
*/
add_action( 'wp_before_admin_bar_render', 'sunshine_customize_admin_toolbar' );
function sunshine_customize_admin_toolbar() {
	global $wp_admin_bar, $sunshine;
	if ( ! is_admin() && is_sunshine_page( 'home' ) && ! empty( SPC()->frontend->is_gallery() ) ) {
		$wp_admin_bar->add_menu(
			array(
				'id'     => 'edit',
				'parent' => false,
				'title'  => __( 'Edit Gallery', 'sunshine-photo-cart' ),
				'href'   => admin_url( 'post.php?post=' . SPC()->frontend->current_gallery->get_id() . '&action=edit' ),
				'class'  => 'ab-item',
			)
		);

	}
}

/**********************
CUSTOM IMAGE UPLOAD LOCATION
 ***********************/
function sunshine_doing_upload( $gallery_id ) {
	// A constant can only be set once per request, but the background queue processes
	// images from several galleries in a single run. Track the current gallery in a
	// global so each image lands in its own folder; SUNSHINE_UPLOAD is still defined
	// for anything outside the plugin that reads it.
	$GLOBALS['sunshine_upload_gallery_id'] = intval( $gallery_id );

	if ( ! defined( 'SUNSHINE_UPLOAD' ) ) {
		define( 'SUNSHINE_UPLOAD', intval( $gallery_id ) );
	}
	add_filter( 'upload_dir', 'sunshine_custom_upload_dir' );
	// Restrict size generation to Sunshine's own thumbnail + large during the
	// upload. Stock WP sizes (medium, 1536x1536, etc.) and add-on-registered
	// sizes (digital-downloads' per-product sizes, etc.) are skipped here
	// and lazily generated on demand when actually requested. Mirrors the
	// existing Sunshine_Admin::image_sizes behavior for admin-ajax uploads,
	// but runs in every context (REST, CLI, cron) since Sunshine_Admin only
	// loads under is_admin().
	add_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );
	// List the gallery folder once per request rather than once per photo.
	add_filter( 'pre_wp_unique_filename_file_list', 'sunshine_import_folder_file_list', 10, 2 );
	add_filter( 'wp_unique_filename', 'sunshine_import_remember_file_name', 10, 3 );
	add_filter( 'wp_update_attachment_metadata', 'sunshine_import_remember_size_files', PHP_INT_MAX, 2 );
	set_time_limit( 600 );
}

/**
 * Undo sunshine_doing_upload().
 *
 * WP-Cron runs every due task in one request, so a task that adds photos has to call
 * this or the tasks after it write their files into the gallery's folder.
 */
function sunshine_done_upload() {
	unset( $GLOBALS['sunshine_upload_gallery_id'] );
	remove_filter( 'upload_dir', 'sunshine_custom_upload_dir' );
	remove_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );
	remove_filter( 'pre_wp_unique_filename_file_list', 'sunshine_import_folder_file_list', 10 );
	remove_filter( 'wp_unique_filename', 'sunshine_import_remember_file_name', 10 );
	remove_filter( 'wp_update_attachment_metadata', 'sunshine_import_remember_size_files', PHP_INT_MAX );
}

/**
 * Whitelist of intermediate sizes generated during a Sunshine upload.
 * Add-ons can extend the list via the `sunshine_image_sizes` filter (the
 * existing extension point used by the admin path).
 */
function sunshine_upload_image_sizes( $sizes ) {
	$allowed = array( 'sunshine-thumbnail', 'sunshine-large' );
	return (array) apply_filters( 'sunshine_image_sizes', $allowed );
}

function sunshine_custom_upload_dir( $param ) {
	$gallery_id = ! empty( $GLOBALS['sunshine_upload_gallery_id'] ) ? intval( $GLOBALS['sunshine_upload_gallery_id'] ) : 0;
	if ( ! $gallery_id && defined( 'SUNSHINE_UPLOAD' ) ) {
		$gallery_id = intval( SUNSHINE_UPLOAD );
	}

	if ( ! empty( $gallery_id ) && 'sunshine-gallery' == get_post_type( $gallery_id ) ) {
		$custom_directory = '/sunshine/' . $gallery_id;
		$param['path']    = $param['basedir'] . $custom_directory;
		$param['url']     = $param['baseurl'] . $custom_directory;
	}
	return $param;
}

/**********************
PROPHOTO 4/5 retina workaround
*/
add_action( 'the_content', 'sunshine_prevent_prophoto_retina_sunshine', 5000 );
function sunshine_prevent_prophoto_retina_sunshine( $content ) {
	$theme = wp_get_theme();
	if ( 'ProPhoto' != $theme->name || ! is_sunshine() ) {
		return $content;
	}
	$pattern = "/(<a[^>]+href=(?:\"|')([^'\"]+)(?:\"|')[^>]*>)?(?:[ \t\n]+)?(<img[^>]*>)(?:[ \t\n]+)?(<\/a>)?/i";
	preg_match( $pattern, $content, $matches );
	if ( empty( $matches ) ) {
		return $content;
	}
	// prevent p5 retina-zation by fooling it to think it already has a `data-src-2x` attr
	return str_replace( ' src=', ' data-prevent-data-src-2x="no" src=', $content );
}


function sunshine_core_order_statuses() {
	return array( 'new', 'cancelled', 'pending', 'processing', 'refunded', 'pickup', 'shipped', 'failed' );
}

/* Prevent order comments/log from appearing in various places */
add_action( 'pre_get_comments', 'sunshine_hide_comments', 10 );
function sunshine_hide_comments( $query ) {

	$sunshine_comment_types = array(
		'sunshine_order_log',
		'sunshine_order_comment',
	);
	if ( isset( $query->query_vars['type'] ) && in_array( $query->query_vars['type'], $sunshine_comment_types ) ) {
		return;
	}
	$types = isset( $query->query_vars['type__not_in'] ) ? $query->query_vars['type__not_in'] : array();
	if ( ! is_array( $types ) ) {
		$types = array( $types );
	}
	$query->query_vars['type__not_in'] = array_merge( $types, $sunshine_comment_types );

}

/**
 * Simple per-visitor attempt limits for things that can be guessed or abused, such as gallery
 * passwords, logins and sharing. Visitors are told apart by user ID, or by IP address when logged out.
 */
function sunshine_rate_limit_key( $action ) {
	$visitor = is_user_logged_in() ? 'user' . get_current_user_id() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
	return 'sunshine_limit_' . md5( $action . '|' . $visitor );
}

// How many attempts are counted, read again every time: another request may have added one since.
function sunshine_get_rate_limit_attempts( $action ) {
	return sunshine_get_count( sunshine_rate_limit_key( $action ) );
}

// A counter kept in a transient, read from the database, not this request's copy.
function sunshine_get_count( $key ) {
	if ( wp_using_ext_object_cache() ) {
		return (int) wp_cache_get( $key, 'transient', true );
	}
	foreach ( array( 'notoptions', '_transient_' . $key, '_transient_timeout_' . $key ) as $cached ) {
		wp_cache_delete( $cached, 'options' );
	}
	return (int) get_transient( $key );
}

// Whether the current visitor has used up their attempts for this action.
function sunshine_is_rate_limited( $action, $limit ) {
	$limit = apply_filters( 'sunshine_rate_limit', $limit, $action );
	return sunshine_get_rate_limit_attempts( $action ) >= $limit;
}

// Count one attempt for this action. Attempts are forgotten once $window seconds pass without a new one.
function sunshine_add_rate_limit_attempt( $action, $window ) {
	sunshine_add_count( sunshine_rate_limit_key( $action ), $window );
}

// Add one to a counter kept in a transient. Ones that arrive together are counted one after the other, so none is missed.
function sunshine_add_count( $key, $window ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $key ) );
	set_transient( $key, sunshine_get_count( $key ) + 1, $window );
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
}

/**
 * Whether an address typed in at a gallery or for a free download can be used for $action now, or with $add, count one use.
 *
 * Anyone can type in an address that isn't theirs. So one connection can use 200 addresses an hour, enough
 * for an event where everyone uses the same wifi, and one address can be used 10 times a day. The hour and
 * the day are in the names, so counting starts over with each. Ask first, then count only what was really sent.
 *
 * @param string $action What the address is used for, like 'mailchimp_signup'.
 * @param string $email  The address typed in.
 * @param bool   $add    True to count one use.
 * @return bool
 */
function sunshine_typed_email_allowed( $action, $email, $add = false ) {
	$per_connection = $action . '_' . gmdate( 'YmdH' );
	$per_address    = 'sunshine_' . $action . '_' . md5( strtolower( $email ) . gmdate( 'Ymd' ) );

	if ( $add ) {
		sunshine_add_count( $per_address, DAY_IN_SECONDS );
		sunshine_add_rate_limit_attempt( $per_connection, HOUR_IN_SECONDS );
		return true;
	}

	// Filtered with the plain action name, without the hour in it.
	$per_hour = apply_filters( 'sunshine_rate_limit', 200, $action );
	return sunshine_get_count( $per_address ) < 10 && sunshine_get_rate_limit_attempts( $per_connection ) < $per_hour;
}

/**
 * Whether the visitor still has attempts left for something that can be guessed, like a gallery password.
 *
 * Compare what they sent first, then ask here before saying or doing anything with the answer. A wrong
 * one is counted, and once there are $limit of those nothing gets through, the right one included. That
 * way the limit also holds for attempts that arrive together.
 *
 * @param string $action   What is being guessed.
 * @param int    $limit    How many wrong ones are allowed.
 * @param int    $window   They are forgotten once this many seconds pass without a new one.
 * @param bool   $is_right Whether this one was right.
 * @return bool
 */
function sunshine_allow_guess( $action, $limit, $window, $is_right ) {
	global $wpdb;
	$key = sunshine_rate_limit_key( $action );
	$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $key ) );
	$allowed = ! sunshine_is_rate_limited( $action, $limit );
	if ( $allowed && ! $is_right ) {
		set_transient( $key, sunshine_get_rate_limit_attempts( $action ) + 1, $window );
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	return $allowed;
}

/**
 * Run one guess that can be wrong, like a login, so the limit holds even when many arrive together.
 *
 * Only one runs at a time for a visitor. The limit is checked, then $try runs, and a wrong one is counted before the next starts.
 * Use sunshine_allow_guess() instead when the answer can be compared before asking the limiter.
 *
 * @param string   $action  What is being guessed.
 * @param int      $limit   How many wrong ones are allowed.
 * @param int      $window  They are forgotten once this many seconds pass without a new one.
 * @param callable $try     Runs the guess. Returns a WP_Error when it was wrong.
 * @return mixed|false What $try returned, or false when the limit was used up or the turn couldn't be had, and $try didn't run.
 */
function sunshine_limited_guess( $action, $limit, $window, $try ) {
	global $wpdb;
	$key = sunshine_rate_limit_key( $action );
	// No lock after 15 seconds means others are still waiting their turn: turn this one away rather than run it unguarded.
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $key ) ) ) {
		return false;
	}
	$result = false;
	if ( ! sunshine_is_rate_limited( $action, $limit ) ) {
		$result = call_user_func( $try );
		if ( is_wp_error( $result ) ) {
			set_transient( $key, sunshine_get_rate_limit_attempts( $action ) + 1, $window );
		}
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	return $result;
}

/* Comment feeds build their own query and skip the filter above, so leave order logs and gallery photo comments out of them too */
add_filter( 'comment_feed_where', 'sunshine_hide_comments_from_feeds' );
function sunshine_hide_comments_from_feeds( $where ) {
	return $where . ' AND ' . sunshine_hidden_comments_where_sql();
}

/**
 * Collect new Stripe or Square keys from sunshinephotocart.com after a connect. The return
 * address only carries a one-time pickup code, so the keys never sit in a web address.
 *
 * @param string $provider 'stripe' or 'square'.
 * @param string $code     Pickup code from the return address.
 * @return array|false The keys, or false when they couldn't be collected.
 */
function sunshine_collect_connect_keys( $provider, $code ) {
	if ( empty( $code ) ) {
		return false;
	}
	$response = wp_remote_post(
		'https://www.sunshinephotocart.com/?' . $provider . '_connect_pickup=1',
		array(
			'body'    => array( 'pickup' => $code ),
			'timeout' => 30,
		)
	);
	if ( is_wp_error( $response ) ) {
		SPC()->log( ucfirst( $provider ) . ' keys could not be collected: ' . $response->get_error_message() );
		return false;
	}
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $body['success'] ) || empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
		SPC()->log( ucfirst( $provider ) . ' keys could not be collected: ' . wp_remote_retrieve_body( $response ) );
		return false;
	}
	return $body['data'];
}

function sunshine_image_placeholder_url() {
	return apply_filters( 'sunshine_image_placeholder_url', SUNSHINE_PHOTO_CART_URL . '/assets/images/missing-image.png' );
}

/**
 * Image shown in place of a photo that is still waiting to be processed.
 *
 * Separate from sunshine_image_placeholder_url(), which means missing or broken,
 * so clients can tell a photo that is on its way from one that is not there.
 * Uses the photographer's own image from settings when there is one.
 *
 * @return string
 */
function sunshine_image_processing_placeholder_url() {
	$url            = '';
	$placeholder_id = SPC()->get_option( 'processing_placeholder' );
	// A picked image still in the queue would ask for a placeholder of its own, forever.
	if ( $placeholder_id && ! sunshine_image_is_awaiting_processing( $placeholder_id ) ) {
		$url = wp_get_attachment_image_url( $placeholder_id, 'large' );
	}
	if ( ! $url ) {
		$url = SUNSHINE_PHOTO_CART_URL . 'assets/images/processing-image.png';
	}
	return apply_filters( 'sunshine_image_processing_placeholder_url', $url );
}

function sunshine_image_placeholder_html( $args = array() ) {
	$atts = '';
	if ( ! empty( $args ) ) {
		foreach ( $args as $key => $value ) {
			$atts .= ' ' . esc_attr( $key ) . '="' . esc_attr( $value ) . '"';
		}
	}
	return '<img src="' . sunshine_image_placeholder_url() . '" alt="" ' . $atts . ' />';
}

// Enable attachment pages for WP 6.4.
add_action( 'pre_option_wp_attachment_pages_enabled', '__return_true' );

function sunshine_random_string( $length = 10 ) {
	$characters        = '0123456789abcdefghijklmnopqrstuvwxyz';
	$characters_length = strlen( $characters );
	$random_string     = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$random_string .= $characters[ random_int( 0, $characters_length - 1 ) ];
	}
	return $random_string;
}

// Make .htaccess file which protects all the download files.
function sunshine_create_htaccess( $force = false ) {

	$upload_dir = wp_upload_dir();
	$file       = $upload_dir['basedir'] . '/sunshine/.htaccess';

	// Check if the URL we are protecting is still accurate, delete if not. May have moved domains from staging to live.
	// Also rebuild it when these rules change, so existing stores get the new ones.
	$rules_version = 2;
	$url           = get_bloginfo( 'url' );
	$url           = str_replace( array( 'http://', 'https://', 'www.' ), '', $url );
	$existing_url  = get_option( 'sunshine_download_htaccess_url' );
	if ( $url != $existing_url || $force || (int) get_option( 'sunshine_download_htaccess_version' ) !== $rules_version ) {
		@unlink( $file );
	}

	if ( ! file_exists( $file ) ) {
		SPC()->log( 'New htaccess file created' );
		$escaped_url = preg_replace( '/\./', '\.', $url );
		// [NC] so camera files named .JPG or .jpeg are covered too. The referrer has to be this site
		// exactly, not just start with its domain (example.com.evil.com).
		$data = "Options -Indexes

RewriteEngine on

# Block direct access to log files
RewriteRule \.(txt|log)$ - [F,L,NC]

# Allow intermediate-sized images without restrictions
RewriteCond %{REQUEST_URI} ^/.*-\d+x\d+\.(jpe?g|png|gif|webp|avif)$ [NC]
RewriteRule \.(jpe?g|png|gif|webp|avif)$ - [L,NC]

# Block hotlinking from external referrers for full-size images
RewriteCond %{HTTP_REFERER} !^https?://(www\.)?$escaped_url(/|$) [NC]
RewriteRule \.(jpe?g|png|gif|webp|avif)$ - [F,L,NC]

# Allow access to full-sized images only if they exist
RewriteCond %{REQUEST_FILENAME} -s
RewriteRule \.(jpe?g)$ - [L,NC]";
		file_put_contents( $file, $data );
		update_option( 'sunshine_download_htaccess_url', $url, false );
		update_option( 'sunshine_download_htaccess_version', $rules_version, false );
	}

	// Photos waiting in the FTP import folder are only ever read by PHP, never by a browser.
	$import_dir = sunshine_get_import_directory();
	if ( is_dir( $import_dir ) && ! file_exists( $import_dir . '/.htaccess' ) ) {
		file_put_contents( $import_dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
	}

}

add_action( 'sunshine_daily', 'sunshine_create_htaccess' );

function sunshine_get_import_directory() {
	$upload_dir = wp_upload_dir();
	return apply_filters( 'sunshine_import_directory', $upload_dir['basedir'] . '/sunshine/upload' );
}

/**
 * Resolve a user-supplied subdirectory against the import directory and
 * confirm that the resolved path lies inside it. Returns the normalized
 * absolute folder path on success, or false if the directory is invalid,
 * does not exist, or escapes the import root via traversal sequences.
 *
 * @param string $dir Relative subdirectory from POST input.
 * @return string|false
 */
function sunshine_validate_import_subdirectory( $dir ) {
	$dir = str_replace( chr( 0 ), '', (string) $dir );
	$dir = ltrim( $dir, '/\\' );

	$base_raw = sunshine_get_import_directory();
	$base     = realpath( $base_raw );
	if ( ! $base ) {
		return false;
	}
	$base = wp_normalize_path( $base );

	$candidate = realpath( $base_raw . '/' . $dir );
	if ( ! $candidate ) {
		return false;
	}
	$candidate = wp_normalize_path( $candidate );

	if ( $candidate !== $base && strpos( $candidate, $base . '/' ) !== 0 ) {
		return false;
	}

	if ( ! is_dir( $candidate ) ) {
		return false;
	}

	return $candidate;
}

/**
 * The @font-face rules for the SunshineIcons font, with the plugin version on every font address.
 *
 * The font files keep the same names when icons are added, so the version makes browsers fetch
 * the new font after an update. Printed after icons.css wherever that stylesheet loads.
 *
 * @return string
 */
function sunshine_icons_font_css() {
	$fonts   = SUNSHINE_PHOTO_CART_URL . 'assets/fonts/SunshineIcons';
	$version = '?ver=' . SUNSHINE_PHOTO_CART_VERSION;
	return '@font-face {
  font-family: "SunshineIcons";
  src: url("' . $fonts . '.eot' . $version . '");
  src: url("' . $fonts . '.eot' . $version . '#iefix") format("embedded-opentype"),
  url("' . $fonts . '.woff2' . $version . '") format("woff2"),
  url("' . $fonts . '.woff' . $version . '") format("woff"),
  url("' . $fonts . '.ttf' . $version . '") format("truetype"),
  url("' . $fonts . '.svg' . $version . '#font") format("svg");
  font-weight: normal;
  font-style: normal;
}
@media screen and (-webkit-min-device-pixel-ratio: 0) {
  @font-face {
	font-family: "SunshineIcons";
	src: url("' . $fonts . '.svg' . $version . '#SunshineIcons") format("svg");
  }
}';
}
