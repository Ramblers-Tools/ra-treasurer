<?php

/**
 * 17/12/26 RH created - the few Stripe API calls card payments need
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

use Joomla\CMS\Http\HttpFactory;

/**
 * Calls the Stripe API directly over HTTPS, so the package doesn't need to
 * bundle the stripe-php library. Only Checkout Sessions are used: Stripe hosts
 * the payment page, so card details never reach this site.
 */
final class StripeClient {

    private const API_BASE = 'https://api.stripe.com/v1/';

    // Pinned so a change to the account's default API version can't change what we get back
    private const API_VERSION = '2024-06-20';

    private string $secretKey;

    public function __construct(string $secretKey) {
        $this->secretKey = $secretKey;
    }

    /**
     * @return  array  The new session; its 'url' is Stripe's payment page
     */
    public function createCheckoutSession(array $params): array {
        return $this->request('POST', 'checkout/sessions', $params);
    }

    public function retrieveCheckoutSession(string $sessionId): array {
        return $this->request('GET', 'checkout/sessions/' . rawurlencode($sessionId));
    }

    /**
     * Stops an unpaid session from being paid, e.g. when the member starts again
     */
    public function expireCheckoutSession(string $sessionId): array {
        return $this->request('POST', 'checkout/sessions/' . rawurlencode($sessionId) . '/expire');
    }

    public static function isSessionId(string $value): bool {
        return (bool) preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $value);
    }

    private function request(string $method, string $path, array $params = []): array {
        $headers = [
            'Authorization' => 'Bearer ' . $this->secretKey,
            'Stripe-Version' => self::API_VERSION,
        ];
        $http = HttpFactory::getHttp();
        $url = self::API_BASE . $path;

        if ($method === 'GET') {
            $response = $http->get($url, $headers, 30);
        } else {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $response = $http->post($url, http_build_query($params, '', '&'), $headers, 30);
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data)) {
            throw new \RuntimeException('Stripe returned an unreadable response (HTTP ' . $status . ')');
        }

        if ($status >= 400) {
            $message = $data['error']['message'] ?? ('HTTP ' . $status);
            throw new \RuntimeException('Stripe API error: ' . $message);
        }

        return $data;
    }

}
