<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * When a change of the settings needs an approval (ISS03149): on all the tables, on one table (an
 * exception to "all": required false lets that table through), or on the settings of no table;
 * for some kinds, operations and sources only (null: all). The strictest rule that matches wins.
 *
 * @property int $id
 * @property string $scope all, table, system
 * @property int|null $custom_table_id
 * @property bool $required
 * @property array<int, string>|null $kinds
 * @property array<int, string>|null $ops
 * @property array<int, string>|null $sources ai, people, import
 * @property array<string, mixed>|null $approvers
 * @property bool $self_approve
 * @property int $steps
 * @property bool $active
 */
class ChangeApprovalRule extends Model
{
    public const SCOPE_ALL = 'all';
    public const SCOPE_TABLE = 'table';
    public const SCOPE_SYSTEM = 'system';

    public const SOURCE_AI = 'ai';
    public const SOURCE_PEOPLE = 'people';
    public const SOURCE_IMPORT = 'import';

    protected $table = 'change_approval_rules';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'custom_table_id' => 'integer',
        'required' => 'boolean',
        'kinds' => 'array',
        'ops' => 'array',
        'sources' => 'array',
        'approvers' => 'array',
        'self_approve' => 'boolean',
        'steps' => 'integer',
        'active' => 'boolean',
    ];

    /** Whether the rule is for a kind, an operation and a source (null: all of them). */
    public function matches(string $kind, string $op, string $source): bool
    {
        foreach ([[$this->kinds, $kind], [$this->ops, $op], [$this->sources, $source]] as [$list, $value]) {
            if (is_array($list) && count($list) > 0 && !in_array($value, $list, true)) {
                return false;
            }
        }
        return true;
    }
}
