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
 * @property array<int, mixed>|null $read_tables
 * @property array<int, mixed>|null $write_columns
 * @property bool $write_comment
 * @property bool $active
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
        'read_tables' => 'json',
        'write_columns' => 'json',
        'write_comment' => 'boolean',
        'active' => 'boolean',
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
     * Whether a person may act for it: chosen by user, by one of their organizations or role groups.
     */
    public function mayAct(LoginUser $user): bool
    {
        if (!$this->active) {
            return false;
        }
        $userId = intval($user->base_user_id);
        if (in_array($userId, static::ids($this->act_users), true)) {
            return true;
        }
        $organizations = static::ids($this->act_organizations);
        if (count($organizations) > 0) {
            $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_role_group(), JoinedOrgFilterType::ALL);
            $mine = array_map('intval', (array)AuthUserOrgHelper::getOrganizationIdsForQuery($enum, $userId));
            if (count(array_intersect($organizations, $mine)) > 0) {
                return true;
            }
        }
        $groups = static::ids($this->act_role_groups);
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
     * What it may write on a row of a table: the columns of that table chosen here, and whether one comment.
     *
     * @return array{columns: array<int, string>, comment: bool}
     */
    public function rulesFor(string $tableName): array
    {
        $columns = [];
        foreach ((array)$this->write_columns as $key) {
            $parts = explode('.', strval($key), 2);
            if (count($parts) === 2 && $parts[0] === $tableName && $parts[1] !== '') {
                $columns[] = $parts[1];
            }
        }
        return ['columns' => array_values(array_unique($columns)), 'comment' => boolval($this->write_comment)];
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
