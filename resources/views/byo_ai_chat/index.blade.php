{{-- the page of the chatbot (ISS03119): the conversation is kept by the browser (the tab), the answers are shown as text --}}
<div class="box box-default" data-byo-ai-chat-url="{{ $url }}" data-byo-ai-chat-history="{{ $history }}" data-byo-ai-chat-owner="{{ $owner }}"
    data-byo-ai-chat-waiting="{{ exmtrans('byo_ai_chat.waiting') }}"
    data-byo-ai-chat-failed="{{ exmtrans('byo_ai_feature.errors.api') }}">
    <style>
        [data-byo-ai-chat-log] { height: 420px; overflow-y: auto; padding: 10px; background: #f9f9f9; border: 1px solid #eee; border-radius: 4px; }
        .exm-byo-ai-chat-item { margin: 6px 0; display: flex; }
        .exm-byo-ai-chat-question { justify-content: flex-end; }
        .exm-byo-ai-chat-text { max-width: 80%; padding: 8px 12px; border-radius: 8px; white-space: pre-wrap; word-break: break-word; }
        .exm-byo-ai-chat-question .exm-byo-ai-chat-text { background: #3c8dbc; color: #fff; }
        .exm-byo-ai-chat-answer .exm-byo-ai-chat-text { background: #fff; border: 1px solid #ddd; }
    </style>
    <div class="box-header with-border">
        <div class="box-tools pull-right">
            <a href="#" class="btn btn-sm btn-default" data-byo-ai-chat-clear><i class="fa fa-eraser" aria-hidden="true"></i> {{ exmtrans('byo_ai_chat.clear') }}</a>
        </div>
    </div>
    <div class="box-body">
        <div data-byo-ai-chat-log aria-live="polite"></div>
        <p class="text-muted small" style="margin-top:8px">{{ exmtrans('byo_ai_chat.help', ['count' => $history]) }}</p>
        <form data-byo-ai-chat-form>
            <div class="input-group">
                <textarea class="form-control" rows="2" maxlength="{{ $max }}" placeholder="{{ exmtrans('byo_ai_chat.placeholder') }}" aria-label="{{ exmtrans('byo_ai_chat.placeholder') }}"></textarea>
                <span class="input-group-btn">
                    <button type="submit" class="btn btn-primary" style="height:100%"><i class="fa fa-paper-plane" aria-hidden="true"></i> {{ exmtrans('byo_ai_chat.send') }}</button>
                </span>
            </div>
        </form>
    </div>
</div>
