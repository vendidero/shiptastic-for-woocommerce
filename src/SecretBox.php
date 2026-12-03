<?php

namespace Vendidero\Shiptastic;

class SecretBox {

	public static function supports_storing_secrets() {
		return function_exists( 'sodium_crypto_secretbox_keygen' ) && defined( 'SODIUM_CRYPTO_PWHASH_SALTBYTES' );
	}

	public static function get_encryption_key_notice( $encryption_type = '', $explanation = '' ) {
		$notice = '';

		if ( ! self::has_valid_encryption_key( $encryption_type ) ) {
			$constant = self::get_encryption_key_constant( $encryption_type );
			$new_key  = self::get_random_encryption_key();

			if ( is_wp_error( $new_key ) ) {
				return '';
			}

			if ( empty( $explanation ) ) {
				if ( empty( $encryption_type ) ) {
					$explanation = _x( 'General purpose encryption, e.g. application password stored within settings', 'shipments', 'shiptastic-for-woocommerce' );
				} else {
					$explanation = sprintf( _x( 'Encryption of type %s', 'shipments', 'shiptastic-for-woocommerce' ), $encryption_type );
				}
			}

			$notice  = '<p>' . sprintf( x_( 'Attention! The <em>%1$s</em> (%2$s) constant is missing. Shiptastic uses a derived key based on the <em>LOGGED_IN_KEY</em> constant instead. This constant might change under certain circumstances. To prevent data losses, please insert the following snippet within your <a href="%3$s" target="_blank">wp-config.php</a> file:', 'shipments', 'shiptastic-for-woocommerce' ), $constant, $explanation, 'https://wordpress.org/support/article/editing-wp-config-php/' ) . '</p>';
			$notice .= '<p style="overflow: scroll">' . "<code>define( '" . $constant . "', '" . $new_key . "' );</code></p>";
		}

		return $notice;
	}

	/**
	 * @return string|\WP_Error
	 */
	public static function get_random_encryption_key() {
		try {
			return sodium_bin2hex( sodium_crypto_secretbox_keygen() );
		} catch ( \Exception $e ) {
			return self::log_error( new \WP_Error( 'encrypt-key-error', sprintf( 'Error while creating new encryption key: %s', wc_print_r( $e, true ) ) ) );
		}
	}

	public static function get_encryption_key_constant( $encryption_type = '' ) {
		return apply_filters( 'woocommerce_shiptastic_encryption_key_constant', 'WC_SHIPTASTIC_ENCRYPTION_KEY', $encryption_type );
	}

	/**
	 * @param string $salt
	 * @param string $encryption_type
	 *
	 * @return array|\WP_Error
	 */
	public static function get_encryption_key_data( $salt = '', $encryption_type = '', $force_fallback = false ) {
		$result = array(
			'key'  => '',
			'salt' => ! empty( $salt ) ? $salt : random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES ),
		);

		if ( self::has_valid_encryption_key( $encryption_type ) && ! $force_fallback ) {
			$result['key'] = sodium_hex2bin( constant( self::get_encryption_key_constant( $encryption_type ) ) );
		} else {
			try {
				if ( ! defined( 'LOGGED_IN_KEY' ) && ! defined( 'DB_PASSWORD' ) ) {
					$pw = 'insecure-default-pw';
				} else {
					$pw = defined( 'LOGGED_IN_KEY' ) ? LOGGED_IN_KEY : DB_PASSWORD;
				}

				$result['key'] = sodium_crypto_pwhash(
					SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
					$pw,
					$result['salt'],
					SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
					SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
				);

				self::memzero( $pw );
			} catch ( \Exception $e ) {
				return self::log_error( new \WP_Error( 'encrypt-key-error', sprintf( 'Error while retrieving encryption key: %s', wc_print_r( $e, true ) ) ) );
			}
		}

		return $result;
	}

	/**
	 * The sodium_compat does not support zeroing memory and throws an exception:
	 * https://github.com/paragonie/sodium_compat/blob/master/src/Compat.php#L3301
	 *
	 * @param $pw
	 */
	protected static function memzero( $pw ) {
		try {
			sodium_memzero( $pw );
		} catch ( \SodiumException $e ) {
			return;
		}
	}

	public static function has_valid_encryption_key( $encryption_type = '' ) {
		return defined( self::get_encryption_key_constant( $encryption_type ) );
	}

	/**
	 * @param $message
	 * @param string $encryption_type
	 *
	 * @return string|\WP_Error
	 */
	public static function encrypt( $message, $encryption_type = '' ) {
		if ( ! self::supports_storing_secrets() ) {
			$error = new \WP_Error();
			$error->add( 'secrets-not-supported', 'Client does not support storing secrets.' );

			return self::log_error( $error );
		}

		try {
			$key_data = self::get_encryption_key_data( $encryption_type );
			$nonce    = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

			if ( is_wp_error( $key_data ) ) {
				return $key_data;
			}

			return base64_encode( $key_data['salt'] . $nonce . sodium_crypto_secretbox( $message, $nonce, $key_data['key'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		} catch ( \Exception $e ) {
			return self::log_error( new \WP_Error( 'encrypt-error', sprintf( 'Error while encrypting data: %s', wc_print_r( $e, true ) ) ) );
		}
	}

	/**
	 * @param $message
	 * @param string $encryption_type
	 *
	 * @return string
	 */
	public static function maybe_encrypt( $message, $encryption_type = '' ) {
		$encoded = self::encrypt( $message, $encryption_type );

		if ( ! is_wp_error( $encoded ) ) {
			$message = $encoded;
		}

		return $message;
	}

	/**
	 * Decrypts a message of a certain type.
	 *
	 * @param $cipher
	 * @param string $encryption_type
	 *
	 * @return \WP_Error|mixed
	 */
	public static function decrypt( $cipher, $encryption_type = '' ) {
		if ( is_null( $cipher ) ) {
			return null;
		}

		$decoded = base64_decode( $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$error   = new \WP_Error();

		if ( ! self::supports_storing_secrets() ) {
			$error->add( 'secrets-not-supported', 'Client does not support storing secrets.' );
			return self::log_error( $error );
		}

		if ( false === $decoded ) {
			$error->add( 'decrypt-decode', 'Error while decoding the encrypted message.' );
			return self::log_error( $error );
		}

		try {
			if ( mb_strlen( $decoded, '8bit' ) < ( SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) ) {
				$error->add( 'decrypt-truncate', 'Message was truncated.' );
				return self::log_error( $error );
			}

			$salt     = mb_substr( $decoded, 0, SODIUM_CRYPTO_PWHASH_SALTBYTES, '8bit' );
			$key_data = self::get_encryption_key_data( $salt, $encryption_type );

			if ( is_wp_error( $key_data ) ) {
				return $key_data;
			}

			$key        = $key_data['key'];
			$nonce      = mb_substr( $decoded, SODIUM_CRYPTO_PWHASH_SALTBYTES, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit' );
			$ciphertext = mb_substr( $decoded, SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit' );
			$plain      = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );

			/**
			 * Try the fallback key.
			 */
			if ( false === $plain ) {
				$key_data = self::get_encryption_key_data( $salt, $encryption_type, true );

				if ( is_wp_error( $key_data ) ) {
					return $key_data;
				}

				$key   = $key_data['key'];
				$plain = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
			}

			if ( false === $plain ) {
				$error->add( 'decrypt', 'Message could not be decrypted.' );
				return self::log_error( $error );
			}

			self::memzero( $ciphertext );
			self::memzero( $key );

			return $plain;
		} catch ( \Exception $e ) {
			$error->add( 'decrypt-error', sprintf( 'Error while decrypting data: %s', wc_print_r( $e, true ) ) );
			return self::log_error( $error );
		}
	}

	/**
	 * @param $message
	 * @param string $encryption_type
	 *
	 * @return string
	 */
	public static function maybe_decrypt( $cipher, $encryption_type = '' ) {
		$decrypted = self::decrypt( $cipher, $encryption_type );

		if ( ! is_wp_error( $decrypted ) ) {
			$cipher = $decrypted;
		}

		return $cipher;
	}

	/**
	 * Determine the path to wp-config.php to (check whether it is possible to) auto-insert the encryption key.
	 * Plugin review team: This path is NOT used to include the wp-config.php file.
	 *
	 * @return string
	 */
	protected static function get_wp_config_path() {
		return ABSPATH . '/wp-config.php'; // phpcs:ignore
	}

	/**
	 * Checks whether this installation supports auto-inserting the encryption key to the wp-config.php file.
	 *
	 * @return bool
	 */
	public static function supports_auto_insert() {
		$supports          = false;
		$path_to_wp_config = self::get_wp_config_path();

		/**
		 * The tokenizer is needed to validate the wp-config.php before writing it.
		 */
		if ( function_exists( 'token_get_all' ) && defined( 'TOKEN_PARSE' ) && @file_exists( $path_to_wp_config ) && @is_writeable( $path_to_wp_config ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_is_writeable
			$supports = true;
		}

		return $supports;
	}

	/**
	 * Inserts the constant into the wp-config.php contents passed. Just like WordPress core recommends
	 * (and WP-CLI does), the constant is placed above the "That's all, stop editing!" line. As that comment may be
	 * translated or missing, the line loading wp-settings.php serves as a fallback. Other, e.g. customized, files are not touched.
	 *
	 * @param string $content Contents of the wp-config.php file.
	 * @param string $constant
	 * @param string $key_value
	 *
	 * @return string|false The new contents or false in case the constant could not be inserted safely.
	 */
	public static function insert_key_into_config( $content, $constant, $key_value ) {
		if ( ! is_string( $content ) || false !== strpos( $content, $constant ) ) {
			return false;
		}

		$eol     = false !== strpos( $content, "\r\n" ) ? "\r\n" : "\n";
		$define  = "define( '" . $constant . "', '" . addcslashes( $key_value, "\\'" ) . "' );" . $eol;
		$anchors = array(
			'/^\/\*.*stop editing!.*\*\/\s*$/m',
			'/^require(_once)?[ (]+ABSPATH \. [\'"]wp-settings\.php[\'"]/m',
		);

		foreach ( $anchors as $anchor ) {
			if ( preg_match( $anchor, $content, $matches, PREG_OFFSET_CAPTURE ) ) {
				$new_content = substr_replace( $content, $define, $matches[0][1], 0 );

				/**
				 * Make sure the result is valid PHP.
				 */
				try {
					token_get_all( $new_content, TOKEN_PARSE );
				} catch ( \Throwable $e ) {
					return false;
				}

				return $new_content;
			}
		}

		return false;
	}

	/**
	 * Try to insert the encryption key (e.g. for securely storing API credentials) in the wp-config.php file.
	 * The file is left untouched in case the key cannot be inserted safely.
	 *
	 * @param $encryption_type
	 *
	 * @return bool
	 */
	public static function maybe_insert_missing_key( $encryption_type = '' ) {
		if ( ! self::supports_storing_secrets() || self::has_valid_encryption_key( $encryption_type ) || ! self::supports_auto_insert() ) {
			return false;
		}

		$key_value = self::get_random_encryption_key();

		if ( is_wp_error( $key_value ) ) {
			return false;
		}

		$path_to_wp_config = self::get_wp_config_path();
		$content           = @file_get_contents( $path_to_wp_config ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$new_content       = self::insert_key_into_config( $content, self::get_encryption_key_constant( $encryption_type ), $key_value );

		if ( false === $new_content ) {
			return false;
		}

		$updated = strlen( $new_content ) === @file_put_contents( $path_to_wp_config, $new_content, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		/**
		 * Restore the original file in case writing failed, e.g. due to a full disk.
		 */
		if ( ! $updated ) {
			@file_put_contents( $path_to_wp_config, $content, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path_to_wp_config, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return $updated;
	}

	/**
	 * @param \WP_Error $error
	 */
	protected static function log_error( $error ) {
		update_option( 'woocommerce_shiptastic_has_encryption_error', 'yes' );

		foreach ( $error->get_error_messages() as $message ) {
			Package::log( $message, 'error', 'encryption' );
		}

		return $error;
	}

	public static function has_errors() {
		return 'yes' === get_option( 'woocommerce_shiptastic_has_encryption_error', 'no' );
	}
}
