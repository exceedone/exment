<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * Restores an answer of an AI that comes in parts (SensitiveDataMasker::restoringStream()). What push() and finish()
 * give, put together, is what SensitiveDataMasker::restoreText() gives for the whole answer, wherever the parts end:
 * in the middle of a URL, of a link or of a placeholder.
 *
 * restoreText() never looks over a line break, so a whole line is restored once it has ended. Within the line, the
 * text is given up to the last space that is outside of brackets, parentheses, angle brackets and quoted attribute
 * values: no link and no placeholder goes over such a space. A line that starts with "[" may be a reference
 * definition ("[ref]: url"), so it is given only once it has ended. The rest is held back.
 *
 * A reference definition whose target is a whole URL ("[ref]: [URL_1]") is put back unless an image anywhere in the
 * answer refers to it: from such a line on, the answer is given at finish().
 */
class RestoringStream
{
    /** @var callable(string): string */
    protected $restore;

    /** The line not given yet in full, from its start. */
    protected string $line = '';

    /** How many bytes of $line have been given, and what they gave once restored. */
    protected int $given = 0;

    protected string $givenRestored = '';

    /** @var (callable(string): bool)|null */
    protected $holds;

    /** The lines given (before the one held), and how long they are once restored. */
    protected string $done = '';

    protected int $doneRestored = 0;

    /** From a line on, everything is given at finish(). */
    protected bool $held = false;

    /**
     * @param callable(string): string $restore restoreText() with its vault
     * @param (callable(string): bool)|null $holds whether what a line gives depends on the whole answer (from that
     *   line on, nothing is given before finish())
     */
    public function __construct(callable $restore, ?callable $holds = null)
    {
        $this->restore = $restore;
        $this->holds = $holds;
    }

    /**
     * Add the next part of the answer; returns the restored text that can be shown now (may be '').
     */
    public function push(string $part): string
    {
        $this->line .= $part;
        $out = '';
        if ($this->held) {
            return $out;
        }
        while (($break = strpos($this->line, "\n", $this->given)) !== false) {
            if ($this->given === 0 && $this->holds && ($this->holds)(substr($this->line, 0, $break))) {
                $this->held = true;

                return $out;
            }
            $given = $this->giveUpTo($break + 1);
            $out .= $given;
            $this->done .= substr($this->line, 0, $break + 1);
            $this->doneRestored += strlen($this->givenRestored);
            $this->line = (string) substr($this->line, $break + 1);
            $this->given = 0;
            $this->givenRestored = '';
        }
        $cut = $this->cut($this->line);
        if ($cut > $this->given) {
            $out .= $this->giveUpTo($cut);
        }

        return $out;
    }

    /**
     * The end of the answer: returns the rest, restored.
     */
    public function finish(): string
    {
        if ($this->held || ($this->given === 0 && $this->holds && ($this->holds)($this->line))) {
            // the lines given are restored the same in the whole answer: what was given is its start
            $out = (string) substr(($this->restore)($this->done . $this->line), $this->doneRestored);
        } else {
            $out = $this->giveUpTo(strlen($this->line));
        }
        $this->held = false;
        $this->done = '';
        $this->doneRestored = 0;
        $this->line = '';
        $this->given = 0;
        $this->givenRestored = '';

        return $out;
    }

    /**
     * Restore the line up to $length bytes, and return what was not given yet.
     */
    protected function giveUpTo(int $length): string
    {
        $restored = ($this->restore)(substr($this->line, 0, $length));
        // the part given before is restored the same (cut()), so what was given is the start of $restored
        $out = (string) substr($restored, strlen($this->givenRestored));
        $this->given = $length;
        $this->givenRestored = $restored;

        return $out;
    }

    /**
     * How many bytes of $line (no line break in it) can be restored without what comes after: up to the end of the
     * last space that is outside of brackets, parentheses, angle brackets and quoted attribute values; 0 when there is
     * none. A closing bracket ends only the bracket it pairs with; inside "<...>" and a quoted value only their end
     * counts. What is not closed holds the rest of the line back (it is given at the end of the line).
     */
    protected function cut(string $line): int
    {
        // may be a reference definition: "[ref]: url" holds a space that a link goes over
        if (preg_match('/^\h{0,3}[\[［【]/u', $line) === 1) {
            return 0;
        }
        if (@preg_match_all('/=["\']|[\[［【(<>)\]］】"\']|\s/u', $line, $tokens, PREG_OFFSET_CAPTURE) === false) {
            return 0;
        }
        $pairs = [']' => '[', '］' => '［', '】' => '【', ')' => '('];
        $cut = 0;
        $open = [];
        // the ends waited for, innermost last: '>' of "<...>", a quote of a quoted value (also inside "<...>")
        $until = [];
        foreach ($tokens[0] as [$token, $offset]) {
            $waited = end($until);
            if ($waited !== false && $token === $waited) {
                array_pop($until);
            } elseif ($token === '="' || $token === "='") {
                if ($waited === false || $waited === '>') {
                    $until[] = $token[1];
                }
            } elseif ($waited !== false) {
                continue;
            } elseif ($token === '<') {
                $until[] = '>';
            } elseif (in_array($token, ['[', '［', '【', '('], true)) {
                $open[] = $token;
            } elseif (isset($pairs[$token])) {
                if (end($open) === $pairs[$token]) {
                    array_pop($open);
                }
            } elseif ($open === [] && trim($token) === '' && $token !== '') {
                $cut = $offset + strlen($token);
            }
        }

        return $cut;
    }
}
