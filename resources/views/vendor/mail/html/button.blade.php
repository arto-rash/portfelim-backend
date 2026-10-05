@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
@php
    $bg = ['primary' => '#4f36dd', 'blue' => '#4f36dd', 'success' => '#16a34a', 'green' => '#16a34a', 'error' => '#dc2626', 'red' => '#dc2626'][$color] ?? '#4f36dd';
@endphp
{{-- One solid fill, painted as a background on both the cell and the link,
     with the size coming from padding. Laravel's stock button builds its
     padding out of thick same-colour borders instead; Gmail's dark mode
     recolours borders and backgrounds differently, so the button turned
     two-tone (dark text block inside a light frame). --}}
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td bgcolor="{{ $bg }}" style="background-color: {{ $bg }}; border-radius: 8px;">
<a href="{{ $url }}" class="button" target="_blank" rel="noopener" style="display: inline-block; padding: 12px 24px; background-color: {{ $bg }}; border-radius: 8px; color: #ffffff; font-weight: 600; text-decoration: none;">{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
