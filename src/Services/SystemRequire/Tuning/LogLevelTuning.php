<?php

namespace Exceedone\Exment\Services\SystemRequire\Tuning;

use Exceedone\Exment\Enums\SystemRequireResult;

/**
 * The level of the application log (LOG_LEVEL of .env, config logging.channels.*.level).
 *
 * Laravel's default is "debug": every message of Laravel, Exment and the plugins down to debug is
 * written to the file on each request. On a site in use, "warning" keeps what is needed to find
 * a problem and writes much less. A site of SaaS (ex1task, 2026-12) had LOG_LEVEL=debug.
 * Not the logs of Exment for investigation (DebugLogTuning): those are other settings.
 */
class LogLevelTuning extends TuningBase
{
    /** The levels that write more than a site in use needs. */
    public const NOISY_LEVELS = ['debug', 'info'];

    /** @var array<string, string>|null channel => level (a test sets them) */
    public $levels;

    protected function key(): string
    {
        return 'log_level';
    }

    /**
     * The levels of the channels the application writes to: the default channel, and the
     * channels of a "stack". Laravel's default of a channel without a level is debug.
     *
     * @return array<string, string>
     */
    public function levels(): array
    {
        if (isset($this->levels)) {
            return $this->levels;
        }
        $levels = [];
        $default = strval(config('logging.default', 'stack'));
        $channels = [$default];
        if (config("logging.channels.{$default}.driver") === 'stack') {
            $channels = (array) config("logging.channels.{$default}.channels", []);
        }
        foreach ($channels as $channel) {
            $channel = strval($channel);
            if (!is_array(config("logging.channels.{$channel}"))) {
                continue;
            }
            $levels[$channel] = strtolower(strval(config("logging.channels.{$channel}.level", 'debug')));
        }
        return $levels;
    }

    /**
     * The channels that write debug or info.
     *
     * @return array<string, string>
     */
    public function noisy(): array
    {
        return array_filter($this->levels(), function ($level) {
            return in_array($level, static::NOISY_LEVELS, true);
        });
    }

    public function checkResult(): string
    {
        return count($this->noisy()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    public function getResultText(): ?string
    {
        $levels = $this->levels();
        if (count($levels) == 0) {
            return parent::getResultText();
        }
        return collect($levels)->map(function ($level, $channel) {
            return "{$channel}: {$level}";
        })->implode(' / ');
    }

    protected function getMessageWarning(): ?string
    {
        $levels = collect($this->noisy())->map(function ($level, $channel) {
            return "{$channel}: {$level}";
        })->implode(' / ');
        return exmtrans('tuning.item.log_level.warning', ['levels' => $levels]);
    }

    public function getFixText(): ?string
    {
        return implode("\n", [
            '# .env',
            'LOG_LEVEL=warning',
            '# ' . exmtrans('tuning.fix_comment.config_cached'),
            'php artisan config:cache',
        ]);
    }
}
