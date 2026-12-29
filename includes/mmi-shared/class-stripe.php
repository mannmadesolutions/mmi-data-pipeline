<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls to Stripe, and the check of what Stripe sends us. The version is fixed, so a change on
 * Stripe's side can't change what this code reads. Used by mmi-events (tickets) and mmi-wallet (prepaid balances).
 */
final class MMI_Stripe {

	private const BASE     = 'https://api.stripe.com/v1/';
	private const API      = 'stripe';
	public const VERSION   = '2026-12-16.endive';
	private const TRIES    = 3;
	private const MAX_AGE  = 300; // Seconds a signed message stays good.

	/**
	 * @param string $key     Secret key.
	 * @param string $account The seller's account the call is about, or '' for our own.
	 * @param string $once    Same text, same call: Stripe answers a repeat without doing it again.
	 */
	public static function call( string $key, string $method, string $path, array $params = array(), string $account = '', string $once = '' ): array {
		if ( '' === $key ) {
			throw new MMI_Stripe_Error( 'No Stripe key is set.' );
		}
		$headers = array(
			'Authorization'  => 'Bearer ' . $key,
			'Stripe-Version' => self::VERSION,
		);
		if ( '' !== $account ) {
			$headers['Stripe-Account'] = $account;
		}
		if ( 'POST' === $method ) {
			// Every try of this one call carries the same mark, so a lost answer can't charge or refund twice.
			$headers['Idempotency-Key'] = '' !== $once ? $once : wp_generate_uuid4();
		}
		$code   = 0;
		$said   = '';
		$unsure = false; // A try that got no clear answer may have been carried out, whatever a later try hears.
		for ( $try = 1; $try <= self::TRIES; $try++ ) {
			MMI_API_Throttler::throttle( self::API, array( 'min_gap_ms' => 40 ) );
			$r = wp_remote_request(
				self::BASE . $path,
				array(
					'method'  => $method,
					'timeout' => 20,
					'headers' => $headers,
					'body'    => $params,
				)
			);
			if ( is_wp_error( $r ) ) {
				$unsure = true;
				$said   = $r->get_error_message();
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			$body = json_decode( (string) wp_remote_retrieve_body( $r ), true );
			if ( 200 === $code && is_array( $body ) ) {
				return $body;
			}
			$said   = (string) ( $body['error']['message'] ?? 'HTTP ' . $code );
			$unsure = $unsure || $code >= 500 || 409 === $code;
			if ( 429 === $code ) {
				MMI_API_Throttler::penalize( self::API, (int) wp_remote_retrieve_header( $r, 'retry-after' ) );
			} elseif ( $code < 500 && 409 !== $code ) {
				break;
			}
		}
		throw new MMI_Stripe_Error( $said, $unsure ? 0 : $code );
	}

	/** Closes a payment page nobody should pay on. One that is already paid or closed stays as it is. */
	public static function end_page( string $key, string $session, string $account ): void {
		try {
			self::call( $key, 'POST', 'checkout/sessions/' . $session . '/expire', array(), $account );
		} catch ( MMI_Stripe_Error $e ) {
			MMI_Logger::warn( 'A payment page could not be closed.', array( 'said' => $e->getMessage() ), 'integrations', 'MMI_Stripe' );
		}
	}

	/** The event in a signed message, or null when the signature or its age is wrong. */
	public static function event( string $body, string $signature, string $secret ): ?array {
		$time = 0;
		$sent = array();
		foreach ( explode( ',', $signature ) as $part ) {
			list( $k, $v ) = array_pad( explode( '=', trim( $part ), 2 ), 2, '' );
			if ( 't' === $k ) {
				$time = (int) $v;
			} elseif ( 'v1' === $k ) {
				$sent[] = $v;
			}
		}
		if ( '' === $secret || abs( time() - $time ) > self::MAX_AGE ) {
			return null;
		}
		$right = hash_hmac( 'sha256', $time . '.' . $body, $secret );
		foreach ( $sent as $one ) {
			if ( hash_equals( $right, $one ) ) {
				$event = json_decode( $body, true );
				return is_array( $event ) ? $event : null;
			}
		}
		return null;
	}
}
