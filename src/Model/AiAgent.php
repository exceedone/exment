<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AuthUserOrgHelper;
use Exceedone\Exment\Services\Features;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * An AI worker (BYO AI, ISS03067): its user (made with it, cannot sign in), how it works, its
 * instruction, who may act for it, what it may read and write.
 *
 * Who acts for it: a person whose key has the scope ai_work, chosen here by user, organization or
 * role group. What it reads is what both the person and its user may read, in the tables chosen
 * here; what it writes is the columns chosen here (and one comment when allowed).
 *
 * @property int $id
 * @property string $name
 * @property int|null $agent_user_id
 * @property string $mode
 * @property string|null $instruction
 * @property array<int, mixed>|null $act_users
 * @property array<int, mixed>|null $act_organizations
 * @property array<int, mixed>|null $act_role_groups
 * @property array<int, mixed>|null $review_users
 * @property array<int, mixed>|null $review_organizations
 * @property array<int, mixed>|null $review_role_groups
 * @property array<int, mixed>|null $read_tables
 * @property array<int, mixed>|null $write_columns
 * @property bool $write_comment
 * @property bool|null $read_attachments
 * @property bool $active
 * @property \Carbon\Carbon|null $stopped_at
 * @property int|null $stopped_by
 * @property string|null $stop_reason
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class AiAgent extends Model
{
    protected $table = 'ai_agents';

    protected $guarded = ['id'];

    protected $casts = [
        'agent_user_id' => 'integer',
        'act_users' => 'json',
        'act_organizations' => 'json',
        'act_role_groups' => 'json',
        'review_users' => 'json',
        'review_organizations' => 'json',
        'review_role_groups' => 'json',
        'read_tables' => 'json',
        'write_columns' => 'json',
        'write_comment' => 'boolean',
        'read_attachments' => 'boolean',
        'active' => 'boolean',
        'stopped_at' => 'datetime',
        'stopped_by' => 'integer',
    ];

    /** The longest instruction. */
    public const INSTRUCTION_LENGTH = 4000;

    /** @var bool|null */
    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        return static::$tableExists ??= Schema::hasTable('ai_agents');
    }

    protected static function boot()
    {
        parent::boot();
        // its user, made with it (a user of the type "AI agent": no sign in, no key)
        static::creating(function (AiAgent $agent) {
            if (!isset($agent->agent_user_id)) {
                $agent->agent_user_id = intval(AiAgentUsers::create(strval($agent->name))->base_user_id);
            }
            if (!in_array($agent->mode, AiAgentRun::MODES, true)) {
                $agent->mode = AiAgentRun::MODE_MCP;
            }
            // the defaults of the table, also on the model made now
            if (is_null($agent->getAttributes()['active'] ?? null)) {
                $agent->active = true;
            }
            if (is_null($agent->getAttributes()['write_comment'] ?? null)) {
                $agent->write_comment = false;
            }
        });
    }

    /**
     * The AI worker of its user (null: none, or stopped).
     */
    public static function ofUser(int $agentUserId): ?self
    {
        if (!static::tableExists()) {
            return null;
        }
        /** @var self|null $agent */
        $agent = static::query()->where('agent_user_id', $agentUserId)->where('active', true)->orderBy('id')->first();
        return $agent;
    }

    /**
     * An active AI worker by its id, or by its name (the first of the name).
     *
     * @param int|string $key
     */
    public static function findActive($key): ?self
    {
        if (!static::tableExists()) {
            return null;
        }
        $query = static::query()->where('active', true);
        if (is_int($key) || ctype_digit($key)) {
            $query->where('id', intval($key));
        } elseif ($key !== '') {
            $query->where('name', $key);
        } else {
            return null;
        }
        /** @var self|null $agent */
        $agent = $query->orderBy('id')->first();
        return $agent;
    }

    /**
     * Whether an administrator stopped it (Services\Ai\AiGuard): no new work, its work through MCP
     * answers that it is stopped.
     */
    public function isStopped(): bool
    {
        return isset($this->stopped_at);
    }

    /**
     * Who stopped it, when and why, as AiGuard::describe() takes it (null: not stopped).
     *
     * @return array{at: string, by: int, reason: string}|null
     */
    public function stopInfo(): ?array
    {
        if (!isset($this->stopped_at)) {
            return null;
        }
        return ['at' => $this->stopped_at->format('Y-m-d H:i:s'), 'by' => intval($this->stopped_by), 'reason' => strval($this->stop_reason)];
    }

    /**
     * Whether a person may act for it: chosen by user, by one of their organizations or role groups.
     */
    public function mayAct(LoginUser $user): bool
    {
        if (!$this->active) {
            return false;
        }
        return static::chosen($user, $this->act_users, $this->act_organizations, $this->act_role_groups);
    }

    /**
     * Whether a person may undo or stop its work on a row (who may edit the row is checked apart):
     * anybody when nobody is chosen; else those chosen, and who manages the AI workers.
     */
    public function mayReview(LoginUser $user): bool
    {
        if (count(static::ids($this->review_users)) + count(static::ids($this->review_organizations)) + count(static::ids($this->review_role_groups)) === 0) {
            return true;
        }
        if (\Exceedone\Exment\Services\AiAgent\AiAgentRoles::canManage($user)) {
            return true;
        }
        return static::chosen($user, $this->review_users, $this->review_organizations, $this->review_role_groups);
    }

    /**
     * Whether a person is chosen: by user, by one of their organizations or role groups.
     *
     * @param mixed $users
     * @param mixed $organizations
     * @param mixed $roleGroups
     */
    protected static function chosen(LoginUser $user, $users, $organizations, $roleGroups): bool
    {
        $userId = intval($user->base_user_id);
        if (in_array($userId, static::ids($users), true)) {
            return true;
        }
        $organizations = static::ids($organizations);
        if (count($organizations) > 0) {
            $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ALL);
            $mine = array_map('intval', (array)AuthUserOrgHelper::getOrganizationIdsForQuery($enum, $userId));
            if (count(array_intersect($organizations, $mine)) > 0) {
                return true;
            }
        }
        $groups = static::ids($roleGroups);
        return count($groups) > 0 && count(array_intersect($groups, Features::roleGroupIds($user))) > 0;
    }

    /**
     * The AI workers a person may act for.
     *
     * @return array<int, self>
     */
    public static function actedBy(LoginUser $user): array
    {
        if (!static::tableExists()) {
            return [];
        }
        $out = [];
        foreach (static::query()->where('active', true)->orderBy('id')->get() as $agent) {
            if ($agent->mayAct($user)) {
                $out[] = $agent;
            }
        }
        return $out;
    }

    /**
     * Whether it may read a table (not one hidden from AI).
     */
    public function readsTable(string $tableName): bool
    {
        if (!in_array($tableName, array_map('strval', (array)$this->read_tables), true)) {
            return false;
        }
        return !AiDataFilter::tableHidden(CustomTable::getEloquent($tableName));
    }

    /**
     * What it may write on a row of a table: the columns of that table chosen here, whether one
     * comment, and the child tables it may add rows to under that row: the tables of the columns
     * chosen here that are children of the table (a relation one to many), not hidden from AI.
     *
     * @return array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>}
     */
    public function rulesFor(string $tableName): array
    {
        $columns = [];
        $children = [];
        foreach ((array)$this->write_columns as $key) {
            $parts = explode('.', strval($key), 2);
            if (count($parts) !== 2 || $parts[1] === '') {
                continue;
            }
            if ($parts[0] === $tableName) {
                $columns[] = $parts[1];
            } elseif (\Exceedone\Exment\Services\AiAgent\AiAgentChildren::isChildTable($tableName, $parts[0])) {
                $children[$parts[0]][] = $parts[1];
            }
        }
        foreach ($children as $childName => $childColumns) {
            $children[$childName] = array_values(array_unique($childColumns));
        }
        return ['columns' => array_values(array_unique($columns)), 'comment' => boolval($this->write_comment), 'children' => $children];
    }

    /** The people compared by widerTables() at most. */
    public const WIDER_USERS = 20;

    /**
     * The tables its user reads that a person chosen to act for it does not (the users chosen by
     * name; the organizations and role groups are not looked into). The AI reads only what both
     * read, so these are only a warning on the settings page.
     *
     * @param array<int, string> $tableNames the tables compared
     * @return array<int, string> the names of the tables
     */
    public function widerTables(array $tableNames): array
    {
        $agentLogin = LoginUser::query()->where('base_user_id', intval($this->agent_user_id))->orderBy('id')->first();
        $userIds = array_slice(static::ids($this->act_users), 0, static::WIDER_USERS);
        if (!$agentLogin instanceof LoginUser || count($userIds) === 0 || count($tableNames) === 0) {
            return [];
        }
        $readable = function (LoginUser $login) use ($tableNames): array {
            return \Exceedone\Exment\Services\AiAgent\AiAgentRunner::actingAs($login, function () use ($tableNames) {
                $out = [];
                foreach ($tableNames as $tableName) {
                    $table = CustomTable::getEloquent($tableName);
                    if (isset($table) && $table->enableAccess() === true) {
                        $out[] = $tableName;
                    }
                }
                return $out;
            });
        };
        $agentTables = $readable($agentLogin);
        $wider = [];
        foreach ($userIds as $userId) {
            $login = LoginUser::query()->where('base_user_id', $userId)->orderBy('id')->first();
            $theirs = $login instanceof LoginUser ? $readable($login) : [];
            $wider = array_merge($wider, array_diff($agentTables, $theirs));
        }
        return array_values(array_unique($wider));
    }

    /**
     * @param mixed $values
     * @return array<int, int>
     */
    protected static function ids($values): array
    {
        return array_values(array_map('intval', array_filter((array)$values, 'is_numeric')));
    }
}
