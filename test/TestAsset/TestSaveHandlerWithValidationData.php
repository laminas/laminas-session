<?php

declare(strict_types=1);

namespace LaminasTest\Session\TestAsset;

use Laminas\Session\SaveHandler\SaveHandlerInterface as SaveHandler;
use Laminas\Session\Validator\EnvironmentInterface;
use ReturnTypeWillChange;

use function assert;
use function is_string;
use function serialize;
use function session_create_id;

/**
 * Save handler emulating a session that was written by another client.
 *
 * By default the "__Laminas" metadata holds the initial Environment of the
 * original client, which is the authoritative source for session validation;
 * alternate (e.g. legacy) metadata can be supplied verbatim instead.
 *
 * @see ReturnTypeWillChange
 *
 * @psalm-suppress ImplementedParamTypeMismatch
 * @psalm-suppress ImplementedReturnTypeMismatch
 * @psalm-suppress ParamNameMismatch
 */
final class TestSaveHandlerWithValidationData implements SaveHandler
{
    public bool $readCalled = false;

    /**
     * @param array<string, mixed>|null $metadata Metadata written under "__Laminas";
     *                                           defaults to the "environment" metadata
     */
    public function __construct(
        private EnvironmentInterface $initialEnvironment,
        private ?array $metadata = null
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function close(): bool
    {
        return true;
    }

    /**
     * @param int|string $id
     * @return string
     */
    #[ReturnTypeWillChange]
    public function read($id)
    {
        $this->readCalled = true;

        $metadata = $this->metadata ?? ['environment' => serialize($this->initialEnvironment)];

        return '__Laminas|' . serialize($metadata)
            . 'victim_data|' . serialize('victim-secret');
    }

    /**
     * @param int|string $id
     * @param array $data
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function write($id, $data)
    {
        return true;
    }

    /**
     * @param int|string $id
     */
    public function destroy($id): bool
    {
        return true;
    }

    /**
     * @param int $maxlifetime
     * @return bool
     * @psalm-suppress PossiblyUnusedMethod
     */
    #[ReturnTypeWillChange]
    public function gc($maxlifetime)
    {
        return true;
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps
    public function create_sid(): string
    {
        $id = session_create_id();
        assert(is_string($id));

        return $id;
    }

    public function validateId(string $id): bool
    {
        return true;
    }
}
