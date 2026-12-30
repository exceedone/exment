<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Ai\AiCostLimits;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\AiFeatures\ByoAiChat;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The part of the guard page of BYO AI on the cost of AI (ISS03119, AiCostLimits): the banner (the
 * default limit, 80%, 100%), the limits (of the site, of a person, of one request), the prices of
 * the models the settings do not know, and what was used this month. The system administrators
 * only (the page); each save is in the operation log (the request to the page).
 */
trait AiCostFields
{
    /**
     * @return array<string, mixed>
     */
    protected function costValues(): array
    {
        $settings = AiCostLimits::settings();
        $text = fn (?float $value) => is_null($value) ? '' : rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        return [
            'cost_monthly_limit' => $text($settings['monthly_limit']),
            'cost_user_monthly_limit' => $text($settings['user_monthly_limit']),
            'cost_max_cost_per_run' => $text($settings['max_cost_per_run']),
            'cost_max_output_tokens' => is_null($settings['max_output_tokens']) ? '' : strval($settings['max_output_tokens']),
            'cost_site_requests' => strval($settings['site_requests']),
            'cost_site_tokens' => strval($settings['site_tokens']),
            'cost_user_requests' => strval($settings['user_requests']),
            'cost_user_tokens' => strval($settings['user_tokens']),
            'cost_site_daily_requests' => strval($settings['site_daily_requests']),
            'cost_user_daily_requests' => strval($settings['user_daily_requests']),
        ];
    }

    /**
     * The banner of the page: a limit of the site reached (100%), near (80%), the default used, or
     * no limit at all (marked by classes: the description of the form keeps no data attribute).
     */
    public static function costBannerHtml(): string
    {
        try {
            $limit = AiCostLimits::monthlyLimit();
            $totals = AiCostLimits::totals();
            $hasLimit = AiCostLimits::hasSiteLimit();
        } catch (\Throwable $e) {
            return '';
        }
        $percent = AiCostLimits::percent($totals);
        $values = [
            'usage' => AiCostLimits::describe($totals, AiCostLimits::siteLimits()),
            'percent' => $percent,
            'limit' => AiCostLimits::money($limit['limit']),
        ];
        $html = '';
        if (!is_null($percent) && $percent >= 100) {
            $html .= '<div class="alert alert-danger ai-cost-banner ai-cost-banner-reached">' . esc_html(exmtrans('ai_guard.cost.banner_reached', $values)) . '</div>';
        } elseif (!is_null($percent) && $percent >= AiCostLimits::WARN_PERCENT) {
            $html .= '<div class="alert alert-warning ai-cost-banner ai-cost-banner-warning">' . esc_html(exmtrans('ai_guard.cost.banner_warning', $values)) . '</div>';
        }
        // the limit of the cost does not stop a model without a price (counted as 0): said while a limit of the cost is set
        try {
            $unpriced = $limit['limit'] > 0 ? static::costUnpricedModels() : [];
        } catch (\Throwable $e) {
            $unpriced = [];
        }
        if (count($unpriced) > 0) {
            $html .= '<div class="alert alert-warning ai-cost-banner ai-cost-banner-no-price">' . esc_html(exmtrans('ai_guard.cost.banner_no_price', ['models' => implode(', ', $unpriced)])) . '</div>';
        }
        if ($limit['source'] === AiCostLimits::SOURCE_DEFAULT) {
            $html .= '<div class="alert alert-info ai-cost-banner ai-cost-banner-default">' . esc_html(exmtrans('ai_guard.cost.banner_default', $values)) . '</div>';
        } elseif (!$hasLimit) {
            $html .= '<div class="alert alert-warning ai-cost-banner ai-cost-banner-unlimited">' . esc_html(exmtrans('ai_guard.cost.banner_unlimited')) . '</div>';
        }
        return $html;
    }

    /**
     * The models set to be used now (of the AI agents, of AI-OCR, of the chatbot) that have no
     * price, neither in the settings nor on the screen: their cost is counted as 0, so the limit of
     * the cost does not stop them. None for an AI inside (localhost, a private address: a local
     * LLM is not paid by the token).
     *
     * @return array<int, string>
     */
    public static function costUnpricedModels(): array
    {
        $provider = AiProviders::providerName();
        if (in_array($provider, AiProviders::PROVIDERS, true) && AiProviders::dataUse($provider)[0] === AiProviders::DATA_INTERNAL) {
            return [];
        }
        $models = [];
        foreach ([AiProviders::model($provider), ByoAiOcr::model(), ByoAiChat::model()] as $model) {
            if ($model !== '' && !in_array($model, $models, true) && is_null(AiCostLimits::pricesOf($model))) {
                $models[] = $model;
            }
        }
        return $models;
    }

    protected function setCostFields(WidgetForm $form): void
    {
        $limit = AiCostLimits::monthlyLimit();
        $form->exmheader(exmtrans('ai_guard.cost.header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('ai_guard.cost.help'))
            . '<br><strong>' . esc_html(exmtrans('ai_guard.cost.now', [
                'limit' => $limit['limit'] > 0 ? AiCostLimits::money($limit['limit']) : exmtrans('ai_guard.cost.unlimited'),
                'source' => exmtrans('ai_guard.cost.sources.' . $limit['source']),
            ])) . '</strong>');
        $amount = ['type' => 'number', 'step' => '0.01', 'min' => '0', 'max' => strval(intval(AiCostLimits::MAX_AMOUNT))];
        $form->text('cost_monthly_limit', exmtrans('ai_guard.cost.monthly_limit'))
            ->attribute($amount + ['placeholder' => strval(AiCostLimits::DEFAULT_MONTHLY_LIMIT)])
            ->help(exmtrans('ai_guard.cost.help_monthly_limit', ['default' => AiCostLimits::DEFAULT_MONTHLY_LIMIT, 'warn' => AiCostLimits::WARN_PERCENT]));
        $form->text('cost_user_monthly_limit', exmtrans('ai_guard.cost.user_monthly_limit'))
            ->attribute($amount)
            ->default('0')
            ->help(exmtrans('ai_guard.cost.help_user_monthly_limit'));
        $envCost = max(0.0, floatval(config('exment.ai_agent.max_cost_per_run', 0)));
        // the counts: also the models without a price (a local LLM)
        $count = ['type' => 'number', 'step' => '1', 'min' => '0'];
        foreach (['site_requests', 'site_tokens', 'user_requests', 'user_tokens'] as $key) {
            $form->text('cost_' . $key, exmtrans('ai_guard.cost.' . $key))
                ->attribute($count)
                ->default('0')
                ->help(exmtrans('ai_guard.cost.help_counts'));
        }
        // the requests of one day (0: none, the default)
        foreach (['site_daily_requests', 'user_daily_requests'] as $key) {
            $form->text('cost_' . $key, exmtrans('ai_guard.cost.' . $key))
                ->attribute($count)
                ->default('0')
                ->help(exmtrans('ai_guard.cost.help_daily_requests'));
        }
        $form->text('cost_max_cost_per_run', exmtrans('ai_guard.cost.max_cost_per_run'))
            ->attribute($amount)
            ->help(exmtrans('ai_guard.cost.help_max_cost_per_run', ['value' => $envCost > 0 ? AiCostLimits::money($envCost) : exmtrans('ai_guard.cost.unlimited')]));
        $form->text('cost_max_output_tokens', exmtrans('ai_guard.cost.max_output_tokens'))
            ->attribute(['type' => 'number', 'step' => '1', 'min' => '1', 'max' => '1000000'])
            ->help(exmtrans('ai_guard.cost.help_max_output_tokens', ['value' => max(1, intval(config('exment.ai_agent.max_output_tokens', 16000)))]));
        $form->html(static::costPricesHtml(), esc_html(exmtrans('ai_guard.cost.prices')));
        $form->descriptionHtml('<div class="alert alert-info" style="margin-bottom:0">' . esc_html(exmtrans('ai_guard.cost.estimate')) . '</div>');
    }

    /**
     * The prices of the models the settings do not know: those saved, those used this month
     * without a price, and empty rows to add one.
     */
    public static function costPricesHtml(): string
    {
        $saved = AiCostLimits::settings()['prices'];
        $rows = $saved;
        try {
            foreach (AiCostLimits::usage()['models'] as $model => $sum) {
                $model = strval($model);
                if (!isset($rows[$model]) && AiCostLimits::validModel($model) && is_null(AiProviders::prices($model))) {
                    $rows[$model] = null;
                }
            }
        } catch (\Throwable $e) {
            // only the prices saved
        }
        $rows = array_slice($rows, 0, AiCostLimits::MAX_PRICES, true);
        foreach (['', ' ', '  '] as $empty) {
            $rows[$empty] = null;
        }
        $html = '<table class="table table-condensed" data-ai-cost-prices style="max-width:600px"><thead><tr>'
            . '<th>' . esc_html(exmtrans('ai_guard.cost.price_model')) . '</th>'
            . '<th>' . esc_html(exmtrans('ai_guard.cost.price_input')) . '</th>'
            . '<th>' . esc_html(exmtrans('ai_guard.cost.price_output')) . '</th></tr></thead><tbody>';
        $index = 0;
        foreach ($rows as $model => $price) {
            $model = trim(strval($model));
            $name = 'cost_prices[' . $index . ']';
            $number = fn (string $key) => '<input type="number" step="0.0001" min="0" class="form-control input-sm" name="' . esc_html($name . '[' . $key . ']') . '" value="'
                . esc_html(is_array($price) ? strval($price[$key]) : '') . '" aria-label="' . esc_html(exmtrans('ai_guard.cost.price_' . $key)) . '">';
            $html .= '<tr><td><input type="text" class="form-control input-sm" maxlength="100" name="' . esc_html($name . '[model]') . '" value="' . esc_html($model) . '"></td>'
                . '<td>' . $number('input') . '</td><td>' . $number('output') . '</td></tr>';
            $index++;
        }
        $html .= '</tbody></table><span class="help-block"><i class="fa fa-info-circle"></i>&nbsp;' . esc_html(exmtrans('ai_guard.cost.help_prices')) . '</span>';
        return $html;
    }

    /**
     * Save the part of the cost, or the errors of the fields.
     *
     * @return array<string, string>|null
     */
    protected function saveCost(Request $request): ?array
    {
        if (!$request->has('cost_monthly_limit')) {
            return null;
        }
        $errors = [];
        $amount = function (string $key, bool $nullable) use ($request, &$errors): ?float {
            $value = trim(strval($request->get($key)));
            if ($value === '') {
                return $nullable ? null : 0.0;
            }
            if (!is_numeric($value) || floatval($value) < 0 || floatval($value) > AiCostLimits::MAX_AMOUNT) {
                $errors[$key] = strval(exmtrans('ai_guard.cost.invalid'));
                return null;
            }
            return floatval($value);
        };
        $monthly = $amount('cost_monthly_limit', true);
        $user = $amount('cost_user_monthly_limit', false) ?? 0.0;
        $perRun = $amount('cost_max_cost_per_run', true);
        $tokens = trim(strval($request->get('cost_max_output_tokens')));
        if ($tokens !== '' && (preg_match('/\A\d+\z/', $tokens) !== 1 || intval($tokens) < 1 || intval($tokens) > 1000000)) {
            $errors['cost_max_output_tokens'] = strval(exmtrans('ai_guard.cost.invalid'));
        }
        $counts = [];
        foreach (['site_requests', 'site_tokens', 'user_requests', 'user_tokens', 'site_daily_requests', 'user_daily_requests'] as $key) {
            $value = trim(strval($request->get('cost_' . $key)));
            if ($value !== '' && preg_match('/\A\d{1,15}\z/', $value) !== 1) {
                $errors['cost_' . $key] = strval(exmtrans('ai_guard.cost.invalid'));
            }
            $counts[$key] = intval($value);
        }
        $prices = [];
        foreach ((array)$request->get('cost_prices', []) as $row) {
            $model = is_array($row) ? trim(strval($row['model'] ?? '')) : '';
            if ($model === '' || !AiCostLimits::validModel($model)) {
                continue;
            }
            $input = trim(strval($row['input'] ?? ''));
            $output = trim(strval($row['output'] ?? ''));
            if ($input === '' && $output === '') {
                continue;
            }
            if (!is_numeric($input === '' ? '0' : $input) || !is_numeric($output === '' ? '0' : $output) || floatval($input) < 0 || floatval($output) < 0) {
                $errors['cost_prices'] = strval(exmtrans('ai_guard.cost.invalid'));
                continue;
            }
            $prices[$model] = ['input' => floatval($input), 'output' => floatval($output)];
        }
        if (count($errors) > 0) {
            return $errors;
        }
        AiCostLimits::save([
            'monthly_limit' => $monthly,
            'user_monthly_limit' => $user,
            'max_cost_per_run' => $perRun,
            'max_output_tokens' => $tokens === '' ? null : intval($tokens),
            'prices' => $prices,
        ] + $counts);
        return null;
    }

    /**
     * What was used this month: the total against the limit, by feature, by person, by model.
     */
    public static function costUsageHtml(): string
    {
        try {
            $usage = AiCostLimits::usage();
            $limits = AiCostLimits::siteLimits();
        } catch (\Throwable $e) {
            return '';
        }
        $note = '<p class="text-muted small">' . esc_html(exmtrans('ai_guard.cost.estimate')) . '</p>';
        $total = $usage['total'];
        // against every limit of the site; the percent of the one it is nearest to (as the banner)
        $totals = ['cost' => $total['cost'], 'requests' => $total['requests'], 'tokens' => $total['input'] + $total['output']];
        $nearest = AiCostLimits::nearest($totals);
        $html = '<div data-ai-cost-usage><p><strong>' . esc_html(exmtrans('ai_guard.cost.usage_total')) . ':</strong> '
            . esc_html(AiCostLimits::describe($totals, $limits))
            . '<br><span data-ai-cost-nearest>' . esc_html(is_null($nearest)
                ? exmtrans('ai_guard.cost.unlimited')
                : exmtrans('ai_guard.cost.nearest', ['limit' => exmtrans('ai_guard.cost.limit_names.' . $nearest['key']), 'percent' => $nearest['percent']]))
            . '</span></p>';
        if ($total['requests'] === 0) {
            return $html . '<p>' . esc_html(exmtrans('ai_guard.cost.none')) . '</p>' . $note . '</div>';
        }
        $head = fn (string $first) => '<table class="table table-condensed table-striped" style="max-width:900px"><thead><tr><th>' . esc_html($first) . '</th>'
            . '<th class="text-right">' . esc_html(exmtrans('ai_guard.cost.requests')) . '</th>'
            . '<th class="text-right">' . esc_html(exmtrans('ai_guard.cost.input_tokens')) . '</th>'
            . '<th class="text-right">' . esc_html(exmtrans('ai_guard.cost.output_tokens')) . '</th>'
            . '<th class="text-right">' . esc_html(exmtrans('ai_guard.cost.cost')) . '</th></tr></thead><tbody>';
        $line = fn (string $label, array $sum, string $more = '') => '<tr><td>' . esc_html($label) . $more . '</td>'
            . '<td class="text-right">' . number_format($sum['requests']) . '</td>'
            . '<td class="text-right">' . number_format($sum['input']) . '</td>'
            . '<td class="text-right">' . number_format($sum['output']) . '</td>'
            . '<td class="text-right">' . esc_html(AiCostLimits::money($sum['cost'])) . '</td></tr>';

        $names = [
            AiCostLimits::FEATURE_AGENT => strval(exmtrans('ai_guard.cost.feature_agent')),
            AiCostLimits::FEATURE_OCR => strval(exmtrans('byo_ai_feature.features.ocr')),
            AiCostLimits::FEATURE_CHAT => strval(exmtrans('byo_ai_feature.features.chat')),
        ];
        $html .= $head(strval(exmtrans('ai_guard.cost.usage_feature')));
        foreach ($usage['features'] as $feature => $sum) {
            $html .= $line($names[$feature] ?? strval($feature), $sum);
        }
        $html .= $line(strval(exmtrans('ai_guard.cost.usage_total')), $total) . '</tbody></table>';

        $html .= $head(strval(exmtrans('ai_guard.cost.usage_user', ['count' => count($usage['users'])])));
        foreach ($usage['users'] as $userId => $sum) {
            $html .= $line(AiGuard::userName(intval($userId)), $sum);
        }
        $html .= '</tbody></table>';

        $html .= $head(strval(exmtrans('ai_guard.cost.usage_model')));
        foreach ($usage['models'] as $model => $sum) {
            $html .= $line($model === '' ? '-' : strval($model), $sum, $sum['priced'] ? '' : ' <small class="text-warning">' . esc_html(exmtrans('ai_provider.paren', ['text' => strval(exmtrans('ai_guard.cost.no_price'))])) . '</small>');
        }
        $html .= '</tbody></table>';
        return $html . $note . '</div>';
    }
}
