<?php

namespace App\Services\Ops;

use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\Ops\Receipt;

/**
 * Billing payment method key (cash, bank_transfer, gcash, maya, check, card)
 * for any payment.
 *
 * Invoice Ninja records GCash and Maya with the same payment type
 * (MOBILE_PAYMENT), so the key chosen when the payment was recorded is kept on
 * the official receipt (ops_receipts.method). Other payments are classified
 * from their Invoice Ninja payment type; a mobile payment whose wallet is not
 * known stays null instead of being guessed.
 */
class PaymentMethods
{
    private const CARD_TYPES = [
        PaymentType::DEBIT, PaymentType::VISA, PaymentType::MASTERCARD, PaymentType::AMERICAN_EXPRESS,
        PaymentType::DISCOVER, PaymentType::DINERS, PaymentType::EUROCARD, PaymentType::NOVA,
        PaymentType::CREDIT_CARD_OTHER, PaymentType::CARTE_BLANCHE, PaymentType::UNIONPAY, PaymentType::JCB,
        PaymentType::LASER, PaymentType::MAESTRO, PaymentType::SOLO, PaymentType::SWITCH,
    ];

    private const BANK_TYPES = [
        PaymentType::BANK_TRANSFER, PaymentType::ACH, PaymentType::SEPA, PaymentType::MOLLIE_BANK_TRANSFER,
        PaymentType::DIRECT_DEBIT, PaymentType::INSTANT_BANK_PAY, PaymentType::BACS, PaymentType::STRIPE_BANK_TRANSFER,
    ];

    public static function isKnown(?string $key): bool
    {
        return $key !== null && array_key_exists($key, (array) config('pcfix.payment_methods'));
    }

    public static function forPayment(Payment $payment, ?Receipt $receipt = null): ?string
    {
        $receipt ??= Receipt::query()->where('payment_id', $payment->id)->first();

        if ($receipt && self::isKnown($receipt->method)) {
            return $receipt->method;
        }

        return self::fromType((int) $payment->type_id) ?? self::fromLegacyNote($payment);
    }

    public static function fromType(int $type_id): ?string
    {
        return match (true) {
            $type_id === PaymentType::CASH => 'cash',
            $type_id === PaymentType::CHECK => 'check',
            in_array($type_id, self::CARD_TYPES, true) => 'card',
            in_array($type_id, self::BANK_TYPES, true) => 'bank_transfer',
            default => null, // MOBILE_PAYMENT is GCash or Maya: not decidable from the type
        };
    }

    /**
     * Payments recorded by the billing console before ops_receipts.method
     * existed: PaymentRecorder wrote "<method label> <notes>" to private_notes.
     * Only an exact label at the start of the note is accepted.
     */
    private static function fromLegacyNote(Payment $payment): ?string
    {
        if ((int) $payment->type_id !== PaymentType::MOBILE_PAYMENT) {
            return null;
        }

        $note = trim((string) $payment->private_notes);

        foreach ((array) config('pcfix.payment_methods') as $key => $method) {
            if ((int) ($method['type_id'] ?? 0) !== PaymentType::MOBILE_PAYMENT) {
                continue;
            }

            $label = (string) ($method['label'] ?? '');

            if ($label !== '' && ($note === $label || str_starts_with($note, $label . ' '))) {
                return $key;
            }
        }

        return null;
    }
}
