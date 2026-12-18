<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Auth\HasPermissions;
use Exceedone\Exment\Providers\LoginUserProvider;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use ExmentAdminCore\Admin\Traits\AdminBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\HasApiTokens;
use Illuminate\Support\Facades\Storage;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Enums\MailKeyName;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @phpstan-consistent-constructor
 * @property mixed $password
 * @property mixed $login_provider
 * @property mixed $password_reset_flg
 * @property mixed $base_user_id
 * @property mixed $avatar
 * @property mixed $base_user
 * @property mixed $created_at
 * @property mixed $updated_at
 * @property mixed $suspended_at
 * @method static \Illuminate\Database\Query\Builder whereNull($columns, $boolean = 'and', $not = false)
 */
class LoginUser extends ModelBase implements \Illuminate\Contracts\Auth\Authenticatable, \Illuminate\Contracts\Auth\CanResetPassword, \Laravel\Passport\Contracts\OAuthenticatable
{
    use AdminBuilder;
    use HasPermissions;
    use HasApiTokens;

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    /**
     * send password
     */

    // @phpstan-ignore-next-line
    protected $send_password = null;

    /**
     * is change password
     */

    // @phpstan-ignore-next-line
    protected $changePassword = false;

    /**
     * taale "user"
     */

    // @phpstan-ignore-next-line
    public function base_user(): BelongsTo
    {
        return $this->belongsTo(getModelName(SystemTableName::USER), 'base_user_id');
    }


    // @phpstan-ignore-next-line
    public function getUserNameAttribute()
    {
        return $this->base_user->value['user_name'] ?? null;
    }

    // @phpstan-ignore-next-line
    public function getUserCodeAttribute()
    {
        return $this->base_user->value['user_code'] ?? null;
    }

    // @phpstan-ignore-next-line
    public function getEmailAttribute()
    {
        return $this->base_user->value['email'] ?? null;
    }


    // @phpstan-ignore-next-line
    public function getNameAttribute()
    {
        return $this->base_user->value['user_name'] ?? null;
    }

    /**
     * Get header user info.
     *
     * @return string
     */
    public function getHeaderInfo()
    {
        // The base user record can be missing while the login account is still usable:
        // it is soft-deleted from another session, or it was never linked (ex. sso provisioning).
        // This partial is rendered on every admin screen, so dereferencing it here would take
        // the whole back office down with a 500 instead of only hiding the header info.
        $base_user = $this->base_user;
        if (!isset($base_user)) {
            return '';
        }

        $headers = [];
        foreach (System::header_user_info() as $field) {
            if ($field == SystemColumn::CREATED_AT) {
                $title = exmtrans('common.created_at');
                // in the time zone of the user (ISS02835)
                $value = \Exceedone\Exment\Services\UserTimezone::display($base_user->created_at);
            } else {
                /** @var CustomColumn|null $column */
                $column = CustomColumn::find($field);
                if (!isset($column)) {
                    continue;
                }
                $title = $column->column_view_name;
                $value = $base_user->getValue($column->column_name, true);
            }
            if (is_array($value)) {
                $value = implode(exmtrans('common.separate_word'), $value);
            }
            // the header prints this as HTML; the names and values are text a user may write
            $headers[] = exmtrans('common.format_keyvalue', esc_html($title), esc_html($value));
        }
        return implode('<br />', $headers);
    }

    /**
     * Get avatar attribute.
     *
     * @param string $avatar
     *
     * @return string
     */
    public function getDisplayAvatarAttribute($avatar = null)
    {
        $avatar = $this->avatar;
        if ($avatar) {
            return Storage::disk(config('admin.upload.disk'))->url($avatar);
        }
        // without one: the initials of the user's name, as ExmentPM draws them
        $base = $this->base_user;
        if (isset($base)) {
            return \Exceedone\Exment\Services\InitialsAvatar::url(strval($base->getLabel()));
        }
        return asset(Define::USER_IMAGE_LINK);
    }

    /**
     * Get organizations user joined.
     * ONLY JOIN. not contains upper and downer.
     * @return mixed
     */
    public function belong_organizations()
    {
        return $this->base_user->belong_organizations();
    }



    // @phpstan-ignore-next-line
    public function isLoginProvider()
    {
        return !is_nullorempty($this->login_provider);
    }


    /**
     * The user provider of the passport guards ("exment-auth", see Middleware\Initialize).
     * Passport 13's HasApiTokens::tokens() looks it up among "eloquent" providers only and
     * throws for Exment's custom driver.
     *
     * @return string
     */
    public function getProviderName(): string
    {
        return 'exment-auth';
    }

    // @phpstan-ignore-next-line
    public function findForPassport($username, #[\SensitiveParameter] $credentials = [])
    {
        // Passport 13 passes the OAuth client entity as the second argument;
        // Exment's own LDAP password grant passes an array of credentials.
        $credentials = is_array($credentials) ? $credentials : [];
        return LoginUserProvider::RetrieveByCredential(array_merge(['username' => $username], $credentials));
    }


    // @phpstan-ignore-next-line
    public function validateForPassportPasswordGrant(#[\SensitiveParameter] $password, #[\SensitiveParameter] $credentials = [])
    {
        $credentials = is_array($credentials) ? $credentials : [];
        return LoginUserProvider::ValidateCredential($this, array_merge(['password' => $password], $credentials));
    }

    /**
     * set sendPassword param
     */

    // @phpstan-ignore-next-line
    public function sendPassword($sendPassword)
    {
        $this->send_password = $sendPassword;

        return $this;
    }

    /**
     * Get User Model's ID
     * "This function name defines Custom value's user and login user. But this function always return Custom value's user
     *
     * @return string|int
     */
    public function getUserId()
    {
        return $this->base_user_id;
    }

    /**
     * send Password
     */
    protected function send(bool $is_newuser): ?MailSender
    {
        if (!isset($this->send_password)) {
            return null;
        }
        $user = $this->base_user;
        $prms = [];
        $prms['user'] = $this->base_user->value;
        $prms['user']['password'] = $this->send_password;
        $sender = MailSender::make($is_newuser ? MailKeyName::CREATE_USER : MailKeyName::RESET_PASSWORD_ADMIN, $user)
            ->prms($prms)
            ->user($user)
            ->disableHistoryBody();
        $sender->send();

        return $sender;
    }

    /**
     * get value from user setting table
     */

    // @phpstan-ignore-next-line
    public function getSettingValue($key, $default = null)
    {
        if (is_null($this->base_user_id)) {
            return $default;
        }
        // get settings from settion
        $settings = System::requestSession("user_setting", function () {
            $usersetting = UserSetting::firstOrCreate(['base_user_id' => $this->getUserId()]);
            $settings = $usersetting->settings ?? [];
            return $settings;
        });

        return array_get($settings, $key) ?? $default;

        // $settings = Session::get("user_setting.$key");
        // // if empty, get User Setting table
        // if (!isset($settings)) {
        //     $usersetting = UserSetting::firstOrCreate(['base_user_id' => $this->base_user->id]);
        //     $settings = $usersetting->settings ?? [];
        // }
        // return array_get($settings, $key) ?? $default;
    }


    // @phpstan-ignore-next-line
    public function setSettingValue($key, $value)
    {
        if (is_null($this->base_user)) {
            return null;
        }
        // set User Setting table
        /** @var UserSetting $userSetting */
        $userSetting = UserSetting::firstOrCreate(['base_user_id' => $this->getUserId()]);
        $settings = $userSetting->settings;
        if (!isset($settings)) {
            $settings = [];
        }
        // set value
        array_set($settings, $key, $value);
        $userSetting->settings = $settings;
        $userSetting->saveOrFail();

        // set settings from settion
        System::clearRequestSession("user_setting");
    }

    /**
     * Clear setting value
     *
     * @param string $key
     * @return UserSetting|null
     * @throws \Throwable
     */
    public function forgetSettingValue($key)
    {
        if (is_null($this->base_user)) {
            return null;
        }
        // set User Setting table
        /** @var UserSetting $userSetting */
        $userSetting = UserSetting::firstOrCreate(['base_user_id' => $this->getUserId()]);
        $userSetting->forgetSetting($key);
        $userSetting->saveOrFail();

        // set settings from settion
        System::clearRequestSession("user_setting");

        return $userSetting;
    }


    // @phpstan-ignore-next-line
    protected function setBcryptPassword()
    {
        $password = $this->password;
        $original = $this->getRawOriginal('password');

        if (!isset($password)) {
            return;
        }

        if ($password == $original) {
            return;
        }

        if (isset($original) && Hash::check($password, $original)) {
            $this->password = $original;
        } else {
            $this->password = bcrypt($password);

            // only default login
            if (!isset($this->login_provider)) {
                $this->changePassword = true;
            }
        }
    }

    protected static function boot()
    {
        parent::boot();

        // a login made for a person who has others (SSO, LDAP, OAuth): what the person is goes with
        // it (a guest, ISS02980)
        static::creating(function ($model) {
            \Exceedone\Exment\Services\Guest\GuestPolicy::inheritPerson($model);
            // a stopped person (ISS00151)
            \Exceedone\Exment\Services\AccountSuspensions::inheritPerson($model);
        });

        static::saving(function ($model) {
            $model->setBcryptPassword();

            // A "remember me" cookie is checked only against remember_token, not against the password.
            // Renew the token when the password changes, so that the cookies issued before no longer sign in.
            if ($model->exists && $model->isDirty('password')) {
                $model->setRememberToken(Str::random(60));
            }
        });

        static::saved(function ($model) {
            // a new password: the browsers remembered for the 2-step verification ask for a code again
            if ($model->wasChanged('password')) {
                \Exceedone\Exment\Services\Auth2factor\RememberedDevices::forgetLogin(intval($model->id));
            }
            if ($model->changePassword) {
                // save password history
                PasswordHistory::create([
                    'login_user_id' => $model->id,
                    'password' => $model->password
                ]);
            }
        });

        static::created(function ($model) {
            $model->send(true);
        });
        static::updated(function ($model) {
            $model->send(false);
        });
    }
}
