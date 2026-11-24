<?php

namespace App\Services\Ops\Akaunting;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\Receipt;
use Illuminate\Support\Str;

/**
 * Explicit mapping layer: Invoice Ninja records -> Akaunting 3.2.x request bodies.
 *
 * Field names follow the Akaunting 3.2.4 validators (Common\Contact,
 * Document\Document, Banking\Transaction). Stable external identifiers:
 *   contact.reference      IN-CLIENT-<client hashed id>
 *   document.order_number  IN-INVOICE-<invoice hashed id>
 *   transaction.number     IN-PAY-<payment hashed id>-<invoice hashed id>
 *   transaction.reference  IN-PAYMENT-<payment hashed id>
 * Hashed ids never change, unlike editable invoice / payment numbers.
 *
 * Akaunting recalculates every total; AkauntingSync reconciles the result.
 */
class AkauntingPayloads
{
    public static function contactRef(Client $client): string
    {
        return 'IN-CLIENT-' . $client->hashed_id;
    }

    public static function invoiceRef(Invoice $invoice): string
    {
        return 'IN-INVOICE-' . $invoice->hashed_id;
    }

    public static function paymentRef(Payment $payment): string
    {
        return 'IN-PAYMENT-' . $payment->hashed_id;
    }

    public static function transactionNumber(Payment $payment, Invoice $invoice): string
    {
        return 'IN-PAY-' . $payment->hashed_id . '-' . $invoice->hashed_id;
    }

    /** Dates are sent at noon so a time zone difference can never move the day. */
    public static function dateTime(?string $date): string
    {
        return ($date ? substr($date, 0, 10) : now()->toDateString()) . ' 12:00:00';
    }

    public static function money(float|int|string|null $value, int $precision = 2): float
    {
        return round((float) $value, $precision);
    }

    public static function currencyCode(Client $client): string
    {
        $code = $client->currency()?->code;

        if (! $code) {
            throw AkauntingException::data("Customer {$client->present()->name()} has no currency.");
        }

        return (string) $code;
    }

    public static function contact(Client $client, bool $withEmail = true): array
    {
        $contact = $client->contacts->sortByDesc('is_primary')->first();
        $email = $contact?->email && filter_var($contact->email, FILTER_VALIDATE_EMAIL) ? Str::lower($contact->email) : null;
        $name = trim((string) $client->present()->name());

        if ($name === '') {
            throw AkauntingException::data("Customer #{$client->id} has no name; Akaunting requires one.");
        }

        return array_filter([
            'type' => 'customer',
            'name' => Str::limit($name, 190, ''),
            'email' => $withEmail ? $email : null,
            'phone' => $client->phone ?: $contact?->phone,
            'tax_number' => $client->vat_number ?: null,
            'address' => trim(implode("\n", array_filter([$client->address1, $client->address2]))) ?: null,
            'city' => $client->city ?: null,
            'state' => $client->state ?: null,
            'zip_code' => $client->postal_code ?: null,
            'country' => $client->country?->iso_3166_2 ?: null,
            'currency_code' => self::currencyCode($client),
            'reference' => self::contactRef($client),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Issued invoice -> Akaunting sales document.
     *
     * @param callable(string $productKey): int $itemId  mapped Akaunting catalogue item
     * @param callable(string $name, float $rate, bool $inclusive): int $taxId mapped Akaunting tax
     */
    public static function document(Invoice $invoice, int $contactId, int $categoryId, callable $itemId, callable $taxId): array
    {
        $client = $invoice->client;
        $amountDiscount = (bool) $invoice->is_amount_discount;
        $inclusive = (bool) $invoice->uses_inclusive_taxes;
        $invoiceTaxes = self::taxes($invoice);   // Akaunting only has line taxes: applied to every line

        $items = [];

        foreach ((array) $invoice->line_items as $line) {
            $line = (object) $line;
            $productKey = trim((string) ($line->product_key ?? ''));
            $notes = trim((string) ($line->notes ?? ''));

            $item = [
                'item_id' => $itemId($productKey),
                'name' => Str::limit($productKey !== '' ? $productKey : (Str::before($notes, "\n") ?: 'Billing line'), 180, ''),
                'description' => $notes !== '' ? $notes : null,
                'quantity' => (float) ($line->quantity ?? 0),
                'price' => self::money($line->cost ?? 0, 4),
            ];

            if ((float) ($line->discount ?? 0) != 0.0) {
                $item['discount'] = (float) $line->discount;
                $item['discount_type'] = $amountDiscount ? 'fixed' : 'percentage';
            }

            $taxIds = [];

            foreach (array_merge(self::taxes($line), $invoiceTaxes) as [$name, $rate]) {
                $taxIds[] = $taxId($name, $rate, $inclusive);
            }

            if ($taxIds) {
                $item['tax_ids'] = array_values(array_unique($taxIds));
            }

            $items[] = array_filter($item, fn ($v) => $v !== null);
        }

        $totals = [];

        foreach ([1, 2, 3, 4] as $n) {
            $surcharge = (float) ($invoice->{'custom_surcharge' . $n} ?? 0);

            if ($surcharge != 0.0) {
                $totals[] = ['code' => 'extra', 'name' => 'Surcharge ' . $n, 'amount' => abs(self::money($surcharge)), 'operator' => $surcharge > 0 ? 'addition' : 'subtraction'];
            }
        }

        $payload = [
            'type' => 'invoice',
            'document_number' => (string) $invoice->number,
            'order_number' => self::invoiceRef($invoice),
            'status' => 'sent',
            'issued_at' => self::dateTime($invoice->date),
            'due_at' => self::dateTime($invoice->due_date && $invoice->due_date >= $invoice->date ? $invoice->due_date : $invoice->date),
            'amount' => self::money($invoice->amount),   // Akaunting recalculates; checked afterwards
            'currency_code' => self::currencyCode($client),
            'currency_rate' => (float) $invoice->exchange_rate > 0 ? (float) $invoice->exchange_rate : 1.0,
            'contact_id' => $contactId,
            'contact_name' => Str::limit((string) $client->present()->name(), 190, ''),
            'contact_email' => $client->contacts->sortByDesc('is_primary')->first()?->email ?: null,
            'contact_phone' => $client->phone ?: null,
            'contact_tax_number' => $client->vat_number ?: null,
            'category_id' => $categoryId,
            'notes' => trim((string) $invoice->public_notes) ?: null,
            'items' => $items,
            'totals' => $totals,
        ];

        if ((float) $invoice->discount != 0.0) {
            $payload['discount'] = (float) $invoice->discount;
            $payload['discount_type'] = $amountDiscount ? 'fixed' : 'percentage';
        }

        return array_filter($payload, fn ($v) => $v !== null);
    }

    /** One income transaction for the part of a payment applied to one invoice. */
    public static function transaction(Payment $payment, Invoice $invoice, float $amount, int $documentId, int $contactId, int $categoryId, array $method, ?Receipt $receipt): array
    {
        $description = collect([
            "Invoice Ninja payment {$payment->number} for invoice {$invoice->number}",
            $receipt?->receipt_number ? 'OR ' . $receipt->receipt_number : null,
            $payment->transaction_reference ? 'ref ' . $payment->transaction_reference : null,
        ])->filter()->implode(', ');

        return [
            'type' => 'income',
            'number' => self::transactionNumber($payment, $invoice),
            'account_id' => (int) $method['account_id'],
            'paid_at' => self::dateTime($payment->date),
            'amount' => self::money($amount),
            'currency_code' => self::currencyCode($invoice->client),
            'currency_rate' => (float) $invoice->exchange_rate > 0 ? (float) $invoice->exchange_rate : 1.0,
            'document_id' => $documentId,
            'contact_id' => $contactId,
            'category_id' => $categoryId,
            'payment_method' => (string) $method['payment_method'],
            'reference' => self::paymentRef($payment),
            'description' => Str::limit($description, 250, ''),
        ];
    }

    /** @return array<int, array{0:string, 1:float}> [name, rate] for each non-zero tax on a line or invoice */
    public static function taxes(object $source): array
    {
        $out = [];

        foreach ([1, 2, 3] as $n) {
            $rate = (float) ($source->{'tax_rate' . $n} ?? 0);

            if ($rate != 0.0) {
                $out[] = [trim((string) ($source->{'tax_name' . $n} ?? '')), $rate];
            }
        }

        return $out;
    }

    public static function fingerprint(array $payload): string
    {
        return hash('sha256', json_encode(self::sortKeys($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function sortKeys(array $a): array
    {
        ksort($a);

        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = self::sortKeys($v);
            }
        }

        return $a;
    }
}
