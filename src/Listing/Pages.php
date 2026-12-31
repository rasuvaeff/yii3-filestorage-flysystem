<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageFlysystem\Listing;

use Generator;
use Iterator;
use League\Flysystem\FilesystemException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;

/**
 * Serves the listings of a store page by page, and checks the order of an
 * adapter that was declared to list in one.
 *
 * @internal
 */
final readonly class Pages
{
    /**
     * @param non-empty-string $name The store's name, for messages.
     */
    public function __construct(
        private string $name,
        public bool $ordered,
    ) {}

    /**
     * Serves one page from a listing, continuing the parked one when the
     * cursor is where it stopped.
     *
     * The listing is driven by hand — `valid()`, `current()`, `next()` —
     * because a generator cannot be rewound, and a `foreach` would try.
     *
     * @template T of StoredObject|QuarantinedObject
     *
     * @param Continuation<T> $continuation
     * @param \Closure(?string): Iterator<int, T> $start
     *
     * @return Generator<int, T>
     *
     * @throws StoreException
     */
    public function page(
        Continuation $continuation,
        ?string $after,
        int $limit,
        \Closure $start,
        string $failure,
    ): Generator {
        try {
            $entries = $continuation->resume($after) ?? $start($after);
            $yielded = 0;

            while ($entries->valid()) {
                $entry = $entries->current();
                \assert($entry !== null);
                $key = $this->cursorKey($entry);
                $continuation->park($entries, $key);

                yield $entry;

                if (++$yielded >= $limit) {
                    return;
                }

                if ($continuation->holds($entries)) {
                    $entries->next();
                } else {
                    // Another page of this store took or replaced the parked
                    // listing while this one was suspended. Sharing one
                    // iterator would make each skip the other's entries.
                    $entries = $start($key);
                }
            }
            // An exhausted listing stays parked: the caller's next page, from
            // this page's last key, answers "nothing more" without listing
            // the store again, and is then forgotten.
        } catch (FilesystemException $e) {
            $continuation->clear();

            throw new StoreException($failure, 0, $e);
        } catch (StoreException $e) {
            $continuation->clear();

            throw $e;
        }
    }

    /**
     * @throws StoreException
     */
    public function assertAscending(?string $previous, string $current): void
    {
        if ($previous !== null && strcmp($current, $previous) <= 0) {
            throw new StoreException(
                "Store \"{$this->name}\" was declared with orderedListing, but its adapter does not list in strcmp "
                . "order: \"{$current}\" after \"{$previous}\". Paging on would skip objects; construct the store "
                . 'without orderedListing',
            );
        }
    }

    /**
     * Where a listing of this entry resumes. A concrete union, not the
     * template of page(): psalm 7.0 (the prefer-lowest job) does not narrow a
     * template by instanceof.
     *
     * @return non-empty-string
     */
    private function cursorKey(StoredObject|QuarantinedObject $entry): string
    {
        return $entry instanceof StoredObject ? $entry->id->relativePath : $entry->token;
    }
}
