<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\Storage;

/**
 * The data of a document for the login user: the record, the issuers, the files of Exment and
 * the permission of the seal.
 *
 * The seal of an issuer: a system administrator, or a user of one of the role groups of the
 * issuer's seal_role_groups (none: the system administrators only).
 */
class ExmentDocumentContext implements DocumentContext
{
    protected CustomValue $value;

    /** @var mixed the login user */
    protected $user;

    protected \DateTimeInterface $now;

    /**
     * @param mixed $user the login user
     */
    public function __construct(CustomValue $value, $user, ?\DateTimeInterface $now = null)
    {
        $this->value = $value;
        $this->user = $user;
        $this->now = $now ?? new \DateTimeImmutable();
    }

    public function record(): DocumentRecord
    {
        return new ExmentDocumentRecord($this->value);
    }

    public function issuer(?string $code): ?DocumentIssuer
    {
        return DocumentIssuer::findByCode($code);
    }

    public function image(?string $uuid): ?string
    {
        $file = DocumentIssuer::exmentFile($uuid);
        if ($file === null) {
            return null;
        }
        $disk = Storage::disk(config('admin.upload.disk'));
        $path = $file->path;
        if (!is_string($path) || $path === '' || !$disk->exists($path)) {
            return null;
        }
        $content = $disk->get($path);
        return is_string($content) ? $content : null;
    }

    public function maySeal(DocumentIssuer $issuer): bool
    {
        if (!is_object($this->user)) {
            return false;
        }
        if (method_exists($this->user, 'isAdministrator') && $this->user->isAdministrator()) {
            return true;
        }
        $allowed = array_map('intval', (array)($issuer->options['seal_role_groups'] ?? []));
        if ($allowed === [] || !method_exists($this->user, 'getUserId')) {
            return false;
        }
        return array_intersect($allowed, Features::roleGroupIds($this->user)) !== [];
    }

    public function now(): \DateTimeInterface
    {
        return $this->now;
    }
}
