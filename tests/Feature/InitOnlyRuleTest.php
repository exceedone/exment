<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

/**
 * A column of "input only once" (init_only): the value of a saved record cannot be changed, and
 * the check uses the record being saved. A new record validated after another record in the same
 * request is checked as a new one (the code of an organization is such a column).
 */
class InitOnlyRuleTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    private const KEY = 'value.organization_code';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testASavedValueCannotBeChanged(): void
    {
        $organization = $this->makeOrganization('inittest_a');

        $messages = $this->messages($organization, 'inittest_a');
        $this->assertArrayNotHasKey(self::KEY, $messages, 'the value it has');

        $messages = $this->messages($organization, 'inittest_changed');
        $this->assertArrayHasKey(self::KEY, $messages, 'another value');
        $this->assertStringContainsString($this->initOnlyMessage('inittest_a'), $this->text($messages));
    }

    public function testANewRecordAfterAValidationOfASavedOne(): void
    {
        $organization = $this->makeOrganization('inittest_a');

        // a saved record first, then a new one, with no record
        $this->messages($organization, 'inittest_a');
        $messages = $this->messages(null, 'inittest_new');
        $this->assertArrayNotHasKey(self::KEY, $messages, json_encode($messages, JSON_UNESCAPED_UNICODE) ?: '');

        // the saved one again, and it is still checked
        $messages = $this->messages($organization, 'inittest_changed');
        $this->assertArrayHasKey(self::KEY, $messages);
        $this->assertStringContainsString($this->initOnlyMessage('inittest_a'), $this->text($messages));
    }

    public function testANewRecordAfterASave(): void
    {
        // the save leaves the record on the items of the columns
        $this->makeOrganization('inittest_a', false);

        $messages = $this->messages(null, 'inittest_new');
        $this->assertArrayNotHasKey(self::KEY, $messages, json_encode($messages, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testANewRecordIsCheckedByTheRulesOfTheColumn(): void
    {
        $organization = $this->makeOrganization('inittest_a');
        $this->messages($organization, 'inittest_a');

        // characters the column does not take: refused by the rule of the column, not as a change
        foreach (['inittest new!', 'inittest_a !'] as $code) {
            $messages = $this->messages(null, $code);
            $this->assertArrayHasKey(self::KEY, $messages, $code);
            $this->assertStringNotContainsString($this->initOnlyMessage('inittest_a'), $this->text($messages), $code);
        }
    }

    private function makeOrganization(string $code, bool $clear = true): CustomValue
    {
        $orgModel = getModelName(SystemTableName::ORGANIZATION);
        /** @var CustomValue $organization */
        $organization = new $orgModel();
        $organization->setValue(['organization_code' => $code, 'organization_name' => str_replace('_', ' ', $code)]);
        $organization->save();
        if ($clear) {
            System::clearRequestSession();
            /** @var CustomValue $organization */
            $organization = $orgModel::findOrFail($organization->id);
        }
        return $organization;
    }

    /**
     * The messages of the validation of a save (as the API asks it).
     *
     * @return array<string, mixed>
     */
    private function messages(?CustomValue $organization, string $code): array
    {
        $table = CustomTable::getEloquent(SystemTableName::ORGANIZATION);
        $validator = $table->validateValue(['value' => [
            'organization_code' => $code,
            'organization_name' => str_replace('_', ' ', $code),
        ]], $organization, [
            'systemColumn' => true,
            'column_name_prefix' => 'value.',
            'appendKeyName' => false,
            'asApi' => true,
            'validateLock' => false,
        ]);
        $validator->fails();
        return (array)$validator->getMessages();
    }

    /**
     * @param array<string, mixed> $messages
     */
    private function text(array $messages): string
    {
        return json_encode($messages, JSON_UNESCAPED_UNICODE) ?: '';
    }

    /**
     * The end of the message of the rule ("... cannot be changed from inittest_a."), without the
     * name of the column.
     */
    private function initOnlyMessage(string $original): string
    {
        $message = strval(exmtrans('validation.init_only', ['original_value' => $original]));
        $pos = strpos($message, ':attribute');
        return $pos === false ? $message : substr($message, $pos + strlen(':attribute'));
    }
}
