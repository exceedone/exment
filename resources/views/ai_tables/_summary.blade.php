{{-- The tables AI can see in a few words, with the link to their page (inside .exm-aic). $summary: AiTableAccess::summary(). --}}
<div class="aic-card">
    <div class="aic-head" style="flex-wrap:nowrap">
        <div class="aic-grow">
            <h3>{{ exmtrans('ai_tables.header') }}</h3>
            <p class="aic-sub">{{ exmtrans('ai_tables.description') }}</p>
            @foreach (['write', 'read', 'name'] as $level)
            @if (count($summary[$level]) > 0)
            <p class="aic-sub">{{ $summary['levels'][$level] }}: {{ count($summary[$level]) > 3 ? exmtrans('ai_tables.more', ['name' => implode(', ', array_slice($summary[$level], 0, 3)), 'count' => count($summary[$level]) - 3]) : implode(', ', $summary[$level]) }}</p>
            @endif
            @endforeach
            @if (count($summary['write']) + count($summary['read']) === 0)
            <p class="aic-sub"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> {{ exmtrans('ai_tables.nothing') }}</p>
            @endif
        </div>
        <a class="aic-btn" style="flex:none" href="{{ $summary['url'] }}">{{ exmtrans('ai_tables.change') }}</a>
    </div>
</div>
