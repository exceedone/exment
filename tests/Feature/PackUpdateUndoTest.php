<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Updating a pack the site has, and undoing it (ISS03035): the update adds only what the pack
 * lacks and keeps what it made; the undo removes what it made and holds no data, keeps what holds
 * data, and declines what it removed (the update of Exment does not make it again by itself); an
 * update asked for makes it again. Tables and columns are made outside a transaction: the test
 * puts the features and the columns back itself.
 */
class PackUpdateUndoTest extends FeatureTestBase
{
    /** @var mixed the features as they were */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        Features::reset();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withoutMiddleware(\Exceedone\Exment\Middleware\VerifyCsrfToken::class);
        if (!CustomTable::getEloquent('hr_employee')) {
            (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'hr_pack'])]);
            System::clearCache();
        }
    }

    protected function tearDown(): void
    {
        \DB::table(getDBTableName('hr_employee'))->where(ValueKey::of('hr_employee', 'employee_no'), 'PUU-1')->delete();
        // the pack as the template has it again
        FeaturePacks::addMissingColumns(Features::HR);
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function column(string $name): ?CustomColumn
    {
        System::clearCache();
        return CustomColumn::getEloquent($name, CustomTable::getEloquent('hr_employee'));
    }

    public function testUpdateUndoAndUpdateAgain(): void
    {
        $table = CustomTable::getEloquent('hr_employee');
        foreach (['qualification', 'contract_end'] as $name) {
            $this->column($name)?->delete();
        }
        System::clearCache();
        $this->assertNull(FeaturePacks::lastUpdate(Features::HR));

        // the update: what the pack lacks, and nothing else
        $this->post(admin_url('feature/pack/' . Features::HR . '/update'))->assertRedirect(admin_url('feature'));
        System::clearCache();
        Features::reset();
        $this->assertNotNull($this->column('qualification'));
        $this->assertNotNull($this->column('contract_end'));
        $last = FeaturePacks::lastUpdate(Features::HR);
        $this->assertIsArray($last);
        $this->assertEqualsCanonicalizing(['hr_employee.qualification', 'hr_employee.contract_end'], $last['columns']);
        $this->assertSame([], $last['tables']);

        // data in one of the columns made
        $row = $table->getValueModel();
        $row->setValue(['employee_no' => 'PUU-1', 'status' => 'active', 'contract_end' => '2027-03-31']);
        $row->save();

        // the undo: the empty column goes, the one with data stays; the empty one is declined
        $this->get(admin_url('feature'))->assertOk()->assertSee('data-feature-pack-undo', false);
        $this->post(admin_url('feature/pack/' . Features::HR . '/undo'))->assertRedirect(admin_url('feature'));
        System::clearCache();
        Features::reset();
        $this->assertNull($this->column('qualification'), 'no data: removed');
        $this->assertNotNull($this->column('contract_end'), 'data: kept');
        $this->assertSame('2027-03-31', CustomTable::getEloquent('hr_employee')->getValueModel($row->id)->getValue('contract_end'));
        $this->assertSame(['hr_employee.qualification'], FeaturePacks::declined(Features::HR));
        $this->assertNull(FeaturePacks::lastUpdate(Features::HR));

        // the update of Exment does not make it again by itself
        FeaturePacks::addMissingColumnsOfInstalled();
        $this->assertNull($this->column('qualification'));
        // Feature management offers the update, and an update asked for makes it again
        $this->get(admin_url('feature'))->assertOk()->assertSee('data-feature-pack-update', false);
        $this->post(admin_url('feature/pack/' . Features::HR . '/update'))->assertRedirect(admin_url('feature'));
        System::clearCache();
        Features::reset();
        $this->assertNotNull($this->column('qualification'));
        $this->assertSame([], FeaturePacks::declined(Features::HR));
    }

    public function testOnlyTheSystemAdministrators(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->post(admin_url('feature/pack/' . Features::HR . '/update'))->assertForbidden();
        $this->post(admin_url('feature/pack/' . Features::HR . '/undo'))->assertForbidden();
    }
}
