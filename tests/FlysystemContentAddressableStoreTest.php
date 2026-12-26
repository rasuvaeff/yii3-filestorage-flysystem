<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageFlysystem\Tests;

use DateTimeImmutable;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Store\ContentAddressableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\FlatSiblingLayout;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\PubliclyReadableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreResult;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageFlysystem\AdapterSemantics;
use Rasuvaeff\Yii3FilestorageFlysystem\FlysystemContentAddressableStore;
use Rasuvaeff\Yii3FilestorageFlysystem\FlysystemStore;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\FixedSizeStream;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\Fixtures;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\RacingFilesystem;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\StallingStream;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\UnsizedStream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(FlysystemContentAddressableStore::class)]
final class FlysystemContentAddressableStoreTest
{
    private const string KEY = 'sha/e3/b0/e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855/original';

    private Filesystem $filesystem;
    private FlysystemContentAddressableStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->filesystem = Fixtures::filesystem();
        $this->store = new FlysystemContentAddressableStore(
            store: new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory()),
            semantics: AdapterSemantics::guaranteed(),
        );
    }

    public function itIsTheCapabilityTheLedgerLooksFor(): void
    {
        Assert::instanceOf($this->store, ContentAddressableStoreInterface::class);
        Assert::true($this->store->semantics()->atomicVisibility);
    }

    public function aFirstPutPublishesTheBytes(): void
    {
        $result = $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY));

        Assert::true($result->created);
        Assert::same($result->size, 5);
        Assert::same($result->relativePath, self::KEY);
        Assert::same($this->filesystem->read(self::KEY), 'hello');
    }

    /**
     * The point of the whole exercise: the second writer of identical content
     * does not write, and says so. The flag is informational: the ledger counts
     * references by reservation, not by who created the object.
     */
    public function aSecondPutReusesThemAndSaysSo(): void
    {
        $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY));

        $result = $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY));

        Assert::false($result->created);
        Assert::same($result->size, 5);
    }

    /**
     * Two writers that both see the key absent both publish, and both report
     * `created`. The flag is advisory, and this pins down what the contract
     * actually is: identical bytes, published whole, at one key, with nothing
     * lost to the second PUT. A caller that deleted on `created` would remove
     * bytes the other writer has already committed against, which is why none
     * does.
     */
    public function concurrentWritersBothPublishTheSameBytesAndBothReportCreated(): void
    {
        $filesystem = new RacingFilesystem(new InMemoryFilesystemAdapter());
        $store = new FlysystemContentAddressableStore(
            store: new FlysystemStore('flysystem', $filesystem, Fixtures::factory()),
            semantics: AdapterSemantics::guaranteed(),
        );
        $object = new StoredObjectId(self::KEY);

        $second = null;
        $filesystem->raceOnNextExistenceCheck(static function () use ($store, $object, &$second): void {
            $second = $store->putIfAbsent(Fixtures::upload('hello'), $object);
        });

        $first = $store->putIfAbsent(Fixtures::upload('hello'), $object);

        Assert::instanceOf($second, StoreResult::class);
        Assert::true($first->created);
        Assert::true($second->created);
        Assert::same($first->relativePath, self::KEY);
        Assert::same($second->relativePath, self::KEY);
        Assert::same($first->size, 5);
        Assert::same($second->size, 5);
        Assert::same($filesystem->read(self::KEY), 'hello');

        $third = $store->putIfAbsent(Fixtures::upload('hello'), $object);
        Assert::false($third->created);
        Assert::same($third->size, 5);
    }

    /**
     * The key is the hash of the content, so a different length at that key
     * means something that does not share this convention wrote it. Reusing
     * those bytes would hand the caller somebody else's file; overwriting them
     * would take it away from whoever already references it.
     */
    public function bytesOfTheWrongLengthAtAContentKeyAreAHardError(): void
    {
        $this->filesystem->write(self::KEY, 'not the same content at all');

        // spans the concatenation on purpose: asserting one half lets the operands swap undetected
        Expect::exception(StoreException::class)->withMessageContaining(
            'holds 27 bytes but the upload is 5. Something outside this package wrote that key',
        );

        $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY));
    }

    public function aKnownOversizedUploadIsRefusedBeforeAnyWrite(): void
    {
        Expect::exception(UploadSizeException::class)->withMessageContaining('exceeds the 3 byte limit');

        $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY), maxBytes: 3);
    }

    /**
     * At the cap, not over it. And zero is no cap, not a cap of zero.
     */
    public function abodyExactlyAtTheCapIsAccepted(): void
    {
        $result = $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY), maxBytes: 5);

        Assert::true($result->created);
        Assert::same($result->size, 5);
    }

    public function zeroMeansNoCapAtAll(): void
    {
        $result = $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY), maxBytes: 0);

        Assert::same($result->size, 5);
    }

    /**
     * The cap is verified after the write too, for a body that under-reported.
     * Unlike a unique write the object is *not* removed: another writer may
     * already reference it, so reclaiming it is the collector's decision.
     */
    public function anUploadThatLiedAboutItsSizeIsRefusedButLeftForTheCollector(): void
    {
        $factory = Fixtures::factory();
        $upload = Upload::fromStream(new UnsizedStream($factory->createStream('hello')), 'a.bin', $factory);

        try {
            $this->store->putIfAbsent($upload, new StoredObjectId(self::KEY), maxBytes: 3);
            Assert::fail('the cap should have refused this upload');
        } catch (UploadSizeException $e) {
            Assert::string($e->getMessage())->contains('exceeds the 3 byte limit');
        }

        Assert::true($this->filesystem->fileExists(self::KEY));
    }

    public function nothingIsWrittenWhenTheCapRefusesTheUpload(): void
    {
        try {
            $this->store->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId(self::KEY), maxBytes: 3);
        } catch (UploadSizeException) {
            // asserted in its own test
        }

        Assert::false($this->filesystem->fileExists(self::KEY));
    }

    /**
     * Every non-dedup operation is the base store's, and delegation has to be
     * complete — a store that answered differently through this class than
     * through the plain one would make the dedup binding change behaviour it
     * has no business changing.
     */
    public function everythingElseBehavesLikeThePlainStore(): void
    {
        $result = $this->store->write(Fixtures::upload('hello'), 'common', new RandomPathGenerator());
        $file = Fixtures::file(relativePath: $result->relativePath);

        Assert::same($this->store->name(), 'flysystem');
        Assert::true($this->store->exists($file));
        Assert::same($this->store->size($file), 5);
        Assert::same((string) $this->store->stream($file)?->getContents(), 'hello');
        Assert::true($this->store->lastModified($file) instanceof DateTimeImmutable);
        Assert::null($this->store->publicUrl($file));
        Assert::null(
            $this->store->temporaryUrl($file, new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
        Assert::same(\count(iterator_to_array($this->store->objects(), preserve_keys: false)), 1);

        $this->store->delete($file);
        Assert::false($this->store->exists($file));
    }

    /**
     * The quarantine is the base store's too: collected blobs leave and come
     * back through the same prefix, under the same layout.
     */
    public function theQuarantineAndTheLayoutAreTheBaseStores(): void
    {
        $layout = new FlatSiblingLayout();
        $store = new FlysystemContentAddressableStore(
            store: new FlysystemStore(
                'flysystem',
                $this->filesystem,
                Fixtures::factory(),
                quarantinePrefix: '.quarantine',
                layout: $layout,
            ),
            semantics: AdapterSemantics::guaranteed(),
        );
        $this->filesystem->write('blobs/ab/cd/abc.jpg', 'x');
        $this->filesystem->write('blobs/ab/cd/abc-s.webp', 'y');

        Assert::same($store->layout(), $layout);
        Assert::null($store->quarantineProblem());

        $entry = $store->quarantine(
            ObjectSet::fileWithDerivatives('blobs/ab/cd', 'abc', 'jpg'),
            new DateTimeImmutable('@1700000000'),
        );
        \assert($entry instanceof QuarantinedObject);
        Assert::same(\count($entry->objects), 2);
        Assert::same(iterator_to_array($store->objects(), preserve_keys: false), []);

        $listed = iterator_to_array($store->quarantined(), preserve_keys: false);
        Assert::same($listed[0]->token, $entry->token);
        Assert::same(iterator_to_array($store->quarantined(afterToken: $entry->token)), []);
        Assert::same(\count(iterator_to_array($store->quarantined(limit: 1))), 1);

        $store->restore($entry);
        Assert::same($this->filesystem->read('blobs/ab/cd/abc.jpg'), 'x');

        $again = $store->quarantine(ObjectSet::fileWithDerivatives('blobs/ab/cd', 'abc', 'jpg'), new DateTimeImmutable());
        \assert($again instanceof QuarantinedObject);
        $store->purge($again);
        Assert::false($this->filesystem->fileExists('blobs/ab/cd/abc.jpg'));
        Assert::same(iterator_to_array($store->quarantined()), []);
    }

    /**
     * Deduplicated blobs live in the same bucket: the decorator is exactly as
     * public as the store it wraps.
     */
    public function publicReadabilityIsTheWrappedStores(): void
    {
        $public = new FlysystemContentAddressableStore(
            store: new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory(), publicBucket: true),
            semantics: AdapterSemantics::guaranteed(),
        );

        Assert::instanceOf($this->store, PubliclyReadableStoreInterface::class);
        Assert::false($this->store->isPubliclyReadable());
        Assert::true($public->isPubliclyReadable());
    }

    public function aStoreWithoutAQuarantineReportsItThroughTheDecorator(): void
    {
        Assert::same(
            $this->store->quarantineProblem(),
            (new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory()))->quarantineProblem(),
        );
        Assert::true($this->store->quarantineProblem() !== null);
    }

    /**
     * A content key inside the quarantine would be listed as held bytes,
     * restored over, purged — never served as the blob it claims to be.
     */
    public function aContentKeyInsideTheQuarantineIsRefused(): void
    {
        $store = new FlysystemContentAddressableStore(
            store: new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory(), quarantinePrefix: '_q'),
            semantics: AdapterSemantics::guaranteed(),
        );

        Expect::exception(StoreException::class)->withMessage(
            'Content-addressed key "_q/ab/abc" lies inside the quarantine of store "flysystem"',
        );

        try {
            $store->putIfAbsent(Fixtures::upload(), new StoredObjectId('_q/ab/abc'));
        } finally {
            Assert::false($this->filesystem->fileExists('_q/ab/abc'));
        }
    }

    public function deleteRemovesTheWholeDirectory(): void
    {
        $result = $this->store->write(Fixtures::upload(), 'common', new RandomPathGenerator());
        $file = Fixtures::file(relativePath: $result->relativePath);

        $this->store->delete($file);

        Assert::false($this->filesystem->fileExists($result->relativePath));
    }

    /**
     * The contract says bytes are reused only after a size check, and "the
     * upload did not declare a length" is the ordinary case for a stream — so
     * skipping the check there made the guarantee vacuous exactly where it was
     * needed. The size is counted instead; this branch transfers nothing, so
     * counting stays far cheaper than the upload it avoids.
     */
    public function reuseChecksTheSizeEvenWhenTheUploadDoesNotDeclareOne(): void
    {
        $this->filesystem->write(self::KEY, 'not the same bytes at all');

        Expect::exception(StoreException::class)->withMessageContaining('Something outside this package wrote');

        $this->store->putIfAbsent($this->unsizedUpload('hello'), new StoredObjectId(self::KEY));
    }

    public function anUnsizedUploadStillReusesMatchingBytes(): void
    {
        $this->filesystem->write(self::KEY, 'hello');

        $result = $this->store->putIfAbsent($this->unsizedUpload('hello'), new StoredObjectId(self::KEY));

        Assert::false($result->created);
        Assert::same($result->size, 5);
    }

    /**
     * A declared size is trusted for the reuse comparison rather than
     * re-measured: measuring is a local read of the whole stream, so paying
     * for it when the upload already states its length would be wasted work
     * on every reuse.
     */
    public function reuseTrustsADeclaredSizeWithoutMeasuring(): void
    {
        $existingBytes = str_repeat('y', 999);
        $this->filesystem->write(self::KEY, $existingBytes);

        $factory = Fixtures::factory();
        $upload = Upload::fromStream(new FixedSizeStream($factory->createStream('hello'), 999), 'a.bin', $factory);

        $result = $this->store->putIfAbsent($upload, new StoredObjectId(self::KEY));

        Assert::false($result->created);
        Assert::same($result->size, 999);
    }

    /**
     * `measure()` reads in fixed-size chunks and accumulates the total; a body
     * spanning more than one chunk is what makes accumulation observable
     * rather than just the last chunk's length.
     */
    public function anUnsizedUploadOverMultipleMeasuringChunksStillCountsTheWhole(): void
    {
        $contents = str_repeat('x', 300_000); // over the 262,144-byte measuring chunk
        $this->filesystem->write(self::KEY, $contents);

        $result = $this->store->putIfAbsent($this->unsizedUpload($contents), new StoredObjectId(self::KEY));

        Assert::false($result->created);
        Assert::same($result->size, 300_000);
    }

    /**
     * The cap is about what this caller may store, not about how the bytes got
     * there. Reusing past it would let a group's limit be bypassed by anything
     * that uploaded the same content under a laxer one.
     *
     * Unsized on purpose: a declared size over the cap is refused by the
     * pre-write check before the reuse branch is ever reached, which would
     * test that check instead of this one.
     */
    public function reuseIsRefusedWhenTheExistingObjectExceedsTheCap(): void
    {
        $this->filesystem->write(self::KEY, 'hello');

        Expect::exception(UploadSizeException::class)->withMessageContaining('exceeds the 2 byte limit');

        $this->store->putIfAbsent($this->unsizedUpload('hello'), new StoredObjectId(self::KEY), maxBytes: 2);
    }

    /**
     * At the cap, not over it — the reuse branch's own boundary, distinct from
     * {@see abodyExactlyAtTheCapIsAccepted()}'s pre-write one.
     */
    public function reuseAtExactlyTheCapIsAccepted(): void
    {
        $this->filesystem->write(self::KEY, 'hello');

        $result = $this->store->putIfAbsent($this->unsizedUpload('hello'), new StoredObjectId(self::KEY), maxBytes: 5);

        Assert::false($result->created);
        Assert::same($result->size, 5);
    }

    private function unsizedUpload(string $contents): Upload
    {
        return Upload::fromStream(
            new UnsizedStream(Fixtures::factory()->createStream($contents)),
            'a.txt',
            Fixtures::factory(),
        );
    }

    /**
     * An empty read before the end is a stalled source, not more data to wait
     * for: measuring stops there. Skipping it instead would count bytes the
     * first read never delivered.
     */
    public function aStalledReadEndsTheMeasurement(): void
    {
        $this->filesystem->write(self::KEY, 'abc');
        $upload = Upload::fromStream(
            new StallingStream(Fixtures::factory()->createStream('abc')),
            'a.txt',
            Fixtures::factory(),
        );

        Expect::exception(StoreException::class)->withMessageContaining('holds 3 bytes but the upload is 0');

        $this->store->putIfAbsent($upload, new StoredObjectId(self::KEY));
    }

    public function anEmptyBodyIsPublishedWithSizeZero(): void
    {
        $result = $this->store->putIfAbsent(Fixtures::upload(''), new StoredObjectId(self::KEY));

        Assert::true($result->created);
        Assert::same($result->size, 0);
    }

    public function anEmptyBodyIsReusedWithSizeZero(): void
    {
        $this->filesystem->write(self::KEY, '');

        $result = $this->store->putIfAbsent(Fixtures::upload(''), new StoredObjectId(self::KEY));

        Assert::false($result->created);
        Assert::same($result->size, 0);
    }

    public function aFailedWriteBecomesAStoreExceptionCarryingTheCause(): void
    {
        $cause = UnableToWriteFile::atLocation(self::KEY, 'disk full');
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
        when(fn() => $filesystem->fileExists(Arg::any()))->returns(false);
        when(fn() => $filesystem->writeStream(Arg::any(), Arg::any()))
            ->answers(static fn(): never => throw $cause);
        $store = new FlysystemContentAddressableStore(
            store: new FlysystemStore('flysystem', $filesystem, Fixtures::factory()),
            semantics: AdapterSemantics::guaranteed(),
        );

        try {
            $store->putIfAbsent(Fixtures::upload(), new StoredObjectId(self::KEY));
        } catch (StoreException $e) {
            Assert::same($e->getMessage(), 'Could not write "' . self::KEY . '" to store "flysystem"');
            Assert::same($e->getCode(), 0);
            Assert::same($e->getPrevious(), $cause);

            return;
        }

        Assert::fail('a StoreException should have been thrown');
    }
}
