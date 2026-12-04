<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A document issued from a layout (forms without templates): the PDF kept as an attachment of its
 * record, and its SHA-256. Made by Services\Document\DocumentIssues::issue only; never changed.
 *
 * @property int $id
 * @property int $document_layout_id
 * @property int $custom_table_id
 * @property int $custom_value_id
 * @property string $file_uuid
 * @property string $file_name
 * @property string $sha256
 * @property int $size
 * @property int $pages
 * @property int|null $issued_user_id
 * @property array<string, mixed>|null $summary what the PDF shows (title, issuer, addressee, rows), kept when it was issued
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class DocumentIssue extends Model
{
    protected $table = 'document_issues';

    protected $guarded = ['id'];

    protected $casts = [
        'summary' => 'array',
        'document_layout_id' => 'integer',
        'custom_table_id' => 'integer',
        'custom_value_id' => 'integer',
        'size' => 'integer',
        'pages' => 'integer',
        'issued_user_id' => 'integer',
    ];

    public function file(): ?File
    {
        $file = File::query()->where('uuid', $this->file_uuid)->first();
        return $file instanceof File ? $file : null;
    }
}
