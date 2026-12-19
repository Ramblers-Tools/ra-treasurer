<?php

/**
 * @package    com_ra_treasurer
 */

namespace Ramblers\Component\Ra_treasurer\Administrator\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\FormField;
use Joomla\CMS\Uri\Uri;

/**
 * Options page help for the Stripe webhook: this site's own webhook URL
 * and links straight to the Stripe dashboard pages where it is added.
 */
class StripewebhookField extends FormField
{
    protected $type = 'Stripewebhook';

    protected function getInput()
    {
        $url = rtrim(Uri::root(), '/') . '/index.php?option=com_ra_treasurer&task=stripe.webhook';
        $e = static fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<div class="small">'
            . '<p>In the Stripe dashboard, add a webhook endpoint (an event destination) for this URL:<br>'
            . '<code style="user-select: all;">' . $e($url) . '</code></p>'
            . '<p>Listen for <code>checkout.session.completed</code> and '
            . '<code>checkout.session.async_payment_succeeded</code>, then paste the endpoint\'s signing secret below.</p>'
            . '<p>Do this once in each mode:<br>'
            . 'Test: <a href="https://dashboard.stripe.com/test/webhooks" target="_blank" rel="noopener noreferrer">https://dashboard.stripe.com/test/webhooks</a><br>'
            . 'Live: <a href="https://dashboard.stripe.com/webhooks" target="_blank" rel="noopener noreferrer">https://dashboard.stripe.com/webhooks</a></p>'
            . '<p>API keys: <a href="https://dashboard.stripe.com/test/apikeys" target="_blank" rel="noopener noreferrer">test</a>, '
            . '<a href="https://dashboard.stripe.com/apikeys" target="_blank" rel="noopener noreferrer">live</a>.</p>'
            . '</div>';
    }
}
