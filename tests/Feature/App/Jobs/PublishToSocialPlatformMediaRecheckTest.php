<?php

declare(strict_types=1);

use App\Dto\MediaItem;
use App\Enums\Post\PublishStatus as PlatformStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Jobs\PublishToSocialPlatform;
use App\Models\Media;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Social\InstagramPublisher;
use App\Services\Social\PinterestPublisher;
use App\Services\Social\ThreadsPublisher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Mail::fake();
    Storage::fake();
    Http::fake();

    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['user_id' => $this->user->id]);
    $this->account = SocialAccount::factory()->instagram()->create(['workspace_id' => $this->workspace->id]);
    $this->post = Post::factory()->forAccount($this->account, ContentType::InstagramFeed)->scheduled()->create([
        'user_id' => $this->user->id,
    ]);
    $this->media = Media::factory()->stored()->ownedByPost($this->post)->create([
        'meta' => ['width' => 1080, 'height' => 1350],
    ]);
    $this->post->update(['media' => [MediaItem::fromMedia($this->media)->toArray()]]);
});

test('a scheduled threads image that became too wide fails without calling threads', function () {
    $threads = SocialAccount::factory()->threads()->create(['workspace_id' => $this->workspace->id]);
    $post = Post::factory()->forAccount($threads, ContentType::ThreadsPost)->scheduled()->create([
        'user_id' => $this->user->id,
    ]);
    $media = Media::factory()->stored()->ownedByPost($post)->create([
        'meta' => ['width' => 2200, 'height' => 200],
    ]);
    $post->update(['media' => [MediaItem::fromMedia($media)->toArray()]]);

    $publisher = Mockery::mock(ThreadsPublisher::class);
    $publisher->shouldNotReceive('publish');
    $this->app->instance(ThreadsPublisher::class, $publisher);

    (new PublishToSocialPlatform($post->fresh()))->handle();

    $platform = $post->fresh();
    $message = trans('posts.form.warnings.aspect_ratio_too_wide', [
        'destination' => ContentType::ThreadsPost->destinationLabel(),
        'current' => '11.00',
        'max' => '10.00',
    ]);

    expect($platform->publish_status)->toBe(PlatformStatus::Failed)
        ->and($platform->error_message)->toBe($message)
        ->and(data_get($platform->error_context, 'reason'))->toBe('media_invalid')
        ->and($post->fresh()->status)->toBe(PostStatus::Failed);
});

test('a scheduled off-ratio instagram feed image reaches the publisher for auto-fitting', function () {
    $this->media->update(['meta' => ['width' => 2000, 'height' => 1000]]);

    $publisher = Mockery::mock(InstagramPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturn(['id' => 'ig-1', 'url' => 'https://instagram.com/p/ig-1']);
    $this->app->instance(InstagramPublisher::class, $publisher);

    (new PublishToSocialPlatform($this->post->fresh()))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PlatformStatus::Published);
});

test('a still valid instagram feed image reaches the publisher', function () {
    $publisher = Mockery::mock(InstagramPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturn(['id' => 'ig-1', 'url' => 'https://instagram.com/p/ig-1']);
    $this->app->instance(InstagramPublisher::class, $publisher);

    (new PublishToSocialPlatform($this->post->fresh()))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PlatformStatus::Published)
        ->and($this->account->platform)->toBe(Platform::Instagram);
});

test('a resume of a publish the provider already accepted is not rechecked', function (string $checkpoint) {
    $this->media->update(['meta' => ['width' => 2000, 'height' => 1000]]);
    $this->post->update(['error_context' => [
        'category' => 'platform_unavailable',
        $checkpoint => ['stage' => 'final_container', 'container_id' => 'container-1'],
    ]]);

    $publisher = Mockery::mock(InstagramPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturn(['id' => 'ig-1', 'url' => 'https://instagram.com/p/ig-1']);
    $this->app->instance(InstagramPublisher::class, $publisher);

    (new PublishToSocialPlatform($this->post->fresh()))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PlatformStatus::Published);
})->with(['instagram_workflow', 'threads_workflow']);

test('a pinterest video resuming its upload is not rechecked', function () {
    $account = SocialAccount::factory()->pinterest()->create(['workspace_id' => $this->workspace->id]);
    $post = Post::factory()->forAccount($account, ContentType::PinterestVideoPin)->scheduled()->create([
        'user_id' => $this->user->id,
        'media' => [MediaItem::fromMedia($this->media)->toArray()],
        'error_context' => [
            'category' => 'platform_unavailable',
            'pinterest_workflow' => ['key' => 'media-key', 'media_id' => 'media-123'],
        ],
    ]);

    $publisher = Mockery::mock(PinterestPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturn(['id' => 'pin-1', 'url' => 'https://pinterest.com/pin/pin-1']);
    $this->app->instance(PinterestPublisher::class, $publisher);

    (new PublishToSocialPlatform($post->fresh()))->handle();

    expect($post->fresh()->publish_status)->toBe(PlatformStatus::Published);
});

test('an off-ratio instagram feed image passes recheck even with a legacy aspect ratio', function (string $legacyRatio) {
    $this->media->update(['meta' => ['width' => 2000, 'height' => 1000]]);
    $this->post->update(['meta' => ['aspect_ratio' => $legacyRatio]]);

    $publisher = Mockery::mock(InstagramPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturn(['id' => 'ig-1', 'url' => 'https://instagram.com/p/ig-1']);
    $this->app->instance(InstagramPublisher::class, $publisher);

    (new PublishToSocialPlatform($this->post->fresh()))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PlatformStatus::Published);
})->with(['1:1', '4:5', 'original']);
