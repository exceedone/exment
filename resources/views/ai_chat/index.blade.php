{{-- the page of the chatbot (ISS03119, stage 3): the conversation is kept by the browser (the tab), the answers are shown as text --}}
<div class="box box-default" data-ai-chat-url="{{ $url }}" data-ai-chat-history="{{ $history }}"
    data-ai-chat-waiting="{{ exmtrans('ai_service.chatbot.waiting') }}"
    data-ai-chat-failed="{{ exmtrans('ai_service.chatbot.failed', ['code' => 'unknown']) }}"
    data-ai-chat-buy="{{ exmtrans('ai_service.buy') }}">
    <style>
        [data-ai-chat-log] { height: 420px; overflow-y: auto; padding: 10px; background: #f9f9f9; border: 1px solid #eee; border-radius: 4px; }
        .exm-ai-chat-item { margin: 6px 0; display: flex; }
        .exm-ai-chat-question { justify-content: flex-end; }
        .exm-ai-chat-text { max-width: 80%; padding: 8px 12px; border-radius: 8px; white-space: pre-wrap; word-break: break-word; }
        .exm-ai-chat-question .exm-ai-chat-text { background: #3c8dbc; color: #fff; }
        .exm-ai-chat-answer .exm-ai-chat-text { background: #fff; border: 1px solid #ddd; }
    </style>
    <div class="box-header with-border">
        <span class="text-muted small" data-ai-chat-via>{{ exmtrans('ai_service.chatbot.via', ['via' => $via]) }}</span>
        <div class="box-tools pull-right">
            <a href="#" class="btn btn-sm btn-default" data-ai-chat-clear><i class="fa fa-eraser" aria-hidden="true"></i> {{ exmtrans('ai_service.chatbot.clear') }}</a>
        </div>
    </div>
    <div class="box-body">
        <div data-ai-chat-log aria-live="polite"></div>
        <p class="text-muted small" style="margin-top:8px">{{ exmtrans('ai_service.chatbot.help', ['count' => $history]) }}</p>
        <form data-ai-chat-form>
            <div class="input-group">
                <textarea class="form-control" rows="2" maxlength="{{ $max }}" placeholder="{{ exmtrans('ai_service.chatbot.placeholder') }}" aria-label="{{ exmtrans('ai_service.chatbot.placeholder') }}"></textarea>
                <span class="input-group-btn">
                    <button type="submit" class="btn btn-primary" style="height:100%"><i class="fa fa-paper-plane" aria-hidden="true"></i> {{ exmtrans('ai_service.chatbot.send') }}</button>
                </span>
            </div>
        </form>
    </div>
</div>
