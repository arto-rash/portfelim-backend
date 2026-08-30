@props(['url'])
<tr>
<td class="header">
{{-- The marketing site, not APP_URL: APP_URL is the API host, and nobody
     tapping a logo in a mail wants a JSON error page. --}}
<a href="https://jabish.az" style="display: inline-block; text-decoration: none;">
<img src="https://jabish.az/brand/app-icon-192-r2.png" width="48" height="48" alt="Jabish" style="width: 48px; height: 48px; border-radius: 12px; display: block; margin: 0 auto 8px;">
<span style="display: block; text-align: center; font-size: 19px; font-weight: bold; color: #0f172a;">{{ trim($slot) }}</span>
</a>
</td>
</tr>
