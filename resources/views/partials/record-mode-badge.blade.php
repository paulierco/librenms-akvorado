{{-- Shared counting-mode badge & multi-exporter mixed-settings notice (uses fast data-akv-tip tooltip, never duplicate native title). --}}
@if(!empty($summary) && is_array($summary))
    @if(!empty($summary['mixed']) && !empty($summary['notice']))
        <div class="akv-mixed-mode-bar" role="status">
            <i class="fa fa-info-circle" aria-hidden="true"></i>
            <span>{{ $summary['notice'] }}</span>
            @if(!empty($summary['tooltip']))
                <span class="akv-help-tip" tabindex="0" role="button" data-akv-tip="{{ $summary['tooltip'] }}" aria-label="{{ $summary['tooltip'] }}">?</span>
            @endif
        </div>
    @elseif(!empty($summary['label']))
        <div style="margin:6px 0 8px">
            <span class="akv-count-badge" tabindex="0" role="note" @if(!empty($summary['tooltip'])) data-akv-tip="{{ $summary['tooltip'] }}" data-akv-tip-tap="1" aria-description="{{ $summary['tooltip'] }}" @endif>{{ $summary['label'] }}</span>
        </div>
    @endif
@elseif(!empty($label))
    <span class="akv-count-badge" tabindex="0" role="note" @if(!empty($tooltip)) data-akv-tip="{{ $tooltip }}" data-akv-tip-tap="1" aria-description="{{ $tooltip }}" @endif>{{ $label }}</span>
@endif
