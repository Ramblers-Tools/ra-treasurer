<?php

/**
 * 17/12/26 RH created - "payment received" email to the member, for card and bank transfer
 * 17/12/26 RH blind copy to the organiser when the event has Notify organiser on
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;

/**
 * Tells a member their payment has been recorded against their booking. Sent once,
 * when a payment is first recorded: by the treasurer for a bank transfer, or
 * automatically for a card payment. Corrections made later in the admin aren't emailed.
 */
final class PaymentConfirmation {

    /**
     * @param   object  $booking  From CardPayment::loadBooking()
     * @param   string  $amount   e.g. "42.00"
     * @param   string  $method   'card' or 'bank'
     *
     * @return  bool  True if the email was sent
     */
    public static function send(object $booking, string $amount, string $method): bool {
        $email = trim((string) ($booking->email ?? ''));

        if ($email === '') {
            return false;
        }

        $app = Factory::getApplication();
        $siteName = (string) $app->get('sitename');
        $name = trim((string) ($booking->preferred_name ?? '')) !== '' ? (string) $booking->preferred_name : (string) ($booking->name ?? '');
        $title = htmlspecialchars((string) $booking->title);
        $date = HTMLHelper::_('date', $booking->event_date, 'l j F Y');
        $time = trim((string) ($booking->event_time ?? ''));
        $places = (int) $booking->num_places;
        $how = $method === 'card' ? 'by card' : 'by bank transfer';

        $website = (string) ComponentHelper::getParams('com_ra_events')->get('website_base', '');
        $website = $website !== '' ? rtrim($website, '/') . '/' : Uri::root();
        $link = $website . 'index.php?option=com_ra_events&view=managebooking&id=' . (int) $booking->id;

        $body = '<p>Hello ' . htmlspecialchars($name) . ',</p>';
        $body .= '<p>Thank you. We have received your payment of <b>£' . htmlspecialchars($amount) . '</b> ' . $how . ' for:</p>';
        $body .= '<p><b>' . $title . '</b><br>' . $date . ($time !== '' ? ' at ' . htmlspecialchars($time) : '');
        $body .= '<br>' . $places . ($places === 1 ? ' place' : ' places') . '</p>';

        if ((int) $booking->state === 1) {
            $body .= '<p>Your booking is confirmed and fully paid.</p>';
        }

        if ($method === 'card') {
            $body .= '<p>Stripe, who handled your card payment, sends its receipt separately.</p>';
        }

        $body .= '<p>You can see your booking at any time on <a href="' . htmlspecialchars($link) . '">Manage My Booking</a>.</p>';
        $body .= '<p>' . htmlspecialchars($siteName) . '</p>';

        try {
            $mailer = Factory::getMailer();
            $mailer->addRecipient($email, $name);

            $organiser = self::organiserEmail($booking);

            if ($organiser !== '' && strcasecmp($organiser, $email) !== 0) {
                $mailer->addBcc($organiser);
            }
            $mailer->setSubject('Payment received: ' . (string) $booking->title);
            $mailer->isHtml(true);
            $mailer->setBody($body);

            return (bool) $mailer->Send();
        } catch (\Throwable $exception) {
            Log::addLogger(['text_file' => 'com_ra_treasurer.php'], Log::ALL, ['com_ra_treasurer']);
            Log::add('Could not send payment confirmation for booking ' . (int) $booking->id . ': ' . $exception->getMessage(), Log::ERROR, 'com_ra_treasurer');

            return false;
        }
    }

    /**
     * The organiser's address for a blind copy, or '' when the event doesn't ask
     * to notify them. Their linked user's email, otherwise the contact record's own,
     * as RA Events does for booking notices.
     */
    public static function organiserEmail(object $booking): string {
        if ((int) ($booking->notify_organiser ?? 0) !== 1) {
            return '';
        }

        $userEmail = trim((string) ($booking->organiser_user_email ?? ''));

        return $userEmail !== '' ? $userEmail : trim((string) ($booking->organiser_contact_email ?? ''));
    }

}
