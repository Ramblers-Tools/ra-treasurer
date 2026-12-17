<?php

/**
 * 17/12/26 RH created - card payment rules and recording for bookings
 */

namespace Ramblers\Component\Ra_treasurer\Site\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * Who can pay by card, how much, and recording a card payment on a booking.
 *
 * A booking can be paid by card when: the event requires payment, the organiser
 * has turned on card payment for it, it has a fee per place, the booking is
 * confirmed (state 1), nothing has been paid yet, and the event hasn't happened.
 * Bank transfers are still recorded by the treasurer as before.
 */
final class CardPayment {

    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';        // this same payment was already recorded
    public const ALREADY_PAID = 'already_paid';  // the booking was paid some other way first
    public const NOT_FOUND = 'not_found';

    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db) {
        $this->db = $db;
    }

    /**
     * Why a booking can't be paid by card, or '' if it can
     *
     * @param   object  $booking  From loadBooking()
     * @param   string  $today    Y-m-d in the site's time zone
     */
    public static function whyNotPayable(object $booking, string $today): string {
        if ((int) ($booking->bookable ?? 1) !== 1 || (int) $booking->requires_payment !== 1 || (int) $booking->card_payment_enabled !== 1) {
            return 'Card payment is not available for this event.';
        }
        if ((float) $booking->fee_per_place <= 0) {
            return 'No fee has been set for this event.';
        }
        if ((int) $booking->state !== 1) {
            return 'You can pay once the organiser has confirmed your booking.';
        }
        if (!self::isUnpaid($booking->amount_paid)) {
            return 'This booking has already been paid.';
        }
        if (substr((string) $booking->event_date, 0, 10) < $today) {
            return 'This event has already taken place.';
        }
        if ((int) $booking->num_places < 1) {
            return 'This booking has no places.';
        }

        return '';
    }

    /**
     * Nothing recorded yet, or recorded as 0.00 (e.g. a payment reset after a refund)
     */
    public static function isUnpaid($amountPaid): bool {
        return $amountPaid === null || $amountPaid === '' || (float) $amountPaid <= 0;
    }

    /**
     * Why a paid Checkout Session doesn't belong to this site, or '' if it does
     */
    public static function foreignSessionReason(array $session, string $siteRoot, bool $live): string {
        $metaId = (string) ($session['metadata']['booking_id'] ?? '');
        $refId = (string) ($session['client_reference_id'] ?? '');

        if ($metaId === '' || $metaId !== $refId) {
            return 'booking reference missing or inconsistent';
        }

        $host = static function (string $url): string {
            $h = strtolower((string) parse_url($url, PHP_URL_HOST));
            return strpos($h, 'www.') === 0 ? substr($h, 4) : $h;
        };

        if ($host((string) ($session['metadata']['site'] ?? '')) !== $host($siteRoot)) {
            return 'started on another site (' . (string) ($session['metadata']['site'] ?? '?') . ')';
        }

        if (array_key_exists('livemode', $session) && (bool) $session['livemode'] !== $live) {
            return $session['livemode'] ? 'a live payment while the site is in test mode' : 'a test payment while the site is in live mode';
        }

        if (strtolower((string) ($session['currency'] ?? 'gbp')) !== 'gbp') {
            return 'not in pounds';
        }

        return '';
    }

    /**
     * The fee for one place in pence, e.g. "12.50" gives 1250
     */
    public static function unitAmountPence($feePerPlace): int {
        return (int) round(((float) $feePerPlace) * 100);
    }

    public static function poundsFromPence(int $pence): string {
        return number_format($pence / 100, 2, '.', '');
    }

    /**
     * A booking with what card payment needs from its event and member
     */
    public function loadBooking(int $bookingId): ?object {
        $sql = 'SELECT b.id, b.event_id, b.user_id, b.state, b.num_places, b.amount_paid, b.payment_method, '
                . 'b.stripe_session_id, b.stripe_payment_intent, '
                . 'e.title, e.event_date, e.event_time, e.bookable, e.requires_payment, e.card_payment_enabled, e.fee_per_place, '
                . 'u.email, u.name, p.preferred_name, '
                . 'e.notify_organiser, c.email_to AS organiser_contact_email, ou.email AS organiser_user_email '
                . 'FROM ' . $this->db->quoteName('#__ra_bookings') . ' AS b '
                . 'INNER JOIN ' . $this->db->quoteName('#__ra_events') . ' AS e ON e.id = b.event_id '
                . 'LEFT JOIN ' . $this->db->quoteName('#__users') . ' AS u ON u.id = b.user_id '
                . 'LEFT JOIN ' . $this->db->quoteName('#__ra_profiles') . ' AS p ON p.id = b.user_id '
                . 'LEFT JOIN ' . $this->db->quoteName('#__contact_details') . ' AS c ON c.id = e.contact_id '
                . 'LEFT JOIN ' . $this->db->quoteName('#__users') . ' AS ou ON ou.id = c.user_id '
                . 'WHERE b.id = ' . (int) $bookingId;
        $this->db->setQuery($sql);
        $row = $this->db->loadObject();

        return $row ?: null;
    }

    public function saveSessionId(int $bookingId, string $sessionId): void {
        $query = $this->db->getQuery(true)
                ->update($this->db->quoteName('#__ra_bookings'))
                ->set($this->db->quoteName('stripe_session_id') . ' = ' . $this->db->quote($sessionId))
                ->where($this->db->quoteName('id') . ' = ' . (int) $bookingId)
                // Never replace the session of a payment that has just been recorded
                ->where('(' . $this->db->quoteName('amount_paid') . ' IS NULL OR ' . $this->db->quoteName('amount_paid') . ' <= 0)');
        $this->db->setQuery($query)->execute();
    }

    /**
     * Mark a booking paid by card. Only an unpaid booking is changed, so the
     * webhook and the return from Stripe can both call this safely.
     *
     * @return  string  One of the class constants
     */
    public function record(int $bookingId, string $amount, string $datePaid, string $sessionId, string $paymentIntent, string $now): string {
        $query = $this->db->getQuery(true)
                ->update($this->db->quoteName('#__ra_bookings'))
                ->set($this->db->quoteName('amount_paid') . ' = ' . $this->db->quote($amount))
                ->set($this->db->quoteName('date_paid') . ' = ' . $this->db->quote($datePaid))
                ->set($this->db->quoteName('payment_method') . ' = ' . $this->db->quote('card'))
                ->set($this->db->quoteName('stripe_session_id') . ' = ' . $this->db->quote($sessionId))
                ->set($this->db->quoteName('stripe_payment_intent') . ' = ' . $this->db->quote($paymentIntent))
                ->set($this->db->quoteName('payment_created') . ' = ' . $this->db->quote($now))
                // 0 = recorded by the system, not by a person
                ->set($this->db->quoteName('payment_created_by') . ' = 0')
                ->where($this->db->quoteName('id') . ' = ' . (int) $bookingId)
                ->where('(' . $this->db->quoteName('amount_paid') . ' IS NULL OR ' . $this->db->quoteName('amount_paid') . ' <= 0)');

        // A payment that was refunded and reset to 0.00 keeps its Stripe ids, so the
        // same payment (an old success link, or a repeated webhook) can't settle it again
        if ($paymentIntent !== '') {
            $query->where('(' . $this->db->quoteName('stripe_payment_intent') . ' IS NULL OR '
                    . $this->db->quoteName('stripe_payment_intent') . ' <> ' . $this->db->quote($paymentIntent) . ')');
        }
        if ($sessionId !== '') {
            $query->where('(' . $this->db->quoteName('payment_method') . ' IS NULL OR '
                    . $this->db->quoteName('payment_method') . ' <> ' . $this->db->quote('card') . ' OR '
                    . $this->db->quoteName('stripe_payment_intent') . ' IS NULL OR '
                    . $this->db->quoteName('stripe_session_id') . ' <> ' . $this->db->quote($sessionId) . ')');
        }
        $this->db->setQuery($query)->execute();

        if ($this->db->getAffectedRows() === 1) {
            return self::RECORDED;
        }

        $booking = $this->loadBooking($bookingId);

        if ($booking === null) {
            return self::NOT_FOUND;
        }

        if ($booking->payment_method === 'card'
                && ($booking->stripe_session_id === $sessionId
                || ($paymentIntent !== '' && $booking->stripe_payment_intent === $paymentIntent))) {
            return self::DUPLICATE;
        }

        return self::ALREADY_PAID;
    }

}
