<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Exceedone\Exment\Validator\OrganizationParentRule;

/**
 * The parent of an organization: a save that would make a circular parent setting (the
 * organization itself, or an organization under it) is refused, and the walks of the tree end
 * for such settings that are already saved.
 */
class OrganizationParentRuleTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testMakesLoop(): void
    {
        // 1 > 2 > 3, a loop 4 <-> 5, and 6 its own parent
        $parents = [1 => null, 2 => 1, 3 => 2, 4 => 5, 5 => 4, 6 => 6];

        $this->assertTrue(OrganizationParentRule::makesLoop(1, 1, $parents), 'itself');
        $this->assertTrue(OrganizationParentRule::makesLoop(1, 2, $parents), 'its child');
        $this->assertTrue(OrganizationParentRule::makesLoop(1, 3, $parents), 'the child of its child');
        $this->assertTrue(OrganizationParentRule::makesLoop(2, 3, $parents));
        $this->assertFalse(OrganizationParentRule::makesLoop(3, 1, $parents), 'an organization above it');
        $this->assertFalse(OrganizationParentRule::makesLoop(3, 99, $parents), 'an organization that is not there');
        // a loop that is already there, without this organization: the walk ends
        $this->assertFalse(OrganizationParentRule::makesLoop(7, 4, $parents));
        $this->assertFalse(OrganizationParentRule::makesLoop(7, 6, $parents));
        $this->assertTrue(OrganizationParentRule::makesLoop(4, 5, $parents));
    }

    public function testAParentThatMakesALoopIsRefused(): void
    {
        // a > b > c
        $ids = $this->makeOrganizations(['a', 'b', 'c'], [['b', 'a'], ['c', 'b']]);
        $message = strval(exmtrans('validation.organization_parent_loop'));
        $this->assertNotSame('', $message);
        $this->assertStringNotContainsString('organization_parent_loop', $message);

        // the rule
        $this->assertFalse((new OrganizationParentRule($this->organization($ids['a'])))->passes('parent_organization', $ids['a']), 'itself');
        $this->assertFalse((new OrganizationParentRule($this->organization($ids['a'])))->passes('parent_organization', strval($ids['b'])), 'its child');
        $this->assertFalse((new OrganizationParentRule($this->organization($ids['a'])))->passes('parent_organization', $ids['c']), 'the child of its child');
        $this->assertFalse((new OrganizationParentRule($this->organization($ids['b'])))->passes('parent_organization', $ids['c']));
        $this->assertTrue((new OrganizationParentRule($this->organization($ids['c'])))->passes('parent_organization', $ids['a']), 'an organization above it');
        $this->assertTrue((new OrganizationParentRule($this->organization($ids['b'])))->passes('parent_organization', $ids['a']), 'the parent it has');
        $this->assertTrue((new OrganizationParentRule($this->organization($ids['a'])))->passes('parent_organization', null), 'no parent');
        $this->assertTrue((new OrganizationParentRule(null))->passes('parent_organization', $ids['c']), 'a new organization');

        // the validation of a save (as the API asks it)
        foreach (['a', 'b', 'c'] as $parent) {
            $validator = $this->validate($this->organization($ids['a']), 'looptest_a', $ids[$parent]);
            $this->assertTrue($validator->fails(), "a under $parent");
            $this->assertStringContainsString($message, $this->messages($validator), "a under $parent");
        }
        $validator = $this->validate($this->organization($ids['c']), 'looptest_c', $ids['a']);
        $this->assertStringNotContainsString($message, $this->messages($validator));
        // a new organization, validated after another one in the same request: under any of them
        foreach (['a', 'b', 'c'] as $parent) {
            $this->validate($this->organization($ids['c']), 'looptest_c', $ids['b'])->fails();
            $validator = $this->validate(null, 'looptest_new', $ids[$parent]);
            $this->assertStringNotContainsString($message, $this->messages($validator), "new under $parent");
        }
    }

    public function testAnOrganizationSavedWithALoopKeepsItsParentAndTheWalksEnd(): void
    {
        // a loop a <-> b with c under a, and d its own parent with e under it
        $ids = $this->makeOrganizations(['a', 'b', 'c', 'd', 'e'], [['a', 'b'], ['b', 'a'], ['c', 'a'], ['d', 'd'], ['e', 'd']]);
        $message = strval(exmtrans('validation.organization_parent_loop'));

        // the parent it has is not asked again (the other values can be saved); another one is
        $validator = $this->validate($this->organization($ids['a']), 'looptest_a', $ids['b']);
        $this->assertStringNotContainsString($message, $this->messages($validator));
        $validator = $this->validate($this->organization($ids['a']), 'looptest_a', $ids['a']);
        $this->assertStringContainsString($message, $this->messages($validator));
        // out of the loop
        $validator = $this->validate($this->organization($ids['a']), 'looptest_a', $ids['e']);
        $this->assertStringNotContainsString($message, $this->messages($validator));

        // the walks of the tree end
        $deeps = intval(config('exment.organization_deeps', 4));
        foreach (['a', 'c', 'd', 'e'] as $name) {
            $organization = $this->organizationModel($ids[$name]);
            $this->assertLessThanOrEqual($deeps, count($organization->all_parent_organizations()), $name);
            $this->assertIsArray($organization->all_children_organizations(), $name);
            foreach ([JoinedOrgFilterType::ALL, JoinedOrgFilterType::ONLY_UPPER, JoinedOrgFilterType::ONLY_DOWNER, JoinedOrgFilterType::ONLY_JOIN] as $type) {
                System::clearRequestSession();
                $this->assertContains($ids[$name], $organization->getOrganizationIdsForQuery($type), "$name, type $type");
            }
        }
        System::clearRequestSession();
        $all = $this->organizationModel($ids['c'])->getOrganizationIdsForQuery(JoinedOrgFilterType::ALL);
        $this->assertContains($ids['a'], $all);
        $this->assertContains($ids['b'], $all);
    }

    /**
     * @param array<int, string> $names
     * @param array<int, array{0: string, 1: string}> $links [child, parent]
     * @return array<string, int>
     */
    private function makeOrganizations(array $names, array $links): array
    {
        $orgModel = getModelName(SystemTableName::ORGANIZATION);
        $ids = [];
        foreach ($names as $name) {
            $org = new $orgModel();
            $org->setValue(['organization_code' => 'looptest_' . $name, 'organization_name' => 'looptest ' . $name]);
            $org->save();
            $ids[$name] = intval($org->id);
        }
        // past the rule (a loop made before it), by the set-based write of Exment: a typed organization table keeps
        // its typed column with the JSON (a raw UPDATE of value-> would leave it behind)
        foreach ($links as [$child, $parent]) {
            \Exceedone\Exment\Model\ValueBulkWriter::setKey(getDBTableName(SystemTableName::ORGANIZATION), $ids[$child], 'parent_organization', strval($ids[$parent]));
        }
        System::clearRequestSession();
        return $ids;
    }

    private function organization(int $id): CustomValue
    {
        /** @var CustomValue $organization */
        $organization = $this->organizationModel($id);
        return $organization;
    }

    /**
     * The model of the organization (with the methods of OrganizationTrait).
     *
     * @return mixed
     */
    private function organizationModel(int $id)
    {
        System::clearRequestSession();
        return getModelName(SystemTableName::ORGANIZATION)::findOrFail($id);
    }

    /**
     * @param int|null $parentId
     * @return \Exceedone\Exment\Validator\ExmentCustomValidator
     */
    private function validate(?CustomValue $organization, string $code, $parentId)
    {
        $table = CustomTable::getEloquent(SystemTableName::ORGANIZATION);
        return $table->validateValue(['value' => [
            'organization_code' => $code,
            'organization_name' => str_replace('_', ' ', $code),
            'parent_organization' => $parentId,
        ]], $organization, [
            'systemColumn' => true,
            'column_name_prefix' => 'value.',
            'appendKeyName' => false,
            'asApi' => true,
            'validateLock' => false,
        ]);
    }

    /**
     * @param \Exceedone\Exment\Validator\ExmentCustomValidator $validator
     */
    private function messages($validator): string
    {
        $validator->fails();
        return json_encode($validator->getMessages(), JSON_UNESCAPED_UNICODE) ?: '';
    }
}
