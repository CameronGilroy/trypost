<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class PostingWindow
{
    /** @var list<int> */
    public const array OPTIONS = [0, 5, 10, 15, 30];

    public const int MAX_MINUTES = 60;

    public static function computePublishAt(?CarbonInterface $scheduledAt, int $windowMinutes, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        if ($scheduledAt === null || $windowMinutes <= 0) {
            return null;
        }

        $target = CarbonImmutable::instance($scheduledAt)->utc();
        $clock = ($now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now())->utc();

        if ($target->lessThanOrEqualTo($clock)) {
            return null;
        }

        $windowSeconds = $windowMinutes * 60;
        $rawLower = $target->subSeconds($windowSeconds);
        $earliest = $clock->addMinute();

        if ($earliest->greaterThan($target)) {
            $lower = $target;
        } elseif ($rawLower->lessThan($earliest)) {
            $lower = $earliest;
        } else {
            $lower = $rawLower;
        }

        $upper = $target->addSeconds($windowSeconds);
        $range = max(0, $upper->getTimestamp() - $lower->getTimestamp());
        $offset = $range > 0 ? random_int(0, $range) : 0;

        return $lower->addSeconds($offset);
    }

    public static function recomputeForChannel(SocialAccount $channel): void
    {
        $windowMinutes = (int) $channel->posting_window_minutes;
        $now = CarbonImmutable::now()->utc();

        $posts = Post::query()
            ->where('social_account_id', $channel->id)
            ->where('status', PostStatus::Scheduled)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '>', $now)
            ->get(['id', 'scheduled_at']);

        foreach ($posts as $post) {
            $publishAt = self::computePublishAt($post->scheduled_at, $windowMinutes, $now);

            Post::query()
                ->whereKey($post->id)
                ->where('status', PostStatus::Scheduled)
                ->update(['publish_at' => $publishAt]);
        }
    }
}
