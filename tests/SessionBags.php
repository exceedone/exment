<?php

namespace Exceedone\Exment\Tests;

use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * The bags of the session (the errors, the messages of admin_info() and its siblings) as objects,
 * for a test that reads the session in the process that saved it.
 *
 * With `session.serialization = json` (Laravel 13's skeleton, exment-boilerplate for 7.4), saving
 * the session turns the ViewErrorBag of "errors" into an array (Store::save(), and back on the next
 * request: Store::loadSession()), and a MessageBag is kept as its array. A test reading
 * session('errors') right after a request gets that array; the next request gets the objects again.
 * With `php` the session keeps the objects and these return them as they are.
 */
class SessionBags
{
    /**
     * session($key) as a ViewErrorBag (null when there is none).
     */
    public static function errors(string $key = 'errors'): ?ViewErrorBag
    {
        $value = session($key);
        if ($value instanceof ViewErrorBag || is_null($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return null;
        }
        // the array of Store::prepareErrorBagForSerialization(): bag name => format and messages
        $bag = new ViewErrorBag();
        foreach ($value as $name => $item) {
            $messages = is_array($item) && array_key_exists('messages', $item) ? (array) $item['messages'] : (array) $item;
            $messageBag = new MessageBag($messages);
            if (is_array($item) && isset($item['format'])) {
                $messageBag->setFormat(strval($item['format']));
            }
            $bag->put(strval($name), $messageBag);
        }
        return $bag;
    }

    /**
     * session($key) as a MessageBag (null when there is none): the messages of admin_error() and
     * its siblings, kept as their array with json.
     */
    public static function messages(string $key): ?MessageBag
    {
        $value = session($key);
        if ($value instanceof MessageBag || is_null($value)) {
            return $value;
        }
        return is_array($value) ? new MessageBag($value) : null;
    }

    /**
     * One message of a bag as text: an HTML message (an Htmlable) is kept by exment-admin-core as
     * ['__html' => ...] when the session is json.
     *
     * @param mixed $message
     */
    public static function text($message): string
    {
        if (is_array($message)) {
            return strval($message['__html'] ?? '');
        }
        return strval($message);
    }

    /**
     * Before the next request of a test that read the session (assertSessionHasErrors() and the
     * like start it again): the errors back to the array the session keeps with json.
     *
     * A test sends no session cookie, so the next request starts the session with a new id and
     * keeps the values of the one in memory; with json, Store::loadSession() then makes the
     * errors a ViewErrorBag again from what it takes for the array, and an error bag that is one
     * already comes out empty. A site reads the session of its cookie, so this is for tests only.
     */
    public static function keepForNextRequest(): void
    {
        if (strval(config('session.serialization', 'php')) !== 'json') {
            return;
        }
        $session = app('session')->driver();
        $errors = $session->get('errors');
        if (!$errors instanceof ViewErrorBag) {
            return;
        }
        $kept = [];
        foreach ($errors->getBags() as $name => $bag) {
            $kept[$name] = ['format' => $bag->getFormat(), 'messages' => $bag->getMessages()];
        }
        $session->put('errors', $kept);
    }
}
