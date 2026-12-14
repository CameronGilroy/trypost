<?php

declare(strict_types=1);

use App\Actions\Post\CreatePosts;
use App\Actions\Post\Queue\ReflowChannelQueue;
use App\Actions\Post\UpdatePost;
use App\Enums\Post\QueuePosition;
use App\Enums\Post\ScheduleMode;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Jobs\PublishPost;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PostingSchedule;
use App\Support\PostingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['user_id' => $this->user->id]);
    $this->workspace->members()->attach($this->user->id, membershipPivot('admin'));
    $this->user->update(['current_workspace_id' => $this->workspace->id]);
    $this->account = SocialAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
        'timezone' => 'UTC',
        'posting_schedule' => PostingSchedule::empty()->withTime(1, '10:15'),
    ]);
});

test('posting window returns null when disabled, missing, or already in the past', function () {
    $now = CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC');

    expect(PostingWindow::computePublishAt($now->addHour(), 0, $now))->toBeNull()
        ->and(PostingWindow::computePublishAt(null, 10, $now))->toBeNull()
        ->and(PostingWindow::computePublishAt($now->subMinute(), 10, $now))->toBeNull();
});

test('posting window picks a publish instant within the configured plus-minus range', function () {
    $now = CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC');
    $slot = CarbonImmutable::parse('2026-12-15 10:15:00', 'UTC');

    for ($i = 0; $i < 25; $i++) {
        $publishAt = PostingWindow::computePublishAt($slot, 10, $now);

        expect($publishAt)->not->toBeNull()
            ->and($publishAt->greaterThanOrEqualTo($slot->subMinutes(10)))->toBeTrue()
            ->and($publishAt->lessThanOrEqualTo($slot->addMinutes(10)))->toBeTrue();
    }
});

test('posting window clamps the lower bound so a near-term post never fires in the past', function () {
    $now = CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC');
    $slot = CarbonImmutable::parse('2026-12-15 10:05:00', 'UTC');

    for ($i = 0; $i < 25; $i++) {
        $publishAt = PostingWindow::computePublishAt($slot, 10, $now);

        expect($publishAt)->not->toBeNull()
            ->and($publishAt->greaterThanOrEqualTo($now->addMinute()))->toBeTrue()
            ->and($publishAt->lessThanOrEqualTo($slot->addMinutes(10)))->toBeTrue();
    }
});

test('updating channel posting schedule saves posting_window_minutes and recomputes future posts', function () {
    $slot = now()->addDays(2)->setTime(10, 15, 0)->utc();
    $post = Post::factory()->forAccount($this->account, ContentType::XPost)->scheduled()->create([
        'user_id' => $this->user->id,
        'scheduled_at' => $slot,
        'publish_at' => null,
    ]);

    $this->actingAs($this->user)
        ->putJson(route('app.channels.posting-schedule.update', $this->account), [
            'timezone' => 'UTC',
            'posting_goal' => 5,
            'posting_window_minutes' => 10,
            'posting_schedule' => $this->account->posting_schedule->toArray(),
        ])
        ->assertOk()
        ->assertJsonPath('posting_window_minutes', 10);

    $post->refresh();

    expect($this->account->fresh()->posting_window_minutes)->toBe(10)
        ->and($post->scheduled_at->equalTo($slot))->toBeTrue()
        ->and($post->publish_at)->not->toBeNull()
        ->and($post->publish_at->betweenIncluded($slot->copy()->subMinutes(10), $slot->copy()->addMinutes(10)))->toBeTrue();

    $this->actingAs($this->user)
        ->putJson(route('app.channels.posting-schedule.update', $this->account), [
            'timezone' => 'UTC',
            'posting_goal' => 5,
            'posting_window_minutes' => 0,
            'posting_schedule' => $this->account->posting_schedule->toArray(),
        ])
        ->assertOk()
        ->assertJsonPath('posting_window_minutes', 0);

    expect($post->fresh()->publish_at)->toBeNull();
});

test('updating channel posting schedule rejects invalid posting_window_minutes', function (int $invalid) {
    $this->actingAs($this->user)
        ->putJson(route('app.channels.posting-schedule.update', $this->account), [
            'timezone' => 'UTC',
            'posting_goal' => 5,
            'posting_window_minutes' => $invalid,
            'posting_schedule' => $this->account->posting_schedule->toArray(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['posting_window_minutes']);
})->with([-1, 61]);

test('queueing a post on a windowed channel keeps scheduled_at on the slot and sets publish_at within the window', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00:00', 'UTC'));
    $this->account->update(['posting_window_minutes' => 10]);

    $posts = CreatePosts::execute($this->workspace, $this->user, [
        'status' => PostStatus::Scheduled->value,
        'queue' => QueuePosition::Next->value,
        'content' => 'Windowed queued post',
        'destinations' => [[
            'social_account_id' => $this->account->id,
            'content_type' => ContentType::XPost->value,
        ]],
    ]);

    $post = $posts->first()->fresh();
    $expectedSlot = CarbonImmutable::parse('2026-12-14 10:15:00', 'UTC');

    expect($post->schedule_mode)->toBe(ScheduleMode::Queue)
        ->and($post->scheduled_at->equalTo($expectedSlot))->toBeTrue()
        ->and($post->publish_at)->not->toBeNull()
        ->and($post->publish_at->betweenIncluded($expectedSlot->subMinutes(10), $expectedSlot->addMinutes(10)))->toBeTrue()
        ->and(ReflowChannelQueue::isFreeSlot($this->account, $expectedSlot))->toBeFalse();

    $originalPublishAt = $post->publish_at->copy();

    UpdatePost::execute($this->workspace, $post, [
        'content' => 'Updated caption without changing slot',
    ], $this->user);

    expect($post->fresh()->publish_at->equalTo($originalPublishAt))->toBeTrue();
});

test('process scheduled posts dispatches based on publish_at when set and scheduled_at when null', function () {
    Queue::fake();
    $now = CarbonImmutable::parse('2026-12-15 10:15:00', 'UTC');
    $this->travelTo($now);

    $earlyWindowPost = Post::factory()->forAccount($this->account, ContentType::XPost)->scheduled()->create([
        'user_id' => $this->user->id,
        'scheduled_at' => $now->addMinutes(5),
        'publish_at' => $now->subMinute(),
    ]);

    $delayedWindowPost = Post::factory()->forAccount($this->account, ContentType::XPost)->scheduled()->create([
        'user_id' => $this->user->id,
        'scheduled_at' => $now->subMinutes(2),
        'publish_at' => $now->addMinutes(5),
    ]);

    $exactDuePost = Post::factory()->forAccount($this->account, ContentType::XPost)->scheduled()->create([
        'user_id' => $this->user->id,
        'scheduled_at' => $now->subMinute(),
        'publish_at' => null,
    ]);

    $this->artisan('posts:process-scheduled')->assertSuccessful();

    Queue::assertPushed(PublishPost::class, fn (PublishPost $job): bool => $job->post->id === $earlyWindowPost->id);
    Queue::assertPushed(PublishPost::class, fn (PublishPost $job): bool => $job->post->id === $exactDuePost->id);
    Queue::assertNotPushed(PublishPost::class, fn (PublishPost $job): bool => $job->post->id === $delayedWindowPost->id);
});
