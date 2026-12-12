<?php

declare(strict_types=1);

namespace LaminasTest\Session\TestAsset;

use Laminas\Session\SaveHandler\SaveHandlerInterface as SaveHandler;
use ReturnTypeWillChange;

use function serialize;

/**
 * Save handler emulating a session that was written by another client.
 *
 * @see ReturnTypeWillChange
 *
 * @psalm-suppress ImplementedParamTypeMismatch
 * @psalm-suppress ImplementedReturnTypeMismatch
 * @psalm-suppress ParamNameMismatch
 */
final class TestSaveHandlerWithValidationData implements SaveHandler
{
    /** @param array<string, string> $validators */
    public function __construct(private array $validators)
    {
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
        return '__Laminas|' . serialize(['_VALID' => $this->validators])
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
     */
    #[ReturnTypeWillChange]
    public function gc($maxlifetime)
    {
        return true;
    }
}
