<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The files of the issuers of the documents (logo, seal) were of the file type '7' in the release
 * candidates of 7.3.0; Exment SaaS uses '7' for its own files (AI OCR). They become '8'
 * (FileType::DOCUMENT_ISSUER).
 *
 * Only the files of an issuer change: of the type '7', kept in the folder "document_issuer", and
 * named by the logo or the seal of a row of document_issuers. Every other file of the type '7'
 * (those of Exment SaaS) is left as it is. A site that never had the release candidates has no
 * such file: nothing changes. It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('document_issuers') || !Schema::hasTable('files')) {
            return;
        }
        $uuids = [];
        foreach (DB::table('document_issuers')->get(['logo_file_uuid', 'seal_file_uuid']) as $issuer) {
            foreach ([$issuer->logo_file_uuid, $issuer->seal_file_uuid] as $uuid) {
                if (is_string($uuid) && $uuid !== '') {
                    $uuids[] = $uuid;
                }
            }
        }
        if ($uuids === []) {
            return;
        }
        foreach (array_chunk(array_values(array_unique($uuids)), 500) as $chunk) {
            DB::table('files')
                ->where('file_type', '7')
                ->where('local_dirname', 'document_issuer')
                ->whereIn('uuid', $chunk)
                ->update(['file_type' => '8']);
        }
    }

    public function down(): void
    {
        // not back to '7': that is the type of the files of Exment SaaS
    }
};
