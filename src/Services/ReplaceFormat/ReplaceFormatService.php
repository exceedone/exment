<?php

namespace Exceedone\Exment\Services\ReplaceFormat;

use Exceedone\Exment\Model\Define;
use Illuminate\Contracts\Support\Htmlable;

/**
 * replace format
 */
class ReplaceFormatService
{
    /**
     * Replace value from format. ex. ${value:user_name} to user_name's value
     */
    // @phpstan-ignore-next-line
    public static function replaceTextFromFormat($format, $custom_value = null, $options = [])
    {
        if (is_null($format)) {
            return null;
        }

        $options = array_merge(
            [
                'matchBeforeCallback' => null,
                'matchBeforeCallbackForce' => null,
                'afterCallBack' => null,
                'escapeValue' => false, // escape html value
                'getReplaceValue' => false, // get replace value
                // the format is HTML: a callback(string): string that escapes each value put in it (not
                // the format). A value that is HTML itself (the text of an editor, a link, a Htmlable
                // parameter) is not escaped, the text of an editor is cleaned.
                'escapeValueCallback' => null,
            ],
            $options
        );

        try {
            // check string
            preg_match_all('/'.Define::RULES_REGEX_VALUE_FORMAT.'/', $format, $matches);
            // @phpstan-ignore-next-line
            if (isset($matches)) {
                // loop for matches. because we want to get inner {}, loop $matches[1].
                for ($i = 0; $i < count($matches[1]); $i++) {
                    $str = null;
                    $matchString = null;
                    $callbacked = false;
                    $matchOptions = [];
                    $item = null;

                    try {
                        $match = $matches[1][$i];
                        $matchString = $matches[0][$i];

                        //split slach
                        $length_array = explode("/", $match);
                        $matchOptions = [];
                        if (count($length_array) > 1) {
                            $targetFormat = $length_array[0];
                            // $item is splited slach, key=value string
                            $optionString = implode('/', array_slice($length_array, 1));
                            foreach (explode(',', $optionString) as $item) {
                                $kv = explode('=', $item);
                                if (count($kv) <= 1) {
                                    continue;
                                }
                                $matchOptions[$kv[0]] = str_replace_ex('"', "", $kv[1]);
                            }
                        } else {
                            $targetFormat = $length_array[0];
                        }

                        //$targetFormat = strtolower($targetFormat);
                        // get length
                        $length_array = explode(":", $targetFormat);

                        if (array_key_value_exists('matchBeforeCallback', $options)) {
                            // execute callback
                            $callbackFunc = $options['matchBeforeCallback'];
                            $result = $callbackFunc($length_array, $match, $format, $custom_value, $options);
                            if ($result) {
                                $str = $result;
                                $callbacked = true;
                            }
                        }
                        if (array_key_value_exists('matchBeforeCallbackForce', $options)) {
                            // execute callback
                            $callbackFunc = $options['matchBeforeCallbackForce'];
                            $result = $callbackFunc($length_array, $custom_value, $options, $matchOptions);
                            // if get value, return this function.
                            if (!is_null($result)) {
                                return $result;
                            }
                        }

                        if (!$callbacked) {
                            $item = Items\ItemBase::getItem($custom_value, $length_array, $matchOptions);
                            if (isset($item)) {
                                $str = $item->replace($format, $options);
                            }
                        }
                    } catch (\Exception $e) {
                        $str = '';
                    }

                    $str = static::escapeReplaceValue($str, $callbacked ? null : $item, $options['escapeValueCallback']);

                    if (array_key_value_exists('link', $matchOptions) && isset($item)) {
                        $str = $item->getLink($str);
                    }

                    if ($options['getReplaceValue']) {
                        return $str;
                    }

                    // replace
                    $format = str_replace_ex($matchString, $str, $format);
                }
            }
        } catch (\Exception $e) {
        }

        if ($options['escapeValue'] ?? false) {
            $format = esc_html($format);
        }

        if (array_key_value_exists('afterCallback', $options)) {
            // execute callback
            $callbackFunc = $options['afterCallback'];
            $format = $callbackFunc($format, $custom_value, $options);
        }
        return $format;
    }

    /**
     * Escape a text for the body of an HTML mail. (esc_html() writes "'" as "&apos;", which some mail
     * programs show as it is.)
     */
    public static function escapeForMail(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A value as it is put in the format: as it is, or escaped for a format that is HTML.
     *
     * @param mixed $value
     * @param Items\ItemBase|null $item the item that gave the value (null: a parameter)
     * @param callable|null $escape
     * @return mixed
     */
    protected static function escapeReplaceValue($value, $item, $escape)
    {
        if (is_null($escape)) {
            return $value instanceof Htmlable ? (method_exists($value, '__toString') ? $value->__toString() : $value->toHtml()) : $value;
        }
        if ($value instanceof Htmlable) {
            return $value->toHtml();
        }
        if (is_null($value) || is_array($value) || (is_object($value) && !method_exists($value, '__toString'))) {
            return $value;
        }
        $type = isset($item) ? $item->valueHtmlType() : Items\ItemBase::VALUE_TEXT;
        if ($type === Items\ItemBase::VALUE_HTML) {
            return $value;
        }
        if ($type === Items\ItemBase::VALUE_EDITOR) {
            return html_clean(strval($value));
        }

        return $escape(strval($value));
    }
}
