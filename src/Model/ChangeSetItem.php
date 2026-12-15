<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * One thing a change set changes (ISS03149): a table, a column, a view, a menu, a relation, a
 * workflow, a notification... with what it was and what it becomes.
 *
 * @property int $id
 * @property int $change_set_id
 * @property int $seq
 * @property string $kind table, column, view, form, workflow, role_group, menu, notify, relation
 * @property string $op create, update, delete
 * @property string $target
 * @property string|null $table_name
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property string $risk normal, data
 */
class ChangeSetItem extends Model
{
    public const KINDS = ['table', 'column', 'view', 'form', 'workflow', 'role_group', 'menu', 'notify', 'relation'];
    public const OPS = ['create', 'update', 'delete'];

    protected $table = 'change_set_items';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'change_set_id' => 'integer',
        'seq' => 'integer',
        'before' => 'array',
        'after' => 'array',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ChangeSet, $this>
     */
    public function change_set(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ChangeSet::class, 'change_set_id');
    }
}
