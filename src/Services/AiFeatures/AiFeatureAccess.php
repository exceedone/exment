<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Services\Features;

/**
 * Who may use each feature that gives data to an AI (ISS03119), as the page of the guard of BYO AI
 * shows it. Decided in Feature management, as every feature: off until a system administrator turns
 * it on; when on, all the users of the site, or the users of the role groups chosen (none chosen:
 * the system administrators only, who always may). The AI workers are not here: what they do is
 * decided by the system administrators (their settings, the steps of the workflows), not by the
 * person who uses them.
 */
class AiFeatureAccess
{
    /** The features shown (the person who uses them chooses what goes to the AI). */
    public const FEATURES = [Features::BYO_AI_OCR, Features::BYO_AI_CHAT, Features::MCP];

    public const ALL = 'all';
    public const ADMINS = 'admins';
    public const GROUPS = 'groups';

    /**
     * The state of a feature: on (null), or why not (locked, off, requires: Features::reason), and
     * who may use it (all, admins, groups) with the names of the role groups.
     *
     * @return array{reason: string|null, who: string, groups: array<int, string>}
     */
    public static function of(string $key): array
    {
        $reason = Features::reason($key);
        $groups = Features::setting($key)['role_groups'];
        if (is_null($groups)) {
            return ['reason' => $reason, 'who' => static::ALL, 'groups' => []];
        }
        $names = [];
        foreach ($groups as $id) {
            $group = RoleGroup::query()->find($id);
            if ($group instanceof RoleGroup) {
                $names[] = strval($group->role_group_view_name);
            }
        }
        return ['reason' => $reason, 'who' => count($names) > 0 ? static::GROUPS : static::ADMINS, 'groups' => $names];
    }

    /**
     * The table of the page.
     */
    public static function html(): string
    {
        $html = '<p class="text-muted small">' . esc_html(exmtrans('byo_ai_security.access.help')) . '</p>'
            . '<table class="table table-condensed" data-ai-feature-access><thead><tr>'
            . '<th>' . esc_html(exmtrans('byo_ai_security.access.feature')) . '</th>'
            . '<th>' . esc_html(exmtrans('byo_ai_security.access.state')) . '</th>'
            . '<th>' . esc_html(exmtrans('byo_ai_security.access.who')) . '</th>'
            . '</tr></thead><tbody>';
        foreach (static::FEATURES as $key) {
            $state = static::of($key);
            $label = Features::label($key);
            $who = $state['who'] === static::GROUPS
                ? strval(exmtrans('byo_ai_security.access.groups', ['groups' => implode(', ', $state['groups'])]))
                : strval(exmtrans('byo_ai_security.access.' . $state['who']));
            $html .= '<tr data-ai-feature-access-key="' . esc_html($key) . '">'
                . '<td>' . esc_html($label) . '</td>'
                . '<td>' . esc_html(strval(exmtrans('byo_ai_security.access.states.' . ($state['reason'] ?? 'on')))) . '</td>'
                . '<td>' . esc_html(is_null($state['reason']) ? $who : '-') . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>'
            . '<a href="' . esc_html(admin_url('feature')) . '"><i class="fa fa-toggle-on" aria-hidden="true"></i> ' . esc_html(exmtrans('byo_ai_security.access.open')) . '</a>';
    }
}
