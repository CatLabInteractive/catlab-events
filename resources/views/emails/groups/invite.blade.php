@extends('emails/layouts/layout')

@section('content')

    <h2>Wij willen jou!</h2>
    <p>
        Dag {{ $invitation->name }},
    </p>

    <p>
        {{ app(\App\Services\EmailTemplates::class)->getInviterName($from, $group) }} nodigt je uit om mee te spelen.
    </p>

    <p>
        Je speelt dan mee in team "{{ $group->name }}".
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
