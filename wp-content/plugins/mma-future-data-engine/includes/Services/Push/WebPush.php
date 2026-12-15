<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Message encryption (RFC 8291, aes128gcm) and the sender's VAPID signature (RFC 8292), on PHP's OpenSSL alone.
 * Keys travel as base64url: a public key is the 65-byte uncompressed P-256 point, a private key its 32-byte scalar.
 */
final class WebPush {
	/** DER prefix of a P-256 SubjectPublicKeyInfo; the 65-byte point follows. */
	private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
	/** Record size written into the header. One record carries the whole message. */
	private const RECORD_SIZE = 4096;
	/** Longest plaintext that keeps the body within the 4096 bytes every push service accepts: 4096 - 86 header - 16 tag - 1 delimiter. */
	public const MAX_PLAINTEXT = 3993;

	public static function b64u_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	public static function b64u_decode( string $text ): string {
		$text = strtr( preg_replace( '/\s+/', '', $text ), '-_', '+/' );
		$bytes = base64_decode( $text . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true );
		if ( false === $bytes ) { throw new \InvalidArgumentException( 'Invalid base64url value.' ); }
		return $bytes;
	}

	/** @return array{public:string,private:string} A new key pair, base64url. */
	public static function generate_keys(): array {
		$key = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		if ( ! $key ) { throw new \RuntimeException( 'OpenSSL could not create a P-256 key.' ); }
		$ec = openssl_pkey_get_details( $key )['ec'] ?? array();
		return array(
			'public'  => self::b64u_encode( self::point( (string) ( $ec['x'] ?? '' ), (string) ( $ec['y'] ?? '' ) ) ),
			'private' => self::b64u_encode( self::pad32( (string) ( $ec['d'] ?? '' ) ) ),
		);
	}

	/**
	 * The encrypted body for one device.
	 *
	 * @param string      $ua_public Device public key (p256dh), base64url.
	 * @param string      $auth      Device authentication secret, base64url.
	 * @param string|null $salt      16 random bytes; fixed only by tests.
	 * @param array|null  $sender    Ephemeral sender key as array( public raw 65 bytes, private raw 32 bytes ); fixed only by tests.
	 */
	public static function encrypt( string $plaintext, string $ua_public, string $auth, ?string $salt = null, ?array $sender = null ): string {
		if ( strlen( $plaintext ) > self::MAX_PLAINTEXT ) { throw new \LengthException( 'Push payload is too long.' ); }
		$ua_public = self::b64u_decode( $ua_public );
		$auth      = self::b64u_decode( $auth );
		if ( 65 !== strlen( $ua_public ) || "\x04" !== $ua_public[0] ) { throw new \InvalidArgumentException( 'The device key is not an uncompressed P-256 point.' ); }
		if ( 16 !== strlen( $auth ) ) { throw new \InvalidArgumentException( 'The device authentication secret must be 16 bytes.' ); }
		$salt = $salt ?? random_bytes( 16 );
		if ( null === $sender ) {
			$key = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
			if ( ! $key ) { throw new \RuntimeException( 'OpenSSL could not create a P-256 key.' ); }
			$ec        = openssl_pkey_get_details( $key )['ec'];
			$as_public = self::point( $ec['x'], $ec['y'] );
			$as_secret = $key;
		} else {
			$as_public = $sender[0];
			$as_secret = openssl_pkey_get_private( self::private_pem( $sender[1], $sender[0] ) );
		}
		$peer = openssl_pkey_get_public( self::public_pem( $ua_public ) );
		$ecdh = $peer && $as_secret ? openssl_pkey_derive( $peer, $as_secret, 32 ) : false;
		if ( false === $ecdh || '' === $ecdh ) { throw new \RuntimeException( 'ECDH key agreement failed.' ); }
		$ecdh = self::pad32( $ecdh );

		$ikm   = hash_hkdf( 'sha256', $ecdh, 32, "WebPush: info\x00" . $ua_public . $as_public, $auth );
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt );
		$tag   = '';
		$cipher = openssl_encrypt( $plaintext . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
		if ( false === $cipher ) { throw new \RuntimeException( 'AES-GCM encryption failed.' ); }
		return $salt . pack( 'N', self::RECORD_SIZE ) . chr( 65 ) . $as_public . $cipher . $tag;
	}

	/** The Authorization header value for one push service origin. */
	public static function vapid_authorization( string $audience, string $subject, int $expires, string $public, string $private ): string {
		$header  = self::b64u_encode( (string) wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$claims  = self::b64u_encode( (string) wp_json_encode( array( 'aud' => $audience, 'exp' => $expires, 'sub' => $subject ), JSON_UNESCAPED_SLASHES ) );
		$input   = $header . '.' . $claims;
		$key     = openssl_pkey_get_private( self::private_pem( self::b64u_decode( $private ), self::b64u_decode( $public ) ) );
		$der     = '';
		if ( ! $key || ! openssl_sign( $input, $der, $key, OPENSSL_ALGO_SHA256 ) ) { throw new \RuntimeException( 'VAPID signing failed.' ); }
		return 'vapid t=' . $input . '.' . self::b64u_encode( self::der_to_raw( $der ) ) . ', k=' . $public;
	}

	/** The scheme and host a VAPID token names: the push service, never the site. */
	public static function audience( string $endpoint ): string {
		$parts = wp_parse_url( $endpoint );
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
	}

	/**
	 * Proves on this host that OpenSSL can do everything sending needs and that the configured keys are a pair.
	 *
	 * @return array<string,bool|string> Each check and whether it passed; 'ok' sums them up.
	 */
	public static function self_test( string $public = '', string $private = '' ): array {
		$checks = array(
			'openssl'     => extension_loaded( 'openssl' ),
			'ecdh'        => function_exists( 'openssl_pkey_derive' ),
			'p256'        => function_exists( 'openssl_get_curve_names' ) && in_array( 'prime256v1', (array) openssl_get_curve_names(), true ),
			'aes128gcm'   => in_array( 'aes-128-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true ),
			'hkdf'        => function_exists( 'hash_hkdf' ),
		);
		try { $checks['rfc8291'] = self::encrypt( 'When I grow up, I want to be a watermelon', 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'BTBZMqHH6r4Tts7J_aSIgg', self::b64u_decode( 'DGv6ra1nlYgDCS1FRnbzlw' ), array( self::b64u_decode( 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8' ), self::b64u_decode( 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw' ) ) ) === self::b64u_decode( self::RFC8291_RESULT ); }
		catch ( \Throwable $e ) { $checks['rfc8291'] = false; }
		if ( '' !== $public || '' !== $private ) {
			try { $checks['key_pair'] = self::verify_pair( $public, $private ); } catch ( \Throwable $e ) { $checks['key_pair'] = false; }
		}
		$checks['ok'] = ! in_array( false, $checks, true );
		return $checks;
	}

	/** The body RFC 8291 section 5 prints for its example. */
	public const RFC8291_RESULT = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';

	/** Signs with the private key and checks the signature with the public one. */
	public static function verify_pair( string $public, string $private ): bool {
		$public_raw = self::b64u_decode( $public );
		$private_key = openssl_pkey_get_private( self::private_pem( self::b64u_decode( $private ), $public_raw ) );
		$public_key  = openssl_pkey_get_public( self::public_pem( $public_raw ) );
		$signature   = '';
		if ( ! $private_key || ! $public_key || ! openssl_sign( 'mmaf-push-key-check', $signature, $private_key, OPENSSL_ALGO_SHA256 ) ) { return false; }
		return 1 === openssl_verify( 'mmaf-push-key-check', $signature, $public_key, OPENSSL_ALGO_SHA256 );
	}

	public static function public_pem( string $point ): string {
		if ( 65 !== strlen( $point ) ) { throw new \InvalidArgumentException( 'A P-256 public key has 65 bytes.' ); }
		return self::pem( 'PUBLIC KEY', hex2bin( self::SPKI_PREFIX ) . $point );
	}

	/** SEC1 ECPrivateKey with the curve and the public point, the form OpenSSL 1.1 and 3 both read. */
	public static function private_pem( string $scalar, string $point ): string {
		if ( 32 !== strlen( $scalar ) || 65 !== strlen( $point ) ) { throw new \InvalidArgumentException( 'A P-256 private key has 32 bytes.' ); }
		$der = hex2bin( '30770201010420' ) . $scalar . hex2bin( 'a00a06082a8648ce3d030107a144034200' ) . $point;
		return self::pem( 'EC PRIVATE KEY', $der );
	}

	/** OpenSSL signs ECDSA as a DER sequence of two integers; JWS wants them as 32 + 32 raw bytes. */
	public static function der_to_raw( string $der ): string {
		$offset = 0;
		if ( "\x30" !== ( $der[ $offset++ ] ?? '' ) ) { throw new \InvalidArgumentException( 'Not a DER sequence.' ); }
		$length = ord( $der[ $offset++ ] );
		if ( $length & 0x80 ) { $offset += $length & 0x7f; }
		$raw = '';
		for ( $i = 0; $i < 2; $i++ ) {
			if ( "\x02" !== ( $der[ $offset++ ] ?? '' ) ) { throw new \InvalidArgumentException( 'Not a DER integer.' ); }
			$size  = ord( $der[ $offset++ ] );
			$raw  .= self::pad32( ltrim( substr( $der, $offset, $size ), "\x00" ) );
			$offset += $size;
		}
		return $raw;
	}

	private static function point( string $x, string $y ): string {
		return "\x04" . self::pad32( $x ) . self::pad32( $y );
	}

	private static function pad32( string $bytes ): string {
		if ( strlen( $bytes ) > 32 ) { throw new \InvalidArgumentException( 'Value is longer than 32 bytes.' ); }
		return str_pad( $bytes, 32, "\x00", STR_PAD_LEFT );
	}

	private static function pem( string $label, string $der ): string {
		return "-----BEGIN $label-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END $label-----\n";
	}
}
