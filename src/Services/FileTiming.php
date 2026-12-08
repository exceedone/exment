<?php

namespace Exceedone\Exment\Services;

/**
 * The time of each step of a file download (FileController::downloadFile), sent in the
 * Server-Timing header of the answer, so the browser's developer tools show which step is
 * slow on a site: the database (fdb), the rights (fauth), making the disk of the storage
 * (fdisk), asking the storage whether the file is there (fexists) and its type (ftype), and
 * sending it or the redirect to it (fsend).
 *
 * Off with config exment.file_server_timing = false.
 */
class FileTiming
{
    /** @var float */
    protected $last;

    /** @var array<int, string> */
    protected $parts = [];

    public function __construct()
    {
        $this->last = microtime(true);
    }

    public function mark(string $name): void
    {
        $now = microtime(true);
        $this->parts[] = $name . ';dur=' . round(($now - $this->last) * 1000, 1);
        $this->last = $now;
    }

    /**
     * @template T of \Symfony\Component\HttpFoundation\Response
     * @param T $response
     * @return T
     */
    public function send($response)
    {
        if (!empty($this->parts) && boolval(config('exment.file_server_timing', true))) {
            $response->headers->set('Server-Timing', implode(', ', $this->parts), false);
        }

        return $response;
    }

    /**
     * The header as it would be sent (for the tests).
     */
    public function header(): string
    {
        return implode(', ', $this->parts);
    }
}
