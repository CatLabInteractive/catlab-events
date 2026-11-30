@extends('layouts/front')

@section('title')
    Je bent erbij
@endsection

@section('content')

    <h3>Je bent erbij</h3>

    <p>
        Welkom in het team <strong>{{ $group->name }}</strong>.
    </p>

    @if($orders->isEmpty())
        <p>Het team heeft op dit moment geen komende quiz.</p>
    @else
        <p>Dit zijn de quizzen waar het team binnenkort aan meedoet. We hebben je de bevestiging ook per mail gestuurd.</p>

        @foreach($orders as $order)
            <p>
                <strong>{{ $order->event->name }}</strong><br>
                {{ $order->getFirstStartDate()->copy()->locale('nl')->translatedFormat('l j F Y \o\m H:i') }}<br>
                <a href="{{ action('OrderController@calendar', [ $order->id ]) }}" class="btn btn-default">Toevoegen aan agenda</a>
            </p>
        @endforeach
    @endif

@endsection
