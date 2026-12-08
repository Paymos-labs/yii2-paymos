<?php

declare(strict_types=1);

namespace Paymos\Yii2\Storage;

use Paymos\Yii2\Contracts\LockInterface;

/**
 * In-memory lock implementation for deterministic unit tests and single-process CLI tools.
 */
final class ArrayLock implements LockInterface
{
    /** @var array<string, bool> */
    private array $locks = [];

    public function acquire(string $name, int $timeoutSeconds = 0): bool
    {
        if ($name === '' || !empty($this->locks[$name])) {
            return false;
        }

        $this->locks[$name] = true;

        return true;
    }

    public function release(string $name): bool
    {
        if (!isset($this->locks[$name])) {
            return false;
        }

        unset($this->locks[$name]);

        return true;
    }

    public function isHeld(string $name): bool
    {
        return !empty($this->locks[$name]);
    }
}
