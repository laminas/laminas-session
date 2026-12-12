<?php

declare(strict_types=1);

namespace LaminasTest\Session;

use ArrayAccess;
use ArrayIterator;
use Laminas\Session\Config\SessionConfig;
use Laminas\Session\Config\StandardConfig;
use Laminas\Session\Exception\InvalidArgumentException;
use Laminas\Session\Exception\RuntimeException;
use Laminas\Session\Exception\SessionValidationFailedException;
use Laminas\Session\SessionManager;
use Laminas\Session\Storage\ArrayStorage;
use Laminas\Session\Storage\SessionArrayStorage;
use Laminas\Session\Storage\SessionStorage;
use Laminas\Session\Validator\Environment;
use Laminas\Session\Validator\EnvironmentInterface;
use Laminas\Session\Validator\HttpUserAgent;
use Laminas\Session\Validator\RemoteAddr;
use Laminas\Session\Validator\ValidatorInterface;
use LaminasTest\Session\TestAsset\Php81CompatibleStorageInterface;
use LaminasTest\Session\TestAsset\TestCustomEnvironment;
use LaminasTest\Session\TestAsset\TestCustomEnvironmentFactory;
use LaminasTest\Session\TestAsset\TestFailingValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use stdClass;
use Traversable;
use TypeError;

use function headers_sent;
use function ini_get;
use function ini_set;
use function ob_flush;
use function restore_error_handler;
use function serialize;
use function session_destroy;
use function session_get_cookie_params;
use function session_id;
use function session_name;
use function session_start;
use function session_status;
use function session_write_close;
use function set_error_handler;
use function uniqid;
use function unserialize;

use const E_WARNING;
use const PHP_SAPI;
use const PHP_SESSION_NONE;
use const PHP_VERSION_ID;

#[PreserveGlobalState(false)]
#[CoversClass(SessionManager::class)]
final class SessionManagerTest extends TestCase
{
    use ReflectionPropertyTrait;

    public false|string $error;

    public string $cookieDateFormat = 'D, d-M-y H:i:s e';

    protected SessionManager $manager;

    protected function setUp(): void
    {
        $this->error = false;
    }

    /**
     * @param int $errno
     * @param string $errstr
     */
    public function handleErrors($errno, $errstr): void
    {
        $this->error = $errstr;
    }

    public function testManagerUsesSessionConfigByDefault(): void
    {
        $this->manager = new SessionManager();
        $config        = $this->manager->getConfig();
        self::assertInstanceOf(SessionConfig::class, $config);
    }

    public function testCanPassConfigurationToConstructor(): void
    {
        $this->manager = new SessionManager();
        $config        = new StandardConfig();
        $manager       = new SessionManager($config);
        self::assertSame($config, $manager->getConfig());
    }

    public function testManagerUsesSessionStorageByDefault(): void
    {
        $this->manager = new SessionManager();
        $storage       = $this->manager->getStorage();
        self::assertInstanceOf(SessionArrayStorage::class, $storage);
    }

    public function testCanPassStorageToConstructor(): void
    {
        $storage = new ArrayStorage();
        $manager = new SessionManager(null, $storage);
        self::assertSame($storage, $manager->getStorage());
    }

    public function testCanPassSaveHandlerToConstructor(): void
    {
        $saveHandler = new TestAsset\TestSaveHandler();
        $manager     = new SessionManager(null, null, $saveHandler);
        self::assertSame($saveHandler, $manager->getSaveHandler());
    }

    public function testCanPassValidatorsToConstructor(): void
    {
        $validators = [new TestFailingValidator()];
        $manager    = new SessionManager(null, null, null, $validators);
        foreach ($validators as $validator) {
            $this->assertAttributeContains($validator, 'validators', $manager);
        }
    }

    public function testCanDisableAttachDefaultValidators(): void
    {
        $options = [
            'attach_default_validators' => false,
        ];
        $manager = new SessionManager(null, null, null, [], $options);
        $this->assertAttributeEquals([], 'validators', $manager);
    }

    #[RunInSeparateProcess]
    public function testSessionExistsReturnsFalseWhenNoSessionStarted(): void
    {
        $this->manager = new SessionManager();
        self::assertFalse($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    public function testSessionExistsReturnsTrueWhenSessionStarted(): void
    {
        $this->manager = new SessionManager();
        session_start();
        self::assertTrue($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    public function testSessionExistsReturnsFalseWhenSessionStartedThenWrittenAndClosed(): void
    {
        $this->manager = new SessionManager();
        session_start();
        session_write_close();
        self::assertFalse($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSessionExistsReturnsFalseWhenSessionStartedThenDestroyed(): void
    {
        $this->manager = new SessionManager();
        session_start();
        session_destroy();
        self::assertFalse($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSessionIsStartedAfterCallingStart(): void
    {
        $this->manager = new SessionManager();
        self::assertFalse($this->manager->sessionExists());
        $this->manager->start();
        self::assertTrue($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStartDoesNothingWhenCalledAfterWriteCloseOperation(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $id1 = session_id();
        session_write_close();
        $this->manager->start();
        $id2 = session_id();
        self::assertTrue($this->manager->sessionExists());
        self::assertEquals($id1, $id2);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStartWithOldTraversableSessionData(): void
    {
        // pre-populate session with data
        $_SESSION['key1'] = 'value1';
        $_SESSION['key2'] = 'value2';
        $storage          = new SessionStorage();
        // create session manager with SessionStorage that will populate object with existing session array
        $manager = new SessionManager(null, $storage);
        self::assertFalse($manager->sessionExists());
        $manager->start();
        self::assertTrue($manager->sessionExists());
        self::assertInstanceOf(Traversable::class, $_SESSION);
        self::assertEquals('value1', $_SESSION->key1);
        self::assertEquals('value2', $_SESSION->key2);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStorageContentIsPreservedByWriteCloseOperation(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->writeClose();
        self::assertInstanceOf(ArrayAccess::class, $storage);
        self::assertArrayHasKey('foo', $storage);
        self::assertEquals('bar', $storage['foo']);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStartCreatesNewSessionIfPreviousSessionHasBeenDestroyed(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $id1 = session_id();
        session_destroy();
        $this->manager->start();
        $id2 = session_id();
        self::assertTrue($this->manager->sessionExists());
        self::assertNotEquals($id1, $id2);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStartConvertsSessionDataFromStorageInterfaceToArrayBeforeMerging(): void
    {
        $this->manager = new SessionManager();

        $key            = 'testData';
        $data           = [$key => 'test'];
        $sessionStorage = $this
            ->createMock(Php81CompatibleStorageInterface::class);
        $_SESSION       = $sessionStorage;
        $sessionStorage
            ->expects(self::once())
            ->method('toArray')
            ->willReturn($data);

        $this->manager->start();

        self::assertIsArray($_SESSION);
        self::assertArrayHasKey($key, $_SESSION);
        self::assertSame($data[$key], $_SESSION[$key]);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testStartConvertsSessionDataFromTraversableToArrayBeforeMerging(): void
    {
        $this->manager = new SessionManager();

        $key      = 'testData';
        $data     = [$key => 'test'];
        $_SESSION = new ArrayIterator($data);

        $this->manager->start();

        self::assertIsArray($_SESSION);
        self::assertArrayHasKey($key, $_SESSION);
        self::assertSame($data[$key], $_SESSION[$key]);
    }

    /**
     * @outputBuffering disabled
     */
    public function testStartWillNotBlockHeaderSentNotices(): void
    {
        $this->manager = new SessionManager();
        if ('cli' === PHP_SAPI) {
            self::markTestSkipped('session_start() will not raise headers_sent warnings in CLI');
        }
        set_error_handler([$this, 'handleErrors'], E_WARNING);
        echo ' ';
        self::assertTrue(headers_sent());
        $this->manager->start();
        restore_error_handler();
        self::assertIsString($this->error);
        self::assertContains('already sent', $this->error);
    }

    #[RunInSeparateProcess]
    public function testGetNameReturnsSessionName(): void
    {
        $this->manager = new SessionManager();
        $ini           = ini_get('session.name');
        self::assertEquals($ini, $this->manager->getName());
    }

    #[RunInSeparateProcess]
    public function testSetNameRaisesExceptionOnInvalidName(): void
    {
        $this->manager = new SessionManager();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Name provided contains invalid characters; must be alphanumeric only');
        $this->manager->setName('foo bar!');
    }

    #[RunInSeparateProcess]
    public function testSetNameSetsSessionNameOnSuccess(): void
    {
        $this->manager = new SessionManager();
        $this->manager->setName('foobar');
        self::assertEquals('foobar', $this->manager->getName());
        self::assertEquals('foobar', session_name());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testCanSetNewSessionNameAfterSessionDestroyed(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        session_destroy();
        $this->manager->setName('foobar');
        self::assertEquals('foobar', $this->manager->getName());
        self::assertEquals('foobar', session_name());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSettingNameWhenAnActiveSessionExistsRaisesException(): void
    {
        $this->manager = new SessionManager();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set session name after a session has already started');
        $this->manager->start();
        $this->manager->setName('foobar');
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testDestroyDoesNotClearSessionStorageByDefault(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->destroy();
        self::assertTrue(isset($storage['foo']));
        self::assertEquals('bar', $storage['foo']);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testPassingClearStorageOptionWhenCallingDestroyClearsStorage(): void
    {
        $this->manager = new SessionManager(
            null,
            null,
            null,
            [],
            [
                'clear_storage' => true,
            ]
        );
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->destroy();
        self::assertFalse(isset($storage['foo']));
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testDestroySessionWhenHeadersHaveBeenSent(): void
    {
        $this->manager = new SessionManager(
            null,
            null,
            null,
            [],
            [
                'clear_storage' => true,
            ]
        );
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        echo ' ';
        ob_flush();
        $this->manager->destroy();
        self::assertFalse(isset($storage['foo']));
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testDestroyEndsTheActiveSession(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        self::assertTrue($this->manager->sessionExists());

        $this->manager->destroy();

        self::assertFalse($this->manager->sessionExists());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testDestroyOptionsOverrideTheConfiguredClearStorageOption(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';

        $this->manager->destroy(['clear_storage' => true]);

        self::assertFalse(isset($storage['foo']));
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testDestroyOptionsCanDisableClearingOfStorage(): void
    {
        $this->manager = new SessionManager(null, null, null, [], ['clear_storage' => true]);
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';

        $this->manager->destroy(['clear_storage' => false]);

        self::assertSame('bar', $storage['foo']);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testCallingWriteCloseMarksStorageAsImmutable(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->writeClose();
        self::assertTrue($storage->isImmutable());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testCallingWriteCloseShouldAlterSessionExistsStatus(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $this->manager->writeClose();
        self::assertFalse($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    public function testIdShouldBeEmptyPriorToCallingStart(): void
    {
        $this->manager = new SessionManager();
        self::assertSame('', $this->manager->getId());
    }

    #[RunInSeparateProcess]
    public function testIdShouldBeMutablePriorToCallingStart(): void
    {
        $this->manager = new SessionManager();
        $this->manager->setId(self::class);
        self::assertSame(self::class, $this->manager->getId());
        self::assertSame(self::class, session_id());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testIdShouldNotBeMutableAfterSessionStarted(): void
    {
        $this->manager = new SessionManager();
        $this->expectException(
            RuntimeException::class
        );
        $this->manager->start();
        $origId = $this->manager->getId();
        $this->manager->setId(__METHOD__);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRegenerateIdShouldWorkAfterSessionStarted(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $origId = $this->manager->getId();
        $this->manager->regenerateId();
        self::assertNotSame($origId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
    public function testRegenerateIdDoesNothingWhenSessioIsNotStarted(): void
    {
        $this->manager = new SessionManager();
        $origId        = $this->manager->getId();
        $this->manager->regenerateId();
        self::assertEquals($origId, $this->manager->getId());
        self::assertEquals('', $this->manager->getId());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRegenerateIdKeepsTheSessionActiveAndPreservesData(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';

        $this->manager->regenerateId();

        self::assertTrue($this->manager->sessionExists());
        self::assertSame('bar', $storage['foo']);
        self::assertSame('bar', $_SESSION['foo']);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRememberMeSetsSessionCookieLifetimeAndRegeneratesId(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(true);
        $this->manager->start();
        $initialId = $this->manager->getId();

        $this->manager->rememberMe(18600);

        self::assertSame(18600, session_get_cookie_params()['lifetime']);
        self::assertTrue($this->manager->sessionExists());
        self::assertNotSame($initialId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRememberMeUsesRememberMeSecondsFromConfigByDefault(): void
    {
        $this->manager = new SessionManager();
        $config        = $this->manager->getConfig();
        $config->setUseCookies(true);
        $config->setRememberMeSeconds(3600);
        $this->manager->start();
        $this->manager->rememberMe();

        self::assertSame(3600, session_get_cookie_params()['lifetime']);
    }

    #[RunInSeparateProcess]
    public function testRememberMeSetsSessionCookieLifetimeWithoutActiveSession(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(true);

        $this->manager->rememberMe(18600);

        self::assertSame(18600, session_get_cookie_params()['lifetime']);
        self::assertFalse($this->manager->sessionExists());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRememberMeDoesNothingWhenCookiesAreDisabled(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(false);
        $this->manager->start();
        $origId = $this->manager->getId();

        $this->manager->rememberMe(18600);

        self::assertSame(0, session_get_cookie_params()['lifetime']);
        self::assertSame($origId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testForgetMeResetsSessionCookieLifetimeToZeroAndRegeneratesId(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(true);
        $this->manager->start();
        $this->manager->rememberMe(18600);
        $initialId = $this->manager->getId();

        $this->manager->forgetMe();

        self::assertSame(0, session_get_cookie_params()['lifetime']);
        self::assertNotSame($initialId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
    public function testStartingSessionThatFailsAValidatorShouldRaiseException(): void
    {
        $this->manager = new SessionManager(validators: [new TestFailingValidator()]);
        $this->expectException(SessionValidationFailedException::class);
        $this->expectExceptionMessage('Validation failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSessionWriteCloseStoresMetadata(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage = $this->manager->getStorage();
        $storage->setMetadata('foo', 'bar');
        $metaData = $storage->getMetadata();
        $this->manager->writeClose();
        self::assertSame($_SESSION['__Laminas'], $metaData);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testProducedSessionManagerWillNotReplaceSessionSuperGlobalValues(): void
    {
        $this->manager   = new SessionManager();
        $_SESSION['foo'] = 'bar';

        $this->manager->start();

        self::assertArrayHasKey('foo', $_SESSION);
        self::assertSame('bar', $_SESSION['foo']);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSessionMetadataIsPreserved(): void
    {
        $this->manager = new SessionManager();
        self::assertFalse($this->manager->sessionExists());
        $this->manager->start();
        $initialEnvironment = unserialize((string) $this->manager->getStorage()->getMetadata('environment'));
        self::assertInstanceOf(Environment::class, $initialEnvironment);

        $preservedData  = unserialize((string) $_SESSION['__Laminas']['environment']);
        $newEnvironment = Environment::fromGlobals($_SERVER);

        self::assertInstanceOf(Environment::class, $preservedData);
        self::assertEquals(
            Environment::fromGlobals($_SERVER),
            unserialize((string) $_SESSION['__Laminas']['environment'])
        );
        self::assertEquals($newEnvironment, $initialEnvironment);
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testSessionMetadataIsPreservedWithCustomEnvironment(): void
    {
        $this->manager = new SessionManager(environmentFactory: new TestCustomEnvironmentFactory());
        self::assertFalse($this->manager->sessionExists());
        $this->manager->start();
        $initialEnvironment = unserialize((string) $this->manager->getStorage()->getMetadata('environment'));
        self::assertInstanceOf(TestCustomEnvironment::class, $initialEnvironment);

        $preservedData  = unserialize((string) $_SESSION['__Laminas']['environment']);
        $newEnvironment = TestCustomEnvironment::fromGlobals($_SERVER);

        self::assertInstanceOf(TestCustomEnvironment::class, $preservedData);
        self::assertEquals('fistCustomValue', $preservedData->getFirstCustomProperty());
        self::assertEquals('secondCustomValue', $preservedData->getSecondCustomProperty());
        self::assertEquals($newEnvironment, $preservedData);
    }

    #[RunInSeparateProcess]
    public function testRemoteAddressValidationWillFailOnInvalidAddress(): void
    {
        // Setting the initial Environment to a false value
        // as the current Environment is generated automatically when validating
        $storage       = (new ArrayStorage())->setMetadata(
            'environment',
            serialize(new Environment(remoteAddr: 'invalid data'))
        );
        $this->manager = new SessionManager(storage: $storage, validators: [new RemoteAddr()]);

        $this->expectException(SessionValidationFailedException::class);
        $this->expectExceptionMessage('Remote address validation failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
    #[IgnoreDeprecations]
    public function testRemoteAddressValidationWillSucceedWithValidPreSetData(): void
    {
        // Setting the initial Environment to a false value
        // as the current Environment is generated automatically when validating
        $storage       = (new ArrayStorage())->setMetadata(
            'environment',
            serialize(new Environment())
        );
        $this->manager = new SessionManager(storage: $storage, validators: [new RemoteAddr()]);

        $this->expectNotToPerformAssertions();

        $this->manager->start();
    }

    /**
     * @return iterable<string, array{class-string<ValidatorInterface>, string, string, string}>
     * @psalm-return iterable<string, array{class-string<ValidatorInterface>, string, string, string}>
     */
    public static function resumedSessionValidators(): iterable
    {
        yield 'remote address' => [
            RemoteAddr::class,
            'REMOTE_ADDR',
            '198.51.100.20',
            '192.0.2.10',
        ];

        yield 'user agent' => [
            HttpUserAgent::class,
            'HTTP_USER_AGENT',
            'Mozilla/5.0 (Attacker)',
            'Mozilla/5.0 (Victim)',
        ];
    }

    /**
     * The environment stored with a resumed session is authoritative.
     * A storage container created before start() that is not hydrated from the
     * resumed $_SESSION must not cause isValid() to create the initial
     * Environment from the current request; doing so compares the attacker's
     * request with itself and allows the victim's session to be stolen.
     *
     * @psalm-suppress InvalidStringClass
     */
    #[RunInSeparateProcess]
    #[DataProvider('resumedSessionValidators')]
    public function testResumedSessionWithValidatorDataFromAnotherRequestIsRejected(
        string $validatorClass,
        string $serverKey,
        string $currentRequestData,
        string $victimData
    ): void {
        $previous = $_SERVER[$serverKey] ?? null;

        try {
            // The current ("attacker") request differs from the one that
            // originally created the session.
            $_SERVER[$serverKey] = $currentRequestData;

            // The victim's session record was written with the environment of
            // the original request as its "environment" metadata.
            $victimEnvironment = Environment::fromGlobals([...$_SERVER, $serverKey => $victimData]);

            // ArrayStorage is created before start() and, as documented, is not
            // repopulated from the resumed $_SESSION.
            /** @var ValidatorInterface $validator */
            $validator     = new $validatorClass();
            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [$validator],
            );

            try {
                $this->manager->start();
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString($victimData, $e->getMessage());
                self::assertStringContainsString($currentRequestData, $e->getMessage());
                return;
            }

            // Guard against a false positive: verify the victim's session was
            // actually resumed and its environment metadata was authoritative.
            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame(
                serialize($victimEnvironment),
                $_SESSION['__Laminas']['environment'] ?? null,
                'The resumed session must carry the victim environment under the "environment" metadata key'
            );
            self::fail(
                'Session validation accepted a resumed session with '
                . $validatorClass
                . ' data from a different request; the stored environment was ignored'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER[$serverKey]);
            } else {
                $_SERVER[$serverKey] = $previous;
            }
        }
    }

    /**
     * Complement to testResumedSessionWithValidatorDataFromAnotherRequestIsRejected:
     * when the current request matches the environment of the resumed session,
     * the session is accepted, the victim data is readable, and the stored
     * environment metadata is not overwritten by current-request data.
     *
     * @psalm-suppress InvalidStringClass
     * @psalm-suppress UnusedParam
     */
    #[RunInSeparateProcess]
    #[DataProvider('resumedSessionValidators')]
    public function testResumedSessionWithMatchingValidatorDataIsAccepted(
        string $validatorClass,
        string $serverKey,
        string $currentRequestData,
        string $victimData
    ): void {
        $previous = $_SERVER[$serverKey] ?? null;

        try {
            // The current request matches the client that created the session.
            $_SERVER[$serverKey] = $victimData;
            $victimEnvironment   = Environment::fromGlobals($_SERVER);

            /** @var ValidatorInterface $validator */
            $validator     = new $validatorClass();
            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [$validator],
            );

            $this->manager->start();

            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame(
                serialize($victimEnvironment),
                $_SESSION['__Laminas']['environment'] ?? null,
                'The resumed session must carry the victim environment under the "environment" metadata key'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER[$serverKey]);
            } else {
                $_SERVER[$serverKey] = $previous;
            }
        }
    }

    /**
     * A custom validator configured on the manager must be run against the
     * authoritative environment stored with the resumed session, not against an
     * environment generated from the current request.
     */
    #[RunInSeparateProcess]
    public function testResumedSessionRunsConfiguredValidatorAgainstStoredEnvironment(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20'; // attacker
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);

            $validator = new class implements ValidatorInterface {
                public EnvironmentInterface|null $initial = null;

                public function validate(EnvironmentInterface $initial, EnvironmentInterface $current): void
                {
                    $this->initial = $initial;
                }
            };

            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [$validator],
            );

            $this->manager->start();

            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame(
                $victimEnvironment->getRemoteAddr(),
                $validator->initial?->getRemoteAddr(),
                'A configured validator was run against the current request instead of the environment '
                . 'stored with the resumed session'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /**
     * preserve_storage keeps the storage container created before start()
     * instead of repopulating it from the resumed $_SESSION, but the stored
     * environment of the resumed session must remain authoritative. Otherwise
     * the initial Environment is created from the attacker's request and
     * validation compares that request with itself.
     */
    #[RunInSeparateProcess]
    public function testResumedSessionWithPreservedStorageIsRejected(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20'; // attacker
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);
            $saveHandler            = new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment);

            // preserve_storage deliberately discards the resumed data from
            // $_SESSION, so victim_data cannot be used as a guard here.
            $this->manager = new SessionManager(
                storage: new SessionStorage(),
                saveHandler: $saveHandler,
                validators: [new RemoteAddr()],
                options: ['preserve_storage' => true],
            );

            try {
                $this->manager->start();
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString('192.0.2.10', $e->getMessage());
                self::assertStringContainsString('198.51.100.20', $e->getMessage());
                return;
            }

            // Guard against a false positive: the victim's record was loaded.
            self::assertTrue($saveHandler->readCalled, 'The victim session record was never read');
            self::fail(
                'Session validation accepted a resumed session with preserve_storage enabled; '
                . 'the stored environment was ignored'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /**
     * Regression: a resumed legacy record whose "__Laminas" metadata has no
     * "environment" key must fail closed. isValid() must not fabricate the
     * initial Environment from the attacker's current request, as that makes
     * every configured validator compare the request with itself.
     */
    #[RunInSeparateProcess]
    public function testResumedSessionWithoutEnvironmentMetadataIsRejected(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20'; // attacker
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);

            // 2.x-style persisted metadata: "_VALID" only, no "environment".
            $metadata = ['_VALID' => [RemoteAddr::class => '192.0.2.10']];

            $this->manager = new SessionManager(
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment, $metadata),
                validators: [new RemoteAddr()],
            );

            try {
                $this->manager->start();
            } catch (RuntimeException $e) {
                self::assertNotSame('', $e->getMessage(), 'Validation failure must report the reason');
                return;
            }

            // Guard against a false positive: verify the victim's session was
            // actually resumed with its legacy metadata.
            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame('192.0.2.10', $_SESSION['__Laminas']['_VALID'][RemoteAddr::class] ?? null);
            self::fail(
                'Session validation accepted a resumed session without stored environment metadata; '
                . 'the initial environment was fabricated from the current request'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /**
     * Complement to testResumedSessionWithPreservedStorageIsRejected: with a
     * matching request, preserve_storage still reconciles the storage with the
     * resumed environment, while retaining its documented data semantics.
     */
    #[RunInSeparateProcess]
    public function testResumedSessionWithMatchingValidatorDataIsAcceptedWithPreservedStorage(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
            $victimEnvironment      = Environment::fromGlobals($_SERVER);

            $this->manager = new SessionManager(
                storage: new SessionStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [new RemoteAddr()],
                options: ['preserve_storage' => true],
            );

            $this->manager->start();

            self::assertSame(
                serialize($victimEnvironment),
                $this->manager->getStorage()->getMetadata('environment'),
                'The authoritative environment must be reconciled onto the preserved storage'
            );
            self::assertSame(serialize($victimEnvironment), $_SESSION['__Laminas']['environment'] ?? null);
            self::assertNull($_SESSION['victim_data'] ?? null, 'preserve_storage keeps pre-start data only');
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /**
     * Reconciliation must also protect writeClose(): an environment generated
     * from the attacker's request must never be persisted over the record.
     */
    #[RunInSeparateProcess]
    public function testResumedSessionDoesNotPersistCurrentRequestEnvironment(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20'; // attacker
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);

            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [new RemoteAddr()],
            );

            try {
                $this->manager->start();
                self::fail('Session validation accepted a resumed session from a different request');
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString('192.0.2.10', $e->getMessage());
                self::assertStringContainsString('198.51.100.20', $e->getMessage());
            }

            $this->manager->writeClose();

            self::assertSame(
                serialize($victimEnvironment),
                $_SESSION['__Laminas']['environment'] ?? null,
                'writeClose() persisted an environment generated from the attacker request'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** Tampered "environment" metadata must fail closed, not raise a TypeError. */
    #[RunInSeparateProcess]
    public function testResumedSessionWithTamperedEnvironmentMetadataIsRejected(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);
            $metadata               = ['environment' => serialize(new stdClass())];

            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment, $metadata),
                validators: [new RemoteAddr()],
            );

            try {
                $this->manager->start();
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString('invalid "environment" metadata', $e->getMessage());
                self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
                return;
            }

            self::fail('Session validation accepted a resumed session with tampered environment metadata');
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** A non-string "environment" entry must fail closed as well. */
    #[RunInSeparateProcess]
    public function testResumedSessionWithNonStringEnvironmentMetadataIsRejected(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);
            $metadata               = ['environment' => ['not-a-string']];

            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment, $metadata),
                validators: [new RemoteAddr()],
            );

            try {
                $this->manager->start();
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString('no "environment" metadata', $e->getMessage());
                self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
                return;
            }

            self::fail('Session validation accepted a resumed session with non-string environment metadata');
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** A resumed record with data but no metadata must fail closed. */
    #[RunInSeparateProcess]
    public function testResumedSessionWithDataButNoMetadataIsRejected(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
            $victimEnvironment      = Environment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);

            // "__Laminas" is present, but carries no metadata at all.
            $metadata = [];

            $this->manager = new SessionManager(
                storage: new ArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment, $metadata),
                validators: [new RemoteAddr()],
            );

            try {
                $this->manager->start();
            } catch (SessionValidationFailedException $e) {
                self::assertStringContainsString('no "environment" metadata', $e->getMessage());
                self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
                return;
            }

            self::fail('Session validation accepted a resumed session without metadata');
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function tamperedStorageMetadata(): iterable
    {
        yield 'foreign object' => [serialize(new stdClass()), 'invalid "environment" metadata'];
        yield 'non-string'     => [['not-a-string'], 'no "environment" metadata'];
    }

    /**
     * isValid() without start() must fail closed on tampered storage metadata
     * instead of handing a foreign object to a validator (TypeError).
     */
    #[RunInSeparateProcess]
    #[DataProvider('tamperedStorageMetadata')]
    public function testIsValidWithoutStartRejectsTamperedStorageMetadata(
        mixed $metadata,
        string $expectedMessage
    ): void {
        $storage = (new ArrayStorage())->setMetadata('environment', $metadata);

        $this->manager = new SessionManager(storage: $storage, validators: [new RemoteAddr()]);

        try {
            $this->manager->isValid();
        } catch (SessionValidationFailedException $e) {
            self::assertStringContainsString($expectedMessage, $e->getMessage());
            return;
        } catch (TypeError) {
            self::fail('isValid() did not fail closed on tampered storage metadata');
        }

        self::fail('isValid() accepted tampered storage metadata');
    }

    /** isValid() invoked without start() keeps the legacy storage-metadata behavior. */
    #[RunInSeparateProcess]
    public function testIsValidWithoutStartUsesStorageMetadata(): void
    {
        $victimEnvironment = new Environment(remoteAddr: '192.0.2.10');
        $storage           = (new ArrayStorage())->setMetadata('environment', serialize($victimEnvironment));

        $validator = new class implements ValidatorInterface {
            public EnvironmentInterface|null $initial = null;

            public function validate(EnvironmentInterface $initial, EnvironmentInterface $current): void
            {
                $this->initial = $initial;
            }
        };

        $this->manager = new SessionManager(storage: $storage, validators: [$validator]);
        $this->manager->isValid();

        self::assertSame('192.0.2.10', $validator->initial?->getRemoteAddr());
        self::assertSame(serialize($victimEnvironment), $storage->getMetadata('environment'));
    }

    /** A custom EnvironmentFactoryInterface remains compatible with stored environments. */
    #[RunInSeparateProcess]
    public function testResumedSessionWithCustomEnvironmentUsesStoredEnvironment(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
            $victimEnvironment      = TestCustomEnvironment::fromGlobals(['REMOTE_ADDR' => '192.0.2.10']);

            $validator = new class implements ValidatorInterface {
                public EnvironmentInterface|null $initial = null;

                public function validate(EnvironmentInterface $initial, EnvironmentInterface $current): void
                {
                    $this->initial = $initial;
                }
            };

            $this->manager = new SessionManager(
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [$validator],
                environmentFactory: new TestCustomEnvironmentFactory(),
            );

            $this->manager->start();

            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertInstanceOf(TestCustomEnvironment::class, $validator->initial);
            self::assertSame('192.0.2.10', $validator->initial->getRemoteAddr());
            self::assertSame('fistCustomValue', $validator->initial->getFirstCustomProperty());
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** writeClose() must not clobber a resumed environment or its data. */
    #[RunInSeparateProcess]
    public function testResumedSessionMetadataIsNotClobberedByWriteClose(): void
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
            $victimEnvironment      = Environment::fromGlobals($_SERVER);

            $this->manager = new SessionManager(
                storage: new SessionArrayStorage(),
                saveHandler: new TestAsset\TestSaveHandlerWithValidationData($victimEnvironment),
                validators: [new RemoteAddr()],
            );

            $this->manager->start();
            $this->manager->writeClose();

            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame(
                serialize($victimEnvironment),
                $_SESSION['__Laminas']['environment'] ?? null,
                'writeClose() overwrote the authoritative environment metadata'
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previous;
            }
        }
    }

    /** @return iterable<string, array{0: null|string, 1: bool}> */
    public static function strictModeProvider(): iterable
    {
        yield 'strict mode off' => ['0', true];
        yield 'strict mode on' => ['1', false];
        yield 'php default' => [null, PHP_VERSION_ID < 80600];
    }

    #[DataProvider('strictModeProvider')]
    #[IgnoreDeprecations]
    #[RunInSeparateProcess]
    public function testSettingTheIdentifierBeforeStartingTheSessionYieldsTheExpectedId(
        ?string $strictMode,
        bool $assertSameId
    ): void {
        if ($strictMode !== null) {
            ini_set('session.use_strict_mode', $strictMode);
        }

        $manager = new SessionManager();

        $id = uniqid();

        $manager->setId($id);

        // setting a session id does not mark a session as started
        self::assertFalse($manager->sessionExists());

        $manager->start();

        self::assertTrue($manager->sessionExists());

        $manager->writeClose();

        self::assertFalse($manager->sessionExists());

        if ($assertSameId) {
            self::assertSame($id, $manager->getId());
        } else {
            // with strict mode, an id unknown to the save handler is replaced
            self::assertNotSame($id, $manager->getId());
        }
    }

    /** @param non-empty-string $property */
    private function assertAttributeEquals(mixed $expected, string $property, object $object): void
    {
        $value = $this->getReflectionProperty($object, $property);
        self::assertEquals($expected, $value);
    }

    /** @param non-empty-string $property */
    private function assertAttributeContains(mixed $expected, string $property, object $object): void
    {
        $value = $this->getReflectionProperty($object, $property);
        self::assertContains($expected, $value);
    }
}
