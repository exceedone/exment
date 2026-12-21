<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * The placeholders of one AI conversation and the values they stand for (SensitiveDataMasker::maskText() and
 * restoreText()). Core has the detector only: where the map is kept (and how it is protected) is up to the
 * feature that restores the answers of an AI, which implements this interface.
 */
interface PlaceholderVault
{
    /**
     * The placeholder of a value, such as [EMAIL_1]. The same value of the same type always gets the same one.
     */
    public function placeholderFor(string $type, string $value): string;

    /**
     * The value of a placeholder written as given by placeholderFor() ("[EMAIL_1]"), or null when it is not known.
     */
    public function valueOf(string $placeholder): ?string;

    /**
     * The values masked so far, to be masked again wherever they come back.
     *
     * @return array<int, array{0: string, 1: string}> type, value; longest value first
     */
    public function known(): array;

    public function isEmpty(): bool;
}
