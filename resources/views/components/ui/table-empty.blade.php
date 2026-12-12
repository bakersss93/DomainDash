@props(['colspan' => 1])

{{-- Empty row for an <x-ui.table> body: one centred, muted message. Use inside @forelse ... @empty (or a lone <tbody>). --}}
<tr class="ui-table__empty">
    <td colspan="{{ $colspan }}">{{ $slot }}</td>
</tr>
