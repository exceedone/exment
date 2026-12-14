<?php

namespace Exceedone\Exment\Form\Navbar;

use Exceedone\Exment\Services\AiService\AiServiceChatbot;

/**
 * The link to the page of the chatbot in the header (ISS03119, stage 3): only while the chatbot has an
 * AI (off by default).
 */
class AiChatNav
{
    public function __toString()
    {
        try {
            if (!AiServiceChatbot::available()) {
                return '';
            }
        } catch (\Throwable $e) {
            // the header is on every page: without the chatbot, nothing
            return '';
        }
        $url = esc_html(admin_url('ai_chat'));
        $label = esc_html(exmtrans('ai_service.chatbot.header'));
        return <<<HTML

<li data-ai-chat-nav>
    <a href="$url" aria-label="$label" title="$label">
        <i class="fa fa-comments" aria-hidden="true"></i>
    </a>
</li>

HTML;
    }
}
