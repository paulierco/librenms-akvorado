@foreach(array_diff_key($settings, ['who_by' => true]) as $key => $value)
    <input type="hidden" name="settings[{{ $key }}]" value="{{ $value }}" @if($key === 'section') data-akv-current-section @endif>
@endforeach
<input type="hidden" name="settings[who_by]" value="{{ ($settings['who_by'] ?? '') === 'destination' ? 'destination' : '' }}" data-akv-current-who-by @if(($settings['who_by'] ?? '') !== 'destination') disabled @endif>
