<?php
/** Web Push encryption against the RFC 8291 example, and VAPID signatures checked with the public key. No database, no network. */
namespace {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function wp_parse_url( $url ) { return parse_url( $url ); }
	require ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/Services/Push/WebPush.php';

	use MMAF\DataEngine\Services\Push\WebPush;

	function push_check( bool $ok, string $label ): void {
		if ( ! $ok ) { throw new RuntimeException( $label ); }
		echo "PASS: $label\n";
	}

	$b = static fn( string $v ): string => WebPush::b64u_decode( $v );

	// RFC 8291, section 5 and appendix A.
	$ua_public = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
	$auth      = 'BTBZMqHH6r4Tts7J_aSIgg';
	$salt      = $b( 'DGv6ra1nlYgDCS1FRnbzlw' );
	$sender    = array( $b( 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8' ), $b( 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw' ) );
	$body      = WebPush::encrypt( 'When I grow up, I want to be a watermelon', $ua_public, $auth, $salt, $sender );
	push_check( WebPush::b64u_encode( $body ) === WebPush::RFC8291_RESULT, 'The RFC 8291 example encrypts to the published body' );
	push_check( 86 === strlen( $body ) - strlen( 'When I grow up, I want to be a watermelon' ) - 1 - 16, 'The header is 86 bytes: salt, record size, key length and the sender key' );

	// The receiver's side of the same message: derive the keys from ua_private and decrypt.
	$ua_private = $b( 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94' );
	$decrypt = static function ( string $body, string $ua_public_raw, string $ua_private_raw, string $auth_raw ): string {
		$salt = substr( $body, 0, 16 ); $idlen = ord( $body[20] ); $as_public = substr( $body, 21, $idlen ); $rest = substr( $body, 21 + $idlen );
		$ecdh = openssl_pkey_derive( openssl_pkey_get_public( WebPush::public_pem( $as_public ) ), openssl_pkey_get_private( WebPush::private_pem( $ua_private_raw, $ua_public_raw ) ), 32 );
		$ikm = hash_hkdf( 'sha256', $ecdh, 32, "WebPush: info\x00" . $ua_public_raw . $as_public, $auth_raw );
		$cek = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt );
		$plain = openssl_decrypt( substr( $rest, 0, -16 ), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr( $rest, -16 ) );
		return false === $plain ? '' : substr( $plain, 0, strrpos( $plain, "\x02" ) );
	};
	push_check( 'When I grow up, I want to be a watermelon' === $decrypt( $body, $b( $ua_public ), $ua_private, $b( $auth ) ), 'The receiver decrypts the RFC example' );

	// A real send uses a fresh salt and sender key each time, and the receiver still reads it.
	$payload = json_encode( array( 'title' => 'Fight announced', 'body' => 'Doe vs Roe · KSW 101 · Sat, Jan 17', 'url' => 'https://example.test/calendar/' ) );
	$one = WebPush::encrypt( $payload, $ua_public, $auth ); $two = WebPush::encrypt( $payload, $ua_public, $auth );
	push_check( $one !== $two && substr( $one, 0, 16 ) !== substr( $two, 0, 16 ), 'Every message gets its own salt and sender key' );
	push_check( $payload === $decrypt( $one, $b( $ua_public ), $ua_private, $b( $auth ) ), 'A message with a random key decrypts to its JSON' );

	$refused = static function ( callable $call ): bool { try { $call(); return false; } catch ( \Throwable $e ) { return true; } };
	push_check( $refused( static fn() => WebPush::encrypt( str_repeat( 'x', WebPush::MAX_PLAINTEXT + 1 ), $ua_public, $auth ) ), 'A payload that would not fit in 4096 bytes is refused' );
	push_check( 4096 === strlen( WebPush::encrypt( str_repeat( 'x', WebPush::MAX_PLAINTEXT ), $ua_public, $auth ) ), 'The longest payload makes a body of exactly 4096 bytes' );
	push_check( $refused( static fn() => WebPush::encrypt( 'x', substr( $ua_public, 0, 40 ), $auth ) ), 'A truncated device key is refused' );
	push_check( $refused( static fn() => WebPush::encrypt( 'x', $ua_public, 'AAAA' ) ), 'A short authentication secret is refused' );

	// VAPID: a fresh key pair, a token for one push service, and a signature the public key verifies.
	$keys = WebPush::generate_keys();
	push_check( 87 === strlen( $keys['public'] ) && 43 === strlen( $keys['private'] ) && "\x04" === $b( $keys['public'] )[0], 'Generated keys have the base64url lengths of a P-256 pair' );
	push_check( WebPush::verify_pair( $keys['public'], $keys['private'] ), 'A generated pair signs and verifies' );
	$other = WebPush::generate_keys();
	push_check( ! WebPush::verify_pair( $keys['public'], $other['private'] ), 'Halves of two different pairs are told apart' );

	$audience = WebPush::audience( 'https://fcm.googleapis.com/fcm/send/abc:def' );
	push_check( 'https://fcm.googleapis.com' === $audience, 'The VAPID audience is the push service origin' );
	$header = WebPush::vapid_authorization( $audience, 'mailto:push@example.test', 1900000000, $keys['public'], $keys['private'] );
	push_check( 1 === preg_match( '/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header, $m ), 'The Authorization header has the vapid t= and k= form' );
	$claims = json_decode( $b( $m[2] ), true );
	push_check( 'https://fcm.googleapis.com' === $claims['aud'] && 1900000000 === $claims['exp'] && 'mailto:push@example.test' === $claims['sub'], 'The token names the audience, expiry and contact' );
	push_check( array( 'typ' => 'JWT', 'alg' => 'ES256' ) === json_decode( $b( $m[1] ), true ) && $keys['public'] === $m[4], 'The token is an ES256 JWT sent with the public key' );
	$raw = $b( $m[3] );
	push_check( 64 === strlen( $raw ), 'The signature is 64 raw bytes' );
	$der_int = static function ( string $v ): string { $v = ltrim( $v, "\x00" ); if ( '' === $v || ord( $v[0] ) & 0x80 ) { $v = "\x00" . $v; } return "\x02" . chr( strlen( $v ) ) . $v; };
	$der = $der_int( substr( $raw, 0, 32 ) ) . $der_int( substr( $raw, 32 ) ); $der = "\x30" . chr( strlen( $der ) ) . $der;
	push_check( 1 === openssl_verify( $m[1] . '.' . $m[2], $der, openssl_pkey_get_public( WebPush::public_pem( $b( $keys['public'] ) ) ), OPENSSL_ALGO_SHA256 ), 'The public key verifies the signature' );

	// der_to_raw keeps short integers at 32 bytes.
	push_check( str_repeat( "\x00", 31 ) . "\x01" . str_repeat( "\x00", 31 ) . "\x7f" === WebPush::der_to_raw( "\x30\x06\x02\x01\x01\x02\x01\x7f" ), 'Short signature integers are padded to 32 bytes' );

	$test = WebPush::self_test( $keys['public'], $keys['private'] );
	push_check( true === $test['ok'] && true === $test['rfc8291'] && true === $test['key_pair'], 'The host self-test passes with a valid pair' );
	push_check( false === WebPush::self_test( $keys['public'], $other['private'] )['ok'], 'The host self-test fails with mismatched keys' );

	echo "All push encryption checks passed.\n";
}
