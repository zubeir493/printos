<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Job Ticket {{ $ticket['number'] }}</title>
<style>
@page { margin: 8mm; }
body { font: 9pt "DejaVu Sans", sans-serif; color: #101010; margin: 0; }
h1 { font-size: 17pt; margin: 0; }
h2 { font-size: 10pt; margin: 4mm 0 1mm; }
table { border-collapse: collapse; width: 100%; }
th, td { border: .65pt solid #333; text-align: left; padding: 1.4mm; vertical-align: top; word-wrap: break-word; }
th { background: #eee; font-size: 7pt; }
tr { page-break-inside: avoid; }
.header { margin-bottom: 3mm; }
.header td { border: 0; padding: 0; }
.press { table-layout: fixed; font-size: 8pt; }
.sign td { height: 14mm; width: 33.33%; }
</style>
</head>
<body>
<table class="header"><tr><td>
Job Ticket
<h1>{{ $ticket['number'] }}</h1>
<b>{{ $ticket['name'] }}</b><br>
{{ $ticket['customer'] }} @if($ticket['code']) · #{{ $ticket['code'] }} @endif
</td><td style="width:22mm"><img width="78" height="78" src="{{ $ticket['qr'] }}" alt="Job QR"></td></tr></table>
<table>
<tr><th>Due date</th><th>Priority</th><th>Finished qty</th><th>Finished size</th></tr>
<tr><td>{{ $ticket['due'] ?? '—' }}</td><td>{{ $ticket['priority'] }}</td><td>{{ $ticket['quantity'] }}</td><td>{{ $ticket['size'] ?? '—' }}</td></tr>
</table>
<h2>Material &amp; press</h2>
<table class="press">
<thead><tr><th style="width:24%">Part / stock</th><th style="width:22%">Press size / ups</th><th style="width:19%">Net + waste</th><th style="width:11%">Colors<br>F / B</th><th>Finishing<br>Plate / die</th></tr></thead>
<tbody>
@forelse($ticket['components'] as $component)
<tr>
<td><b>{{ $component['name'] }}</b><br>{{ $component['stock'] ?? '—' }}</td>
<td>{{ $component['size'] ?? '—' }}<br>{{ $component['ups'] }} up @if($component['pages']) · {{ $component['pages'] }} pp @endif</td>
<td>{{ $component['sheets'] }}</td>
<td>{{ $component['colors'] }}</td>
<td>{{ $component['finishing'] ?: '—' }}<br>{{ $component['tooling'] ?: '—' }}</td>
</tr>
@empty
<tr><td colspan="5">No components specified.</td></tr>
@endforelse
</tbody>
</table>
<h2>Binding and assembly</h2>
{{ $ticket['finishing'] ?: '—' }}
<h2>Operator sign-off</h2>
<table class="sign"><tr><td>Stock pulled</td><td>Press checked</td><td>Finishing approved</td></tr></table>
</body>
</html>
