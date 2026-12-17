<?php

/**
 * 17/12/26 RH created - pay for a confirmed booking by card through Stripe Checkout
 */

namespace Ramblers\Component\Ra_treasurer\Site\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Ramblers\Component\Ra_treasurer\Site\Service\CardPayment;
use Ramblers\Component\Ra_treasurer\Site\Service\PaymentConfirmation;
use Ramblers\Component\Ra_treasurer\Site\Service\StripeClient;
use Ramblers\Component\Ra_treasurer\Site\Service\StripeSettings;
use Ramblers\Component\Ra_treasurer\Site\Service\StripeSignature;

/**
 * Tasks:
 *   stripe.checkout  POST from the member's booking page: sends them to Stripe to pay
 *   stripe.success   Stripe sends the member back here after paying
 *   stripe.cancel    Stripe sends the member back here if they don't pay
 *   stripe.webhook   Stripe calls this when a payment completes (set up in the Stripe dashboard)
 *
 * The webhook is what marks bookings paid. The success page also checks the
 * payment with Stripe and records it, so the booking shows as paid straight
 * away even if the webhook is slow; recording twice is harmless.
 */
class StripeController extends BaseController {

    private ?CardPayment $cardPayment = null;

    public function checkout(): void {
        $app = $this->app;
        $user = $app->getIdentity();
        $bookingId = (int) $this->input->post->getInt('booking_id', 0);
        $itemId = (int) $this->input->post->getInt('Itemid', 0);
        $back = $this->bookingUrl($bookingId, $itemId);

        if ($user->guest || (int) $user->id < 1) {
            $app->enqueueMessage('Please log in to pay for your booking.', 'warning');
            $this->setRedirect($back);
            return;
        }

        $this->checkToken();

        $settings = StripeSettings::load();

        if (!$settings->isEnabled()) {
            $app->enqueueMessage('Card payments are not available at the moment.', 'warning');
            $this->setRedirect($back);
            return;
        }

        $booking = $this->cardPayment()->loadBooking($bookingId);

        if ($booking === null || (int) $booking->user_id !== (int) $user->id) {
            $app->enqueueMessage('Booking not found.', 'warning');
            $this->setRedirect($back);
            return;
        }

        $reason = CardPayment::whyNotPayable($booking, $this->today());

        if ($reason !== '') {
            $app->enqueueMessage($reason, 'warning');
            $this->setRedirect($back);
            return;
        }

        $client = new StripeClient($settings->secretKey());

        // An earlier unpaid attempt can't be paid as well as this one
        if (!empty($booking->stripe_session_id) && StripeClient::isSessionId($booking->stripe_session_id)) {
            try {
                $client->expireCheckoutSession($booking->stripe_session_id);
            } catch (\Throwable $exception) {
                // Already expired or completed: nothing to do
            }
        }

        $root = Uri::root();
        $returnQuery = '&booking_id=' . (int) $booking->id . ($itemId > 0 ? '&Itemid=' . $itemId : '');
        $title = trim((string) $booking->title) !== '' ? (string) $booking->title : 'Event';
        $eventDate = HTMLHelper::_('date', $booking->event_date, 'D d M Y');
        $reference = 'Booking ' . (int) $booking->id . '/' . (int) $booking->event_id;

        $params = [
            'mode' => 'payment',
            'client_reference_id' => (string) $booking->id,
            // One line: the fee per place x the number of places (the member plus any guests)
            'line_items' => [
                [
                    'quantity' => (int) $booking->num_places,
                    'price_data' => [
                        'currency' => 'gbp',
                        'unit_amount' => CardPayment::unitAmountPence($booking->fee_per_place),
                        'product_data' => [
                            'name' => $title . ' (' . $eventDate . ')',
                            'description' => $reference,
                        ],
                    ],
                ],
            ],
            'metadata' => [
                'booking_id' => (string) $booking->id,
                'event_id' => (string) $booking->event_id,
                'site' => $root,
            ],
            'payment_intent_data' => [
                'description' => $reference . ': ' . $title,
                'metadata' => [
                    'booking_id' => (string) $booking->id,
                    'event_id' => (string) $booking->event_id,
                ],
            ],
            // Stripe fills in the session id itself; it must not be URL-encoded
            'success_url' => $root . 'index.php?option=com_ra_treasurer&task=stripe.success' . $returnQuery . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $root . 'index.php?option=com_ra_treasurer&task=stripe.cancel' . $returnQuery,
        ];

        if (!empty($booking->email)) {
            $params['customer_email'] = (string) $booking->email;
        }

        try {
            $session = $client->createCheckoutSession($params);
        } catch (\Throwable $exception) {
            $this->log('Stripe checkout failed for booking ' . (int) $booking->id . ': ' . $exception->getMessage(), Log::ERROR);
            $message = 'Sorry, card payment could not be started. Please try again later, or pay by bank transfer.';
            // In test mode, say why, so set-up problems (such as a wrong key) are obvious
            if (!$settings->isLive() && $user->authorise('core.manage', 'com_ra_treasurer')) {
                $message .= ' (Test mode: ' . htmlspecialchars($exception->getMessage()) . ')';
            }
            $app->enqueueMessage($message, 'error');
            $this->setRedirect($back);
            return;
        }

        if (empty($session['id']) || empty($session['url'])) {
            $app->enqueueMessage('Sorry, card payment could not be started. Please try again later, or pay by bank transfer.', 'error');
            $this->setRedirect($back);
            return;
        }

        $this->cardPayment()->saveSessionId((int) $booking->id, (string) $session['id']);
        $this->setRedirect($session['url']);
    }

    public function success(): void {
        $bookingId = (int) $this->input->getInt('booking_id', 0);
        $sessionId = $this->input->getString('session_id', '');
        $back = $this->bookingUrl($bookingId, (int) $this->input->getInt('Itemid', 0));
        $settings = StripeSettings::load();
        $recorded = false;

        if ($settings->isEnabled() && StripeClient::isSessionId($sessionId)) {
            try {
                $client = new StripeClient($settings->secretKey());
                $session = $client->retrieveCheckoutSession($sessionId);

                if ((string) ($session['client_reference_id'] ?? '') === (string) $bookingId
                        && ($session['payment_status'] ?? '') === 'paid') {
                    $status = $this->handlePaidSession($session, 'return from Stripe', $settings);
                    $recorded = in_array($status, [CardPayment::RECORDED, CardPayment::DUPLICATE], true);
                }
            } catch (\Throwable $exception) {
                $this->log('Stripe success check failed for booking ' . $bookingId . ': ' . $exception->getMessage(), Log::WARNING);
            }
        }

        if ($recorded) {
            $this->app->enqueueMessage('Thank you, your payment has been received. We have emailed you a confirmation.', 'success');
        } else {
            $this->app->enqueueMessage('Thank you. Your payment is being processed and will show on your booking shortly.', 'message');
        }

        $this->setRedirect($back);
    }

    public function cancel(): void {
        $bookingId = (int) $this->input->getInt('booking_id', 0);
        $this->app->enqueueMessage('Card payment cancelled. You have not been charged.', 'message');
        $this->setRedirect($this->bookingUrl($bookingId, (int) $this->input->getInt('Itemid', 0)));
    }

    public function webhook(): void {
        $settings = StripeSettings::load();
        $secret = $settings->webhookSecret();

        if ($secret === '') {
            $this->respond(503, 'Stripe webhook is not configured');
        }

        $payload = (string) file_get_contents('php://input');
        $header = (string) $this->input->server->getString('HTTP_STRIPE_SIGNATURE', '');

        if (!StripeSignature::verify($payload, $header, $secret)) {
            $this->log('Stripe webhook rejected: bad signature', Log::WARNING);
            $this->respond(400, 'Invalid signature');
        }

        $event = json_decode($payload, true);

        if (!is_array($event)) {
            $this->respond(400, 'Invalid payload');
        }

        $type = (string) ($event['type'] ?? '');
        $session = $event['data']['object'] ?? null;

        if (!in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
                || !is_array($session)
                || ($session['payment_status'] ?? '') !== 'paid') {
            $this->respond(200, 'Ignored');
        }

        try {
            $this->handlePaidSession($session, 'webhook ' . ($event['id'] ?? ''), $settings);
        } catch (\Throwable $exception) {
            // Stripe retries on an error response, so the payment isn't lost
            $this->log('Stripe webhook failed: ' . $exception->getMessage(), Log::ERROR);
            $this->respond(500, 'Could not record payment');
        }

        $this->respond(200, 'OK');
    }

    /**
     * @return  string  A CardPayment status, or '' when the payment isn't for this site
     */
    private function handlePaidSession(array $session, string $source, StripeSettings $settings): string {
        $bookingId = (int) ($session['metadata']['booking_id'] ?? $session['client_reference_id'] ?? 0);

        // Only settle payments started by this site, in the mode it is in now. Another
        // copy of the site (such as a test copy) can share the Stripe account and has
        // the same booking ids.
        $reason = CardPayment::foreignSessionReason($session, Uri::root(), $settings->isLive());

        if ($reason !== '') {
            $this->log('Stripe session ' . ($session['id'] ?? '') . ' ignored (' . $source . '): ' . $reason, Log::WARNING);
            return '';
        }
        $sessionId = (string) ($session['id'] ?? '');
        $paymentIntent = $session['payment_intent'] ?? '';
        $paymentIntent = is_array($paymentIntent) ? (string) ($paymentIntent['id'] ?? '') : (string) $paymentIntent;
        $amount = CardPayment::poundsFromPence((int) ($session['amount_total'] ?? 0));
        $now = Factory::getDate()->toSql();

        $status = $this->cardPayment()->record($bookingId, $amount, $this->today(), $sessionId, $paymentIntent, $now);
        $this->log('Stripe payment ' . $paymentIntent . ' of £' . $amount . ' for booking ' . $bookingId . ' (' . $source . '): ' . $status, Log::INFO);

        if ($status === CardPayment::RECORDED) {
            $booking = $this->cardPayment()->loadBooking($bookingId);

            if ($booking !== null) {
                PaymentConfirmation::send($booking, $amount, 'card');

                $expected = CardPayment::poundsFromPence(CardPayment::unitAmountPence($booking->fee_per_place) * (int) $booking->num_places);
                if ($expected !== $amount) {
                    $this->notifyTreasurer($settings, 'Card payment does not match the booking',
                            "A card payment of £$amount has been recorded for booking $bookingId (" . $booking->title . "),\n"
                            . "but the booking now comes to £$expected (the places or fee changed after the member started paying).\n"
                            . "Please check it, and refund or collect the difference.\n\n"
                            . "Stripe payment: $paymentIntent");
                }
            }

            if ($booking !== null && (int) $booking->state !== 1) {
                $this->notifyTreasurer($settings, 'Card payment for a booking that is not confirmed',
                        "A card payment of £$amount has been received for booking $bookingId (" . $booking->title . "),\n"
                        . "but the booking is no longer confirmed. If a refund is due, make it in the Stripe dashboard.\n\n"
                        . "Stripe payment: $paymentIntent");
            }
        } elseif ($status === CardPayment::ALREADY_PAID) {
            $this->notifyTreasurer($settings, 'Booking paid twice: card refund needed',
                    "A card payment of £$amount has been received for booking $bookingId, which was already marked as paid.\n"
                    . "The earlier payment has been kept. Please refund this card payment in the Stripe dashboard.\n\n"
                    . "Stripe payment: $paymentIntent");
        } elseif ($status === CardPayment::NOT_FOUND) {
            $this->notifyTreasurer($settings, 'Card payment for an unknown booking',
                    "A card payment of £$amount has been received for booking $bookingId, which could not be found.\n"
                    . "Please check it in the Stripe dashboard.\n\n"
                    . "Stripe payment: $paymentIntent");
        }

        return $status;
    }

    private function notifyTreasurer(StripeSettings $settings, string $subject, string $body): void {
        $app = $this->app;
        $to = $settings->notifyEmail() !== '' ? $settings->notifyEmail() : (string) $app->get('mailfrom');

        try {
            $mailer = Factory::getMailer();
            $mailer->addRecipient($to);
            $mailer->setSubject($app->get('sitename') . ': ' . $subject);
            $mailer->setBody($body);
            $mailer->isHtml(false);
            $mailer->Send();
        } catch (\Throwable $exception) {
            $this->log('Could not email treasurer about "' . $subject . '": ' . $exception->getMessage(), Log::ERROR);
        }
    }

    private function respond(int $status, string $message): void {
        $this->app->setHeader('status', (string) $status, true);
        $this->app->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
        $this->app->sendHeaders();
        echo $message;
        $this->app->close();
    }

    private function bookingUrl(int $bookingId, int $itemId): string {
        if ($bookingId < 1) {
            return Route::_('index.php', false);
        }

        return Route::_('index.php?option=com_ra_events&view=managebooking&id=' . $bookingId
                . ($itemId > 0 ? '&Itemid=' . $itemId : ''), false);
    }

    /**
     * Write to administrator/logs/com_ra_treasurer.php
     */
    private function log(string $message, int $priority = Log::INFO): void {
        static $registered = false;
        if (!$registered) {
            Log::addLogger(['text_file' => 'com_ra_treasurer.php'], Log::ALL, ['com_ra_treasurer']);
            $registered = true;
        }
        Log::add($message, $priority, 'com_ra_treasurer');
    }

    private function today(): string {
        return Factory::getDate('now', $this->app->get('offset'))->format('Y-m-d', true);
    }

    private function cardPayment(): CardPayment {
        if ($this->cardPayment === null) {
            $this->cardPayment = new CardPayment(Factory::getContainer()->get(DatabaseInterface::class));
        }

        return $this->cardPayment;
    }

}
