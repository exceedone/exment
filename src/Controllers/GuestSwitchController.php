<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * Switch a user to a guest, or a guest to a user (ISS02980, part 3): system administrators only,
 * while the guests are on. Each way has a page that shows what will change first, and asks why.
 */
class GuestSwitchController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('guest.switch.header'), exmtrans('guest.switch.header'), exmtrans('guest.description'), 'fa-exchange');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator() || GuestPolicy::is($user) || !GuestPolicy::enabled()) {
            abort(403);
        }
    }

    /**
     * The login of a user by their mail address or code (the first login of the person).
     */
    protected static function findUser(string $text): ?LoginUser
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $model = getModelName(SystemTableName::USER);
        $user = $model::query()->withoutGlobalScopes()->where(function ($query) use ($text) {
            $query->where(ValueKey::of(SystemTableName::USER, 'email'), $text)->orWhere(ValueKey::of(SystemTableName::USER, 'user_code'), $text);
        })->first();
        if (!isset($user)) {
            return null;
        }
        /** @var LoginUser|null $login */
        $login = LoginUser::query()->where('base_user_id', $user->id)->orderBy('id')->first();
        return $login;
    }

    /**
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function toGuestForm(Request $request, Content $content)
    {
        static::guard();
        $login = static::findUser(strval($request->get('user')));
        if (!isset($login)) {
            admin_toastr(exmtrans('guest.switch.not_found'), 'error');
            return redirect()->to(admin_url('guests'));
        }
        if (GuestPolicy::is($login)) {
            admin_toastr(exmtrans('guest.switch.already_guest'), 'error');
            return redirect()->to(admin_url('guests'));
        }
        $this->AdminContent($content);
        $content->row(view('exment::guest.switch_to_guest', [
            'login' => $login,
            'user' => $login->base_user,
            'inventory' => GuestSwitches::inventory($login),
            'withoutPassword' => GuestSwitches::withoutPassword(intval($login->base_user_id)),
            'choices' => GuestSwitches::CHOICES,
        ]));
        return $content;
    }

    public function toGuest(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'login_user_id' => 'required|integer',
            'reason' => 'required|string|max:2000',
            'guest_until' => 'nullable|date|after:today',
            'company' => 'nullable|string|max:256',
        ]);
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail(intval($request->get('login_user_id')));
        $choices = [];
        foreach (array_keys(GuestSwitches::CHOICES) as $kind) {
            $choices[$kind] = strval($request->get('choice_' . $kind, ''));
        }
        // the user given what is transferred: by mail address or code
        $to = static::findUser(strval($request->get('transfer_to', '')));
        try {
            $until = $request->filled('guest_until') ? Carbon::parse(strval($request->get('guest_until')))->endOfDay() : null;
            $withoutPassword = GuestSwitches::withoutPassword(intval($login->base_user_id));
            GuestSwitches::toGuest($login, strval($request->get('reason')), $until, $choices, $request->get('company'), static::me(),
                isset($to) ? intval($to->base_user_id) : null);
            admin_toastr(exmtrans($withoutPassword ? 'guest.switch.done_to_guest_link' : 'guest.switch.done_to_guest'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('guests'));
    }

    /**
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function toUserForm(Request $request, Content $content, string $id)
    {
        static::guard();
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        if (!GuestPolicy::is($login)) {
            admin_toastr(exmtrans('guest.switch.not_guest'), 'error');
            return redirect()->to(admin_url('guests'));
        }
        $email = strval($login->base_user ? $login->base_user->getValue('email') : '');
        $this->AdminContent($content);
        $content->row(view('exment::guest.switch_to_user', [
            'login' => $login,
            'user' => $login->base_user,
            'profile' => GuestPolicy::profileOf($login),
            'domain' => str_contains($email, '@') ? substr($email, strrpos($email, '@') + 1) : '',
            'roleGroups' => RoleGroup::query()->orderBy('id')->get(),
            'organizations' => getModelName(SystemTableName::ORGANIZATION)::query()->withoutGlobalScopes()->orderBy('id')->get(),
        ]));
        return $content;
    }

    public function toUser(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'reason' => 'required|string|max:2000',
            'role_groups' => 'nullable|array',
            'organizations' => 'nullable|array',
        ]);
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($id);
        try {
            GuestSwitches::toUser($login, strval($request->get('reason')), (array) $request->get('role_groups', []), (array) $request->get('organizations', []),
                boolval($request->get('new_password', false)), static::me());
            admin_toastr(exmtrans('guest.switch.done_to_user'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_url('guests'));
    }

    protected static function me(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }
}
