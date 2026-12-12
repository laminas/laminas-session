<?php

namespace Laminas\Session;

use Laminas\EventManager\EventInterface;
use Laminas\EventManager\EventManager;
use Laminas\EventManager\ResponseCollection;
use Laminas\Session\Storage\StorageInterface;
use Laminas\Session\Validator\ValidatorInterface;

use function array_shift;
use function array_unshift;
use function is_array;
use function is_string;

/**
 * @deprecated This class will be removed without replacement in version 3.0.
 *
 * @see https://docs.laminas.dev/laminas-session/v2/migration/preparing-for-v3/
 *
 * The validator list will be built in the {@see SessionManager} itself, based of the provided configuration.
 */
class ValidatorChain extends EventManager
{
    /** @var array<string, list<array{listener: callable, priority: int, data: mixed}>> */
    private array $attachedValidators = [];

    public function __construct(protected StorageInterface $storage)
    {
        parent::__construct();
        $validators = $storage->getMetadata('_VALID');
        if ($validators) {
            foreach ($validators as $validator => $data) {
                $this->attachValidator('session.validate', [$this->createValidator($validator, $data), 'isValid'], 1);
            }
        }
    }

    /**
     * Attach a listener to the session validator chain.
     *
     * @param string   $eventName
     * @param int      $priority
     * @return callable
     */
    public function attach($eventName, callable $listener, $priority = 1)
    {
        return $this->attachValidator($eventName, $listener, $priority);
    }

    /**
     * Retrieve session storage object
     *
     * @return StorageInterface
     */
    public function getStorage()
    {
        return $this->storage;
    }

    /**
     * Trigger listeners
     *
     * Reconcile the validator listeners with the metadata in storage before
     * validating; a resumed session may have populated the storage after this
     * chain was created.
     *
     * @return ResponseCollection
     * @psalm-suppress MethodSignatureMismatch
     */
    protected function triggerListeners(EventInterface $event, ?callable $callback = null)
    {
        if ($event->getName() === 'session.validate') {
            $this->hydrateValidatorsFromStorage();
        }

        return parent::triggerListeners($event, $callback);
    }

    /**
     * Reconcile attached validator listeners with the authoritative _VALID metadata.
     *
     * Storage is the source of truth for validator data. Listeners attached before
     * the session was started capture data from the current request, so any listener
     * whose recorded data differs from the stored data is replaced with a validator
     * created from the stored data. parent::attach() is used deliberately: attaching
     * through attachValidator() would write the new validator's data back into the
     * metadata, which we do not want.
     *
     * @psalm-suppress MixedAssignment
     */
    private function hydrateValidatorsFromStorage(): void
    {
        $validators = $this->storage->getMetadata('_VALID');
        if (! is_array($validators)) {
            return;
        }

        foreach ($validators as $validator => $data) {
            if (! is_string($validator)) {
                continue;
            }

            $attached = $this->attachedValidators[$validator] ?? [];
            if ($this->attachedValidatorsMatchData($attached, $data)) {
                continue;
            }

            $priority = 1;
            foreach ($attached as $entry) {
                $priority = $entry['priority'];
                break;
            }

            foreach ($attached as $entry) {
                parent::detach($entry['listener'], 'session.validate');
            }

            $listener = parent::attach(
                'session.validate',
                [$this->createValidator($validator, $data), 'isValid'],
                $priority
            );

            $this->attachedValidators[$validator] = [
                ['listener' => $listener, 'priority' => $priority, 'data' => $data],
            ];
        }
    }

    /**
     * @param list<array{listener: callable, priority: int, data: mixed}> $attached
     */
    private function attachedValidatorsMatchData(array $attached, mixed $data): bool
    {
        if ($attached === []) {
            return false;
        }

        foreach ($attached as $entry) {
            if ($entry['data'] !== $data) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-suppress MoreSpecificReturnType
     * @psalm-suppress LessSpecificReturnStatement
     */
    private function createValidator(mixed $validator, mixed $data): ValidatorInterface
    {
        return new $validator($data);
    }

    /**
     * Internal implementation for attaching a listener to the
     * session validator chain.
     *
     * @param string   $event
     * @param callable $callback
     * @param int      $priority
     * @return callable
     */
    private function attachValidator($event, $callback, $priority)
    {
        $context = null;
        if ($callback instanceof ValidatorInterface) {
            $context = $callback;
        } elseif (is_array($callback)) {
            $test = array_shift($callback);
            if ($test instanceof ValidatorInterface) {
                $context = $test;
            }
            array_unshift($callback, $test);
        }

        if ($context instanceof ValidatorInterface) {
            $data = $context->getData();
            $name = $context->getName();
            $this->getStorage()->setMetadata('_VALID', [$name => $data]);

            $listener = parent::attach($event, $callback, $priority);
            if ($event === 'session.validate') {
                $this->attachedValidators[$name][] = [
                    'listener' => $listener,
                    'priority' => $priority,
                    'data'     => $data,
                ];
            }
            return $listener;
        }

        return parent::attach($event, $callback, $priority);
    }
}
