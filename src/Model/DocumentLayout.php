<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * The layout of a document of a table (forms without templates): its definition (JSON, checked
 * by DocumentLayoutSchema) and its state. A draft has no button; only a person makes a layout
 * active (Services\Document\DocumentLayouts::activate). Saved through DocumentLayouts.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property int $custom_table_id
 * @property string $definition
 * @property string $status
 * @property string|null $button_label
 * @property string $source
 * @property array<mixed>|null $options
 * @property int|null $activated_user_id
 * @property \Carbon\Carbon|null $activated_at
 * @property int|null $created_user_id
 * @property int|null $updated_user_id
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class DocumentLayout extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';

    public const SOURCE_SCREEN = 'screen';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_MCP = 'mcp';
    public const SOURCES = [self::SOURCE_SCREEN, self::SOURCE_IMPORT, self::SOURCE_MCP];

    protected $table = 'document_layouts';

    protected $guarded = ['id'];

    protected $casts = [
        'custom_table_id' => 'integer',
        'options' => 'array',
        'activated_at' => 'datetime',
    ];

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * The definition as an array (it was checked when it was saved).
     *
     * @return array<mixed>
     */
    public function definitionArray(): array
    {
        $definition = json_decode($this->definition, true);
        return is_array($definition) ? $definition : [];
    }

    public function customTable(): ?CustomTable
    {
        $table = CustomTable::getEloquent($this->custom_table_id);
        return $table instanceof CustomTable ? $table : null;
    }
}
