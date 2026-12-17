<?php

define('_JEXEC', 1);

require_once dirname(__DIR__) . '/com_ra_treasurer/site/src/Service/StripeSignature.php';
require_once dirname(__DIR__) . '/com_ra_treasurer/site/src/Service/CardPayment.php';
require_once dirname(__DIR__) . '/com_ra_treasurer/site/src/Service/PaymentConfirmation.php';

use Ramblers\Component\Ra_treasurer\Site\Service\CardPayment;
use Ramblers\Component\Ra_treasurer\Site\Service\StripeSignature;

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Stripe-Signature header

$secret = 'whsec_test_secret';
$payload = '{"id":"evt_1","type":"checkout.session.completed"}';
$now = 1797500000;
$good = hash_hmac('sha256', $now . '.' . $payload, $secret);

check(StripeSignature::verify($payload, "t=$now,v1=$good", $secret, 300, $now), 'A correct signature was rejected.');
check(StripeSignature::verify($payload, "t=$now,v1=deadbeef,v1=$good", $secret, 300, $now), 'A correct signature among several was rejected.');
check(StripeSignature::verify($payload, "t=$now,v0=ignored,v1=$good", $secret, 300, $now + 299), 'A signature inside the tolerance was rejected.');
check(!StripeSignature::verify($payload, "t=$now,v1=$good", $secret, 300, $now + 301), 'An old signature was accepted.');
check(!StripeSignature::verify($payload . ' ', "t=$now,v1=$good", $secret, 300, $now), 'A changed body was accepted.');
check(!StripeSignature::verify($payload, "t=$now,v1=$good", 'whsec_other', 300, $now), 'The wrong secret was accepted.');
check(!StripeSignature::verify($payload, "v1=$good", $secret, 300, $now), 'A header with no timestamp was accepted.');
check(!StripeSignature::verify($payload, "t=$now", $secret, 300, $now), 'A header with no signature was accepted.');
check(!StripeSignature::verify($payload, '', $secret, 300, $now), 'An empty header was accepted.');
check(!StripeSignature::verify($payload, "t=$now,v1=$good", '', 300, $now), 'An empty secret was accepted.');

// Amounts

check(CardPayment::unitAmountPence('12.50') === 1250, '£12.50 should be 1250p.');
check(CardPayment::unitAmountPence('0.10') === 10, '£0.10 should be 10p.');
check(CardPayment::unitAmountPence('19.99') === 1999, '£19.99 should be 1999p.');
check(CardPayment::poundsFromPence(3750) === '37.50', '3750p should be 37.50.');

// Who can pay

$payable = (object) [
    'requires_payment' => '1',
    'card_payment_enabled' => '1',
    'fee_per_place' => '12.50',
    'state' => '1',
    'amount_paid' => null,
    'event_date' => '2026-12-20 00:00:00',
    'num_places' => '2',
];
$today = '2026-12-17';

check(CardPayment::whyNotPayable($payable, $today) === '', 'A confirmed, unpaid booking should be payable.');
check(CardPayment::whyNotPayable($payable, '2026-12-20') === '', 'A booking should be payable on the day of the event.');

foreach ([
    ['requires_payment', '0'],
    ['card_payment_enabled', '0'],
    ['fee_per_place', null],
    ['fee_per_place', '0.00'],
    ['state', '0'],    // provisional
    ['state', '-1'],   // waiting list
    ['state', '-2'],   // cancelled
    ['amount_paid', '25.00'],
    ['event_date', '2026-12-16 00:00:00'],
    ['num_places', '0'],
] as [$field, $value]) {
    $booking = clone $payable;
    $booking->$field = $value;
    check(CardPayment::whyNotPayable($booking, $today) !== '', "A booking with $field = " . var_export($value, true) . ' should not be payable.');
}

// A payment reset to 0.00 (e.g. after a refund) counts as unpaid, so the member can pay again
foreach (['0.00', '0', 0, ''] as $value) {
    $booking = clone $payable;
    $booking->amount_paid = $value;
    check(CardPayment::whyNotPayable($booking, $today) === '', 'A booking with amount_paid = ' . var_export($value, true) . ' should be payable.');
}
check(CardPayment::isUnpaid(null) && CardPayment::isUnpaid('0.00') && !CardPayment::isUnpaid('0.01'), 'isUnpaid should treat null and 0.00 as unpaid, and 0.01 as paid.');

// Organiser notice: only when the event has Notify organiser on; linked user's email first
use Ramblers\Component\Ra_treasurer\Site\Service\PaymentConfirmation;
$org = (object) ['notify_organiser' => '1', 'organiser_user_email' => 'user@example.org', 'organiser_contact_email' => 'contact@example.org'];
check(PaymentConfirmation::organiserEmail($org) === 'user@example.org', 'The organiser notice should go to their linked user email.');
$org->organiser_user_email = null;
check(PaymentConfirmation::organiserEmail($org) === 'contact@example.org', 'Without a linked user, the notice should go to the contact email.');
$org->notify_organiser = '0';
check(PaymentConfirmation::organiserEmail($org) === '', 'No notice when Notify organiser is off.');

// Only payments started by this site, in its current mode, are settled
$session = ['id' => 'cs_test_x', 'client_reference_id' => '50', 'metadata' => ['booking_id' => '50', 'site' => 'https://ramblerseastcheshire.org.uk/'], 'livemode' => false, 'currency' => 'gbp'];
check(CardPayment::foreignSessionReason($session, 'https://www.ramblerseastcheshire.org.uk/', false) === '', 'A session from this site should be accepted (www. ignored).');
check(CardPayment::foreignSessionReason($session, 'http://localhost:8080/', false) !== '', 'A session started on another copy of the site should be ignored.');
check(CardPayment::foreignSessionReason($session, 'https://ramblerseastcheshire.org.uk/', true) !== '', 'A test payment should be ignored in live mode.');
$other = $session; $other['client_reference_id'] = '51';
check(CardPayment::foreignSessionReason($other, 'https://ramblerseastcheshire.org.uk/', false) !== '', 'Mismatched booking references should be ignored.');
$other = $session; unset($other['metadata']['booking_id']);
check(CardPayment::foreignSessionReason($other, 'https://ramblerseastcheshire.org.uk/', false) !== '', 'A session without our booking metadata should be ignored.');
$booking = clone $payable; $booking->bookable = '0';
check(CardPayment::whyNotPayable($booking, $today) !== '', 'A booking on an event that is no longer bookable should not be payable.');

echo "CardPaymentTest passed\n";
