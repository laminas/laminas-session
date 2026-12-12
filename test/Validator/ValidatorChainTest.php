<?php

declare(strict_types=1);

namespace LaminasTest\Session\Validator;

use Laminas\EventManager\ResponseCollection;
use Laminas\EventManager\Test\EventListenerIntrospectionTrait;
use Laminas\Session\Storage\ArrayStorage;
use Laminas\Session\Validator\RemoteAddr;
use Laminas\Session\Validator\ValidatorInterface;
use Laminas\Session\ValidatorChain;
use LaminasTest\Session\TestAsset\TestFailingValidator;
use PHPUnit\Framework\TestCase;

use function assert;
use function property_exists;

final class ValidatorChainTest extends TestCase
{
    use EventListenerIntrospectionTrait;

    private ValidatorChain $validatorChain;

    protected function setUp(): void
    {
        $storage              = new ArrayStorage();
        $this->validatorChain = new ValidatorChain($storage);
    }

    public function testGetStorage(): void
    {
        self::assertInstanceOf(ArrayStorage::class, $this->validatorChain->getStorage());
    }

    public function testAttachValidator(): void
    {
        $validator = new TestFailingValidator();

        $this->validatorChain->attach('test', [$validator, 'isValid']);

        $validatorMetadata = $this->validatorChain->getStorage()->getMetadata('_VALID');
        self::assertIsArray($validatorMetadata);
        self::assertArrayHasKey($validator->getName(), $validatorMetadata);
        self::assertSame($validatorMetadata[$validator->getName()], $validator->getData());
    }

    public function testExistingValidatorsAreAttached(): void
    {
        $validator = $this->createValidatorSpy();
        $storage   = new ArrayStorage();
        $storage->setMetadata('_VALID', [$validator::class => $validator->getData()]);

        $this->validatorChain = new ValidatorChain($storage);

        $this->validatorChain->trigger('session.validate');
        assert(property_exists($validator, 'isValidCallCount'));
        self::assertSame(1, $validator::$isValidCallCount);
    }

    /**
     * The data stored with a resumed session is authoritative; a listener attached
     * before the storage was populated must not validate against its own data.
     */
    public function testStoredValidatorDataReplacesListenerAttachedBeforeStorageWasPopulated(): void
    {
        /** @var null|string $previous */
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '1.1.1.1';

            $this->validatorChain->attach('session.validate', [new RemoteAddr('1.1.1.1'), 'isValid']);
            $this->validatorChain->getStorage()->setMetadata('_VALID', [RemoteAddr::class => '2.2.2.2'], true);

            $responses = $this->triggerValidation($this->validatorChain);

            self::assertTrue($responses->stopped(), 'Validation did not fail on the stored validator data');
            self::assertCount(1, $this->getArrayOfListenersForEvent('session.validate', $this->validatorChain));
            self::assertSame(
                [RemoteAddr::class => '2.2.2.2'],
                $this->validatorChain->getStorage()->getMetadata('_VALID')
            );
        } finally {
            $this->restoreRemoteAddress($previous);
        }
    }

    /**
     * A validator present in storage must be attached even when no listener was
     * registered on the chain before the session was started.
     */
    public function testStoredValidatorIsAttachedWhenNoListenerWasAttachedBeforeStorageWasPopulated(): void
    {
        $this->validatorChain->getStorage()->setMetadata(
            '_VALID',
            [TestFailingValidator::class => false],
            true
        );

        $responses = $this->triggerValidation($this->validatorChain);

        self::assertTrue($responses->stopped());
        self::assertCount(1, $this->getArrayOfListenersForEvent('session.validate', $this->validatorChain));
        self::assertSame(
            [TestFailingValidator::class => false],
            $this->validatorChain->getStorage()->getMetadata('_VALID')
        );
    }

    /** Repeated triggers must not duplicate listeners hydrated in the constructor. */
    public function testConstructorHydrationIsNotDuplicatedOnRepeatedTriggers(): void
    {
        $validator = $this->createValidatorSpy();
        $storage   = new ArrayStorage();
        $storage->setMetadata('_VALID', [$validator::class => false]);

        $chain = new ValidatorChain($storage);

        for ($trigger = 0; $trigger < 2; $trigger++) {
            $this->triggerValidation($chain);
            self::assertCount(1, $this->getArrayOfListenersForEvent('session.validate', $chain));
            self::assertSame([$validator::class => false], $storage->getMetadata('_VALID'));
        }
    }

    /** Reconciliation must re-attach a validator at the priority it originally had. */
    public function testHydrationPreservesListenerPriority(): void
    {
        /** @var null|string $previous */
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            $_SERVER['REMOTE_ADDR'] = '1.1.1.1';

            $this->validatorChain->attach('session.validate', [new RemoteAddr('1.1.1.1'), 'isValid'], 5);
            $this->validatorChain->getStorage()->setMetadata('_VALID', [RemoteAddr::class => '2.2.2.2'], true);

            $this->triggerValidation($this->validatorChain);

            $listeners = $this->getArrayOfListenersForEvent('session.validate', $this->validatorChain);
            self::assertCount(1, $listeners);
            $this->assertListenerAtPriority($listeners[0], 5, 'session.validate', $this->validatorChain);
        } finally {
            $this->restoreRemoteAddress($previous);
        }
    }

    private function triggerValidation(ValidatorChain $chain): ResponseCollection
    {
        return $chain->triggerUntil(
            static fn (mixed $response): bool => false === $response,
            'session.validate'
        );
    }

    private function restoreRemoteAddress(?string $previous): void
    {
        if ($previous === null) {
            unset($_SERVER['REMOTE_ADDR']);
            return;
        }

        $_SERVER['REMOTE_ADDR'] = $previous;
    }

    private function createValidatorSpy(): ValidatorInterface
    {
        return new class implements ValidatorInterface {
            /** @var int */
            public static $isValidCallCount = 0;

            public function isValid(): bool
            {
                self::$isValidCallCount++;
                return $this->getData();
            }

            public function getData(): bool
            {
                return false;
            }

            public function getName(): string
            {
                return self::class;
            }
        };
    }
}
