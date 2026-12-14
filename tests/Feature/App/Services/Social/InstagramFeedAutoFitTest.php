<?php

declare(strict_types=1);

use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Services\Media\MediaOptimizer;
use App\Services\Social\InstagramPublisher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake();
    $this->workspace = Workspace::factory()->create();
    $this->socialAccount = SocialAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::Instagram,
        'platform_user_id' => '12345678',
        'access_token' => 'test-token',
    ]);
    $this->post = Post::factory()->forAccount($this->socialAccount)->create([
        'content' => 'Auto-fit test caption',
        'content_type' => ContentType::InstagramFeed,
    ]);
    $this->post->setRelation('socialAccount', $this->socialAccount);
});

test('instagram feed sends an in-bounds image untouched without fitting', function () {
    $mockOptimizer = Mockery::mock(MediaOptimizer::class);
    $mockOptimizer->shouldNotReceive('fitToCanvas');
    app()->instance(MediaOptimizer::class, $mockOptimizer);

    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-1'], 200),
        '*/container-1*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'post-1'], 200),
        '*/post-1*' => Http::response(['permalink' => 'https://instagram.com/p/inbounds'], 200),
    ]);

    $this->post->update([
        'media' => [[
            'id' => 'img-1',
            'path' => 'medias/valid.jpg',
            'url' => 'https://example.com/medias/valid.jpg',
            'mime_type' => 'image/jpeg',
            'original_filename' => 'valid.jpg',
            'meta' => ['width' => 1080, 'height' => 1350],
        ]],
    ]);

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('post-1');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/12345678/media')
        && ! str_contains($request->url(), 'media_publish')
        && data_get($request->data(), 'image_url') === 'https://example.com/medias/valid.jpg');
});

test('instagram feed auto-fits a too-tall image to 3:4 canvas on publish', function () {
    $mockOptimizer = Mockery::mock(MediaOptimizer::class);
    $mockOptimizer->shouldReceive('fitToCanvas')
        ->once()
        ->with(Mockery::type('string'), 1080, 1440)
        ->andReturnUsing(function (string $tempFile): string {
            $out = tempnam(sys_get_temp_dir(), 'ig_feed_fit_');
            copy($tempFile, $out);

            return $out;
        });
    app()->instance(MediaOptimizer::class, $mockOptimizer);

    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-tall'], 200),
        '*/container-tall*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'post-tall'], 200),
        '*/post-tall*' => Http::response(['permalink' => 'https://instagram.com/p/tall'], 200),
        '*' => Http::response(file_get_contents(base_path('tests/fixtures/1x1.png')), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->post->update([
        'media' => [[
            'id' => 'img-tall',
            'path' => 'medias/tall.jpg',
            'url' => 'https://example.com/medias/tall.jpg',
            'mime_type' => 'image/jpeg',
            'original_filename' => 'tall.jpg',
            'meta' => ['width' => 1080, 'height' => 1920],
        ]],
    ]);

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('post-tall');

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/12345678/media') || str_contains($request->url(), 'media_publish')) {
            return false;
        }

        $imageUrl = (string) data_get($request->data(), 'image_url', '');

        return str_contains($imageUrl, 'social-crops/') && ! str_contains($imageUrl, 'example.com');
    });
});

test('instagram feed auto-fits a too-wide image to 1.91:1 canvas on publish', function () {
    $mockOptimizer = Mockery::mock(MediaOptimizer::class);
    $mockOptimizer->shouldReceive('fitToCanvas')
        ->once()
        ->with(Mockery::type('string'), 1440, 754)
        ->andReturnUsing(function (string $tempFile): string {
            $out = tempnam(sys_get_temp_dir(), 'ig_feed_fit_');
            copy($tempFile, $out);

            return $out;
        });
    app()->instance(MediaOptimizer::class, $mockOptimizer);

    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-wide'], 200),
        '*/container-wide*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'post-wide'], 200),
        '*/post-wide*' => Http::response(['permalink' => 'https://instagram.com/p/wide'], 200),
        '*' => Http::response(file_get_contents(base_path('tests/fixtures/1x1.png')), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->post->update([
        'media' => [[
            'id' => 'img-wide',
            'path' => 'medias/wide.jpg',
            'url' => 'https://example.com/medias/wide.jpg',
            'mime_type' => 'image/jpeg',
            'original_filename' => 'wide.jpg',
            'meta' => ['width' => 2500, 'height' => 1000],
        ]],
    ]);

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('post-wide');

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/12345678/media') || str_contains($request->url(), 'media_publish')) {
            return false;
        }

        $imageUrl = (string) data_get($request->data(), 'image_url', '');

        return str_contains($imageUrl, 'social-crops/') && ! str_contains($imageUrl, 'example.com');
    });
});

test('instagram carousel fits only off-ratio images and leaves valid ones untouched', function () {
    $mockOptimizer = Mockery::mock(MediaOptimizer::class);
    $mockOptimizer->shouldReceive('fitToCanvas')
        ->once()
        ->with(Mockery::type('string'), 1080, 1440)
        ->andReturnUsing(function (string $tempFile): string {
            $out = tempnam(sys_get_temp_dir(), 'ig_feed_fit_');
            copy($tempFile, $out);

            return $out;
        });
    app()->instance(MediaOptimizer::class, $mockOptimizer);

    $sentImageUrls = [];

    Http::fake([
        '*/12345678/media' => function ($request) use (&$sentImageUrls) {
            if (data_get($request->data(), 'is_carousel_item') === 'true') {
                $sentImageUrls[] = (string) data_get($request->data(), 'image_url');

                return Http::response(['id' => 'child-'.count($sentImageUrls)], 200);
            }

            return Http::response(['id' => 'carousel-container'], 200);
        },
        '*/carousel-container*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'carousel-post'], 200),
        '*/carousel-post*' => Http::response(['permalink' => 'https://instagram.com/p/carousel'], 200),
        '*' => Http::response(file_get_contents(base_path('tests/fixtures/1x1.png')), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->post->update([
        'media' => [
            [
                'id' => 'img-square',
                'path' => 'medias/square.jpg',
                'url' => 'https://example.com/medias/square.jpg',
                'mime_type' => 'image/jpeg',
                'original_filename' => 'square.jpg',
                'meta' => ['width' => 1080, 'height' => 1080],
            ],
            [
                'id' => 'img-tall',
                'path' => 'medias/tall.jpg',
                'url' => 'https://example.com/medias/tall.jpg',
                'mime_type' => 'image/jpeg',
                'original_filename' => 'tall.jpg',
                'meta' => ['width' => 1080, 'height' => 1920],
            ],
        ],
    ]);

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('carousel-post')
        ->and($sentImageUrls)->toHaveCount(2)
        ->and($sentImageUrls[0])->toBe('https://example.com/medias/square.jpg')
        ->and($sentImageUrls[1])->toContain('social-crops/');
});
