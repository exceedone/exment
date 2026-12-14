<?php

namespace Exceedone\Exment\Enums;

class MailKeyName extends EnumBase
{
    public const CREATE_USER = 'create_user';
    public const RESET_PASSWORD = 'reset_password';
    public const RESET_PASSWORD_ADMIN = 'reset_password_admin';
    public const VERIFY_2FACTOR = 'verify_2factor';
    public const VERIFY_2FACTOR_GOOGLE = 'verify_2factor_google';
    public const VERIFY_2FACTOR_SYSTEM = 'verify_2factor_system';
    public const TIME_NOTIFY = 'time_notify';
    public const DATA_SAVED_NOTIFY = 'data_saved_notify';
    public const PASSWORD_NOTIFY = 'password_notify';
    public const PASSWORD_NOTIFY_HEADER = 'password_notify_header';
    public const MAIL_FOOTER = 'mail_footer';
    public const WORKFLOW_NOTIFY = 'workflow_notify';
    public const PUBLICFORM_COMPLETE_USER = 'publicform_complete_user';
    public const PUBLICFORM_COMPLETE_ADMIN = 'publicform_complete_admin';
    public const PUBLICFORM_ERROR = 'publicform_error';
    public const SENDMAIL_ERROR = 'sendmail_error';
    public const SAFETY_CHECK_MAIL = 'safety_check_mail';
    // an issued document sent by mail (ISS02990, S5)
    public const DOCUMENT_DELIVERY = 'document_delivery';
    public const GUEST_INVITE = 'guest_invite';
    // a guest ends soon: to the user who invited them (ISS02980)
    public const GUEST_EXPIRING = 'guest_expiring';
    /** a link to choose a password, for a person switched to a guest who signed in by SSO or LDAP only */
    public const GUEST_PASSWORD = 'guest_password';
    /** the accounts not used (ISS00151): to the person, and the list to the system administrators */
    public const ACCOUNT_INACTIVE = 'account_inactive';
    public const ACCOUNT_INACTIVE_ADMIN = 'account_inactive_admin';
    /** more people past their leaving date than the night stops: nobody stopped (ISS00151) */
    public const ACCOUNT_LEAVE_HELD = 'account_leave_held';
    /** a review of the permissions started: to its reviewers (ISS00151) */
    public const ACCESS_REVIEW = 'access_review';
    public const ACCESS_REVIEW_REMIND = 'access_review_remind';
    /** the alerts of the logs, to the system administrators (ISS00150) */
    public const LOG_ALERTS = 'log_alerts';
    /** the use of AI reached 80% or 100% of its monthly limit, to the system administrators (ISS03119) */
    public const AI_COST_LIMIT = 'ai_cost_limit';
}
