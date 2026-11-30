@extends('emails/layouts/layout')

@section('content')

    <h2>Wij willen jou!</h2>
    <p>
        Dag {{ $invitation->name }},
    </p>

    <p>
        @if ($from && $from->username)
            {{ $from->username }} heeft je uitgenodigd om mee te spelen met team "{{ $group->name }}".
        @else
            Team {{ $group->name }} nodigt je uit om mee te spelen.
        @endif
    </p>

    @include('emails.blocks.teamEvents', [ 'orders' => $orders ?? [] ])

    <p>
        Klik op de knop om mee te spelen.
    </p>

    @include('emails.blocks.button', [ 'url' => $inviteUrl, 'label' => 'Ik speel mee' ])

    <p>
        Veel quizplezier!<br />
        De Quizfabriek
    </p>

@endsection
