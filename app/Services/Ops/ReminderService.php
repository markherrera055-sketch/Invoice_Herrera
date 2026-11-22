<?php

namespace App\Services\Ops;

use App\Jobs\Entity\EmailEntity;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;

/**
 * Multi-channel payment reminders (TO-BE process 3): Email, SMS and Messenger.
 *
 *  - Email: scheduled reminders remain Invoice Ninja's native reminder engine
 *    (Settings -> Reminders: before/after due date, endless, late fees). A
 *    manual "send reminder" uses the same reminder email template.
 *  - SMS (Twilio) and Facebook Messenger: sent daily for invoices due soon and
 *    for overdue invoices, once per reminder interval per invoice and channel.
 */
class ReminderService
{
    public const CHANNELS = ['email', 'sms', 'messenger'];

    /**
     * Send a reminder for one invoice now (console / API).
     *
     * @return array<string, string> channel => sent | failed | duplicate | unavailable
     */
    public function sendNow(Invoice $invoice, array $channels, ?User $by = null): array
    {
        $invoice->loadMissing(['client.contacts', 'company', 'invitations.contact']);
        $result = [];

        if (in_array('email', $channels, true)) {
            $result['email'] = $this->email($invoice) ? 'sent' : 'unavailable';
        }

        $other = array_values(array_intersect($channels, ['sms', 'messenger']));

        if ($other) {
            // Manual reminders are de-duplicated per minute only (protects against double clicks).
            $result += $this->message($invoice, $other, 'manual:' . now()->format('YmdHi'));
        }

        AuditLogger::log($invoice->company_id, 'invoice.reminder_sent', $invoice, ['invoice' => $invoice->number, 'result' => $result], $by?->id);

        return $result;
    }

    /**
     * Daily automation: SMS / Messenger reminders for invoices due soon and overdue.
     *
     * @return array{due_soon:int, overdue:int}
     */
    public function runDaily(Company $company): array
    {
        $channels = array_values(array_intersect(config('pcfix.reminders.channels', []), ['sms', 'messenger']));
        $counts = ['due_soon' => 0, 'overdue' => 0];

        if (! $channels || (! SmsGateway::isConfigured() && ! MessengerGateway::isConfigured())) {
            return $counts;
        }

        $today = now()->toDateString();
        $interval = max(1, (int) config('pcfix.reminders.interval_days', 7));
        $bucket = now()->year . ':' . intdiv(now()->dayOfYear, $interval);
        $soonDays = (int) config('pcfix.reminders.due_soon_days', 3);

        $open = fn () => Invoice::query()
            ->where('company_id', $company->id)
            ->where('is_deleted', false)
            ->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
            ->where('balance', '>', 0)
            ->whereNotNull('due_date')
            ->with(['client.contacts', 'company']);

        if ($soonDays > 0) {
            $open()->whereBetween('due_date', [$today, now()->addDays($soonDays)->toDateString()])
                ->chunkById(100, function ($invoices) use ($channels, &$counts) {
                    foreach ($invoices as $invoice) {
                        $r = $this->message($invoice, $channels, 'due_soon', 'due_soon');
                        $counts['due_soon'] += in_array('sent', $r, true) ? 1 : 0;
                    }
                });
        }

        $open()->where('due_date', '<', $today)
            ->chunkById(100, function ($invoices) use ($channels, $bucket, &$counts) {
                foreach ($invoices as $invoice) {
                    $r = $this->message($invoice, $channels, 'overdue:' . $bucket, 'overdue');
                    $counts['overdue'] += in_array('sent', $r, true) ? 1 : 0;
                }
            });

        return $counts;
    }

    /** Text used for SMS / Messenger. */
    public function text(Invoice $invoice, string $kind = 'overdue'): array
    {
        $company = $invoice->company->present()->name();
        $balance = number_format((float) $invoice->balance, 2);
        $due = $invoice->due_date ? \Illuminate\Support\Carbon::parse($invoice->due_date)->format('M j, Y') : null;

        $title = match ($kind) {
            'due_soon' => "{$company}: invoice {$invoice->number} due {$due}",
            'overdue' => "{$company}: invoice {$invoice->number} is overdue",
            default => "{$company}: payment reminder for invoice {$invoice->number}",
        };

        $body = "Balance due: {$balance}" . ($due ? " (due {$due})" : '') . '. Pay online through the link or at any PCFix branch. Thank you!';

        return [$title, $body];
    }

    private function message(Invoice $invoice, array $channels, string $dedupe, string $kind = 'manual'): array
    {
        $contact = $invoice->client?->contacts->first(fn ($c) => ! $c->is_locked && ($c->phone || MessengerGateway::psid($c)))
            ?? $invoice->client?->contacts->first();

        [$title, $body] = $this->text($invoice, $kind);

        $invitation = $invoice->invitations()->first();
        $url = $invitation ? $invitation->getLink() : null;

        return OpsNotifier::contact($invoice->company, $contact, 'payment_reminder', 'inv' . $invoice->id . ':' . $dedupe, $title, $body, $url, $channels);
    }

    private function email(Invoice $invoice): bool
    {
        $sent = false;

        foreach ($invoice->invitations as $invitation) {
            $contact = $invitation->contact;

            if (! $contact || $contact->trashed() || $contact->is_locked || ! $contact->email || ! $contact->send_email) {
                continue;
            }

            EmailEntity::dispatch($invitation->withoutRelations(), $invoice->company->db, 'reminder1');
            $invoice->entityEmailEvent($invitation, 'reminder1');
            $sent = true;
        }

        return $sent;
    }
}
