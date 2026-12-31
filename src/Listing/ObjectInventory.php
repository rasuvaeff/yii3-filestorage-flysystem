<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageFlysystem\Listing;

use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use Iterator;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

/**
 * What a store holds outside its quarantine: the listing garbage collection
 * sweeps, and the members of an object set.
 *
 * @internal
 */
final readonly class ObjectInventory
{
    /** @var Continuation<StoredObject> */
    private Continuation $listing;

    /**
     * @param non-empty-string $name The store's name, for messages.
     * @param non-empty-string|null $quarantinePrefix
     */
    public function __construct(
        private string $name,
        private FilesystemOperator $filesystem,
        private Pages $pages,
        private ?string $quarantinePrefix,
    ) {
        /** @var Continuation<StoredObject> $listing */
        $listing = new Continuation();
        $this->listing = $listing;
    }

    /**
     * Whether a path lies inside the quarantine — and so must not be written,
     * listed or restored to.
     */
    public function isQuarantined(string $relativePath): bool
    {
        return $this->quarantinePrefix !== null
            && ($relativePath === $this->quarantinePrefix
                || str_starts_with($relativePath, $this->quarantinePrefix . '/'));
    }

    /**
     * One page of the inventory, in `strcmp` order.
     *
     * A page that starts where the previous one ended continues the same
     * listing, so a whole pass costs one listing of the store, not one per
     * page (review 1.0 #6). Any other cursor starts a fresh listing and skips
     * forward. With `orderedListing` the listing is streamed and its
     * order verified pair by pair; without it, it is read and sorted once per
     * pass — memory proportional to the store, once, instead of per page.
     *
     * Never lists the quarantine, nor a path with a segment starting with `.`
     * (`.keep`, `.well-known/`): no generator emits one.
     *
     * @return iterable<int, StoredObject>
     */
    public function objects(
        ?string $afterPath,
        int $limit,
    ): iterable {
        return $this->pages->page(
            $this->listing,
            $afterPath,
            $limit,
            fn(?string $after): Iterator => $this->inventory($after),
            "Could not list store \"{$this->name}\"",
        );
    }

    /**
     * The files a set describes, by relative path.
     *
     * @return list<non-empty-string>
     *
     * @throws FilesystemException
     */
    public function members(ObjectSet $set): array
    {
        $members = [];

        if ($set->isTree()) {
            if ($this->filesystem->fileExists($set->path)) {
                return [$set->path];
            }

            foreach ($this->filesystem->listContents($set->path, true) as $attributes) {
                if (
                    $attributes instanceof FileAttributes
                    && !$this->isQuarantined($attributes->path())
                    && $this->isAddressable($attributes->path())
                ) {
                    $members[] = (new StoredObjectId($attributes->path()))->relativePath;
                }
            }
        } else {
            foreach ($this->filesystem->listContents($set->directory() ?? '', false) as $attributes) {
                if ($attributes instanceof FileAttributes && $set->contains($attributes->path())) {
                    $members[] = (new StoredObjectId($attributes->path()))->relativePath;
                }
            }
        }

        return $members;
    }

    /**
     * Every object after the cursor, in `strcmp` order.
     *
     * @return Generator<int, StoredObject, mixed, void>
     *
     * @throws FilesystemException
     * @throws StoreException
     */
    private function inventory(?string $after): Generator
    {
        $listing = $this->filesystem->listContents('', true);

        if ($this->pages->ordered) {
            $previous = null;
            foreach ($listing as $attributes) {
                if (!$attributes instanceof FileAttributes) {
                    continue;
                }

                $path = $attributes->path();
                $this->pages->assertAscending($previous, $path);
                $previous = $path;

                if ($this->listable($path) && ($after === null || strcmp($path, $after) > 0)) {
                    yield $this->storedObject($path, $attributes->lastModified(), $attributes->fileSize());
                }
            }

            return;
        }

        // Not sortByPath(): that keeps whole FileAttributes objects. A path,
        // a timestamp and a size are all a page needs.
        /** @var list<array{string, int|null, int|null}> $entries */
        $entries = [];
        foreach ($listing as $attributes) {
            if (!$attributes instanceof FileAttributes) {
                continue;
            }

            $path = $attributes->path();
            if ($this->listable($path) && ($after === null || strcmp($path, $after) > 0)) {
                $entries[] = [$path, $attributes->lastModified(), $attributes->fileSize()];
            }
        }
        unset($listing);

        usort(
            $entries,
            /**
             * @param array{string, int|null, int|null} $a
             * @param array{string, int|null, int|null} $b
             */
            static fn(array $a, array $b): int => strcmp($a[0], $b[0]),
        );

        foreach ($entries as [$path, $modified, $size]) {
            yield $this->storedObject($path, $modified, $size);
        }
    }

    /**
     * Neither the quarantine nor a hidden path (a segment starting with `.`),
     * nor a key this store could not have written.
     */
    private function listable(string $path): bool
    {
        return !$this->isQuarantined($path)
            && !str_starts_with($path, '.')
            && !str_contains($path, '/.')
            && $this->isAddressable($path);
    }

    /**
     * Whether a key can be the path of an object at all. A bucket takes names
     * core's paths never have — a backslash, for one — and whoever wrote them,
     * it was not this store. Listing one used to throw from the middle of the
     * walk and end `gc --orphans` on every run.
     */
    private function isAddressable(string $path): bool
    {
        try {
            new StoredObjectId($path);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Both come with the listing (S3's ListObjectsV2 carries LastModified and
     * Size), so this costs no request per object. An adapter that leaves the
     * timestamp out gets null, and the orphan sweep never deletes an undated
     * object.
     */
    private function storedObject(string $path, ?int $modified, ?int $size): StoredObject
    {
        return new StoredObject(
            id: new StoredObjectId($path),
            lastModified: $modified === null ? null : new DateTimeImmutable('@' . $modified),
            size: $size,
        );
    }
}
