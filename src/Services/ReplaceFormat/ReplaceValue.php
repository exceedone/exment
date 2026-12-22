<?php

namespace Exceedone\Exment\Services\ReplaceFormat;

use Illuminate\Contracts\Support\Htmlable;

/**
 * A value of a parameter of a template with two forms: as text (a subject, a text mail, a message of
 * a chat), and as HTML (the body of an HTML mail).
 */
class ReplaceValue implements Htmlable
{
    /**
     * @var string
     */
    protected $text;

    /**
     * @var string
     */
    protected $html;

    /**
     * @param string $text
     * @param string $html every value in it is escaped already
     */
    public function __construct(string $text, string $html)
    {
        $this->text = $text;
        $this->html = $html;
    }

    public function toHtml(): string
    {
        return $this->html;
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
