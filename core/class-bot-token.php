<?php
/**
 * @copyright (c) 2026.
 * @author            Alan Fuller (support@fullworks)
 * @licence           GPL V3 https://www.gnu.org/licenses/gpl-3.0.en.html
 * @link                  https://fullworks.net
 *
 * This file is part of Fullworks Anti Spam.
 *
 *     Fullworks Anti Spam is free software: you can redistribute it and/or modify
 *     it under the terms of the GNU General Public License as published by
 *     the Free Software Foundation, either version 3 of the License, or
 *     (at your option) any later version.
 *
 *     Fullworks Anti Spam is distributed in the hope that it will be useful,
 *     but WITHOUT ANY WARRANTY; without even the implied warranty of
 *     MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *     GNU General Public License for more details.
 *
 *     You should have received a copy of the GNU General Public License
 *     along with   Fullworks Anti Spam.  https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 *
 */

namespace Fullworks_Anti_Spam\Core;

/**
 * Short-lived, single-use token for the bot check (AS-114).
 *
 * Format "{issued}.{nonce}.{sig}": issue time, 16 hex nonce, and the first 32
 * hex of an HMAC over both. Hex and '.' only, so it passes through jQuery
 * serialize() (Fluent's $_POST['data']) unencoded. It is only ever handed out
 * by the uncached fwas_get_keys AJAX call, never written into page HTML.
 */
class Bot_Token {

	/** @var array<string, string> Results already given in this request, by token. */
	private static $request_memo = array();

	/** @var string */
	private $secret;

	/** @var callable */
	private $clock;

	/** @var callable ( string $nonce, int $ttl ): bool, true if the nonce was already used; marks it used. */
	private $seen;

	/**
	 * @param string        $secret HMAC key.
	 * @param callable|null $clock  Returns the current Unix time.
	 * @param callable|null $seen   Single-use store, see $seen.
	 */
	public function __construct( $secret, $clock = null, $seen = null ) {
		$this->secret = (string) $secret;
		$this->clock  = $clock ? $clock : 'time';
		$this->seen   = $seen ? $seen : array( __CLASS__, 'seen_in_transients' );
	}

	/**
	 * The site's token service, keyed on its nonce salt.
	 *
	 * @return Bot_Token
	 */
	public static function for_site() {
		return new self( wp_salt( 'nonce' ) . 'fwas-bot' );
	}

	public static function reset_request_memo() {
		self::$request_memo = array();
	}

	/**
	 * @return string
	 */
	public function issue() {
		$issued = (int) call_user_func( $this->clock );
		try {
			$nonce = bin2hex( random_bytes( 8 ) );
		} catch ( \Exception $e ) {
			// No system entropy source: still hand out a token rather than fatal the endpoint.
			$nonce = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 16 );
		}

		return $issued . '.' . $nonce . '.' . $this->sign( $issued, $nonce );
	}

	/**
	 * @param mixed $token      The posted value.
	 * @param bool  $single_use Record the nonce and refuse a reuse. Off while the
	 *                          token is only logged, so the free install base does
	 *                          not write a row per submission for no decision.
	 *
	 * @return string ok, missing, malformed, bad_signature, too_young, expired or used.
	 */
	public function check( $token, $single_use = true ) {
		if ( null === $token || '' === $token ) {
			return 'missing';
		}
		if ( ! is_string( $token ) || ! preg_match( '/^([1-9]\d{0,11})\.([0-9a-f]{16})\.([0-9a-f]{32})\z/', $token, $m ) ) {
			return 'malformed';
		}
		if ( isset( self::$request_memo[ $token ] ) ) {
			return self::$request_memo[ $token ];
		}
		list( , $issued, $nonce, $sig ) = $m;
		if ( ! hash_equals( $this->sign( (int) $issued, $nonce ), $sig ) ) {
			return 'bad_signature';
		}
		$age     = (int) call_user_func( $this->clock ) - (int) $issued;
		$max_age = (int) apply_filters( 'fwas_bot_token_max_age', 4 * 3600 );
		if ( $age < (int) apply_filters( 'fwas_bot_token_min_age', 2 ) ) {
			$result = 'too_young';
		} elseif ( $age > $max_age ) {
			$result = 'expired';
		} else {
			$result = ( $single_use && call_user_func( $this->seen, $nonce, $max_age ) ) ? 'used' : 'ok';
		}
		self::$request_memo[ $token ] = $result;

		return $result;
	}

	/**
	 * The token as posted: its own field, or inside Fluent's serialised $_POST['data'].
	 *
	 * @param array  $post The request's POST array.
	 * @param string $name The token field name.
	 *
	 * @return string
	 */
	public static function from_post( $post, $name ) {
		if ( isset( $post[ $name ] ) ) {
			return is_string( $post[ $name ] ) ? $post[ $name ] : '';
		}
		if ( isset( $post['data'] ) && is_string( $post['data'] ) ) {
			parse_str( $post['data'], $data );
			if ( isset( $data[ $name ] ) && is_string( $data[ $name ] ) ) {
				return $data[ $name ];
			}
		}

		return '';
	}

	/**
	 * @param string $nonce
	 * @param int    $ttl
	 *
	 * @return bool
	 */
	public static function seen_in_transients( $nonce, $ttl ) {
		$key = 'fwas_t_' . $nonce;
		if ( false !== get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, $ttl );

		return false;
	}

	private function sign( $issued, $nonce ) {
		return substr( hash_hmac( 'sha256', $issued . '.' . $nonce, $this->secret ), 0, 32 );
	}
}
