<?php

/**
 * The tests run on a site whose system tables are in typed columns, as a new 8.0 site makes them (the CI job
 * "systables"; owner 2026-12-18): the database is installed by
 *
 *   php artisan exment:inittest --yes --system-tables-column
 *
 * and this script writes phpunit-systables.xml (phpunit.xml of the host with these files only):
 *
 *   php vendor/exceedone/exment/tests/Support/system-tables-column-suite.php
 *
 * The files are the tests of what reads and writes the users, the organizations, the roles, the comments, the
 * documents, the mail templates and logs, LINE and the safety check: the login and the logout, the passwords and their
 * reset, the two-factor login, the lock, SSO (SAML, OAuth) and LDAP, the guests, the API (me, users, members,
 * comments), the import and export, the archive, the notifications. SystemTablesColumnTest checks that the system
 * tables are typed and that every row follows its JSON; the job runs it again alone after the others.
 * Left out: the tests that reinstall or restore the whole database (they would put back JSON system tables), the
 * installers of LINE and the safety check (they remove and make their tables again), and the tests that add a column
 * to the users inside the transaction of a test (AccountInactivityTest, UserSettingEditableColumnsTest): on a typed
 * table the column is an ALTER TABLE, which ends the transaction on MySQL / MariaDB, so what the test changes after it
 * is kept and breaks the tests that follow (the login users stopped, a column left). SystemTablesColumnAddedColumnTest
 * adds a column to the typed users without a transaction and removes it again.
 */

$tests = getenv('EXMENT_TESTS_DIR') ?: 'vendor/exceedone/exment/tests';
$files = [
    'Feature/SystemTablesColumnTest.php',
    // the page of the conversion never handles a system table
    'Feature/StorageConversionSystemTableTest.php',

    // the login, the passwords, the lock, the two-factor login
    'Feature/LoginLockoutTest.php',
    'Feature/LoginUnlockTest.php',
    'Feature/LoginRehashOnLoginTest.php',
    'Feature/LoginThrottleSettingTest.php',
    'Feature/LoginSettingCoverageTest.php',
    'Feature/LoginHistoryPageTest.php',
    'Feature/AdministratorUserLockTest.php',
    'Feature/ChangePasswordCoverageTest.php',
    'Feature/PasswordChangeRememberTokenTest.php',
    'Feature/PasswordExpiredNoticeTest.php',
    'Feature/PasswordResetFlowTest.php',
    'Feature/PasswordResetSecurityTest.php',
    'Feature/Auth2factorGoogleRouteTest.php',
    'Feature/Auth2factorGraceRememberTest.php',
    'Feature/Auth2factorReverifyTest.php',
    'Feature/Auth2factorSettingsAtOnceTest.php',
    'Feature/Auth2factorThrottleTest.php',
    'Feature/WebApiLoginStepsTest.php',
    'Unit/ThrottlesLoginsTest.php',
    'Unit/TwoFactorLoginMailTest.php',
    'Unit/PasswordPolicyTest.php',
    'Unit/LoginHistoryTest.php',

    // SSO and LDAP: the users made and updated at the login
    'Feature/SsoLoginCoverageTest.php',
    'Feature/SamlAcsResponseCheckTest.php',
    'Feature/SamlEmailVerifiedTest.php',
    'Feature/SamlLogoutTest.php',
    'Feature/SystemAuthSettingCoverageTest.php',
    'Unit/OAuthLoginTest.php',
    'Unit/OAuthEmailVerifiedTest.php',
    'Unit/OAuthAvatarTest.php',
    'Unit/LdapServiceTest.php',
    'Unit/LdapEntryTest.php',

    // the guests
    'Feature/GuestInviteTest.php',
    'Feature/GuestLifecycleTest.php',
    'Feature/GuestPolicyTest.php',
    'Feature/GuestRulesTest.php',
    'Feature/GuestSwitchTest.php',
    'Feature/GuestFixesTest.php',
    'Feature/Guest2factorLoginTest.php',

    // the users, the organizations, the roles
    'Feature/OrganizationIdsForQueryTest.php',
    'Feature/OrganizationParentRuleTest.php',
    'Unit/OrganizationIdsTest.php',
    'Unit/AccessibleUserTest.php',
    'Feature/RoleGroupInlineEditTest.php',
    'Feature/RoleGroupPermissionScopeTest.php',
    'Feature/RoleGroupUserCountTest.php',
    'Feature/RoleGroupsOfMembersTest.php',
    'Feature/UserLocaleTest.php',
    'Feature/InitialsAvatarUserTest.php',
    'Feature/UserRoleMenuLogCoverageTest.php',
    'Feature/UserApiKeyTest.php',
    'Feature/UserApiKeyPageTest.php',
    'Unit/ModelCacheUserIsolationTest.php',

    // the API
    'Feature/ApiAuthTest.php',
    'Feature/ApiUserTest.php',
    'Feature/ApiUsersTest.php',
    'Feature/ApiMemberTest.php',
    'Feature/ApiCommentTest.php',
    'Feature/ApiPasswordGrant2factorTest.php',
    'Feature/OAuthAuthorizationCodeTest.php',
    'Feature/OAuthTokenGuardTest.php',
    'Feature/McpMemberToolsTest.php',

    // the import and export, the comments, the documents
    'Feature/ImportExportTest.php',
    'Feature/ImportCommentFileCommandTest.php',
    'Feature/ExportCommentTest.php',
    'Feature/CommentAuthorOnlyTest.php',
    'Feature/CommentMarkdownTest.php',
    'Unit/CommentMentionTest.php',
    'Feature/DocumentReplaceVersionTest.php',
    'Feature/DataArchiveTest.php',
    'Feature/DataArchiveTableTest.php',

    // the mails and the notifications
    'Feature/MailSendLogUserTest.php',
    'Feature/NotifyTest.php',
    'Feature/NotifyMailDuplicateTest.php',
    'Feature/NotifyParentUserColumnTest.php',
    'Unit/NotifyTest.php',
    'Unit/SendMailReplaceWordsTest.php',
    'Unit/TwoFactorMailWordingTest.php',

    // LINE and the safety check (not their installers)
    'Feature/Line/LineAccountLinkerTest.php',
    'Feature/Line/LineLinkPageTest.php',
    'Feature/Line/LineWebhookTest.php',
    'Feature/Line/LineWorkflowNotifyTest.php',
    'Unit/Line/LineSendLoggerTest.php',
    'Feature/SafetyCheck/SafetyCheckSenderTest.php',
    'Feature/SafetyCheck/SafetyCheckSendProgressTest.php',
    'Feature/SafetyCheck/SafetyCheckWebAnswerTest.php',
    'Feature/SafetyCheck/SafetyCheckAdminPageTest.php',

    // a column added to the users (an ALTER of the typed table: not in a transaction of a test)
    'Feature/SystemTablesColumnAddedColumnTest.php',

    // every admin screen answers (the lists and forms of the users and organizations among them)
    'Feature/AdminScreensSmokeTest.php',
];

$lines = [];
foreach ($files as $file) {
    $path = $tests . '/' . $file;
    if (!is_file($path)) {
        fwrite(STDERR, "not there (left out): $path\n");
        continue;
    }
    $lines[] = '<file>./' . $path . '</file>';
}
$suite = '<testsuites><testsuite name="SystemTablesColumn">' . "\n" . implode("\n", $lines) . "\n</testsuite></testsuites>";
$xml = preg_replace('#<testsuites>.*?</testsuites>#s', $suite, (string) file_get_contents('phpunit.xml'), 1);
file_put_contents('phpunit-systables.xml', $xml);
fwrite(STDERR, 'system tables in typed columns: ' . count($lines) . " files\n");
