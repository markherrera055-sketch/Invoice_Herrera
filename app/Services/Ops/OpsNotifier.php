<?php

namespace App\Services\Ops;

use App\Jobs\Mail\NinjaMailer;
use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\NinjaMailerObject;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Ops\OpsNotification;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Sends operations notifications through the existing Invoice Ninja mailer
 * (NinjaMailerJob, respecting each company's mail settings), an in-app inbox,
 * SMS (Twilio) and Facebook Messenger.
 *
 * Every delivery is recorded in ops_notifications with a unique dedupe key per
 * channel + recipient, so the same event never notifies anyone twice.
 */
class OpsNotifier
{
    /**
     * Notify staff users holding an ability (in-app + email).
     */
    public static function staff(Company $company, string $ability, string $type, string $dedupe, string $title, string $body, ?string $url = null, bool $email = true): void
    {
        foreach (OpsAccess::usersWithAbility($company, $ability) as $user) {
            self::user($company, $user, $type, $dedupe, $title, $body, $url, $email);
        }
    }

    public static function user(Company $company, User $user, string $type, string $dedupe, string $title, string $body, ?string $url = null, bool $email = true): void
    {
        self::record($company, 'database', 'user', $user->id, $type, $dedupe, $title, $body, $url);

        if ($email && $user->email && self::record($company, 'mail', 'user', $user->id, $type, $dedupe, $title, $body, $url)) {
            self::mail($company, $user, $title, $body, $url);
        }
    }

    /**
     * Notify a customer contact on the requested channels (mail | sms | messenger).
     * Each channel is de-duplicated separately; the result says what happened per channel:
     * sent | failed | duplicate | unavailable (no address / provider not configured).
     *
     * @return array<string, string>
     */
    public static function contact(Company $company, ?ClientContact $contact, string $type, string $dedupe, string $title, string $body, ?string $url = null, array $channels = ['mail']): array
    {
        $result = [];

        if (! $contact) {
            return array_fill_keys($channels, 'unavailable');
        }

        foreach ($channels as $channel) {
            $available = match ($channel) {
                'mail' => (bool) $contact->email,
                'sms' => $contact->phone && SmsGateway::isConfigured() && SmsGateway::normalise($contact->phone),
                'messenger' => MessengerGateway::isConfigured() && MessengerGateway::psid($contact),
                default => false,
            };

            if (! $available) {
                $result[$channel] = 'unavailable';
                continue;
            }

            $n = self::record($company, $channel, 'contact', $contact->id, $type, $dedupe, $title, $body, $url);

            if (! $n) {
                $result[$channel] = 'duplicate';
                continue;
            }

            $ok = match ($channel) {
                'mail' => self::mail($company, $contact, $title, $body, $url),
                'sms' => SmsGateway::send($contact->phone, $title . ': ' . $body),
                'messenger' => MessengerGateway::send(MessengerGateway::psid($contact), $title . "\n" . $body . ($url ? "\n" . $url : '')),
            };

            $n->delivery_status = $ok ? 'sent' : 'failed';
            $n->save();
            $result[$channel] = $n->delivery_status;
        }

        return $result;
    }

    /**
     * Returns the new delivery record, or null when it is a duplicate.
     */
    private static function record(Company $company, string $channel, string $recipient_type, int $recipient_id, string $type, string $dedupe, string $title, string $body, ?string $url): ?OpsNotification
    {
        try {
            $n = new OpsNotification();
            $n->company_id = $company->id;
            $n->channel = $channel;
            $n->recipient_type = $recipient_type;
            $n->recipient_id = $recipient_id;
            $n->type = $type;
            $n->title = mb_substr($title, 0, 191);
            $n->body = $body;
            $n->url = $url ? mb_substr($url, 0, 500) : null;
            $n->dedupe_key = mb_substr($type . ':' . $dedupe, 0, 191);
            $n->save();

            return $n;
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) == 1062) {
                return null; // duplicate notification suppressed
            }

            throw $e;
        }
    }

    private static function mail(Company $company, User|ClientContact $recipient, string $title, string $body, ?string $url): bool
    {
        try {
            $settings = $company->settings;

            $mail_obj = new \stdClass();
            $mail_obj->subject = $title;
            $mail_obj->markdown = 'email.admin.generic';
            $mail_obj->tag = $company->company_key;
            $mail_obj->text_view = 'email.template.text';
            // The generic template prints `content` unescaped, so escape user-provided text here.
            $safe = e($body);
            $mail_obj->data = [
                'title' => $title,
                'content' => $safe,
                'url' => $url,
                'button' => 'texts.view',
                'signature' => $settings->email_signature ?? '',
                'logo' => $company->present()->logo(),
                'settings' => $settings,
                'whitelabel' => $company->account->isPaid(),
                'text_body' => $body,
                'template' => $company->account->isPremium() ? 'email.template.admin_premium' : 'email.template.admin',
            ];

            $nmo = new NinjaMailerObject();
            $nmo->mailable = new NinjaMailer($mail_obj);
            $nmo->company = $company;
            $nmo->settings = $settings;
            $nmo->to_user = $recipient;

            NinjaMailerJob::dispatch($nmo);

            return true;
        } catch (\Throwable $e) {
            // A failed email must never roll back a business transaction.
            Log::warning('PCFix notification email failed: ' . $e->getMessage());

            return false;
        }
    }

    public static function unreadFor(int $company_id, int $user_id, int $limit = 10)
    {
        return OpsNotification::query()
            ->where('company_id', $company_id)
            ->where('channel', 'database')
            ->where('recipient_type', 'user')
            ->where('recipient_id', $user_id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
