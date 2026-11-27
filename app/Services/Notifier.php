<?php

namespace App\Services;

use App\Models\FactoryInstance;
use App\Models\User;
use App\Notifications\Channel;
use App\Notifications\NtfyChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the project's owners when something waits for them: a spec to approve, a change to review, a question from an
 * agent, a run stopped by a limit. Never progress. What waits is queued and sent by factory:notify, at most once every
 * 15 minutes per person, held through their quiet hours, with later events counted into the next one.
 */
final class Notifier
{
    /** @var array<string, class-string<Channel>> */
    public const CHANNELS = ['ntfy' => NtfyChannel::class];

    public const KINDS = ['spec', 'review', 'decision', 'limit', 'blueprint'];

    public const BATCH_MINUTES = 15;

    /** Queue a line for every owner of the factory's project who has a channel set up. */
    public static function notify(FactoryInstance $factory, string $kind, string $line, ?int $workItemId = null): void
    {
        $owners = $factory->project->members()->wherePivot('role', 'owner')->get();
        foreach ($owners as $user) {
            if (self::channel($user) === null) {
                continue;
            }
            DB::table('factory_notifications')->insert([
                'user_id' => $user->id, 'factory_id' => $factory->id, 'kind' => $kind, 'line' => Str::limit($line, 290),
                'work_item_id' => $workItemId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Send what is due. Returns how many people were notified. */
    public function flush(): int
    {
        $sent = 0;
        foreach (DB::table('factory_notifications')->whereNull('sent_at')->distinct()->pluck('user_id') as $userId) {
            $user = User::query()->whereKey($userId)->first();
            $channel = $user ? self::channel($user) : null;
            if (! $user || ! $channel) {
                DB::table('factory_notifications')->where('user_id', $userId)->whereNull('sent_at')->update(['sent_at' => now()]);

                continue;
            }
            if ($this->quiet($user) || $this->tooSoon($user)) {
                continue;
            }

            $waiting = DB::table('factory_notifications')->where('user_id', $user->id)->whereNull('sent_at')->orderBy('id')->get();
            $first = $waiting->first();
            $factory = FactoryInstance::query()->whereKey($first->factory_id)->first();
            if (! $factory) {
                continue;
            }
            $more = $waiting->count() - 1;
            $body = $first->line.($more > 0 ? "\n\nAnd {$more} more waiting for you." : '');
            $url = app(LoginLinks::class)->create($user, $factory, (int) config('factory.notifications.link_ttl_minutes') * 60, $first->work_item_id);

            try {
                $channel->send($user, 'Software factory: '.$factory->name, $body, $url);
            } catch (Throwable $e) {
                // A channel that is down is tried again at the next run of the command; the person loses nothing.
                report($e);

                continue;
            }
            DB::table('factory_notifications')->whereIn('id', $waiting->pluck('id'))->update(['sent_at' => now()]);
            $sent++;
        }

        return $sent;
    }

    public static function channel(User $user): ?Channel
    {
        $class = self::CHANNELS[(string) data_get($user->notification_settings, 'channel')] ?? null;
        $channel = $class ? app($class) : null;

        return $channel && $channel->ready($user) ? $channel : null;
    }

    /** Inside the person's quiet hours, in their own time zone (22:00 to 07:00 unless they set others). */
    private function quiet(User $user): bool
    {
        $settings = (array) $user->notification_settings;
        $now = Carbon::now((string) ($settings['timezone'] ?? config('app.timezone')))->format('H:i');
        $start = (string) ($settings['quiet_start'] ?? '22:00');
        $end = (string) ($settings['quiet_end'] ?? '07:00');

        return $start === $end ? false : ($start < $end ? $now >= $start && $now < $end : $now >= $start || $now < $end);
    }

    private function tooSoon(User $user): bool
    {
        $last = DB::table('factory_notifications')->where('user_id', $user->id)->whereNotNull('sent_at')->max('sent_at');

        return $last !== null && Carbon::parse($last)->gt(now()->subMinutes(self::BATCH_MINUTES));
    }
}
