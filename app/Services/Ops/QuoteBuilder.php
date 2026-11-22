<?php

namespace App\Services\Ops;

use App\Events\Quote\QuoteWasCreated;
use App\Factory\InvoiceItemFactory;
use App\Factory\QuoteFactory;
use App\Models\Client;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Ops\QuoteTemplate;
use App\Repositories\QuoteRepository;
use App\Utils\Ninja;
use Illuminate\Support\Facades\Log;

/**
 * Creates quotations through the existing Invoice Ninja quote pipeline
 * (QuoteRepository -> calc -> MarkSent -> SendEmail), so totals, taxes,
 * numbering, invitations, PDF design and client-portal approval behave exactly
 * as for quotes created in the admin app.
 */
class QuoteBuilder
{
    public static function line(string $product_key, string $notes, float $cost, float $quantity = 1, string $type_id = '1'): array
    {
        $item = (array) InvoiceItemFactory::create();
        $item['product_key'] = $product_key;
        $item['notes'] = $notes;
        $item['cost'] = round($cost, 2);
        $item['quantity'] = $quantity;
        $item['type_id'] = $type_id;

        return $item;
    }

    /** Build a line from an Invoice Ninja product, using its selling price. */
    public static function productLine(Product $product, float $quantity, ?float $price = null): array
    {
        return self::line($product->product_key, $product->notes ?: $product->product_key, $price ?? (float) $product->price, $quantity, '1');
    }

    /** Invoice Ninja line items from a standardized template. */
    public static function templateLines(QuoteTemplate $template): array
    {
        return collect($template->lines ?? [])->map(fn ($l) => self::line(
            (string) ($l['product_key'] ?? ''),
            (string) ($l['notes'] ?? ''),
            (float) ($l['cost'] ?? 0),
            (float) ($l['quantity'] ?? 1),
            (string) ($l['type_id'] ?? '1'),
        ))->values()->all();
    }

    /**
     * Normalise API / form lines: [{product_key?, description|notes, quantity, unit_price|cost, type?}].
     */
    public static function fromInput(array $rows): array
    {
        return collect($rows)->map(fn ($r) => self::line(
            (string) ($r['product_key'] ?? ''),
            (string) ($r['description'] ?? ($r['notes'] ?? '')),
            (float) ($r['unit_price'] ?? ($r['cost'] ?? 0)),
            (float) ($r['quantity'] ?? 1),
            ($r['type'] ?? '') === 'service' || ($r['type_id'] ?? '') === '2' ? '2' : '1',
        ))->filter(fn ($l) => $l['quantity'] > 0)->values()->all();
    }

    /**
     * @param array{public_notes?:string, terms?:string, po_number?:string, valid_days?:int|null} $attributes
     */
    public function issue(Client $client, int $user_id, array $lines, array $attributes = [], bool $send = true): Quote
    {
        $data = [
            'client_id' => $client->id,
            'line_items' => array_values($lines),
            'public_notes' => (string) ($attributes['public_notes'] ?? ''),
            'po_number' => mb_substr((string) ($attributes['po_number'] ?? ''), 0, 180),
            'date' => now()->format('Y-m-d'),
        ];

        if (! empty($attributes['terms'])) {
            $data['terms'] = $attributes['terms'];
        }

        if (! empty($attributes['valid_days'])) {
            $data['due_date'] = now()->addDays((int) $attributes['valid_days'])->format('Y-m-d');
        }

        $quote = app(QuoteRepository::class)->save($data, QuoteFactory::create($client->company_id, $user_id));

        $quote = $quote->service()->fillDefaults()->save();

        event(new QuoteWasCreated($quote, $quote->company, Ninja::eventVars($user_id)));

        if ($send) {
            $this->send($quote);
        } else {
            $quote = $quote->service()->markSent()->save();
        }

        return $quote->fresh();
    }

    /** Mark sent (assigns number) and email it to the client's contacts. */
    public function send(Quote $quote): Quote
    {
        $quote = $quote->service()->markSent()->save();

        try {
            $quote->service()->sendEmail();
        } catch (\Throwable $e) {
            // Quote stays "sent" and is still approvable in the client portal.
            Log::warning('PCFix quote email failed: ' . $e->getMessage());
        }

        return $quote;
    }
}
