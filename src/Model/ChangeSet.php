<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Services\Encryption\Secrets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * A change set (ISS03149): changes of the settings (tables, columns, views, menus, relations,
 * workflows, notifications...) made as a draft, approved or rejected by a person on the pages of
 * Exment, then applied. Services\ChangeApproval\ChangeSets.
 *
 * @property int $id
 * @property string $suuid
 * @property string $title
 * @property string $source mcp, ai_agent, api, screen, import, command, undo
 * @property string|null $source_detail
 * @property bool $is_ai
 * @property int|null $author_user_id
 * @property array<string, mixed>|null $ai_context
 * @property string $status
 * @property array<int, int>|null $rule_ids
 * @property array<string, string>|null $base_fingerprint
 * @property array<string, mixed>|null $before_snapshot
 * @property array<string, mixed>|null $after_snapshot
 * @property string|null $replay encrypted (replayData(), setReplay()); null once the change set is closed
 * @property array<string, mixed>|null $applied_result
 * @property int|null $undo_of
 * @property int|null $decided_by
 * @property \Carbon\Carbon|null $decided_at
 * @property string|null $decision_note
 * @property \Carbon\Carbon|null $applied_at
 * @property \Carbon\Carbon|null $apply_at
 * @property \Carbon\Carbon|null $expires_at
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class ChangeSet extends Model
{
    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const APPLIED = 'applied';
    public const REJECTED = 'rejected';
    public const WITHDRAWN = 'withdrawn';
    public const EXPIRED = 'expired';
    public const CONFLICT = 'conflict';
    public const FAILED = 'failed';
    public const UNDONE = 'undone';
    public const STATUSES = [self::DRAFT, self::APPROVED, self::APPLIED, self::REJECTED, self::WITHDRAWN, self::EXPIRED, self::CONFLICT, self::FAILED, self::UNDONE];

    /** Waiting for a decision. */
    public const OPEN = [self::DRAFT, self::CONFLICT];

    public const SOURCE_MCP = 'mcp';
    public const SOURCE_UNDO = 'undo';

    protected $table = 'change_sets';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'is_ai' => 'boolean',
        'author_user_id' => 'integer',
        'ai_context' => 'array',
        'rule_ids' => 'array',
        'base_fingerprint' => 'array',
        'before_snapshot' => 'array',
        'after_snapshot' => 'array',
        'applied_result' => 'array',
        'undo_of' => 'integer',
        'decided_by' => 'integer',
        'decided_at' => 'datetime',
        'applied_at' => 'datetime',
        'apply_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /** @var bool|null whether the tables are there (asked once a process) */
    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        try {
            return static::$tableExists ??= Schema::hasTable('change_sets') && Schema::hasTable('change_set_items') && Schema::hasTable('change_approval_rules');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Forget whether the tables are there (the tests make them). */
    public static function forgetTableExists(): void
    {
        static::$tableExists = null;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<ChangeSetItem, $this>
     */
    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ChangeSetItem::class, 'change_set_id');
    }

    /** Waiting for a decision. */
    public function isOpen(): bool
    {
        return in_array($this->status, static::OPEN, true);
    }

    /** Waited longer than its time (expired at the next reading of the change sets). */
    public function overdue(): bool
    {
        return isset($this->expires_at) && $this->expires_at->isPast();
    }

    /**
     * Take the change set from one of these states to the next, once: the row is locked and its
     * state read again, so of two requests at the same time (two administrators, a double click, a
     * decision and the expiry) only one takes it, whatever the model in hand said. The model is as
     * the row after it (what was set on it before is dropped: give all in the values).
     *
     * @param array<int, string> $from the states it may be taken from
     * @param array<string, mixed> $values the new state and what is written with it
     * @return bool false: it is not in one of the states any more (nothing is written)
     */
    public function claim(array $from, array $values): bool
    {
        return boolval(\DB::transaction(function () use ($from, $values) {
            $fresh = static::query()->whereKey($this->id)->lockForUpdate()->first();
            if (!$fresh instanceof self) {
                return false;
            }
            $this->setRawAttributes($fresh->getAttributes(), true);
            if (!in_array($fresh->status, $from, true)) {
                return false;
            }
            $this->forceFill($values);
            $this->save();
            return true;
        }));
    }

    /**
     * How to make the change again (encrypted: it holds what was asked). Kept while the change
     * set waits only: taken away when it is closed (applied, failed, rejected, withdrawn, expired);
     * the pages and the undo read the items and applied_result, not this.
     *
     * @param array<string, mixed> $replay
     */
    public function setReplay(array $replay): void
    {
        $this->replay = Secrets::encrypt(strval(json_encode($replay, JSON_UNESCAPED_UNICODE)));
    }

    /**
     * @return array<string, mixed>
     */
    public function replayData(): array
    {
        $plain = Secrets::decrypt($this->replay);
        $data = is_null($plain) ? null : json_decode($plain, true);
        return is_array($data) ? $data : [];
    }

    /** The number shown to people: "#12". */
    public function number(): string
    {
        return '#' . $this->id;
    }
}
