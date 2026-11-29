<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * An issuer printed on the documents (forms without templates): the name, the address, the
 * registration number of a qualified invoice issuer, the bank account, the logo and the seal.
 *
 * One issuer now (the default one); the data has a code so that a layout can name one of
 * several later ("issuer": "<code>"). The logo and the seal are files of Exment (files.uuid)
 * only: never a URL nor a path of the server. Who may print the seal is checked when the PDF
 * is made.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $postal_code
 * @property string|null $address
 * @property string|null $tel
 * @property string|null $fax
 * @property string|null $email
 * @property string|null $registration_number
 * @property string|null $bank_account
 * @property string|null $logo_file_uuid
 * @property string|null $seal_file_uuid
 * @property bool $is_default
 * @property int $order
 * @property array<mixed>|null $options
 * @property int|null $created_user_id
 * @property int|null $updated_user_id
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class DocumentIssuer extends Model
{
    public const DEFAULT_CODE = 'default';

    /** T and the 13 digits of the corporate number (or of the number given to a person) */
    public const REGISTRATION_NUMBER_PATTERN = '/^T\d{13}$/';

    protected $table = 'document_issuers';

    protected $guarded = ['id'];

    protected $casts = [
        'is_default' => 'boolean',
        'order' => 'integer',
        'options' => 'array',
    ];

    /**
     * The issuer of the code, or the default one (code null).
     */
    public static function findByCode(?string $code): ?self
    {
        if ($code === null) {
            $issuer = static::query()->where('is_default', true)->orderBy('order')->orderBy('id')->first()
                ?? static::query()->orderBy('order')->orderBy('id')->first();
        } else {
            $issuer = static::query()->where('code', $code)->first();
        }
        return $issuer instanceof self ? $issuer : null;
    }

    public function logoFile(): ?File
    {
        return static::exmentFile($this->logo_file_uuid);
    }

    public function sealFile(): ?File
    {
        return static::exmentFile($this->seal_file_uuid);
    }

    /**
     * A file of Exment by its uuid (nothing else: not a URL, not a path).
     */
    public static function exmentFile(?string $uuid): ?File
    {
        if (!is_string($uuid) || !is_uuid($uuid)) {
            return null;
        }
        $file = File::query()->where('uuid', $uuid)->first();
        return $file instanceof File ? $file : null;
    }
}
