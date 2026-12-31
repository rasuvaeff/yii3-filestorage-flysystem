<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageFlysystem\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use League\Flysystem\Config;
use League\Flysystem\DirectoryListing;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use Rasuvaeff\Yii3Filestorage\Mime\ActiveMediaTypes;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Store\ContentAddressableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\PubliclyReadableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\RangeReadableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreUrlProviderInterface;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3FilestorageFlysystem\AdapterSemantics;
use Rasuvaeff\Yii3FilestorageFlysystem\FlysystemContentAddressableStore;
use Rasuvaeff\Yii3FilestorageFlysystem\FlysystemStore;
use Rasuvaeff\Yii3FilestorageFlysystem\Listing\ObjectInventory;
use Rasuvaeff\Yii3FilestorageFlysystem\Listing\Pages;
use Rasuvaeff\Yii3FilestorageFlysystem\PrefixQuarantine;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\FixedPathGenerator;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\Fixtures;
use Rasuvaeff\Yii3FilestorageFlysystem\Tests\Support\UnsizedStream;
use Rasuvaeff\Yii3FilestorageFlysystem\Url\S3TemporaryUrlOptions;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(FlysystemStore::class)]
#[Covers(ObjectInventory::class)]
#[Covers(Pages::class)]
#[Covers(PrefixQuarantine::class)]
final class FlysystemStoreTest
{
    private Filesystem $filesystem;
    private FlysystemStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->filesystem = Fixtures::filesystem();
        $this->store = new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory());
    }

    public function keepsTheNameItWasGiven(): void
    {
        Assert::same($this->store->name(), 'flysystem');
    }

    /**
     * Whether a bucket is public is configuration, not a class: the store
     * answers what it was told, and a bucket nobody declared is private.
     */
    public function aBucketIsNotPubliclyReadableUnlessDeclared(): void
    {
        Assert::instanceOf($this->store, PubliclyReadableStoreInterface::class);
        Assert::false($this->store->isPubliclyReadable());
    }

    public function aBucketDeclaredPublicSaysSo(): void
    {
        $store = new FlysystemStore('flysystem', $this->filesystem, Fixtures::factory(), publicBucket: true);

        Assert::true($store->isPubliclyReadable());
    }

    #[DataProvider('invalidNameProvider')]
    public function rejectsAnInvalidStoreName(string $name): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessageContaining('Invalid store name');

        new FlysystemStore($name, $this->filesystem, Fixtures::factory());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'with a slash' => ['a/b'];
        yield 'leading dash' => ['-a'];
        yield 'over 64 characters' => [str_repeat('a', 65)];
        yield 'a trailing newline' => ["flysystem\n"];
    }

    public function writesTheUploadAndReportsWhereItWent(): void
    {
        $result = $this->store->write(
            upload: Fixtures::upload('hello'),
            groupName: 'common',
            pathGenerator: new RandomPathGenerator(),
            mediaType: 'text/plain',
        );

        Assert::same($result->size, 5);
        Assert::true($result->created);
        Assert::true($this->filesystem->fileExists($result->relativePath));
        Assert::same($this->filesystem->read($result->relativePath), 'hello');
        // an object store addresses by key, and the key is the path
        Assert::null($result->externalId, 'the path is all there is');
    }

    /**
     * The wrapper exists so Flysystem reads the upload once, straight through.
     * A body larger than any sane buffer proves it is not being materialised.
     */
    public function streamsWithoutBufferingTheWholeBody(): void
    {
        $contents = str_repeat('x', 3_000_000);

        $result = $this->store->write(
            upload: Fixtures::upload($contents),
            groupName: 'common',
            pathGenerator: new RandomPathGenerator(),
        );

        Assert::same($result->size, 3_000_000);
        Assert::same(strlen($this->filesystem->read($result->relativePath)), 3_000_000);
    }

    /**
     * A generated path that already exists is an error, never sharing: the
     * caller asked for a new object, and returning somebody else's ties two
     * logical files to bytes only one of them owns.
     */
    public function aPathCollisionIsAnErrorRatherThanSilentSharing(): void
    {
        $generator = new FixedPathGenerator('common/fixed/original.txt');
        $this->store->write(Fixtures::upload(), 'common', $generator);

        Expect::exception(StoreException::class)->withMessageContaining('already exists in store "flysystem"');

        $this->store->write(Fixtures::upload(), 'common', $generator);
    }

    /**
     * A remote PUT cannot be aborted halfway, so a known-oversized upload is
     * refused before any bytes leave the process.
     */
    public function aKnownOversizedUploadIsRefusedBeforeAnyWrite(): void
    {
        Expect::exception(UploadSizeException::class)->withMessageContaining('exceeds the 3 byte limit');

        $this->store->write(
            upload: Fixtures::upload('hello'),
            groupName: 'common',
            pathGenerator: new RandomPathGenerator(),
            maxBytes: 3,
        );
    }

    public function nothingIsLeftBehindWhenTheCapIsRefused(): void
    {
        try {
            $this->store->write(Fixtures::upload('hello'), 'common', new RandomPathGenerator(), maxBytes: 3);
        } catch (UploadSizeException) {
            // asserted in its own test
        }

        Assert::same(iterator_to_array($this->store->objects(), preserve_keys: false), []);
    }

    /**
     * The second half of the cap: a body that under-reported its size is
     * caught after the write, and the object is removed rather than left for
     * a metadata row to point at.
     */
    public function anUploadThatLiedAboutItsSizeIsRemovedAfterTheWrite(): void
    {
        $factory = Fixtures::factory();
        $upload = \Rasuvaeff\Yii3Filestorage\Upload::fromStream(
            new UnsizedStream($factory->createStream('hello')),
            'a.txt',
            $factory,
        );

        try {
            $this->store->write($upload, 'common', new RandomPathGenerator(), maxBytes: 3);
            Assert::fail('the cap should have refused this upload');
        } catch (UploadSizeException $e) {
            Assert::string($e->getMessage())->contains('exceeds the 3 byte limit');
        }

        // the object really is gone, not merely reported as refused
        Assert::same(iterator_to_array($this->store->objects(), preserve_keys: false), []);
    }

    /**
     * A body exactly at the cap is allowed. Off-by-one here rejects the
     * uploads a group's limit was written to permit.
     */
    public function abodyExactlyAtTheCapIsAccepted(): void
    {
        $result = $this->store->write(
            upload: Fixtures::upload('hello'),
            groupName: 'common',
            pathGenerator: new RandomPathGenerator(),
            maxBytes: 5,
        );

        Assert::same($result->size, 5);
    }

    public function anUnknownSizedBodyExactlyAtTheCapIsAccepted(): void
    {
        $factory = Fixtures::factory();
        $upload = Upload::fromStream(new UnsizedStream($factory->createStream('hello')), 'a.txt', $factory);

        $result = $this->store->write($upload, 'common', new RandomPathGenerator(), maxBytes: 5);

        Assert::same($result->size, 5);
    }

    /**
     * Zero means no cap, not a cap of zero — every upload would otherwise be
     * refused by a group that simply did not configure a limit.
     */
    public function zeroMeansNoCapAtAll(): void
    {
        $result = $this->store->write(
            upload: Fixtures::upload('hello'),
            groupName: 'common',
            pathGenerator: new RandomPathGenerator(),
            maxBytes: 0,
        );

        Assert::same($result->size, 5);
    }

    public function anEmptyBodyIsStoredRatherThanRefused(): void
    {
        $result = $this->store->write(Fixtures::upload(''), 'common', new RandomPathGenerator());

        Assert::same($result->size, 0);
        Assert::same($this->filesystem->read($result->relativePath), '');
    }

    public function readsBackWhatItWrote(): void
    {
        $result = $this->store->write(Fixtures::upload('hello'), 'common', new RandomPathGenerator());
        $file = Fixtures::file(relativePath: $result->relativePath);

        Assert::true($this->store->exists($file));
        Assert::same($this->store->size($file), 5);
        Assert::same((string) $this->store->stream($file)?->getContents(), 'hello');
        Assert::true($this->store->lastModified($file) instanceof DateTimeImmutable);
    }

    public function readsOfAMissingObjectAnswerWithNull(): void
    {
        $file = Fixtures::file(relativePath: 'nothing/here/original.txt');

        Assert::false($this->store->exists($file));
        Assert::null($this->store->size($file));
        Assert::null($this->store->lastModified($file));
        Assert::null($this->store->stream($file));
    }

    /**
     * Deleting removes the file's whole directory. On an object store that is
     * a prefix, and everything under it — the derivatives a preview package
     * wrote beside the original — has to go with it, or it leaks forever and
     * indistinguishably from live data.
     */
    public function deleteRemovesTheDirectoryIncludingSiblings(): void
    {
        $result = $this->store->write(Fixtures::upload(), 'common', new FixedPathGenerator('g/key/original.txt'));
        $this->filesystem->write('g/key/thumb.webp', 'preview');
        $this->filesystem->write('g/other/original.txt', 'untouched');

        $this->store->delete(Fixtures::file(relativePath: $result->relativePath));

        Assert::false($this->filesystem->fileExists('g/key/original.txt'));
        Assert::false($this->filesystem->fileExists('g/key/thumb.webp'));
        Assert::true($this->filesystem->fileExists('g/other/original.txt'));
    }

    public function theInventoryPagesAndResumes(): void
    {
        foreach (['a', 'b', 'c'] as $key) {
            $this->filesystem->write("g/{$key}/original.txt", $key);
        }

        $first = array_map(
            static fn(StoredObject $o): string => $o->id->relativePath,
            iterator_to_array($this->store->objects(limit: 2), preserve_keys: false),
        );
        $rest = array_map(
            static fn(StoredObject $o): string => $o->id->relativePath,
            iterator_to_array($this->store->objects(afterPath: 'g/b/original.txt'), preserve_keys: false),
        );

        Assert::same($first, ['g/a/original.txt', 'g/b/original.txt']);
        Assert::same($rest, ['g/c/original.txt']);
    }

    /**
     * The in-memory adapter has no URL generator, which is the common case for
     * everything that is not S3 — and the honest answer is null, not a throw
     * and not a guess.
     */
    public function anAdapterWithoutUrlSupportAnswersWithNull(): void
    {
        $file = Fixtures::file();

        Assert::null($this->store->publicUrl($file));
        Assert::null($this->store->temporaryUrl($file, new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()));
    }

    /**
     * A presigned URL that cannot carry the delivery policy is worse than no
     * presigned URL — it would serve an uploaded HTML file inline from your
     * bucket. Without a mapping, the store declines and the caller falls back
     * to the application proxy, which enforces the headers itself.
     */
    public function withoutAnOptionsMapperNoTemporaryUrlIsIssued(): void
    {
        $generator = Understudy::for(PublicUrlGenerator::class, TemporaryUrlGenerator::class);
        when(fn() => $generator->publicUrl(Arg::any(), Arg::any()))
            ->answers(static fn(Invocation $call): string => 'https://cdn.example.com/' . $call->args[0]);
        $store = new FlysystemStore('flysystem', $this->urlCapable($generator), Fixtures::factory());

        Assert::same($store->publicUrl(Fixtures::file()), 'https://cdn.example.com/common/ab/cd/key/original.txt');
        Assert::null(
            $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
    }

    public function withAnOptionsMapperTheDeliveryPolicyReachesTheUrl(): void
    {
        $generator = Understudy::for(PublicUrlGenerator::class, TemporaryUrlGenerator::class);
        $config = Arg::captor(Config::class);
        when(fn() => $generator->temporaryUrl(Arg::any(), Arg::any(), $config->capture()))
            ->answers(static fn(Invocation $call): string => 'https://cdn.example.com/' . $call->args[0] . '?signed');
        $store = new FlysystemStore(
            'flysystem',
            $this->urlCapable($generator),
            Fixtures::factory(),
            new S3TemporaryUrlOptions(new ActiveMediaTypes()),
        );

        $url = $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions());

        Assert::same($url, 'https://cdn.example.com/common/ab/cd/key/original.txt?signed');
        Assert::same(
            $config->last()->get('get_object_options')['ResponseContentDisposition'],
            'attachment; filename="a.txt"; filename*=UTF-8\'\'a.txt',
        );
    }

    /**
     * Flysystem raises these when no generator is configured for the adapter,
     * and they are a capability answer rather than a failure.
     */
    public function generatorFailuresBecomeNullRatherThanExceptions(): void
    {
        $generator = Understudy::for(PublicUrlGenerator::class, TemporaryUrlGenerator::class);
        when(fn() => $generator->publicUrl(Arg::any(), Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToGeneratePublicUrl::noGeneratorConfigured($call->args[0]));
        when(fn() => $generator->temporaryUrl(Arg::any(), Arg::any(), Arg::any()))
            ->answers(
                static fn(Invocation $call): never => throw UnableToGenerateTemporaryUrl::dueToError($call->args[0], new \RuntimeException('no')),
            );
        $store = new FlysystemStore(
            'flysystem',
            $this->urlCapable($generator),
            Fixtures::factory(),
            new S3TemporaryUrlOptions(new ActiveMediaTypes()),
        );

        Assert::null($store->publicUrl(Fixtures::file()));
        Assert::null(
            $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
    }

    /**
     * Not only the dedicated URL exceptions: an adapter that fails while
     * generating — a network error inside a signing call — is still a
     * capability answer, not something to propagate out of a URL getter.
     */
    public function anAdapterFailureDuringGenerationAlsoBecomesNull(): void
    {
        $generator = Understudy::for(PublicUrlGenerator::class, TemporaryUrlGenerator::class);
        when(fn() => $generator->publicUrl(Arg::any(), Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToReadFile::fromLocation($call->args[0], 'the signing service is down'));
        when(fn() => $generator->temporaryUrl(Arg::any(), Arg::any(), Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToReadFile::fromLocation($call->args[0], 'the signing service is down'));
        $store = new FlysystemStore(
            'flysystem',
            $this->urlCapable($generator),
            Fixtures::factory(),
            new S3TemporaryUrlOptions(new ActiveMediaTypes()),
        );

        Assert::null($store->publicUrl(Fixtures::file()));
        Assert::null(
            $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
    }

    /**
     * An operator that answers with an empty string has not produced a URL.
     * Passing that through hands the caller a link to the current page.
     */
    public function anEmptyUrlIsNotAUrl(): void
    {
        $generator = Understudy::for(PublicUrlGenerator::class, TemporaryUrlGenerator::class);
        when(fn() => $generator->publicUrl(Arg::any(), Arg::any()))->returns('');
        when(fn() => $generator->temporaryUrl(Arg::any(), Arg::any(), Arg::any()))->returns('');
        $store = new FlysystemStore(
            'flysystem',
            $this->urlCapable($generator),
            Fixtures::factory(),
            new S3TemporaryUrlOptions(new ActiveMediaTypes()),
        );

        Assert::null($store->publicUrl(Fixtures::file()));
        Assert::null(
            $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
    }

    /**
     * The capabilities this store claims, and the two it deliberately does
     * not. Range is absent because Flysystem has no range primitive and an
     * S3 body is not seekable — implementing it by discarding a prefix would
     * advertise cheap seeking and deliver a full download.
     */
    public function itClaimsExactlyTheCapabilitiesItCanHonour(): void
    {
        Assert::instanceOf($this->store, StoreUrlProviderInterface::class);
        Assert::instanceOf($this->store, MaintenanceStoreInterface::class);
        Assert::false($this->store instanceof RangeReadableStoreInterface);
        Assert::false($this->store instanceof ContentAddressableStoreInterface);
    }

    private function urlCapable(PublicUrlGenerator&TemporaryUrlGenerator $generator): Filesystem
    {
        return new Filesystem(
            adapter: new \League\Flysystem\InMemory\InMemoryFilesystemAdapter(),
            publicUrlGenerator: $generator,
            temporaryUrlGenerator: $generator,
        );
    }

    /**
     * A store that cannot answer at all — a reset connection, an expired
     * credential, a throttling response.
     *
     * Flysystem reports "no such key" and "the request failed" with the same
     * exception type, so the only double that tells the two apart is one where
     * the follow-up existence probe fails too. The double is strict: any
     * operator call the tests did not script fails the test instead of
     * pretending to work.
     *
     * @param bool $existenceAnswers When true the probe succeeds and reports the
     *        object as present — a store that can be reached but cannot serve
     *        the bytes, which is a different fault from being unreachable.
     */
    private function unreachableFilesystem(bool $existenceAnswers = false): FilesystemOperator
    {
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));

        when(fn() => $filesystem->readStream(Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToReadFile::fromLocation($call->args[0], 'connection reset'));
        when(fn() => $filesystem->fileSize(Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToReadFile::fromLocation($call->args[0], 'connection reset'));
        when(fn() => $filesystem->lastModified(Arg::any()))
            ->answers(static fn(Invocation $call): never => throw UnableToReadFile::fromLocation($call->args[0], 'connection reset'));
        when(fn() => $filesystem->fileExists(Arg::any()))
            ->answers($existenceAnswers
                ? static fn(): bool => true
                : static fn(Invocation $call): never => throw UnableToCheckExistence::forLocation($call->args[0]));

        return $filesystem;
    }

    /**
     * Null means the object is not there. A transport failure is not that —
     * and swallowing every FilesystemException made a reset connection, an
     * expired credential and a throttling response indistinguishable from a
     * missing key. The download action reads null as "gone" and answers 404 for
     * a live file; verify reports a whole directory as missing during an
     * outage.
     */
    public function anUnreachableStoreIsNotAMissingObject(): void
    {
        $store = new FlysystemStore('flysystem', $this->unreachableFilesystem(), Fixtures::factory());

        Expect::exception(StoreException::class)->withMessageContaining('could not be reached')->withCode(0);

        $store->stream(Fixtures::file());
    }

    /**
     * The third case, and the one silence hid best: the store answers, the
     * object is there, and the read still failed. Reporting that as "missing"
     * sends an operator looking for a lost file that is not lost.
     */
    public function anUnreadablePresentObjectIsNotAMissingOne(): void
    {
        $store = new FlysystemStore(
            'flysystem',
            $this->unreachableFilesystem(existenceAnswers: true),
            Fixtures::factory(),
        );

        Expect::exception(StoreException::class)->withMessageContaining('but could not be read')->withCode(0);

        $store->stream(Fixtures::file());
    }

    public function aGenuinelyMissingObjectStillStreamsAsNull(): void
    {
        Assert::null($this->store->stream(Fixtures::file(relativePath: 'nothing/here/original.bin')));
    }

    /**
     * exists() has no cheaper follow-up probe than itself, so its own failure
     * is the answer: the store could not be reached.
     */
    public function anUnreachableStoreCannotAnswerWhetherAFileExists(): void
    {
        $store = new FlysystemStore('flysystem', $this->unreachableFilesystem(), Fixtures::factory());

        Expect::exception(StoreException::class)->withMessageContaining('Could not determine whether')->withCode(0);

        $store->exists(Fixtures::file());
    }

    public function anUnreachableStoreIsNotAMissingObjectWhenReadingSize(): void
    {
        $store = new FlysystemStore('flysystem', $this->unreachableFilesystem(), Fixtures::factory());

        Expect::exception(StoreException::class)->withMessageContaining('could not be reached')->withCode(0);

        $store->size(Fixtures::file());
    }

    public function anUnreadablePresentObjectsSizeIsNotAMissingOne(): void
    {
        $store = new FlysystemStore(
            'flysystem',
            $this->unreachableFilesystem(existenceAnswers: true),
            Fixtures::factory(),
        );

        Expect::exception(StoreException::class)->withMessageContaining('but could not be read')->withCode(0);

        $store->size(Fixtures::file());
    }

    public function anUnreachableStoreIsNotAMissingObjectWhenReadingLastModified(): void
    {
        $store = new FlysystemStore('flysystem', $this->unreachableFilesystem(), Fixtures::factory());

        Expect::exception(StoreException::class)->withMessageContaining('could not be reached')->withCode(0);

        $store->lastModified(Fixtures::file());
    }

    public function anUnreadablePresentObjectsLastModifiedIsNotAMissingOne(): void
    {
        $store = new FlysystemStore(
            'flysystem',
            $this->unreachableFilesystem(existenceAnswers: true),
            Fixtures::factory(),
        );

        Expect::exception(StoreException::class)->withMessageContaining('but could not be read')->withCode(0);

        $store->lastModified(Fixtures::file());
    }

    /**
     * The detected media type is what the object is stored with — on S3 the
     * `ContentType` a public URL serves — rather than Flysystem guessing again
     * from the extension or the bytes (review 1.0 #15). A type that is not
     * RFC 9110 grammar (CR/LF included) is not stored at all, and an unknown
     * type leaves the adapter's default. A
     * scriptable type is never stored as itself: core keys it `.bin` so a
     * public bucket serves it as a download (core review 1.0 B5).
     */
    public function theDetectedMediaTypeIsStoredWithTheObject(): void
    {
        $cases = [
            ['image/png', ['ContentType' => 'image/png']],
            // malformed (review 1.0 pass 2, N4): stripping CR/LF glued
            // `image/svg+xmlX: y` together — not stored as a type at all
            ["text/pl\r\nain", []],
            ["image/svg+xml\r\nX: y", []],
            ['text/plain; charset', []],
            ['text/plain; charset=utf-8', ['ContentType' => 'text/plain; charset=utf-8']],
            ['application/pdf', ['ContentType' => 'application/pdf']],
            [null, []],
            ["\n", []],
            // scriptable: left to the key's inert `.bin`, never stored as itself
            ['image/svg+xml', []],
            ['Text/HTML; charset=utf-8', []],
            // any `*/*+xml` is scriptable since core 0.10
            ['model/vnd.collada+xml', []],
        ];
        foreach ($cases as [$type, $expected]) {
            $configs = [];
            $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
            when(fn() => $filesystem->fileExists(Arg::any()))->returns(false);
            when(fn() => $filesystem->writeStream(Arg::any(), Arg::any(), Arg::any()))
                ->answers(static function (Invocation $call) use (&$configs): void {
                    $configs[] = $call->args[2] ?? null;
                });
            when(fn() => $filesystem->fileSize(Arg::any()))->returns(5);
            $store = new FlysystemStore('flysystem', $filesystem, Fixtures::factory());

            $store->write(Fixtures::upload('hello'), 'g', new FixedPathGenerator('g/a/original.png'), $type);
            // The same rule for a deduplicated object: it had no type at all,
            // and a bucket then served whatever the adapter guessed.
            (new FlysystemContentAddressableStore($store, semantics: AdapterSemantics::guaranteed()))
                ->putIfAbsent(Fixtures::upload('hello'), new StoredObjectId('sha/ab/cd/x/original'), $type);

            Assert::same($configs, [$expected, $expected]);
        }
    }

    /**
     * "Refused before any I/O" is a claim about the filesystem, not about the
     * result: the post-write check would refuse the same body with the same
     * message, so only a filesystem that is never touched can tell the two
     * checks apart.
     */
    public function aKnownOversizedUploadNeverTouchesTheFilesystem(): void
    {
        $store = new FlysystemStore(
            'flysystem',
            Understudy::strict(Understudy::for(FilesystemOperator::class)),
            Fixtures::factory(),
        );

        Expect::exception(UploadSizeException::class)->withMessageContaining('exceeds the 3 byte limit');

        $store->write(Fixtures::upload('hello'), 'common', new RandomPathGenerator(), maxBytes: 3);
    }

    public function theSizeOfAnEmptyObjectIsZero(): void
    {
        $this->filesystem->write('g/a/original.txt', '');

        Assert::same($this->store->size(Fixtures::file(relativePath: 'g/a/original.txt')), 0);
    }

    public function anOperatorWithoutUrlMethodsAnswersWithNull(): void
    {
        $store = new FlysystemStore(
            'flysystem',
            Understudy::strict(Understudy::for(FilesystemOperator::class)),
            Fixtures::factory(),
            new S3TemporaryUrlOptions(new ActiveMediaTypes()),
        );

        Assert::null($store->publicUrl(Fixtures::file()));
        Assert::null(
            $store->temporaryUrl(Fixtures::file(), new DateTimeImmutable('+1 hour'), Fixtures::deliveryOptions()),
        );
    }

    public function aFailedWriteBecomesAStoreExceptionCarryingTheCause(): void
    {
        $cause = UnableToWriteFile::atLocation('a/b', 'disk full');
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
        when(fn() => $filesystem->fileExists(Arg::any()))->returns(false);
        when(fn() => $filesystem->writeStream(Arg::any(), Arg::any()))
            ->answers(static fn(): never => throw $cause);
        $store = new FlysystemStore('flysystem', $filesystem, Fixtures::factory());

        $this->assertStoreFailure(
            static fn() => $store->write(Fixtures::upload(), 'common', new FixedPathGenerator('a/b')),
            'Could not write "a/b" to store "flysystem"',
            $cause,
        );
    }

    public function aFailedDeleteBecomesAStoreExceptionCarryingTheCause(): void
    {
        $cause = UnableToDeleteDirectory::atLocation('common/ab/cd/key', 'denied');
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
        when(fn() => $filesystem->deleteDirectory(Arg::any()))->answers(static fn(): never => throw $cause);
        $store = new FlysystemStore('flysystem', $filesystem, Fixtures::factory());

        $this->assertStoreFailure(
            static fn() => $store->delete(Fixtures::file()),
            'Could not delete "common/ab/cd/key" from store "flysystem"',
            $cause,
        );
    }

    /**
     * An over-cap object that cannot be removed again is a store failure, not
     * a size refusal: the caller must learn that bytes were left behind.
     */
    public function aFailedRemovalOfAnOverCapObjectBecomesAStoreExceptionCarryingTheCause(): void
    {
        $cause = UnableToDeleteFile::atLocation('g/a/original.txt', 'denied');
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
        when(fn() => $filesystem->fileExists(Arg::any()))->returns(false);
        when(fn() => $filesystem->writeStream(Arg::any(), Arg::any(), Arg::any()))->returns(null);
        when(fn() => $filesystem->fileSize(Arg::any()))->returns(5);
        when(fn() => $filesystem->delete(Arg::any()))->answers(static fn(): never => throw $cause);
        $store = new FlysystemStore('flysystem', $filesystem, Fixtures::factory());
        $factory = Fixtures::factory();
        $upload = \Rasuvaeff\Yii3Filestorage\Upload::fromStream(
            new UnsizedStream($factory->createStream('hello')),
            'a.txt',
            $factory,
        );

        $this->assertStoreFailure(
            static fn() => $store->write($upload, 'g', new FixedPathGenerator('g/a/original.txt'), maxBytes: 3),
            'Could not delete "g/a/original.txt" from store "flysystem"',
            $cause,
        );
    }

    public function aFailedListingBecomesAStoreExceptionCarryingTheCause(): void
    {
        $cause = UnableToListContents::atLocation('', deep: true, previous: new \RuntimeException('timeout'));
        $filesystem = Understudy::strict(Understudy::for(FilesystemOperator::class));
        when(fn() => $filesystem->listContents(Arg::any(), Arg::any()))
            ->answers(static fn(): DirectoryListing => new DirectoryListing(
                (static function () use ($cause): \Generator {
                    yield from [];

                    throw $cause;
                })(),
            ));
        $store = new FlysystemStore('flysystem', $filesystem, Fixtures::factory());

        $this->assertStoreFailure(
            static fn() => iterator_to_array($store->objects(), preserve_keys: false),
            'Could not list store "flysystem"',
            $cause,
        );
    }

    /**
     * @param \Closure(): mixed $action
     */
    private function assertStoreFailure(\Closure $action, string $message, \Throwable $cause): void
    {
        try {
            $action();
        } catch (StoreException $e) {
            Assert::same($e->getMessage(), $message);
            Assert::same($e->getCode(), 0);
            Assert::same($e->getPrevious(), $cause);

            return;
        }

        Assert::fail('a StoreException should have been thrown');
    }
}
