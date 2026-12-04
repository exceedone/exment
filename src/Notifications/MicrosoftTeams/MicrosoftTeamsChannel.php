<?php

namespace Exceedone\Exment\Notifications\MicrosoftTeams;

use Exceedone\Exment\Jobs\MicrosoftTeamsJob;
use Exceedone\Exment\Notifications\TeamsWorkflowSender;
use Illuminate\Notifications\Notification;
use GuzzleHttp\Client as HttpClient;

class MicrosoftTeamsChannel
{
    /**
     * The HTTP client instance.
     *
     * @var \GuzzleHttp\Client
     */
    protected $http;

    /**
     * Create a new Slack channel instance.
     *
     * @param  \GuzzleHttp\Client  $http
     * @return void
     */
    public function __construct(HttpClient $http)
    {
        $this->http = $http;
    }
    /**
     * Notify
     *
     * @param  mixed  $notifiable
     * @param  Notification  $notification
     * @return void
     */
    public function send($notifiable, Notification $notification)
    {
        if (! $url = $notifiable->routeNotificationFor('microsoft_teams', $notification)) {
            return;
        }

        $this->http->post($url, $this->buildJsonPayload(
            // @phpstan-ignore-next-line
            $notification->toChat($notifiable),
            strval($url)
        ));
    }

    /**
     * Build up a JSON payload for the Teams webhook.
     *
     * @param mixed $message
     * @param string $url the address it is posted to
     * @return array<string, mixed>
     */
    protected function buildJsonPayload($message, string $url = '')
    {
        return [
            'json' => static::payload($url, strval($message->title), strval($message->content)),
            // the URL was checked (WebhookUrlGuard); a redirect is not followed elsewhere
            'allow_redirects' => false,
            'timeout' => 30,
        ];
    }

    /**
     * The JSON for the address. A Teams workflow ("When a Teams webhook request is received",
     * Power Automate) takes a message with an Adaptive Card; the old Office 365 connector
     * (Incoming Webhook, being retired by Microsoft) takes {title, text}. Both keep working.
     *
     * @return array<string, mixed>
     */
    public static function payload(string $url, string $title, string $text): array
    {
        if (!static::isWorkflowUrl($url)) {
            return [
                'title' => $title,
                'text' => $text,
            ];
        }

        $items = [[
            'type' => 'TextBlock',
            'text' => $title,
            'weight' => 'Bolder',
            'size' => 'Medium',
            'wrap' => true,
        ]];
        foreach (TeamsWorkflowSender::paragraphs($text) as $paragraph) {
            $items[] = ['type' => 'TextBlock', 'text' => $paragraph, 'wrap' => true];
        }
        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $items,
                ],
            ]],
        ];
    }

    /**
     * Whether the address is a Teams workflow (Power Automate / Logic Apps), not an Office 365 connector.
     */
    public static function isWorkflowUrl(string $url): bool
    {
        $host = strtolower(strval(parse_url($url, PHP_URL_HOST)));
        if ($host === '') {
            return false;
        }
        foreach (['.logic.azure.com', '.powerplatform.com', '.powerautomate.com', '.flow.microsoft.com'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        return false;
    }
}
