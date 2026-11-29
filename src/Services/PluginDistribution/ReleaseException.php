<?php

namespace Exceedone\Exment\Services\PluginDistribution;

/**
 * A release of a plugin that cannot be trusted or used here (ReleaseVerifier).
 * The reason: format, field, value, key, signature, zip, config, version.
 */
class ReleaseException extends \RuntimeException
{
    protected string $reason;

    protected string $detail;

    public function __construct(string $reason, string $detail = '')
    {
        $this->reason = $reason;
        $this->detail = $detail;
        parent::__construct(strval(exmtrans('plugin_distribution.error_' . $reason, ['detail' => $detail])));
    }

    /**
     * The reason code (not translated): the same in every language.
     */
    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * The detail put in the message (a version, a uuid...), not translated.
     */
    public function detail(): string
    {
        return $this->detail;
    }
}
