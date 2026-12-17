<?php

/**
 * 17/12/26 RH created - checks the Stripe-Signature header on webhook calls
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

/**
 * Verifies that a webhook call really came from Stripe.
 *
 * Stripe signs each call with the endpoint's signing secret (whsec_...). The
 * Stripe-Signature header looks like "t=1700000000,v1=abc...,v1=def...": t is
 * the time it was signed and each v1 is an HMAC-SHA256 of "<t>.<raw body>".
 * See https://docs.stripe.com/webhooks#verify-manually
 */
final class StripeSignature {

    /**
     * @param   string    $payload    The raw request body, exactly as received
     * @param   string    $header     The Stripe-Signature header
     * @param   string    $secret     The endpoint's signing secret
     * @param   int       $tolerance  Seconds either side of now that a signature is accepted
     * @param   int|null  $now        The current time (for tests)
     */
    public static function verify(string $payload, string $header, string $secret, int $tolerance = 300, ?int $now = null): bool {
        if ($payload === '' || $header === '' || $secret === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't' && ctype_digit($pair[1])) {
                $timestamp = (int) $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        $now = $now ?? time();

        if (abs($now - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

}
