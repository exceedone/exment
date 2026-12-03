<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Notifications\MicrosoftTeams\MicrosoftTeamsChannel;

/**
 * The channel notify "Microsoft Teams": a Teams workflow (Power Automate) gets a message with an
 * Adaptive Card; the old Office 365 connector keeps getting {title, text}.
 */
class TeamsChannelWorkflowTest extends UnitTestBase
{
    public function testTheAddressOfAWorkflowIsKnown(): void
    {
        $this->assertTrue(MicrosoftTeamsChannel::isWorkflowUrl('https://prod-12.japaneast.logic.azure.com:443/workflows/abc/triggers/manual/paths/invoke?api-version=2016-06-01&sig=x'));
        $this->assertTrue(MicrosoftTeamsChannel::isWorkflowUrl('https://default0123.ab.environment.api.powerplatform.com:443/powerautomate/automations/direct/workflows/abc/triggers/manual/paths/invoke'));
        $this->assertFalse(MicrosoftTeamsChannel::isWorkflowUrl('https://example.webhook.office.com/webhookb2/abc/IncomingWebhook/def/ghi'));
        $this->assertFalse(MicrosoftTeamsChannel::isWorkflowUrl('https://outlook.office.com/webhook/abc'));
        // a host that only contains the name is not a workflow
        $this->assertFalse(MicrosoftTeamsChannel::isWorkflowUrl('https://logic.azure.com.example.test/x'));
        $this->assertFalse(MicrosoftTeamsChannel::isWorkflowUrl('not a url'));
    }

    public function testAWorkflowGetsAnAdaptiveCard(): void
    {
        $json = MicrosoftTeamsChannel::payload('https://prod-1.japaneast.logic.azure.com/workflows/x', 'The title', "First line\nsecond line\n\nNext paragraph");
        $this->assertSame('message', $json['type']);
        $attachment = $json['attachments'][0];
        $this->assertSame('application/vnd.microsoft.card.adaptive', $attachment['contentType']);
        $card = $attachment['content'];
        $this->assertSame('AdaptiveCard', $card['type']);
        $this->assertSame('The title', $card['body'][0]['text']);
        $this->assertSame('Bolder', $card['body'][0]['weight']);
        // the same paragraphs as the personal Teams card: a line of the text is a line in Teams
        $this->assertSame(["First line\n\nsecond line", 'Next paragraph'], array_column(array_slice($card['body'], 1), 'text'));
    }

    public function testAnHtmlBodyLosesItsTags(): void
    {
        $json = MicrosoftTeamsChannel::payload('https://prod-1.japaneast.logic.azure.com/workflows/x', 'T', '<p>Hello <b>world</b></p><p>Bye</p>');
        $texts = array_column(array_slice($json['attachments'][0]['content']['body'], 1), 'text');
        $this->assertSame(["Hello world\n\nBye"], $texts);
    }

    public function testAConnectorKeepsTheOldForm(): void
    {
        $json = MicrosoftTeamsChannel::payload('https://example.webhook.office.com/webhookb2/abc', 'The title', 'The text');
        $this->assertSame(['title' => 'The title', 'text' => 'The text'], $json);
    }
}
