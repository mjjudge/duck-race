<?php

declare(strict_types=1);

namespace DuckRace\Tests\Unit;

use DuckRace\Services\StripeService;

final class StripeServiceTest {

    public static function run(): void {
        $GLOBALS['duck_race_test_requests'] = [];

        $session = ( new StripeService() )->create_checkout_session( 42, 12.50, 'Duck Race — 5 ducks', 'Ref #42' );
        self::assert_true( 'https://checkout.stripe.com/c/pay/cs_1' === $session['checkout_url'], 'Buyer should be sent to Stripe.' );

        $body    = $GLOBALS['duck_race_test_requests'][0]['body'];
        $message = (string) ( $body['custom_text[submit][message]'] ?? '' );
        self::assert_true( str_starts_with( $message, '**Your bank may ask you to approve this payment.**' ), 'Stripe page should warn about bank approval.' );
        self::assert_true( strlen( $message ) <= 1200, 'Stripe refuses custom text over 1200 characters.' );
        self::assert_true( '1250' === $body['line_items[0][price_data][unit_amount]'], 'Amount should be unchanged, in pence.' );
        self::assert_true( '42' === $body['metadata[purchase_id]'], 'Purchase id should still be sent.' );
        self::assert_true( '' === $session['error'], 'A started checkout has no error.' );

        // DR-241: when Stripe cannot start a checkout there is no page to send the buyer to.
        $GLOBALS['duck_race_test_reply'] = [ 'code' => 400, 'body' => '{"error":{"message":"Bad thing"}}' ];
        self::assert_no_checkout( 'Bad thing' );
        $GLOBALS['duck_race_test_reply'] = [ 'code' => 502, 'body' => '<html>' ];
        self::assert_no_checkout( 'HTTP 502' );
        $GLOBALS['duck_race_test_reply'] = new class( 'timed out' ) extends \RuntimeException {
            public function get_error_message(): string {
                return $this->getMessage();
            }
        };
        self::assert_no_checkout( 'timed out' );
        unset( $GLOBALS['duck_race_test_reply'] );
        $GLOBALS['duck_race_test_key'] = '';
        self::assert_no_checkout( 'no Stripe secret key' );
        unset( $GLOBALS['duck_race_test_key'] );
    }

    private static function assert_no_checkout( string $why ): void {
        $session = ( new StripeService() )->create_checkout_session( 43, 5.0, 'Duck Race — 2 ducks' );
        self::assert_true( '' === $session['checkout_url'] && '' === $session['session_id'], "No page to send the buyer to: {$why}." );
        self::assert_true( str_contains( $session['error'], $why ), "The log should say why: {$why}." );
    }

    private static function assert_true( bool $condition, string $message ): void {
        if ( ! $condition ) {
            throw new \RuntimeException( $message );
        }
    }
}
