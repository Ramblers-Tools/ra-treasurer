<?php

/**
 * 17/12/26 RH created - Stripe settings from the component Options
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\Registry\Registry;

/**
 * The Stripe settings for this site, from RA Treasurer's Options (Stripe tab).
 *
 * Each group's site has its own Stripe account, so these are entered per site.
 * A key is only used if it matches the chosen mode (sk_test_/rk_test_ in test
 * mode, sk_live_/rk_live_ in live mode), so a live key can't be used by mistake
 * while testing, or the other way round.
 */
final class StripeSettings {

    private Registry $params;

    public function __construct(?Registry $params = null) {
        $this->params = $params ?? ComponentHelper::getParams('com_ra_treasurer');
    }

    public static function load(): self {
        return new self();
    }

    /**
     * True when card payments are switched on with a usable secret key and webhook
     * signing secret: without the webhook, a member who closes the Stripe page
     * before returning would be charged without the booking being marked paid
     */
    public function isEnabled(): bool {
        return (int) $this->params->get('stripe_enabled', 0) === 1 && $this->secretKey() !== '' && $this->webhookSecret() !== '';
    }

    public function isLive(): bool {
        return $this->params->get('stripe_mode', 'test') === 'live';
    }

    public function secretKey(): string {
        $mode = $this->isLive() ? 'live' : 'test';
        $key = trim((string) $this->params->get('stripe_' . $mode . '_secret_key', ''));

        if (strpos($key, 'sk_' . $mode . '_') !== 0 && strpos($key, 'rk_' . $mode . '_') !== 0) {
            return '';
        }

        return $key;
    }

    public function webhookSecret(): string {
        $mode = $this->isLive() ? 'live' : 'test';
        $secret = trim((string) $this->params->get('stripe_' . $mode . '_webhook_secret', ''));

        return strpos($secret, 'whsec_') === 0 ? $secret : '';
    }

    /**
     * Who is told about card payments that need a refund (paid twice, or for a
     * cancelled booking). Falls back to the site's own email address.
     */
    public function notifyEmail(): string {
        return trim((string) $this->params->get('stripe_notify_email', ''));
    }

}
