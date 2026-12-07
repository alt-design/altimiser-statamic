<?php

namespace AltDesign\Altimiser\Assets;

use AltDesign\Altimiser\Applying\GitRepository;
use AltDesign\Altimiser\Applying\RecordFile;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Statamic\Contracts\Assets\Asset;
use Statamic\Contracts\Assets\AssetContainer;
use Throwable;

/**
 * An image from Altimiser, saved into the site's asset library.
 *
 * The bytes are stored exactly as they arrive. Google's images carry a signed
 * credential bound to the file, so this writes through the container's disk and
 * builds the asset from the path instead of using an upload, which would apply
 * the container's source preset and discard it.
 *
 * The reference is recorded on the asset as altimiser_image, so sending the same
 * image again returns the asset already saved, with whatever alt text the site
 * has given it since.
 */
class ImageAssets
{
    /** @var array<string, string> */
    private array $typesByExtension = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    private int $maximumSide = 8000;

    private int $maximumPixels = 40000000;

    public function __construct(
        private ImageContainer $containers,
        private GitRepository $git,
    ) {}

    /**
     * @param  array{reference: string, filename: string, mime_type: string, data: string, alt: string}  $image
     * @return array<string, mixed>
     */
    public function store(array $image): array
    {
        $container = $this->containers->resolve();

        if ($container === null) {
            return $this->refused('no_container', 'This site has no usable asset container to save images into: none called "'.config('altimiser.assets.container').'", or it is private or cannot be written to. Set ALTIMISER_ASSET_CONTAINER to the handle of a public one.');
        }

        if (! Cache::getStore() instanceof LockProvider) {
            return $this->refused('lock_unavailable', "This site's cache store cannot take locks, which saving an image needs so that two images cannot write to one file. Use a cache store that supports locks, such as file, database or redis.");
        }

        $lock = Cache::lock($this->lockName($container, $image['filename']), 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return $this->refused('busy', 'Another image with this file name is being saved. Try again in a moment.');
        }

        try {
            return $this->storeLocked($container, $image);
        } finally {
            $lock->release();
        }
    }

    /** One lock for every image that could take the same path, whichever reference it carries. */
    private function lockName(AssetContainer $container, string $filename): string
    {
        $folder = trim((string) config('altimiser.assets.folder'), '/');
        $path = $folder === '' ? $filename : "{$folder}/{$filename}";

        return 'altimiser.asset.'.sha1("{$container->handle()}::{$path}");
    }

    /**
     * @param  array{reference: string, filename: string, mime_type: string, data: string, alt: string}  $image
     * @return array<string, mixed>
     */
    private function storeLocked(AssetContainer $container, array $image): array
    {
        $bytes = (string) base64_decode($image['data'], true);

        if (! $this->isImageOfType($bytes, $image['mime_type'], $image['filename'])) {
            return $this->refused('not_an_image', "The file sent is not a {$image['mime_type']} image, or does not match its file name, so it was not saved.");
        }

        if ($this->exceedsPixelLimit($bytes)) {
            return $this->refused('too_large', "The image is larger than {$this->maximumSide} pixels on a side or {$this->maximumPixels} pixels in all, so it was not saved.");
        }

        [$asset, $existing] = $this->place($container, $image['filename'], $image['reference']);

        if ($existing) {
            return $this->describe('existing', $asset);
        }

        $alt = $this->altField($asset);

        try {
            $this->write($container, $asset, $bytes, $image, $alt);
        } catch (Throwable $exception) {
            $this->discard($container, $asset);

            return $this->refused('not_saved', "The image could not be written to the {$container->handle()} container: {$exception->getMessage()}");
        }

        $commit = $this->commit($asset, $image['filename']);

        if ($alt === null) {
            $commit['message'] = $this->noAltMessage($commit['message'] ?? null);
        }

        return $this->describe('created', $asset, $commit);
    }

    /**
     * @param  array{reference: string, alt: string}  $image
     *
     * @throws Throwable
     */
    private function write(AssetContainer $container, Asset $asset, string $bytes, array $image, ?string $alt): void
    {
        $container->disk()->put($asset->path(), $bytes);

        $asset->set('altimiser_image', $image['reference']);

        if ($alt !== null) {
            $asset->set($alt, $image['alt']);
        }

        if ($asset->save() === false) {
            throw new RuntimeException('Statamic declined to save the asset.');
        }
    }

    /** Takes away the file and any record of it, so a failed save leaves nothing to be mistaken for a saved image. */
    private function discard(AssetContainer $container, Asset $asset): void
    {
        rescue(fn () => $asset->deleteQuietly(), report: false);
        rescue(fn () => $container->disk()->delete($asset->path()), report: false);
    }

    private function exceedsPixelLimit(string $bytes): bool
    {
        [$width, $height] = getimagesizefromstring($bytes);

        return $width > $this->maximumSide || $height > $this->maximumSide || $width * $height > $this->maximumPixels;
    }

    private function isImageOfType(string $bytes, string $mimeType, string $filename): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($bytes === '' || ($this->typesByExtension[$extension] ?? null) !== $mimeType) {
            return false;
        }

        return finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $bytes) === $mimeType
            && getimagesizefromstring($bytes) !== false;
    }

    /**
     * The asset for this reference if it is already saved, otherwise a new one
     * at the first free path, numbered the way DraftEntries numbers a slug.
     *
     * @return array{0: Asset, 1: bool}
     */
    private function place(AssetContainer $container, string $filename, string $reference): array
    {
        $folder = trim((string) config('altimiser.assets.folder'), '/');
        $name = pathinfo($filename, PATHINFO_FILENAME);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        for ($suffix = 1; ; $suffix++) {
            $file = $suffix === 1 ? "{$name}.{$extension}" : "{$name}-{$suffix}.{$extension}";
            $path = $folder === '' ? $file : "{$folder}/{$file}";
            $saved = $container->asset($path);

            if ($saved === null && $container->disk()->exists($path)) {
                $saved = $container->makeAsset($path);
            }

            if ($saved === null) {
                return [$container->makeAsset($path), false];
            }

            if ($saved?->get('altimiser_image') === $reference) {
                return [$saved, $container->disk()->exists($path)];
            }
        }
    }

    /** The first of the configured alt text fields that the asset's blueprint has. */
    private function altField(Asset $asset): ?string
    {
        $blueprint = $asset->blueprint();

        foreach ((array) config('altimiser.fields.image', []) as $handle) {
            if ($blueprint->hasField($handle)) {
                return $handle;
            }
        }

        return null;
    }

    private function noAltMessage(?string $commitMessage): string
    {
        $candidates = implode(' or ', (array) config('altimiser.fields.image', []));
        $message = "The image was saved, but the alt text was not: the asset blueprint has no {$candidates} field to put it in.";

        return $commitMessage === null ? $message : "{$message} {$commitMessage}";
    }

    /**
     * Commits the file and its meta file together where the container's disk is
     * inside the repository. A remote disk, or one outside the working tree, has
     * nothing for git to hold.
     *
     * @return array<string, mixed>
     */
    private function commit(Asset $asset, string $filename): array
    {
        $files = $this->repositoryFiles($asset);

        if ($files === [] || ! $this->git->enabled() || ! $this->git->isAvailable() || $this->allClean($files)) {
            return [];
        }

        $commit = $this->git->commit($files, "[BOT] Altimiser: image {$filename}");

        return $commit === null
            ? ['commit' => null, 'message' => "{$filename} was saved but could not be committed. It needs committing by hand."]
            : ['file' => $files[0], 'commit' => $commit, 'pushed' => $this->git->push()];
    }

    /**
     * The asset's file first, then its meta file, as paths from the project root.
     *
     * @return array<int, string>
     */
    private function repositoryFiles(Asset $asset): array
    {
        $files = [];

        foreach ([$asset->path(), $asset->metaPath()] as $path) {
            $relative = $this->relativeToProject($asset, $path);

            if ($relative !== null) {
                $files[] = $relative;
            }
        }

        return $files;
    }

    private function relativeToProject(Asset $asset, string $path): ?string
    {
        try {
            $absolute = $asset->container()->disk()->filesystem()->path($path);
        } catch (Throwable) {
            return null;
        }

        return is_string($absolute) ? RecordFile::existing($absolute) : null;
    }

    /** @param  array<int, string>  $files */
    private function allClean(array $files): bool
    {
        foreach ($files as $file) {
            if (! $this->git->isClean($file)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function describe(string $status, Asset $asset, array $extra = []): array
    {
        return [
            'status' => $status,
            'asset' => $asset->id(),
            'url' => $asset->absoluteUrl(),
            'edit_url' => $this->editUrl($asset),
            ...$extra,
        ];
    }

    private function editUrl(Asset $asset): ?string
    {
        try {
            return $asset->editUrl();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{status: string, reason: string, message: string} */
    private function refused(string $reason, string $message): array
    {
        return ['status' => 'refused', 'reason' => $reason, 'message' => $message];
    }
}
