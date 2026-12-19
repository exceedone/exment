<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;

/**
 * One model save in a dual-write state: the storage metadata validated under the shared lock
 * (state and generation cannot change until the transaction ends) and whether the projection
 * ran for the save's INSERT/UPDATE.
 */
final class DualWriteContext
{
    /** @var TableStorage */
    private $storage;
    /** @var CustomTable */
    private $table;
    /** @var bool */
    private $projected = false;
    /** @var array<string, string> column_name => reason of the cells the projection could not type */
    private $reasons = [];
    /** @var string|null the `value` the statement wrote, without the JSON copy (shadow-free writes only) */
    private $storedValue;
    /** @var bool whether the statement wrote `value` without the JSON copy */
    private $wroteShadowFree = false;
    /** @var array{0: string|null}|null the `value` stored before the save (as it was checked), when it was known */
    private $storedBefore = null;

    public function __construct(TableStorage $storage, CustomTable $table)
    {
        $this->storage = $storage;
        $this->table = $table;
    }

    public function storage(): TableStorage
    {
        return $this->storage;
    }

    public function table(): CustomTable
    {
        return $this->table;
    }

    /** The save writes no JSON copy of the single-valued columns (CLEANED, TableStorage::writesWithoutShadow). */
    public function shadowFree(): bool
    {
        return $this->storage->writesWithoutShadow();
    }

    /** The statement wrote `value` without the JSON copy: $stored is the text it wrote. */
    public function recordStoredValue(?string $stored): void
    {
        $this->wroteShadowFree = true;
        $this->storedValue = $stored;
    }

    /** The `value` stored before the save, as the save checked it (the row as loaded). */
    public function rememberStoredBefore(?string $stored): void
    {
        $this->storedBefore = [$stored];
    }

    /**
     * The `value` stored now, as far as this save knows: what its statement wrote, else what was stored before it (a
     * save that did not write `value`); null when neither is known.
     *
     * @return array{0: string|null}|null
     */
    public function storedNow(): ?array
    {
        if ($this->wroteShadowFree) {
            return [$this->storedValue];
        }
        return $this->storedBefore;
    }

    public function wroteShadowFree(): bool
    {
        return $this->wroteShadowFree;
    }

    public function storedValue(): ?string
    {
        return $this->storedValue;
    }

    public function markProjected(): void
    {
        $this->projected = true;
    }

    public function wasProjected(): bool
    {
        return $this->projected;
    }

    /** @param array<string, string> $reasons column_name => reason (Projection::reasons) */
    public function recordReasons(array $reasons): void
    {
        $this->reasons = $reasons;
    }

    /** @return array<string, string> */
    public function reasons(): array
    {
        return $this->reasons;
    }
}
