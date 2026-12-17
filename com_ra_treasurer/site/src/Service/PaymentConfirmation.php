<?php

/**
 * 17/12/26 RH created - "payment received" email to the member, for card and bank transfer
 * 17/12/26 RH separate notice to the organiser when the event has Notify organiser on
 * 17/12/26 RH part payments: "fully paid" and the balance use the total paid, not just this payment
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;

/**
 * Tells a member their payment has been recorded against their booking, and, when
 * the event has Notify organiser on, sends the organiser a short notice. Sent once,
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

        // Only say "fully paid" when everything paid so far covers the fee for every place.
        // $booking->amount_paid is the total once recorded (bank transfer); a card
        // payment is passed in before it is loaded, so use whichever is larger.
        $expectedPence = (int) round((float) ($booking->fee_per_place ?? 0) * 100) * $places;
        $totalPence = max((int) round((float) $amount * 100), (int) round((float) ($booking->amount_paid ?? 0) * 100));
        $paidInFull = $expectedPence > 0 && $totalPence >= $expectedPence;
        $balance = $expectedPence > $totalPence ? '£' . number_format(($expectedPence - $totalPence) / 100, 2) : '';

        if ($totalPence > (int) round((float) $amount * 100)) {
            $body .= '<p>You have now paid £' . number_format($totalPence / 100, 2) . ' in total.</p>';
        }

        if ((int) $booking->state === 1) {
            $body .= $paidInFull || $expectedPence === 0
                    ? '<p>Your booking is confirmed and fully paid.</p>'
                    : '<p>Your booking is confirmed. The full amount for your places is £'
                    . number_format($expectedPence / 100, 2) . ', so ' . $balance
                    . ' is still to pay; please contact the organiser about the balance.</p>';
        }

        if ($method === 'card') {
            $body .= '<p>Stripe, who handled your card payment, sends its receipt separately.</p>';
        }

        $body .= '<p>You can see your booking at any time on <a href="' . htmlspecialchars($link) . '">Manage My Booking</a>.</p>';
        $body .= '<p>' . htmlspecialchars($siteName) . '</p>';

        $sent = $email !== '' && self::mail($email, $name, 'Payment received: ' . (string) $booking->title, $body, (int) $booking->id);

        // The organiser gets their own notice rather than a copy of the member's,
        // which reads as if the organiser had paid
        $organiser = self::organiserEmail($booking);

        if ($organiser !== '' && ($email === '' || strcasecmp($organiser, $email) !== 0)) {
            $notice = '<p>A payment has been recorded for a booking on your event.</p>';
            $notice .= '<p><b>' . htmlspecialchars($name) . '</b> has paid <b>£' . htmlspecialchars($amount) . '</b> ' . $how
                    . ' for ' . $places . ($places === 1 ? ' place' : ' places') . ' on:</p>';
            $notice .= '<p><b>' . $title . '</b><br>' . $date . ($time !== '' ? ' at ' . htmlspecialchars($time) : '') . '</p>';
            $notice .= '<p>The booking now shows as '
                    . ($paidInFull || $expectedPence === 0 ? 'paid' : 'part paid (' . $balance . ' still to pay)')
                    . ' on Show Bookings. '
                    . ($sent ? htmlspecialchars($name) . ' has been emailed to confirm it.' : 'The member could not be emailed, so you may want to let them know.')
                    . '</p>';
            $notice .= '<p>' . htmlspecialchars($siteName) . '</p>';
            self::mail($organiser, '', 'Payment received from ' . $name . ': ' . (string) $booking->title, $notice, (int) $booking->id);
        }

        return $sent;
    }

    private static function mail(string $to, string $toName, string $subject, string $body, int $bookingId): bool {
        try {
            $mailer = Factory::getMailer();
            $mailer->addRecipient($to, $toName);
            $mailer->setSubject($subject);
            $mailer->isHtml(true);
            $mailer->setBody($body);

            return (bool) $mailer->Send();
        } catch (\Throwable $exception) {
            Log::addLogger(['text_file' => 'com_ra_treasurer.php'], Log::ALL, ['com_ra_treasurer']);
            Log::add('Could not send payment email for booking ' . $bookingId . ' to ' . $to . ': ' . $exception->getMessage(), Log::ERROR, 'com_ra_treasurer');

            return false;
        }
    }

    /**
     * The organiser's address for the payment notice, or '' when the event doesn't ask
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
