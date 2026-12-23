<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $user->name }} — Biography</title>
    <style>
        @page { margin: 0.9in 1in; }
        body { font-family: 'DejaVu Serif', serif; font-size: 11.5pt; line-height: 1.55; color: #1a1a1a; margin: 0; }
        h1 { font-family: 'DejaVu Sans', sans-serif; font-size: 20pt; margin: 0 0 4px; }
        .rule { border: 0; border-top: 2px solid #0f766e; margin: 8px 0 18px; }
        .biography p { margin: 0 0 10pt; }
        .biography ul, .biography ol { margin: 0 0 10pt; padding-left: 22pt; }
        .biography li { margin-bottom: 3pt; }
        .biography blockquote { margin: 0 0 10pt 14pt; padding-left: 10pt; border-left: 2px solid #ccc; color: #444; }
        .biography a { color: #0f766e; }
        .footer { font-family: 'DejaVu Sans', sans-serif; font-size: 8pt; color: #999; margin-top: 24px; }
    </style>
</head>
<body>
    <h1>{{ $user->name }}</h1>
    <hr class="rule">

    <div class="biography">{!! $biography->content !!}</div>

    <div class="footer">
        {{ $biography->isUserEdited() ? 'Edited by '.$user->name : 'Written with AI' }}@if ($biography->displayTimestamp()) &middot; {{ $biography->timestampLabel() }} {{ $biography->displayTimestamp()->timezone(config('app.timezone'))->format('F j, Y') }}@endif
        &middot; ChoirTrends
    </div>
</body>
</html>
