@php
    $state = (string) ($state ?? 'empty');
    $title = (string) ($title ?? match ($state) {
        'loading' => 'Loading traffic data',
        'error' => 'Not available',
        default => 'No traffic seen',
    });
    $message = (string) ($message ?? '');
    $actionLabel = isset($actionLabel) && is_string($actionLabel) ? $actionLabel : null;
    $actionUrl = isset($actionUrl) && is_string($actionUrl) ? $actionUrl : null;
    $role = $state === 'error' ? 'alert' : 'status';
@endphp
<div class="akv-ui-state akv-ui-state--{{ $state }}" role="{{ $role }}" data-akv-ui-state="{{ $state }}">
    <div class="akv-ui-state-title">{{ $title }}</div>
    @if($message !== '')
        <div class="akv-ui-state-msg">{{ $message }}</div>
    @endif
    @if($actionLabel !== null && $actionUrl !== null)
        <a href="{{ $actionUrl }}" class="akv-ui-btn">{{ $actionLabel }}</a>
    @endif
</div>
