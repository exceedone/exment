<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * An older version of an attachment of a record (see Services\DocumentVersionService).
 *
 * @property int $id
 * @property int $document_id
 * @property int $version_no
 * @property string $file_uuid
 * @property string|null $document_name
 * @property int|null $created_user_id
 * @property \Carbon\Carbon|null $created_at
 * @property bool $keep never removed by the thinning (ISS02982)
 * @property int|null $size the size of its file (null: not read yet)
 * @property string|null $storage_class the storage class it was moved to on S3 (ISS02982)
 * @property \Carbon\Carbon|string|null $trashed_at put in the trash by the thinning (ISS02982)
 */
class DocumentVersion extends Model
{
    protected $table = 'document_versions';

    protected $fillable = ['document_id', 'version_no', 'file_uuid', 'document_name', 'created_user_id', 'keep'];

    protected $casts = [
        'document_id' => 'integer',
        'version_no' => 'integer',
        'created_user_id' => 'integer',
        'keep' => 'boolean',
        'size' => 'integer',
    ];
}
