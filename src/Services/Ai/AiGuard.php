<?php

namespace Exceedone\Exment\Services\Ai;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;

/**
 * The guard of BYO AI (ISS03067, stage 2): what the administrators decide for the whole site about
 * the data given to an AI. Kept in one system setting (ai_guard, json).
 *
 * The stop: a system administrator stops all of BYO AI at once (stopAll()), or one AI worker
 * (stop()). While stopped, no new work is made, the works waiting or running are given back to a
 * person (reason "stopped"), and the tools of MCP answer that the AI is stopped: all of them for
 * the site, the tools of the work of the AI worker for one. What people do (undo, stop a work) is
 * not stopped. Stopping is not turning the feature off: the pages stay, with who stopped, when and
 * why, until someone resumes. Each stop and resume is in the operation log (the request to the page).
 *
 * The AI allowed: the apps a person may connect through MCP (the name an app gives of itself, so
 * only a label: a key is the strong limit), and what to do with an app not in the list (refuse it,
 * or let it work and flag it); the providers and the models the server may call. Off by default:
 * every app and every model of the settings, as before.
 */
class AiGuard
{
    /** The system setting. */
    public const SETTING = 'ai_guard';

    /** The reason of the works given back by a stop. */
    public const STOPPED = 'stopped';

    /** The longest reason of a stop. */
    public const REASON_LENGTH = 200;

    /** The answer of MCP while the site is stopped (English, as the other answers of MCP). */
    public const SITE_STOPPED_MESSAGE = 'An administrator stopped the use of AI on this site. Nothing is given to an AI until it is resumed.';

    /** The answer of MCP for the work of an AI worker that is stopped. */
    public const AGENT_STOPPED_MESSAGE = 'An administrator stopped this AI worker. Its work cannot be done until it is resumed.';

    /** What to do with an app not in the list. */
    public const UNKNOWN_REFUSE = 'refuse';
    public const UNKNOWN_FLAG = 'flag';
    public const UNKNOWNS = [self::UNKNOWN_REFUSE, self::UNKNOWN_FLAG];

    /** The most names of apps. */
    public const MAX_CLIENTS = 50;

    /** The reason of a work given back: a daily limit of the data given to AI is reached (kept for the works of before). */
    public const DAILY_LIMIT = 'daily_limit';

    /** The reasons of a work given back, by the daily limit reached: of the site, of the AI worker, of the person. */
    public const DAILY_LIMIT_SITE = 'daily_limit_site';
    public const DAILY_LIMIT_AGENT = 'daily_limit_agent';
    public const DAILY_LIMIT_USER = 'daily_limit_user';

    /** The reason of each daily limit (by the name of the limit). */
    public const DAILY_LIMIT_REASONS = ['site_bytes' => self::DAILY_LIMIT_SITE, 'agent_rows' => self::DAILY_LIMIT_AGENT, 'user_rows' => self::DAILY_LIMIT_USER];

    /** The answers of MCP when a daily limit is reached (English, as the other answers of MCP). */
    public const DAILY_LIMIT_MESSAGES = [
        'site_bytes' => 'The daily limit of the data given to AI on this site is reached. It is counted again from 0:00.',
        'agent_rows' => 'The daily limit of the rows given to AI for this AI worker is reached. It is counted again from 0:00.',
        'user_rows' => 'Your daily limit of the rows given to AI is reached. It is counted again from 0:00.',
    ];

    /** The tools of MCP that give the values of rows: the daily limits stop them (the others go on, and are counted). */
    public const DATA_TOOLS = ['get_data', 'search_data', 'list_choices', 'get_ai_task', 'read_ai_task_attachments'];

    /** The reasons of a work of the server given back. */
    public const PROVIDER_NOT_ALLOWED = 'provider_not_allowed';
    public const MODEL_NOT_ALLOWED = 'model_not_allowed';
    /** The model of the AI workers does not call tools (or none is chosen): not run on the server (ISS03119). */
    public const MODEL_NO_TOOLS = 'model_no_tools';

    /**
     * The settings (read once a request; a job of the queue reads them again).
     *
     * @return array{stopped: array{at: string, by: int, reason: string}|null, clients: array{enabled: bool, names: array<int, string>, unknown: string}, server: array{enabled: bool, providers: array<int, string>, models: array<int, string>}, limits: array{site_bytes: int, agent_rows: int, user_rows: int}}
     */
    public static function settings(): array
    {
        return System::requestSession('ai_guard_settings', fn () => static::read());
    }

    public static function reset(): void
    {
        System::clearRequestSession('ai_guard_settings');
    }

    /**
     * @return array{stopped: array{at: string, by: int, reason: string}|null, clients: array{enabled: bool, names: array<int, string>, unknown: string}, server: array{enabled: bool, providers: array<int, string>, models: array<int, string>}, limits: array{site_bytes: int, agent_rows: int, user_rows: int}}
     */
    protected static function read(): array
    {
        $saved = static::saved();
        $stopped = $saved['stopped'] ?? null;
        $clients = is_array($saved['clients'] ?? null) ? $saved['clients'] : [];
        $server = is_array($saved['server'] ?? null) ? $saved['server'] : [];
        $limits = is_array($saved['limits'] ?? null) ? $saved['limits'] : [];
        $unknown = strval($clients['unknown'] ?? static::UNKNOWN_REFUSE);
        return [
            'stopped' => is_array($stopped) && isset($stopped['at'])
                ? ['at' => strval($stopped['at']), 'by' => intval($stopped['by'] ?? 0), 'reason' => strval($stopped['reason'] ?? '')]
                : null,
            'clients' => [
                'enabled' => boolval($clients['enabled'] ?? false),
                'names' => static::namesOf($clients['names'] ?? []),
                'unknown' => in_array($unknown, static::UNKNOWNS, true) ? $unknown : static::UNKNOWN_REFUSE,
            ],
            'server' => [
                'enabled' => boolval($server['enabled'] ?? false),
                'providers' => static::namesOf($server['providers'] ?? []),
                'models' => static::namesOf($server['models'] ?? []),
            ],
            'limits' => [
                'site_bytes' => max(0, intval($limits['site_bytes'] ?? 0)),
                'agent_rows' => max(0, intval($limits['agent_rows'] ?? 0)),
                'user_rows' => max(0, intval($limits['user_rows'] ?? 0)),
            ],
        ];
    }

    /**
     * Names: one a line (a text) or a list; trimmed, without control characters, each once.
     *
     * @param mixed $names
     * @return array<int, string>
     */
    public static function namesOf($names): array
    {
        $list = is_array($names) ? $names : preg_split('/\r\n|\r|\n/', strval($names));
        $out = [];
        foreach ((array)$list as $name) {
            $name = trim(strval(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strval($name))));
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = mb_substr($name, 0, 100);
            }
        }
        return array_slice($out, 0, static::MAX_CLIENTS);
    }

    /**
     * Save the AI allowed (the page "BYO AI: guard").
     *
     * @param array<int, string> $clientNames
     * @param array<int, string> $providers
     * @param array<int, string> $models
     */
    public static function saveAllowed(bool $clientsOn, array $clientNames, string $unknown, bool $serverOn, array $providers, array $models): void
    {
        static::put('clients', [
            'enabled' => $clientsOn,
            'names' => static::namesOf($clientNames),
            'unknown' => in_array($unknown, static::UNKNOWNS, true) ? $unknown : static::UNKNOWN_REFUSE,
        ]);
        static::put('server', [
            'enabled' => $serverOn,
            'providers' => static::namesOf($providers),
            'models' => static::namesOf($models),
        ]);
    }

    // ---------------------------------------------------------------- the daily limits

    /**
     * Save the daily limits (0: none).
     */
    public static function saveLimits(int $siteBytes, int $agentRows, int $userRows): void
    {
        static::put('limits', ['site_bytes' => max(0, $siteBytes), 'agent_rows' => max(0, $agentRows), 'user_rows' => max(0, $userRows)]);
    }

    /**
     * Which daily limit is reached (site_bytes, agent_rows, user_rows), or null: of the site, of
     * an AI worker (its id, or none), of a person (a base user id, or none). Checked before a call:
     * a call may go past a limit by what it gives. When the counts cannot be read, as reached.
     */
    public static function limitReached(?int $agentId, ?int $userId): ?string
    {
        $limits = static::settings()['limits'];
        if ($limits['site_bytes'] + $limits['agent_rows'] + $limits['user_rows'] === 0) {
            return null;
        }
        try {
            if ($limits['site_bytes'] > 0 && AiSent::totalOf()['bytes_sent'] >= $limits['site_bytes']) {
                return 'site_bytes';
            }
            if ($limits['agent_rows'] > 0 && isset($agentId) && $agentId > 0 && AiSent::totalOf(null, $agentId)['rows_sent'] >= $limits['agent_rows']) {
                return 'agent_rows';
            }
            if ($limits['user_rows'] > 0 && isset($userId) && $userId > 0 && AiSent::totalOf(null, null, $userId)['rows_sent'] >= $limits['user_rows']) {
                return 'user_rows';
            }
        } catch (\Throwable $e) {
            \Log::warning('[AiGuard] the counts of the data given to an AI cannot be read: ' . get_class($e));
            return 'site_bytes';
        }
        return null;
    }

    /**
     * Whether a tool of MCP gives the values of rows (the daily limits stop it). The tools that
     * list the works, the tables or the people, and those that plan and write, do not.
     */
    public static function givesRowData(string $name): bool
    {
        return in_array($name, static::DATA_TOOLS, true);
    }

    /**
     * The answer of MCP for a daily limit reached (site_bytes, agent_rows, user_rows).
     */
    public static function limitMessage(string $limit): string
    {
        return static::DAILY_LIMIT_MESSAGES[$limit] ?? static::DAILY_LIMIT_MESSAGES['site_bytes'];
    }

    /**
     * The reason of a work given back for a daily limit reached.
     */
    public static function limitReason(string $limit): string
    {
        return static::DAILY_LIMIT_REASONS[$limit] ?? static::DAILY_LIMIT;
    }

    // ---------------------------------------------------------------- the AI allowed

    /**
     * Whether an app (the name it gave of itself) is in the list: the name starts with a name of
     * the list, letters of any case. Always when the list is not used.
     */
    public static function clientListed(?string $name): bool
    {
        $clients = static::settings()['clients'];
        if (!$clients['enabled']) {
            return true;
        }
        $name = mb_strtolower(trim(strval($name)));
        if ($name === '') {
            return false;
        }
        foreach ($clients['names'] as $allowed) {
            $allowed = mb_strtolower($allowed);
            if ($allowed !== '' && str_starts_with($name, $allowed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an app is refused: not in the list, and the list refuses the others.
     */
    public static function clientRefused(?string $name): bool
    {
        return !static::clientListed($name) && static::settings()['clients']['unknown'] === static::UNKNOWN_REFUSE;
    }

    /**
     * Whether an app works but is flagged: not in the list, and the list lets the others work.
     */
    public static function clientFlagged(?string $name): bool
    {
        return !static::clientListed($name) && static::settings()['clients']['unknown'] === static::UNKNOWN_FLAG;
    }

    /**
     * The answer of MCP to an app refused (English, as the other answers of MCP).
     */
    public static function clientRefusedMessage(?string $name): string
    {
        $name = trim(strval($name));
        return 'This AI app is not allowed on this site by the administrators: ' . ($name === '' ? '(the app gave no name)' : $name) . '.';
    }

    /**
     * Whether the server may call a provider (always when the server is not limited).
     */
    public static function providerAllowed(string $provider): bool
    {
        $server = static::settings()['server'];
        return !$server['enabled'] || in_array($provider, $server['providers'], true);
    }

    /**
     * Whether the server may call a model (always when the server is not limited).
     */
    public static function modelAllowed(string $model): bool
    {
        $server = static::settings()['server'];
        return !$server['enabled'] || in_array($model, $server['models'], true);
    }

    /**
     * The models allowed of a list (the fallbacks).
     *
     * @param array<int, string> $models
     * @return array<int, string>
     */
    public static function allowedModels(array $models): array
    {
        return array_values(array_filter($models, fn ($model) => static::modelAllowed(strval($model))));
    }

    /**
     * Why the server may not call the AI of the settings now, or null (it may).
     */
    public static function serverRefusal(): ?string
    {
        $provider = AiProviders::providerName();
        if (!static::providerAllowed($provider)) {
            return static::PROVIDER_NOT_ALLOWED;
        }
        $model = AiProviders::model($provider);
        // another provider than Anthropic: a model that calls tools and answers in a JSON form, as the administrator said
        if ($provider !== AnthropicProvider::NAME && ($model === '' || !AiModels::can($provider, $model, AiModels::TOOLS))) {
            return static::MODEL_NO_TOOLS;
        }
        if (!static::modelAllowed($model)) {
            return static::MODEL_NOT_ALLOWED;
        }
        return null;
    }

    /**
     * The saved setting as an array (a json setting is read as objects).
     *
     * @return array<string, mixed>
     */
    protected static function saved(): array
    {
        try {
            $saved = System::ai_guard();
        } catch (\Throwable $e) {
            return [];
        }
        $saved = is_object($saved) ? json_decode(strval(json_encode($saved)), true) : $saved;
        return is_array($saved) ? $saved : [];
    }

    /**
     * Save a part of the setting (the others are kept).
     *
     * @param mixed $value
     */
    protected static function put(string $key, $value): void
    {
        $saved = static::saved();
        $saved[$key] = $value;
        System::ai_guard($saved);
        System::clearCache();
        static::reset();
    }

    // ---------------------------------------------------------------- the stop

    /**
     * Whether the guard of the data given to AI is used on the site: a way that gives the data of
     * Exment to an AI is on (MCP, or the AI workers of BYO AI). The one rule for the counts (AiSent),
     * the stop, the daily limits and the page of the usage.
     */
    public static function dataGuardActive(): bool
    {
        return \Exceedone\Exment\Services\Features::enabled(\Exceedone\Exment\Services\Features::MCP)
            || \Exceedone\Exment\Services\AiAgent\AiAgents::enabled();
    }

    /**
     * The words of the stop of the site: of BYO AI, or of the data given to AI while the AI workers
     * are off (then MCP is what it stops).
     *
     * @param array<string, mixed> $replace
     */
    public static function siteText(string $key, array $replace = []): string
    {
        return strval(exmtrans((\Exceedone\Exment\Services\AiAgent\AiAgents::enabled() ? 'ai_guard.stop.' : 'ai_guard.stop_data.') . $key, $replace));
    }

    /**
     * Who stopped the site, when and why (null: not stopped).
     *
     * @return array{at: string, by: int, reason: string}|null
     *
     * @phpstan-impure
     */
    public static function siteStopped(): ?array
    {
        return static::settings()['stopped'];
    }

    /**
     * Whether the work of an AI worker is stopped: the site, or the AI worker (by its id).
     */
    public static function stoppedFor(?int $agentId): bool
    {
        if (static::siteStopped() !== null) {
            return true;
        }
        if (!isset($agentId) || $agentId <= 0 || !AiAgent::tableExists()) {
            return false;
        }
        /** @var AiAgent|null $agent */
        $agent = AiAgent::query()->find($agentId);
        return isset($agent) && $agent->isStopped();
    }

    /**
     * Stop all of BYO AI: no new work, the works waiting or running given back to a person.
     *
     * @return int the works given back
     */
    public static function stopAll(LoginUser $by, ?string $reason = null): int
    {
        static::put('stopped', [
            'at' => Carbon::now()->format('Y-m-d H:i:s'),
            'by' => intval($by->base_user_id),
            'reason' => static::reasonOf($reason),
        ]);
        $count = static::giveBack(null);
        static::tell($by, static::siteText('notify_site_subject'), static::siteText('notify_site_body', [
            'user' => static::userName(intval($by->base_user_id)),
            'reason' => static::reasonOf($reason),
            'count' => $count,
        ]));
        return $count;
    }

    /**
     * Resume BYO AI on the site (the works given back stay with the people).
     */
    public static function resumeAll(LoginUser $by): void
    {
        static::put('stopped', null);
    }

    /**
     * Stop one AI worker.
     *
     * @return int the works given back
     */
    public static function stop(AiAgent $agent, LoginUser $by, ?string $reason = null): int
    {
        $agent->stopped_at = Carbon::now();
        $agent->stopped_by = intval($by->base_user_id);
        $agent->stop_reason = static::reasonOf($reason);
        $agent->save();
        $count = static::giveBack(intval($agent->id));
        static::tell($by, strval(exmtrans('ai_guard.stop.notify_agent_subject', ['name' => $agent->name])), strval(exmtrans('ai_guard.stop.notify_agent_body', [
            'name' => $agent->name,
            'user' => static::userName(intval($by->base_user_id)),
            'reason' => static::reasonOf($reason),
            'count' => $count,
        ])));
        return $count;
    }

    /**
     * Resume one AI worker.
     */
    public static function resume(AiAgent $agent, LoginUser $by): void
    {
        $agent->stopped_at = null;
        $agent->stopped_by = null;
        $agent->stop_reason = null;
        $agent->save();
    }

    /**
     * Give the works waiting or running back to a person: of an AI worker, or all (null).
     *
     * @return int how many
     */
    public static function giveBack(?int $agentId): int
    {
        if (!AiAgentRun::tableExists()) {
            return 0;
        }
        $query = AiAgentRun::query()->whereIn('status', [AiAgentRun::PENDING, AiAgentRun::RUNNING]);
        if (isset($agentId)) {
            $query->where('ai_agent_id', $agentId);
        }
        $now = Carbon::now();
        return $query->update([
            'status' => AiAgentRun::FAILED,
            'reason' => static::STOPPED,
            'error' => 'Stopped by an administrator.',
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The words of a stop for the pages: who, when, why.
     *
     * @param array{at: string, by: int, reason: string}|null $stopped
     */
    public static function describe(?array $stopped): ?string
    {
        if (!isset($stopped)) {
            return null;
        }
        $text = strval(exmtrans('ai_guard.stop.stopped_by', ['user' => static::userName($stopped['by']), 'at' => $stopped['at']]));
        if ($stopped['reason'] !== '') {
            $text .= ' ' . strval(exmtrans('ai_guard.stop.reason_is', ['reason' => $stopped['reason']]));
        }
        return $text;
    }

    public static function reasonOf(?string $reason): string
    {
        $reason = trim(strval(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strval($reason))));
        return mb_substr($reason, 0, static::REASON_LENGTH);
    }

    public static function userName(?int $userId): string
    {
        if (!isset($userId) || $userId <= 0) {
            return '-';
        }
        try {
            $name = getUserName(strval($userId));
        } catch (\Throwable $e) {
            $name = null;
        }
        return is_string($name) && $name !== '' ? strip_tags($name) : ('#' . $userId);
    }

    /**
     * Tell the other system administrators with the bell (not who stopped it).
     */
    protected static function tell(LoginUser $by, string $subject, string $body): void
    {
        try {
            $admins = array_unique(array_map('intval', (array)System::system_admin_users()));
        } catch (\Throwable $e) {
            return;
        }
        foreach ($admins as $userId) {
            if ($userId <= 0 || $userId === intval($by->base_user_id)) {
                continue;
            }
            try {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $userId,
                    'notify_subject' => mb_substr($subject, 0, 200),
                    'notify_body' => mb_substr($body, 0, 2000),
                    'trigger_user_id' => intval($by->base_user_id),
                ]);
                $navbar->save();
            } catch (\Throwable $e) {
                \Log::warning('[AiGuard] the bell to user ' . $userId . ': ' . get_class($e));
            }
        }
    }
}
