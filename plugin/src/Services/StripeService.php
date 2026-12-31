<?php

namespace DuckRace\Services;

defined( 'ABSPATH' ) || exit;

class StripeService {

    /**
     * Start a Stripe Checkout Session. If Stripe cannot start one, 'error' says why (for
     * the admin log, not the buyer) and there is nowhere to send the buyer to pay (DR-241).
     *
     * @return array{session_id:string, checkout_url:string, error:string}
     */
    public function create_checkout_session( int $purchase_id, float $amount_gbp, string $description, string $payment_ref = '' ): array {
        $settings = get_option( 'duck_race_settings', [] );
        $secret_key = (string) ( $settings['stripe_secret_key'] ?? '' );

        if ( '' === $secret_key ) {
            return $this->no_session( 'no Stripe secret key is saved in Settings' );
        }

        $success_slug = (string) ( $settings['success_page_slug'] ?? 'duck-race-success' );
        $failure_slug = (string) ( $settings['failure_page_slug'] ?? 'duck-race-failure' );
        $currency     = strtolower( (string) ( $settings['currency_code'] ?? 'gbp' ) );

        $success_url = add_query_arg( [ 'purchase_id' => $purchase_id ], home_url( '/' . $success_slug ) );
        $cancel_url  = add_query_arg( [ 'purchase_id' => $purchase_id ], home_url( '/' . $failure_slug ) );

        $body = [
            'mode' => 'payment',
            'success_url' => $success_url,
            'cancel_url' => $cancel_url,
            'client_reference_id' => (string) $purchase_id,
            'metadata[purchase_id]' => (string) $purchase_id,
            'payment_intent_data[description]' => $payment_ref ?: $description,
            // Shown by Stripe beside its Pay button; ** is bold. The bank's own approval
            // screen can't be changed, so warn buyers before they reach it (DR-240).
            'custom_text[submit][message]' => __( '**Your bank may ask you to approve this payment.** Have your phone ready: check your banking app or your text messages, and keep this page open until the payment has gone through.', 'duck-race' ),
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => $currency,
            'line_items[0][price_data][product_data][name]' => $description,
            'line_items[0][price_data][unit_amount]' => (string) max( 1, (int) round( $amount_gbp * 100 ) ),
        ];

        $response = wp_remote_post(
            'https://api.stripe.com/v1/checkout/sessions',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $secret_key,
                ],
                'body' => $body,
                'timeout' => 20,
            ]
        );

        if ( is_wp_error( $response ) ) {
            return $this->no_session( 'could not reach Stripe: ' . $response->get_error_message() );
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $status || ! is_array( $decoded ) || empty( $decoded['id'] ) || empty( $decoded['url'] ) ) {
            $reason = is_array( $decoded ) ? (string) ( $decoded['error']['message'] ?? '' ) : '';
            return $this->no_session( sprintf( 'Stripe refused (HTTP %d) %s', $status, sanitize_text_field( $reason ) ) );
        }

        return [
            'session_id' => sanitize_text_field( (string) $decoded['id'] ),
            'checkout_url' => esc_url_raw( (string) $decoded['url'] ),
            'error' => '',
        ];
    }

    /**
     * @return array{session_id:string, checkout_url:string, error:string}
     */
    private function no_session( string $error ): array {
        return [
            'session_id' => '',
            'checkout_url' => '',
            'error' => $error,
        ];
    }

    public function verify_webhook_signature( string $raw_body, string $provided_signature, string $secret ): bool {
        if ( '' === $secret || '' === $provided_signature || '' === $raw_body ) {
            return false;
        }

        $parts = [];
        foreach ( explode( ',', $provided_signature ) as $segment ) {
            [ $k, $v ] = array_pad( explode( '=', trim( $segment ), 2 ), 2, '' );
            $parts[ $k ] = $v;
        }

        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';
        if ( '' === $timestamp || '' === $signature ) {
            return false;
        }

        $signed_payload = $timestamp . '.' . $raw_body;
        $expected = hash_hmac( 'sha256', $signed_payload, $secret );

        return hash_equals( $expected, $signature );
    }
}
