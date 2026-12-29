<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stripe said no: getCode() is the HTTP status. Or nobody knows whether it did what was asked: getCode() is 0. */
final class MMI_Stripe_Error extends RuntimeException {}
