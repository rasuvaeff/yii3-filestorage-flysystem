<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageFlysystem;

use DateTimeImmutable;
use Generator;
use Iterator;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Visibility;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3FilestorageFlysystem\Listing\Continuation;
use Rasuvaeff\Yii3FilestorageFlysystem\Listing\ObjectInventory;
use Rasuvaeff\Yii3FilestorageFlysystem\Listing\Pages;

/**
 * The private prefix a store moves objects into instead of deleting them.
 *
 * Without a prefix it still answers {@see problem()}, and every operation
 * throws.
 *
 * @internal
 */
final readonly class PrefixQuarantine
{
    /** @var Continuation<QuarantinedObject> */
    private Continuation $listing;

    /**
     * @param non-empty-string $name The store's name, for messages.
     * @param non-empty-string|null $prefix
     */
    public function __construct(
        private string $name,
        private FilesystemOperator $filesystem,
        private ObjectInventory $inventory,
        private Pages $pages,
        private ?string $prefix,
    ) {
        /** @var Continuation<QuarantinedObject> $listing */
        $listing = new Continuation();
        $this->listing = $listing;
    }

    /**
     * Moves every existing member of the set to `<prefix>/<token>/<path>`.
     *
     * The move asks for private visibility, because Flysystem's S3 copy
     * otherwise carries the source's ACL along and a deleted public object
     * would stay downloadable for the whole retention period. A member that
     * vanished between the listing and its move is skipped, as on a local
     * filesystem. Any other failure puts the members already moved back
     * before throwing, so the set stays whole (core 0.10 contract): a
     * half-quarantined set whose row stays would have the moved part purged
     * by the retention. A member that cannot go back stays under the entry,
     * where {@see quarantined()} finds it and `gc` restores it while a row
     * references it. A member put back gets the filesystem's default
     * visibility, like {@see restore()}.
     */
    public function quarantine(ObjectSet $objects, DateTimeImmutable $now): ?QuarantinedObject
    {
        $quarantine = $this->requireQuarantine();

        try {
            $members = $this->inventory->members($objects);
        } catch (FilesystemException $e) {
            throw new StoreException("Could not list \"{$objects->path}\" in store \"{$this->name}\"", 0, $e);
        }

        $token = QuarantinedObject::newToken($now);
        $moved = [];

        foreach ($members as $member) {
            try {
                $this->filesystem->move(
                    $member,
                    $quarantine . '/' . $token . '/' . $member,
                    [Config::OPTION_VISIBILITY => Visibility::PRIVATE],
                );
            } catch (FilesystemException $e) {
                if ($this->vanished($member)) {
                    continue;
                }

                throw new StoreException(
                    "Could not quarantine \"{$member}\" in store \"{$this->name}\""
                    . $this->rollBack($quarantine . '/' . $token, $moved, $member),
                    0,
                    $e,
                );
            }

            $moved[] = new StoredObjectId($member);
        }

        return $moved === [] ? null : new QuarantinedObject($token, $moved);
    }

    /**
     * Puts the entry's objects back unless their key is taken again.
     *
     * Put-if-absent is a `fileExists()` followed by a `move()`: atomic on no
     * remote adapter, and on S3 the move itself is a copy and a delete. That is
     * sufficient for what garbage collection restores — content-addressed keys,
     * where a writer that re-published meanwhile wrote the same bytes, so
     * losing the race to it replaces the object with an identical one. A
     * restored object gets this filesystem's default visibility, like a fresh
     * write, not the private one it had in the quarantine.
     */
    public function restore(QuarantinedObject $entry): void
    {
        $base = $this->requireQuarantine() . '/' . $entry->token;

        foreach ($entry->objects as $object) {
            $target = $object->relativePath;
            if ($this->inventory->isQuarantined($target)) {
                throw new StoreException(
                    "Cannot restore \"{$target}\" into the quarantine of store \"{$this->name}\"",
                );
            }

            $held = $base . '/' . $target;

            try {
                if (!$this->filesystem->fileExists($held) || $this->filesystem->fileExists($target)) {
                    continue;
                }

                $this->filesystem->move($held, $target, [Config::OPTION_RETAIN_VISIBILITY => false]);
            } catch (FilesystemException $e) {
                throw new StoreException(
                    "Could not restore \"{$target}\" in store \"{$this->name}\"",
                    0,
                    $e,
                );
            }
        }

        $this->purge($entry);
    }

    public function purge(QuarantinedObject $entry): void
    {
        try {
            $this->filesystem->deleteDirectory($this->requireQuarantine() . '/' . $entry->token);
        } catch (FilesystemException $e) {
            throw new StoreException(
                "Could not purge quarantine entry \"{$entry->token}\" of store \"{$this->name}\"",
                0,
                $e,
            );
        }
    }

    /**
     * One shallow listing of the prefix per pass, continued across pages the
     * way {@see ObjectInventory::objects()} is, then one deep listing per entry yielded. An
     * orphan sweep leaves one entry per object, so the tokens are not "a
     * handful" (review 1.0 #8): re-listing them all for every page was
     * quadratic in the size of the sweep.
     *
     * @return iterable<int, QuarantinedObject>
     */
    public function quarantined(
        ?string $afterToken,
        int $limit,
    ): iterable {
        $quarantine = $this->requireQuarantine();

        return $this->pages->page(
            $this->listing,
            $afterToken,
            $limit,
            fn(?string $after): Iterator => $this->quarantineEntries($quarantine, $after),
            "Could not list the quarantine of store \"{$this->name}\"",
        );
    }

    /**
     * Only a missing prefix is reported. Whether the prefix is publicly
     * readable is a bucket policy this store cannot inspect, and a move on a
     * remote adapter is never atomic — which the restore path is written for.
     *
     * @return non-empty-string|null
     */
    public function problem(): ?string
    {
        if ($this->prefix !== null) {
            return null;
        }

        return "Store \"{$this->name}\" has no quarantine prefix, so filestorage:gc cannot delete from it. "
            . 'Pass quarantinePrefix: a private prefix such as ".quarantine", excluded from any public read policy';
    }

    /**
     * Every quarantine entry after the cursor, in token order, skipping
     * entries already emptied.
     *
     * @return Generator<int, QuarantinedObject, mixed, void>
     *
     * @throws FilesystemException
     * @throws StoreException
     */
    private function quarantineEntries(string $quarantine, ?string $after): Generator
    {
        $tokens = $this->quarantineTokens($quarantine, $after);
        if (!$this->pages->ordered) {
            $tokens = iterator_to_array($tokens, preserve_keys: false);
            sort($tokens, SORT_STRING);
        }

        foreach ($tokens as $token) {
            $base = $quarantine . '/' . $token . '/';
            $objects = [];
            foreach ($this->filesystem->listContents($base, true) as $attributes) {
                if ($attributes instanceof FileAttributes) {
                    $objects[] = new StoredObjectId(substr($attributes->path(), \strlen($base)));
                }
            }

            if ($objects !== []) {
                yield new QuarantinedObject($token, $objects);
            }
        }
    }

    /**
     * The entry tokens after the cursor, as the adapter lists them — streamed,
     * so under `orderedListing` the quarantine pass holds no token list in
     * memory either (review 1.0 pass 2, N14).
     *
     * @return Generator<int, string, mixed, void>
     *
     * @throws FilesystemException
     * @throws StoreException
     */
    private function quarantineTokens(string $quarantine, ?string $after): Generator
    {
        $previous = null;
        foreach ($this->filesystem->listContents($quarantine, false) as $attributes) {
            if (!$attributes->isDir()) {
                continue;
            }

            // DirectoryAttributes trims slashes itself, so an adapter that
            // reports `prefix/token/` still yields the bare token.
            $token = substr($attributes->path(), \strlen($quarantine) + 1);
            if ($this->pages->ordered) {
                $this->pages->assertAscending($previous, $token);
                $previous = $token;
            }

            if (QuarantinedObject::isToken($token) && ($after === null || strcmp($token, $after) > 0)) {
                yield $token;
            }
        }
    }

    /**
     * Puts already moved members back after a failed quarantine.
     *
     * @param list<StoredObjectId> $moved
     * @param string $failed The member whose move failed. On S3 a move is a
     *        copy and a delete, so a failed delete leaves a copy of it in
     *        the entry while the original stays in place.
     *
     * @return string Appended to the failure message: what moved back, what
     *         could not, and what else the entry still holds.
     */
    private function rollBack(string $entry, array $moved, string $failed): string
    {
        $stuck = [];
        foreach ($moved as $object) {
            $target = $object->relativePath;

            try {
                if ($this->filesystem->fileExists($target)) {
                    $stuck[] = $target;

                    continue;
                }

                $this->filesystem->move(
                    $entry . '/' . $target,
                    $target,
                    [Config::OPTION_RETAIN_VISIBILITY => false],
                );
            } catch (FilesystemException) {
                $stuck[] = $target;
            }
        }

        if ($stuck !== []) {
            // The entry stays, and the message names everything in it
            // (review 1.0 pass 2, N12).
            try {
                $copy = $this->filesystem->fileExists($entry . '/' . $failed);
            } catch (FilesystemException) {
                $copy = false;
            }

            return '; left in the quarantine, restored by gc while a row references them: ' . implode(', ', $stuck)
                . ($copy ? "; the entry also holds a copy of {$failed}, whose original is in place" : '');
        }

        try {
            // A partial copy of the failed member goes with it.
            $this->filesystem->deleteDirectory($entry);
        } catch (FilesystemException) {
            // Empty after the moves back; quarantined() skips an empty entry.
        }

        if ($moved === []) {
            return '; nothing was moved';
        }

        return '; moved back: ' . implode(', ', array_map(
            static fn(StoredObjectId $object): string => $object->relativePath,
            $moved,
        ));
    }

    /**
     * Whether a member whose move failed is simply gone. A probe that fails
     * in turn means the store could not be reached, which is not "gone".
     */
    private function vanished(string $path): bool
    {
        try {
            return !$this->filesystem->fileExists($path);
        } catch (FilesystemException) {
            return false;
        }
    }

    /**
     * @return non-empty-string
     *
     * @throws StoreException
     */
    private function requireQuarantine(): string
    {
        if ($this->prefix === null) {
            throw new StoreException(
                "Store \"{$this->name}\" has no quarantine prefix configured, so it cannot quarantine objects",
            );
        }

        return $this->prefix;
    }
}
