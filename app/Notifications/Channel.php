<?php

namespace App\Notifications;

use App\Models\User;

/** One way to reach a person off-screen. A new channel (email, Slack) implements this and is listed in Notifier::CHANNELS. */
interface Channel
{
    /** Whether this person has set up what the channel needs. */
    public function ready(User $user): bool;

    /** Send one notification: what waits, and a link straight to it. */
    public function send(User $user, string $title, string $body, string $url): void;
}
