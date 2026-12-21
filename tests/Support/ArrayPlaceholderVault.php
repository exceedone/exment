<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Services\Ai\PlaceholderVault;

/**
 * A PlaceholderVault in memory, for the tests of SensitiveDataMasker (core keeps no vault of its own).
 */
class ArrayPlaceholderVault implements PlaceholderVault
{
    /** @var array<string, string> placeholder => value */
    protected array $values = [];

    /** @var array<string, string> type and value => placeholder */
    protected array $placeholders = [];

    /** @var array<string, int> */
    protected array $counters = [];

    public function placeholderFor(string $type, string $value): string
    {
        $key = $type . "\0" . $value;
        if (isset($this->placeholders[$key])) {
            return $this->placeholders[$key];
        }
        $this->counters[$type] = ($this->counters[$type] ?? 0) + 1;
        $placeholder = '[' . $type . '_' . $this->counters[$type] . ']';
        $this->placeholders[$key] = $placeholder;
        $this->values[$placeholder] = $value;

        return $placeholder;
    }

    public function valueOf(string $placeholder): ?string
    {
        return $this->values[$placeholder] ?? null;
    }

    public function known(): array
    {
        $known = [];
        foreach (array_keys($this->placeholders) as $key) {
            [$type, $value] = explode("\0", (string) $key, 2);
            if (strlen($value) >= 4) {
                $known[] = [$type, $value];
            }
        }
        usort($known, static fn ($a, $b) => strlen($b[1]) <=> strlen($a[1]));

        return $known;
    }

    public function isEmpty(): bool
    {
        return $this->values === [];
    }
}
