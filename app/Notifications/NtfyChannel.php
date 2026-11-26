<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * ntfy (ntfy.sh or a server of your own): a push to a phone with no account. Anyone who knows a topic's name can read
 * it, so the topic must be long and random, because the message carries a sign-in link.
 */
final class NtfyChannel implements Channel
{
    public function ready(User $user): bool
    {
        return strlen((string) data_get($user->notification_settings, 'ntfy_topic')) >= 16;
    }

    public function send(User $user, string $title, string $body, string $url): void
    {
        $server = rtrim((string) (data_get($user->notification_settings, 'ntfy_server') ?: config('factory.notifications.ntfy_server')), '/');

        Http::timeout(10)->withHeaders(['Title' => $title, 'Click' => $url, 'Tags' => 'factory'])
            ->withBody($body, 'text/plain')->post($server.'/'.data_get($user->notification_settings, 'ntfy_topic'))->throw();
    }
}
