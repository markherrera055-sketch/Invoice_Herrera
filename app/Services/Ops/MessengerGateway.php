<?php

namespace App\Services\Ops;

use App\Models\ClientContact;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Facebook Messenger delivery through the Graph "Send API".
 *
 * Needs a Page access token (PCFIX_MESSENGER_PAGE_TOKEN) and the customer's
 * Page-scoped ID (PSID), stored in a client contact custom field
 * (PCFIX_MESSENGER_PSID_FIELD, default custom_value4). The PSID is obtained
 * when the customer messages the PCFix Facebook page. Messages outside the
 * 24-hour window are sent with a message tag (PCFIX_MESSENGER_TAG).
 */
class MessengerGateway
{
    public static function isConfigured(): bool
    {
        return (bool) config('pcfix.messenger.page_token');
    }

    public static function psid(?ClientContact $contact): ?string
    {
        $field = (string) config('pcfix.messenger.psid_field', 'custom_value4');

        if (! $contact || ! in_array($field, ['custom_value1', 'custom_value2', 'custom_value3', 'custom_value4'], true)) {
            return null;
        }

        $value = preg_replace('/\D+/', '', (string) $contact->{$field});

        return strlen($value) >= 5 ? $value : null;
    }

    public static function send(?string $psid, string $message): bool
    {
        if (! $psid || ! self::isConfigured()) {
            Log::info('PCFix Messenger skipped', ['reason' => $psid ? 'provider not configured' : 'no PSID']);

            return false;
        }

        try {
            $version = config('pcfix.messenger.graph_version', 'v19.0');
            $response = Http::timeout(10)
                ->withToken((string) config('pcfix.messenger.page_token'))
                ->post("https://graph.facebook.com/{$version}/me/messages", [
                    'recipient' => ['id' => $psid],
                    'messaging_type' => 'MESSAGE_TAG',
                    'tag' => config('pcfix.messenger.tag', 'POST_PURCHASE_UPDATE'),
                    'message' => ['text' => mb_substr($message, 0, 1900)],
                ]);

            if (! $response->successful()) {
                Log::warning('PCFix Messenger failed: HTTP ' . $response->status());
            }

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('PCFix Messenger failed: ' . $e->getMessage());

            return false;
        }
    }
}
