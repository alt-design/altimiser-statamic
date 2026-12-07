<?php

use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use BadMethodCallException;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Statamic\Events\AssetSaved;
use Statamic\Events\AssetSaving;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Stache;

uses(PanelTestCase::class);

beforeEach(function () {
    $this->scratch = sys_get_temp_dir().'/altimiser-images-'.uniqid();
    File::ensureDirectoryExists("{$this->scratch}/containers");

    Stache::store('asset-containers')->directory("{$this->scratch}/containers");

    config()->set('altimiser.secret', 'shared-secret');
    config()->set('altimiser.git.enabled', false);
    config()->set('filesystems.disks.altimiser_images', [
        'driver' => 'local',
        'root' => "{$this->scratch}/public",
        'url' => '/assets',
        'visibility' => 'public',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->scratch);
});

function imageContainer(string $handle = 'assets'): void
{
    AssetContainer::make($handle)->disk('altimiser_images')->save();
}

function pngBytes(int $width = 4): string
{
    $image = imagecreatetruecolor($width, 4);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** @return array<string, string> */
function imagePayload(array $overrides = []): array
{
    return [
        'reference' => 'generated-image-17',
        'filename' => 'a-loft-with-a-skylight-17.png',
        'mime_type' => 'image/png',
        'data' => base64_encode(pngBytes()),
        'alt' => 'A loft room with a skylight',
        ...$overrides,
    ];
}

function postSigned(string $uri, array $payload, bool $signed = true)
{
    $body = json_encode($payload);
    $timestamp = time();
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($signed) {
        $headers['HTTP_X_ALTIMISER_TIMESTAMP'] = (string) $timestamp;
        $headers['HTTP_X_ALTIMISER_SIGNATURE'] = 'sha256='.hash_hmac('sha256', "{$timestamp}\n{$body}", 'shared-secret');
    }

    return test()->call('POST', "/!/altimiser/{$uri}", [], [], [], $headers, $body);
}

it('saves the image unchanged and writes the alt text', function () {
    imageContainer();
    $payload = imagePayload();

    $response = postSigned('assets', $payload)->assertOk();

    expect($response->json('status'))->toBe('created')
        ->and($response->json('asset'))->toBe('assets::altimiser/a-loft-with-a-skylight-17.png')
        ->and($response->json('url'))->toEndWith('/assets/altimiser/a-loft-with-a-skylight-17.png')
        ->and($response->json('url'))->toStartWith('http')
        ->and($response->json('edit_url'))->toContain('assets/browse/assets/altimiser/a-loft-with-a-skylight-17.png/edit')
        ->and(file_get_contents("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBe(base64_decode($payload['data']));

    $asset = AssetContainer::find('assets')->asset('altimiser/a-loft-with-a-skylight-17.png');

    expect($asset->get('alt'))->toBe('A loft room with a skylight')
        ->and($asset->get('altimiser_image'))->toBe('generated-image-17');
});

it('returns the asset already saved for the same reference and leaves its alt text alone', function () {
    imageContainer();
    postSigned('assets', imagePayload())->assertOk();

    $asset = AssetContainer::find('assets')->asset('altimiser/a-loft-with-a-skylight-17.png');
    $asset->set('alt', 'Edited by an editor')->save();

    $response = postSigned('assets', imagePayload(['alt' => 'A different description']))->assertOk();

    expect($response->json('status'))->toBe('existing')
        ->and($response->json('asset'))->toBe('assets::altimiser/a-loft-with-a-skylight-17.png')
        ->and(AssetContainer::find('assets')->assets()->count())->toBe(1)
        ->and(AssetContainer::find('assets')->asset('altimiser/a-loft-with-a-skylight-17.png')->get('alt'))->toBe('Edited by an editor');
});

it('numbers the file name when another image has taken it', function () {
    imageContainer();
    postSigned('assets', imagePayload())->assertOk();

    $other = imagePayload(['reference' => 'generated-image-18', 'data' => base64_encode(pngBytes(8))]);
    $response = postSigned('assets', $other)->assertOk();

    expect($response->json('status'))->toBe('created')
        ->and($response->json('asset'))->toBe('assets::altimiser/a-loft-with-a-skylight-17-2.png');

    $again = postSigned('assets', $other)->assertOk();

    expect($again->json('status'))->toBe('existing')
        ->and($again->json('asset'))->toBe('assets::altimiser/a-loft-with-a-skylight-17-2.png')
        ->and(AssetContainer::find('assets')->assets()->count())->toBe(2);
});

it('does not overwrite a file that is in the folder without being an asset of ours', function () {
    imageContainer();
    File::ensureDirectoryExists("{$this->scratch}/public/altimiser");
    File::put("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png", 'somebody else');

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('asset'))->toBe('assets::altimiser/a-loft-with-a-skylight-17-2.png')
        ->and(file_get_contents("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBe('somebody else');
});

it('refuses bytes that are not the image type named', function (string $filename, string $mime, string $data) {
    imageContainer();

    $response = postSigned('assets', imagePayload(['filename' => $filename, 'mime_type' => $mime, 'data' => $data]))->assertOk();

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('not_an_image')
        ->and($response->json('message'))->not->toBeEmpty()
        ->and(AssetContainer::find('assets')->assets()->count())->toBe(0);
})->with([
    'a png sent as a jpeg' => ['loft.jpg', 'image/jpeg', fn () => base64_encode(pngBytes())],
    'text sent as a png' => ['loft.png', 'image/png', fn () => base64_encode('not an image at all')],
    'an extension that disagrees with the type' => ['loft.jpg', 'image/png', fn () => base64_encode(pngBytes())],
]);

it('refuses with no_container when the site has none', function () {
    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('no_container');
});

it('refuses with no_container when the named one is missing and the site has several', function () {
    imageContainer('first');
    imageContainer('second');

    expect(postSigned('assets', imagePayload())->json('reason'))->toBe('no_container');
});

it('uses the only container when the named one does not exist', function () {
    imageContainer('library');

    expect(postSigned('assets', imagePayload())->json('asset'))->toBe('library::altimiser/a-loft-with-a-skylight-17.png');
});

it('saves into the container and folder the settings name', function () {
    imageContainer('first');
    imageContainer('second');
    config()->set('altimiser.assets', ['container' => 'second', 'folder' => 'generated/ai']);

    expect(postSigned('assets', imagePayload())->json('asset'))->toBe('second::generated/ai/a-loft-with-a-skylight-17.png');
});

it('saves the image and says so when the blueprint has no alt text field', function () {
    imageContainer();
    config()->set('altimiser.fields.image', ['no_such_field']);

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('status'))->toBe('created')
        ->and($response->json('message'))->toContain('alt text was not')
        ->and(AssetContainer::find('assets')->asset('altimiser/a-loft-with-a-skylight-17.png')->get('alt'))->toBeNull();
});

it('rejects a request that does not meet the limits', function (array $overrides) {
    imageContainer();

    postSigned('assets', imagePayload($overrides))->assertStatus(422);
})->with([
    'a file name with capitals' => [['filename' => 'Loft.png']],
    'a file name with a path' => [['filename' => '../loft.png']],
    'a file name with doubled hyphens' => [['filename' => 'a--b.png']],
    'an extension that is not allowed' => [['filename' => 'loft.gif']],
    'a type that is not allowed' => [['mime_type' => 'image/gif']],
    'data that is not base64' => [['data' => 'not base64!!']],
    'a missing alt' => [['alt' => '']],
    'a reference over 64 characters' => [['reference' => str_repeat('a', 65)]],
    'data over 10 MB' => [['data' => base64_encode(str_repeat('a', 10 * 1024 * 1024 + 1))]],
]);

it('answers an unreadable body with the usual 422', function () {
    imageContainer();

    $response = test()->call('POST', '/!/altimiser/assets', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) time(),
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', time()."\n{not json", 'shared-secret'),
    ], '{not json');

    $response->assertStatus(422);
});

it('refuses an unsigned request', function () {
    imageContainer();

    postSigned('assets', imagePayload(), signed: false)->assertStatus(401);

    expect(AssetContainer::find('assets')->assets()->count())->toBe(0);
});

it('lists content.images on health only when a container resolves', function () {
    $without = healthCapabilities();
    imageContainer();
    $with = healthCapabilities();

    expect($without)->not->toContain('content.images')
        ->not->toContain('content.draft_images')
        ->and($with)->toContain('content.images')
        ->toContain('content.draft_images');
});

function healthCapabilities(): array
{
    $timestamp = time();
    $response = test()->call('GET', '/!/altimiser/health', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', "{$timestamp}\n", 'shared-secret'),
    ]);

    return $response->assertOk()->json('capabilities');
}

function repositoryDisk(): void
{
    $root = base_path('tests/tmp/assets');
    File::ensureDirectoryExists($root);
    config()->set('filesystems.disks.altimiser_images.root', $root);
}

it('commits the file and its meta file together', function () {
    repositoryDisk();
    imageContainer();

    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(true);
    $git->shouldReceive('isClean')->andReturn(false);
    $git->shouldReceive('commit')->once()->with([
        'tests/tmp/assets/altimiser/a-loft-with-a-skylight-17.png',
        'tests/tmp/assets/altimiser/.meta/a-loft-with-a-skylight-17.png.yaml',
    ], '[BOT] Altimiser: image a-loft-with-a-skylight-17.png')->andReturn('abc1234');
    $git->shouldReceive('push')->andReturn(true);
    app()->instance(GitRepository::class, $git);

    $response = postSigned('assets', imagePayload())->assertOk();

    File::deleteDirectory(base_path('tests/tmp'));

    expect($response->json('commit'))->toBe('abc1234')
        ->and($response->json('pushed'))->toBeTrue()
        ->and($response->json('file'))->toBe('tests/tmp/assets/altimiser/a-loft-with-a-skylight-17.png');
});

it('says so when the commit fails, and still returns the asset', function () {
    repositoryDisk();
    imageContainer();

    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldReceive('isAvailable')->andReturn(true);
    $git->shouldReceive('isClean')->andReturn(false);
    $git->shouldReceive('commit')->andReturn(null);
    app()->instance(GitRepository::class, $git);

    $response = postSigned('assets', imagePayload())->assertOk();

    File::deleteDirectory(base_path('tests/tmp'));

    expect($response->json('status'))->toBe('created')
        ->and($response->json())->toHaveKey('commit')
        ->and($response->json('commit'))->toBeNull()
        ->and($response->json('message'))->toContain('could not be committed');
});

it('skips git for a container outside the repository', function () {
    imageContainer();

    $git = Mockery::mock(GitRepository::class);
    $git->shouldReceive('enabled')->andReturn(true);
    $git->shouldNotReceive('commit');
    app()->instance(GitRepository::class, $git);

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json())->not->toHaveKey('commit');
});

it('refuses an image declaring more pixels than the limit', function (int $width, int $height) {
    imageContainer();
    $bytes = pngBytes();
    $bytes = substr_replace($bytes, pack('N2', $width, $height), 16, 8);

    $response = postSigned('assets', imagePayload(['data' => base64_encode($bytes)]))->assertOk();

    expect($response->json('reason'))->toBe('too_large')
        ->and(AssetContainer::find('assets')->assets()->count())->toBe(0);
})->with([
    'too tall' => [4, 9000],
    'too many pixels' => [7000, 7000],
]);

it('removes the file and refuses with not_saved when the save is declined', function () {
    imageContainer();
    Event::listen(AssetSaving::class, fn () => false);

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('not_saved')
        ->and($response->json('message'))->toContain('declined')
        ->and(file_exists("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBeFalse();
});

it('removes the record as well as the file when something fails after the asset is saved, so the next try saves it afresh', function () {
    imageContainer();
    Event::listen(AssetSaved::class, fn () => throw new RuntimeException('The search index could not be updated.'));

    $failed = postSigned('assets', imagePayload())->assertOk();

    expect($failed->json('reason'))->toBe('not_saved')
        ->and(AssetContainer::find('assets')->asset('altimiser/a-loft-with-a-skylight-17.png'))->toBeNull();

    Event::forget(AssetSaved::class);

    expect(postSigned('assets', imagePayload())->json('status'))->toBe('created');
});

it('writes the file again for an image of ours whose file has gone', function () {
    imageContainer();
    postSigned('assets', imagePayload())->assertOk();
    File::delete("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png");

    expect(postSigned('assets', imagePayload())->json('status'))->toBe('created')
        ->and(file_exists("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBeTrue();
});

it('refuses with not_saved when the disk cannot be written to', function () {
    imageContainer();
    File::ensureDirectoryExists("{$this->scratch}/public/altimiser");
    chmod("{$this->scratch}/public/altimiser", 0555);

    $response = postSigned('assets', imagePayload())->assertOk();

    chmod("{$this->scratch}/public/altimiser", 0755);

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('not_saved');
});

it('does not use a private container, or advertise images for one', function () {
    config()->set('filesystems.disks.altimiser_images.url', null);
    imageContainer();

    expect(postSigned('assets', imagePayload())->json('reason'))->toBe('no_container')
        ->and(healthCapabilities())->not->toContain('content.images');
});

it('does not use a local disk that cannot be written to, whatever code_writable says', function () {
    imageContainer();
    File::ensureDirectoryExists("{$this->scratch}/public");
    chmod("{$this->scratch}/public", 0555);
    config()->set('altimiser.code_writable', true);

    $unwritable = healthCapabilities();

    chmod("{$this->scratch}/public", 0755);

    expect($unwritable)->not->toContain('content.images');
});

it('returns the existing asset when the listing is stale but the file is there', function () {
    imageContainer();
    postSigned('assets', imagePayload())->assertOk();
    $container = AssetContainer::find('assets');
    $container->asset('altimiser/a-loft-with-a-skylight-17.png');
    Cache::flush();

    expect(postSigned('assets', imagePayload())->json('status'))->toBe('existing');
});

/** @param  class-string<Store>  $store */
function cacheStoreOf(string $store): void
{
    Cache::extend('altimiser_test', fn () => Cache::repository(new $store));
    config()->set('cache.stores.altimiser_test', ['driver' => 'altimiser_test']);
    config()->set('cache.default', 'altimiser_test');
}

class LockRecordingStore extends ArrayStore
{
    /** @var array<int, string> */
    public static array $names = [];

    public function lock($name, $seconds = 0, $owner = null)
    {
        self::$names[] = $name;

        return parent::lock($name, $seconds, $owner);
    }
}

class StoreWithHeldLocks extends ArrayStore
{
    public function lock($name, $seconds = 0, $owner = null)
    {
        return new HeldLock($this, $name, $seconds, $owner);
    }
}

class HeldLock extends ArrayLock
{
    public function block($seconds, $callback = null)
    {
        throw new LockTimeoutException;
    }
}

class StoreWithoutLocks implements Store
{
    public function lock($name, $seconds = 0, $owner = null)
    {
        throw new BadMethodCallException('This cache store does not support locks.');
    }

    public function get($key)
    {
        return null;
    }

    public function many(array $keys)
    {
        return array_fill_keys($keys, null);
    }

    public function put($key, $value, $seconds)
    {
        return true;
    }

    public function putMany(array $values, $seconds)
    {
        return true;
    }

    public function increment($key, $value = 1)
    {
        return false;
    }

    public function decrement($key, $value = 1)
    {
        return false;
    }

    public function forever($key, $value)
    {
        return true;
    }

    public function touch($key, $seconds)
    {
        return true;
    }

    public function forget($key)
    {
        return true;
    }

    public function flush()
    {
        return true;
    }

    public function getPrefix()
    {
        return '';
    }
}

it('takes the same lock for two different images with one file name, and another for a different name', function () {
    imageContainer();
    cacheStoreOf(LockRecordingStore::class);
    LockRecordingStore::$names = [];

    postSigned('assets', imagePayload())->assertOk();
    postSigned('assets', imagePayload(['reference' => 'generated-image-18', 'data' => base64_encode(pngBytes(8))]))->assertOk();
    postSigned('assets', imagePayload(['reference' => 'generated-image-19', 'filename' => 'a-different-name-19.png']))->assertOk();

    $names = array_values(array_filter(LockRecordingStore::$names, fn (string $name): bool => str_starts_with($name, 'altimiser.asset.')));

    expect($names)->toHaveCount(3)
        ->and($names[0])->toBe($names[1])
        ->and($names[2])->not->toBe($names[0]);
});

it('refuses with lock_unavailable when the cache store cannot take locks', function () {
    imageContainer();
    cacheStoreOf(StoreWithoutLocks::class);

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('lock_unavailable')
        ->and(file_exists("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBeFalse();
});

it('refuses with busy when the lock is still held after the wait', function () {
    imageContainer();
    cacheStoreOf(StoreWithHeldLocks::class);

    $response = postSigned('assets', imagePayload())->assertOk();

    expect($response->json('status'))->toBe('refused')
        ->and($response->json('reason'))->toBe('busy')
        ->and(file_exists("{$this->scratch}/public/altimiser/a-loft-with-a-skylight-17.png"))->toBeFalse();
});
