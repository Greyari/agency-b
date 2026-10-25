<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Audit trail</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #111; }
        h1 { font-size: 14px; margin: 0 0 4px; }
        p { margin: 0 0 8px; color: #555; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 3px 4px; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #f1f1f1; }
    </style>
</head>
<body>
    <h1>Audit trail — {{ $scope === 'admin' ? 'Administration' : 'Activity' }}</h1>
    <p>
        Generated {{ $generatedAt }} (UTC) · {{ count($rows) }} rows
        @if (! empty($filters)) · Filters: {{ collect($filters)->map(fn ($v, $k) => "$k=$v")->implode(', ') }} @endif
    </p>
    <table>
        <thead>
            <tr>@foreach ($headings as $heading)<th>{{ $heading }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
