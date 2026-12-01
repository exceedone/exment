<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentIssuerCheck;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The page of the issuer printed on the documents (forms without templates, phase F4): only the
 * system administrators and only while the feature is used, what each kind of document still
 * needs, the images kept so that only the system administrators open them by their URL.
 * The database is rolled back; the files saved are removed.
 */
class DocumentIssuerPageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turnOn();
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // as ajax: a page of a refusal ends the process otherwise (the test would pass unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    protected function tearDown(): void
    {
        foreach (ExmentFile::query()->where('file_type', FileType::DOCUMENT_ISSUER)->get() as $file) {
            Storage::disk(config('admin.upload.disk'))->delete($file->path);
        }
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function turnOn(bool $on = true): void
    {
        Features::save([DocumentLayouts::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
    }

    protected function asUser(string $id): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($id));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function values(array $values = []): array
    {
        return $values + [
            'name' => '株式会社テスト',
            'postal_code' => '100-0001',
            'address' => '東京都千代田区千代田1-1',
            'tel' => '03-0000-0000',
            'email' => 'billing@example.com',
            'registration_number' => 'T1234567890123',
            'bank_account' => "テスト銀行 本店 普通 1234567\nカ）テスト",
        ];
    }

    public function testWhatEachKindStillNeeds(): void
    {
        foreach (DocumentIssuerCheck::KINDS as $kind) {
            $this->assertSame(DocumentIssuerCheck::needs($kind), DocumentIssuerCheck::missing(null, $kind), $kind);
        }
        $issuer = new DocumentIssuer(['name' => 'A', 'address' => ' ']);
        $this->assertSame(['address'], DocumentIssuerCheck::missing($issuer, 'quote'));
        $issuer->address = 'Tokyo';
        $this->assertSame([], DocumentIssuerCheck::missing($issuer, 'quote'));
        $this->assertSame(['registration_number'], DocumentIssuerCheck::missing($issuer, 'receipt'));
        $this->assertSame(['registration_number', 'bank_account'], DocumentIssuerCheck::missing($issuer, 'invoice'));
        // a quote does not need the registration number nor the bank account
        $this->assertNotContains('bank_account', DocumentIssuerCheck::needs('quote'));
    }

    public function testThePageAndItsMarks(): void
    {
        $this->assertSame(0, DocumentIssuer::query()->count());
        $html = strval($this->get(admin_url('document_issuer'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('id="document-issuer-check"', $html);
        $this->assertStringContainsString('data-document-kind="invoice" data-missing="name,address,registration_number,bank_account"', $html);

        $this->post(admin_url('document_issuer'), $this->values(['registration_number' => '', 'bank_account' => '']))->assertRedirect(admin_url('document_issuer'));
        $issuer = DocumentIssuer::findByCode(null);
        $this->assertNotNull($issuer);
        $this->assertSame('株式会社テスト', $issuer->name);
        $this->assertTrue($issuer->is_default);

        $html = strval($this->get(admin_url('document_issuer'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('data-document-kind="quote" data-missing=""', $html);
        $this->assertStringContainsString('data-document-kind="invoice" data-missing="registration_number,bank_account"', $html);
        $this->assertStringContainsString('value="株式会社テスト"', $html);

        // saved again: the same issuer, now ready for every kind
        $this->post(admin_url('document_issuer'), $this->values())->assertRedirect(admin_url('document_issuer'));
        $this->assertSame(1, DocumentIssuer::query()->count());
        $html = strval($this->get(admin_url('document_issuer'))->getContent());
        $this->assertStringContainsString('data-document-kind="invoice" data-missing=""', $html);
    }

    public function testWrongValuesAreNotSaved(): void
    {
        $this->post(admin_url('document_issuer'), $this->values(['registration_number' => '1234']))->assertStatus(302);
        $this->post(admin_url('document_issuer'), $this->values(['name' => '']))->assertStatus(302);
        $this->post(admin_url('document_issuer'), $this->values(['seal' => UploadedFile::fake()->create('seal.pdf', 10, 'application/pdf')]))->assertStatus(302);
        $this->assertSame(0, DocumentIssuer::query()->count());
        $this->assertSame(0, ExmentFile::query()->where('file_type', FileType::DOCUMENT_ISSUER)->count());
    }

    public function testTheSealIsOpenedOnlyByTheSystemAdministrators(): void
    {
        $group = RoleGroup::query()->first();
        $this->post(admin_url('document_issuer'), $this->values([
            'seal' => UploadedFile::fake()->image('seal.png', 60, 60),
            'logo' => UploadedFile::fake()->image('logo.jpg', 120, 40),
            'seal_role_groups' => isset($group) ? [(string)$group->id] : [],
        ]))->assertRedirect(admin_url('document_issuer'));

        $issuer = DocumentIssuer::findByCode(null);
        $this->assertNotNull($issuer);
        $seal = $issuer->sealFile();
        $this->assertNotNull($seal);
        $this->assertSame(FileType::DOCUMENT_ISSUER, (string)$seal->file_type);
        $this->assertNotNull($issuer->logoFile());
        if (isset($group)) {
            $this->assertSame([(int)$group->id], $issuer->options['seal_role_groups'] ?? null);
        }

        $this->get(admin_urls('files', $seal->uuid))->assertStatus(200);
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_urls('files', $seal->uuid))->assertStatus(403);
        // without a login: the login comes first (401 or a redirect), never the image
        auth()->logout();
        $status = $this->get(admin_urls('files', $seal->uuid))->getStatusCode();
        $this->assertContains($status, [302, 401, 403]);

        // removed: the issuer has no seal and the file is gone
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_url('document_issuer'), $this->values(['seal_remove' => '1']))->assertRedirect(admin_url('document_issuer'));
        $issuer->refresh();
        $this->assertNull($issuer->seal_file_uuid);
        $this->assertNotNull($issuer->logo_file_uuid);
        $this->assertNull(ExmentFile::query()->where('uuid', $seal->uuid)->first());
    }

    /**
     * A site of the release candidates of 7.3.0 kept the files of its issuer as '7', the type that
     * Exment SaaS uses for its own files: the migration makes only those of the issuer '8'.
     */
    public function testTheFilesOfTheIssuerOfAReleaseCandidateBecomeTheirType(): void
    {
        $this->post(admin_url('document_issuer'), $this->values([
            'seal' => UploadedFile::fake()->image('seal.png', 60, 60),
            'logo' => UploadedFile::fake()->image('logo.jpg', 120, 40),
        ]))->assertRedirect(admin_url('document_issuer'));
        $issuer = DocumentIssuer::findByCode(null);
        $this->assertNotNull($issuer);
        $seal = $issuer->sealFile();
        $logo = $issuer->logoFile();
        $this->assertNotNull($seal);
        $this->assertNotNull($logo);
        $this->assertSame('8', FileType::DOCUMENT_ISSUER);

        // as on a site of the release candidates, and a file of Exment SaaS of the type '7'
        ExmentFile::query()->whereIn('uuid', [$seal->uuid, $logo->uuid])->update(['file_type' => '7']);
        $add = function (string $dir, string $name): string {
            $uuid = (string)\Illuminate\Support\Str::uuid();
            \DB::table('files')->insert([
                'uuid' => $uuid, 'file_type' => '7', 'local_dirname' => $dir, 'local_filename' => $name, 'filename' => $name,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $uuid;
        };
        $other = $add('ai_ocr', 'scan.pdf');
        // a file of the type '7' in the folder of the issuers, but of no issuer: left too
        $stray = $add('document_issuer', 'stray.png');

        $migration = require __DIR__ . '/../../database/migrations/2026_12_19_000000_document_issuer_file_type.php';
        $migration->up();
        // again: nothing more
        $migration->up();

        $type = fn ($uuid) => (string)ExmentFile::query()->where('uuid', $uuid)->value('file_type');
        $this->assertSame(FileType::DOCUMENT_ISSUER, $type($seal->uuid));
        $this->assertSame(FileType::DOCUMENT_ISSUER, $type($logo->uuid));
        $this->assertSame('7', $type($other));
        $this->assertSame('7', $type($stray));

        // the seal is still the issuer's: a system administrator opens it, a user does not
        $this->get(admin_urls('files', $seal->uuid))->assertStatus(200);
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_urls('files', $seal->uuid))->assertStatus(403);
    }

    public function testOnlyTheSystemAdministratorsWhileTheFeatureIsUsed(): void
    {
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('document_issuer'))->assertStatus(403);
        $this->post(admin_url('document_issuer'), $this->values())->assertStatus(403);
        $this->assertSame(0, DocumentIssuer::query()->count());

        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnOn(false);
        $this->get(admin_url('document_issuer'))->assertStatus(404);
        $this->post(admin_url('document_issuer'), $this->values())->assertStatus(404);
        $this->assertSame(0, DocumentIssuer::query()->count());
    }
}
