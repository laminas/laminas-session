<?php

declare(strict_types=1);

namespace LaminasTest\Session;

use ArrayIterator;
use Laminas\EventManager\Test\EventListenerIntrospectionTrait;
use Laminas\Session\Config\SessionConfig;
use Laminas\Session\Config\StandardConfig;
use Laminas\Session\Exception\InvalidArgumentException;
use Laminas\Session\Exception\RuntimeException;
use Laminas\Session\SessionManager;
use Laminas\Session\Storage\ArrayStorage;
use Laminas\Session\Storage\SessionArrayStorage;
use Laminas\Session\Storage\SessionStorage;
use Laminas\Session\Validator\HttpUserAgent;
use Laminas\Session\Validator\Id;
use Laminas\Session\Validator\RemoteAddr;
use Laminas\Session\Validator\ValidatorInterface;
use Laminas\Session\ValidatorChain;
use LaminasTest\Session\TestAsset\Php81CompatibleStorageInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Traversable;

use function array_merge;
use function headers_sent;
use function ini_get;
use function ini_set;
use function iterator_to_array;
use function ob_flush;
use function restore_error_handler;
use function session_destroy;
use function session_get_cookie_params;
use function session_id;
use function session_name;
use function session_start;
use function session_status;
use function session_write_close;
use function set_error_handler;
use function uniqid;

use const E_WARNING;
use const PHP_SAPI;
use const PHP_SESSION_NONE;
use const PHP_VERSION_ID;

#[PreserveGlobalState(false)]
#[CoversClass(SessionManager::class)]
final class SessionManagerTest extends TestCase
{
    use EventListenerIntrospectionTrait;
    use ReflectionPropertyTrait;

    /** @var false|string */
    public $error;

    /** @var string */
    public $cookieDateFormat = 'D, d-M-y H:i:s e';

    /** @var SessionManager */
    protected $manager;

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
        $validators = [
            'foo',
            'bar',
        ];
        $manager    = new SessionManager(null, null, null, $validators);
        foreach ($validators as $validator) {
            $this->assertAttributeContains($validator, 'validators', $manager);
        }
    }

    public function testAttachDefaultValidatorsByDefault(): void
    {
        $manager = new SessionManager();
        $this->assertAttributeEquals([Id::class], 'validators', $manager);
    }

    public function testCanMergeValidatorsWithDefault(): void
    {
        $defaultValidators = [
            Id::class,
        ];
        $validators        = [
            'foo',
            'bar',
        ];
        $manager           = new SessionManager(null, null, null, $validators);
        $this->assertAttributeEquals(array_merge($defaultValidators, $validators), 'validators', $manager);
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
    #[IgnoreDeprecations]
    public function testSessionExistsReturnsTrueWhenSessionStartedThenWritten(): void
    {
        $this->manager = new SessionManager();
        session_start();
        session_write_close();
        self::assertTrue($this->manager->sessionExists());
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
    public function testStorageContentIsPreservedByWriteCloseOperation(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->writeClose();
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
    public function testSettingNameWhenAnActiveSessionExistsRaisesException(): void
    {
        $this->manager = new SessionManager();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set session name after a session has already started');
        $this->manager->start();
        $this->manager->setName('foobar');
    }

    #[RunInSeparateProcess]
    public function testDestroyDoesNothingWhenNoSessionIsActive(): void
    {
        $this->manager = new SessionManager();
        $this->manager->destroy();

        self::assertFalse($this->manager->sessionExists());
        self::assertSame(PHP_SESSION_NONE, session_status());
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
    public function testPassingClearStorageOptionWhenCallingDestroyClearsStorage(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        $this->manager->destroy(['clear_storage' => true]);
        self::assertFalse(isset($storage['foo']));
    }

    #[RunInSeparateProcess]
    public function testDestroySessionWhenHeadersHaveBeenSent(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $storage        = $this->manager->getStorage();
        $storage['foo'] = 'bar';
        echo ' ';
        ob_flush();
        $this->manager->destroy(['clear_storage' => true]);
        self::assertFalse(isset($storage['foo']));
    }

    #[RunInSeparateProcess]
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
    public function testCallingWriteCloseShouldNotAlterSessionExistsStatus(): void
    {
        $this->manager = new SessionManager();
        $this->manager->start();
        $this->manager->writeClose();
        self::assertTrue($this->manager->sessionExists());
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
    public function testRememberMeSetsSessionCookieLifetimeAndRegeneratesId(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(true);
        $this->manager->start();
        $origId = $this->manager->getId();

        $this->manager->rememberMe(18600);

        self::assertSame(18600, session_get_cookie_params()['lifetime']);
        self::assertTrue($this->manager->sessionExists());
        self::assertNotSame($origId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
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
    public function testForgetMeResetsSessionCookieLifetimeToZeroAndRegeneratesId(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getConfig()->setUseCookies(true);
        $this->manager->start();
        $this->manager->rememberMe(18600);
        $origId = $this->manager->getId();

        $this->manager->forgetMe();

        self::assertSame(0, session_get_cookie_params()['lifetime']);
        self::assertNotSame($origId, $this->manager->getId());
    }

    #[RunInSeparateProcess]
    public function testStartingSessionThatFailsAValidatorShouldRaiseException(): void
    {
        $this->manager = new SessionManager();
        $chain         = $this->manager->getValidatorChain();
        $chain->attach('session.validate', [new TestAsset\TestFailingValidator(), 'isValid']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
    public function testResumeSessionThatFailsAValidatorShouldRaiseException(): void
    {
        $this->manager = new SessionManager();
        $this->manager->setSaveHandler(new TestAsset\TestSaveHandlerWithValidator());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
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
    public function testSessionValidationDoesNotHaltOnNoopListener(): void
    {
        $this->manager   = new SessionManager();
        $validatorCalled = false;
        $validator       = static function () use (&$validatorCalled): void {
            $validatorCalled = true;
        };

        $this->manager->getValidatorChain()->attach('session.validate', $validator);

        self::assertTrue($this->manager->isValid());
        self::assertTrue($validatorCalled);
    }

    #[RunInSeparateProcess]
    public function testProducedSessionManagerWillNotReplaceSessionSuperGlobalValues(): void
    {
        $this->manager   = new SessionManager();
        $_SESSION['foo'] = 'bar';

        $this->manager->start();

        self::assertArrayHasKey('foo', $_SESSION);
        self::assertSame('bar', $_SESSION['foo']);
    }

    #[RunInSeparateProcess]
    public function testValidatorChainSessionMetadataIsPreserved(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getValidatorChain()
            ->attach('session.validate', [new RemoteAddr(), 'isValid']);

        self::assertFalse($this->manager->sessionExists());

        $this->manager->start();

        self::assertIsArray($_SESSION['__Laminas']['_VALID']);
        self::assertArrayHasKey(RemoteAddr::class, $_SESSION['__Laminas']['_VALID']);
        self::assertEquals('', $_SESSION['__Laminas']['_VALID'][RemoteAddr::class]);
    }

    #[RunInSeparateProcess]
    public function testRemoteAddressValidationWillFailOnInvalidAddress(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getValidatorChain()
            ->attach('session.validate', [new RemoteAddr('123.123.123.123'), 'isValid']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Session validation failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
    public function testRemoteAddressValidationWillSucceedWithValidPreSetData(): void
    {
        $this->manager = new SessionManager();
        $_SESSION      = [
            '__Laminas' => [
                '_VALID' => [
                    RemoteAddr::class => '',
                ],
            ],
        ];

        $this->manager->start();

        self::assertTrue($this->manager->isValid());
    }

    #[RunInSeparateProcess]
    public function testRemoteAddressValidationWillFailWithInvalidPreSetData(): void
    {
        $this->manager = new SessionManager();
        $_SESSION      = [
            '__Laminas' => [
                '_VALID' => [
                    RemoteAddr::class => '123.123.123.123',
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Session validation failed');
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
     * Regression: a validator attached before start() (as documented in the
     * "Basic Usage" of the validator docs) must not validate a resumed session
     * against data captured from the current request. The validator data stored
     * with the resumed session belongs to the original client; using current
     * request data could allow anther client to steal the session.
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

            // The save handler resumes the victim's already persisted session,
            // including its _VALID metadata, when session_start() is called.
            $this->manager = new SessionManager();
            $this->manager->setSaveHandler(
                new TestAsset\TestSaveHandlerWithValidationData([$validatorClass => $victimData])
            );

            // Documented basic usage: attach the validator BEFORE start().
            $this->manager->getValidatorChain()
                ->attach('session.validate', [new $validatorClass(), 'isValid']);

            try {
                $this->manager->start();
            } catch (RuntimeException $e) {
                self::assertSame('Session validation failed', $e->getMessage());
                return;
            }

            // Guard against a false positive: verify the victim's session was
            // actually resumed before reporting the security failure.
            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);
            self::assertSame(
                $victimData,
                $this->manager->getStorage()->getMetadata('_VALID')[$validatorClass] ?? null
            );
            self::fail(
                'Session validation accepted a resumed session with '
                . $validatorClass
                . ' data from a different request'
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
     * when the current request matches the validator data of the resumed session,
     * the session is accepted, and reconciling the chain neither duplicates
     * listeners nor overwrites the resumed session's metadata.
     *
     * @psalm-suppress InvalidStringClass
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

            $this->manager = new SessionManager();
            $this->manager->setSaveHandler(
                new TestAsset\TestSaveHandlerWithValidationData([$validatorClass => $victimData])
            );

            // Attach a validator with stale data before start(), forcing the
            // chain to reconcile its listeners with the resumed metadata.
            $this->manager->getValidatorChain()
                ->attach('session.validate', [new $validatorClass($currentRequestData), 'isValid']);

            $this->manager->start();

            self::assertTrue($this->manager->isValid());
            self::assertSame('victim-secret', $_SESSION['victim_data'] ?? null);

            /** @var array<array-key, mixed> $validators */
            $validators = $this->manager->getStorage()->getMetadata('_VALID');
            self::assertSame($victimData, $validators[$validatorClass] ?? null);
            self::assertArrayHasKey(Id::class, $validators);
            self::assertCount(2, $validators);

            $chain = $this->manager->getValidatorChain();
            self::assertInstanceOf(ValidatorChain::class, $chain);
            self::assertCount(2, iterator_to_array($this->getListenersForEvent('session.validate', $chain)));
        } finally {
            if ($previous === null) {
                unset($_SERVER[$serverKey]);
            } else {
                $_SERVER[$serverKey] = $previous;
            }
        }
    }

    /** Regression guard for arbitrary stored validator classes without a constructor. */
    #[RunInSeparateProcess]
    public function testResumedSessionWithStoredFailingValidatorIsRejected(): void
    {
        $this->manager = new SessionManager();
        $this->manager->setSaveHandler(
            new TestAsset\TestSaveHandlerWithValidationData([TestAsset\TestFailingValidator::class => ''])
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Session validation failed');
        $this->manager->start();
    }

    #[RunInSeparateProcess]
    public function testIdValidationWillFailOnInvalidData(): void
    {
        $this->manager = new SessionManager();
        $this->manager->getValidatorChain()
            ->attach('session.validate', [new Id('invalid.value'), 'isValid']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Session validation failed');
        $this->manager->start();
    }

    /** @psalm-return iterable<string, array{0: null|string, 1: bool}> */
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

        // calling writeClose() does not mark the session as closed
        self::assertTrue($manager->sessionExists());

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
