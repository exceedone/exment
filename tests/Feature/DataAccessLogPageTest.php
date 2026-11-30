<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The reads and writes of the data as sentences (ISS00150, stage 3): who did what to which data,
 * found by the table, the kind and the id; the CSV; the system administrators and Audit only.
 */
class DataAccessLogPageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    protected function admin(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    /** @return array{0: CustomTable, 1: \Exceedone\Exment\Model\CustomValue} */
    protected function record(): array
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $record = getModelName($table)::query()->orderBy('id')->firstOrFail();
        return [$table, $record];
    }

    protected function log(string $kind, ?int $recordId, string $at = '2031-02-03 10:00:00'): DataAccessLog
    {
        [$table] = $this->record();
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $row = (new DataAccessLog())->forceFill(['base_user_id' => $user->base_user_id, 'custom_table_id' => $table->id, 'record_id' => $recordId,
            'kind' => $kind, 'via' => DataAccessLog::VIA_API, 'ip' => '192.0.2.7', 'created_at' => $at]);
        $row->save();
        return $row;
    }

    public function testTheRowsAreSentences(): void
    {
        [$table, $record] = $this->record();
        $update = $this->log(DataAccessLog::KIND_UPDATE, intval($record->id));
        $list = $this->log(DataAccessLog::KIND_LIST, null);
        $this->admin();
        $html = strval($this->get(admin_urls_query('log_management', 'data_access', ['from' => '2031-02-03', 'to' => '2031-02-03']))->assertOk()->getContent());
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user;
        $sentence = strval(exmtrans('data_access_log.sentence', [
            'user' => strval($user->getValue('user_name')) . ' (' . strval($user->getValue('user_code')) . ')',
            'table' => strval($table->table_view_name),
            'record' => strval($record->getLabel()) . ' (#' . $record->id . ')',
            'kind' => strval(exmtrans('audit_report.data_kind.update')),
        ]));
        $this->assertStringContainsString(e($sentence), $html);
        $this->assertStringContainsString('data-data-access="' . $update->id . '"', $html);
        $this->assertStringContainsString('data-data-access="' . $list->id . '"', $html);
        // the data and its history
        $this->assertStringContainsString(e(admin_urls('data', $table->table_name, $record->id)), $html);
        $this->assertStringContainsString('data-history="1"', $html);

        // found by the kind, the table and the id
        $html = strval($this->get(admin_urls_query('log_management', 'data_access', ['from' => '2031-02-03', 'kind' => 'list', 'table' => $table->table_name]))->getContent());
        $this->assertStringContainsString('data-data-access="' . $list->id . '"', $html);
        $this->assertStringNotContainsString('data-data-access="' . $update->id . '"', $html);
        $html = strval($this->get(admin_urls_query('log_management', 'data_access', ['from' => '2031-02-03', 'record' => strval($record->id)]))->getContent());
        $this->assertStringContainsString('data-data-access="' . $update->id . '"', $html);
        $this->assertStringNotContainsString('data-data-access="' . $list->id . '"', $html);
        // the link from the log management
        $this->get(admin_url('log_management'))->assertOk()->assertSee('data-open-data-access="1"', false);
    }

    public function testTheCsv(): void
    {
        [, $record] = $this->record();
        $this->log(DataAccessLog::KIND_EXPORT, null, '2031-02-04 09:00:00');
        $this->log(DataAccessLog::KIND_DELETE, intval($record->id), '2031-02-04 09:05:00');
        $this->admin();
        $response = $this->get(admin_urls_query('log_management', 'data_access.csv', ['from' => '2031-02-04', 'to' => '2031-02-04']));
        $response->assertOk();
        $csv = $response->streamedContent();
        $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv))));
        $this->assertCount(3, $lines);
        $this->assertStringContainsString(strval(exmtrans('data_access_log.csv.user_code')), $lines[0]);
        // the newest first
        $this->assertStringContainsString(strval(exmtrans('audit_report.data_kind.delete')), $lines[1]);
        $this->assertStringContainsString('192.0.2.7', $lines[1]);
    }

    public function testOnlyTheAdministratorsAndAudit(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('log_management/data_access'))->getStatusCode());
        $this->assertNotSame(200, $this->get(admin_url('log_management/data_access.csv'))->getStatusCode());
    }
}
