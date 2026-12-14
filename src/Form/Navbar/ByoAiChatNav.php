<?php

namespace Exceedone\Exment\Form\Navbar;

use Exceedone\Exment\Services\AiFeatures\ByoAiChat;

/**
 * The button of the chatbot in the header (ISS03119): only while the chatbot is used (off by default).
 */
class ByoAiChatNav
{
    public function __toString()
    {
        try {
            if (!ByoAiChat::enabled()) {
                return '';
            }
        } catch (\Throwable $e) {
            // the header is on every page: without the chatbot, nothing
            return '';
        }
        $url = esc_html(admin_url('byo_ai_chat'));
        $label = esc_html(exmtrans('byo_ai_chat.header'));
        return <<<HTML

<li data-byo-ai-chat-nav>
    <a href="$url" aria-label="$label" title="$label">
        <i class="fa fa-comments" aria-hidden="true"></i>
    </a>
</li>

HTML;
    }
}
