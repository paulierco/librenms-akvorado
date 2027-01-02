@php
    $akvLayoutPreview = !empty($data['layoutPreview']) ? (string) ($data['layout'] ?? '') : (!empty($layoutPreview) ? (string) ($layout ?? '') : '');
@endphp
@if(in_array($akvLayoutPreview, ['classic', 'option_a', 'option_b'], true))
    <input type="hidden" name="layout" value="{{ $akvLayoutPreview }}">
@endif
