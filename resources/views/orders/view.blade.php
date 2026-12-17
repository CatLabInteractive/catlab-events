@extends('layouts/register')

@section('title')
    {{ $order->event->name }}
@endsection

@section('register-content')

    <?php $event = $order->event; ?>

    <h2 class="intro-title">{{ $event->name }}</h2>
    <h3 class="intro-sub-title">Mijn ticket</h3>

    @if($order->isPending())
    <div class="alert alert-warning">
        <p>
            <strong>Dit ticket is nog niet betaald en is dus nog niet geldig!</strong>
            <a href="{{ $order->getPayUrl() }}">Betaal nu</a>
        </p>
    </div>
    @endif

    @include('blocks.livestream-order-link', [ 'order' => $order ])

    @if($playLink = $order->getAvailablePlayLink())
        <div class="alert alert-success order-play-link">
            <p><strong>Start de quiz</strong></p>
            <p>
                Open de link op het scherm waar iedereen naar kijkt, bijvoorbeeld een laptop of tv.
                De quiz start pas na activatie, daarna kan je 72 uur spelen.
            </p>
            <p><a href="{{ $playLink }}" class="btn btn-success" target="_blank" rel="noopener">Start de quiz</a></p>
            <div class="order-thanks-link">
                <input type="text" readonly value="{{ $playLink }}" id="order-play-link" aria-label="Link om te spelen">
                <button type="button" class="btn btn-default btn-sm" data-copy="#order-play-link">Kopieer</button>
            </div>
        </div>
    @elseif($order->isAccepted() && $playableFrom = $order->getPlayableFrom())
        <div class="alert alert-info">
            <p>De quiz is speelbaar vanaf {{ $playableFrom->translatedFormat('j F Y') }}. Vanaf dan staat de link om te spelen hier.</p>
        </div>
    @endif

    <div class="invoice">
        <h3>Overzicht</h3>
        <table class="table">
            @if($order->group)
                <tr>
                    <td>Team</td>
                    <td>{{ $order->group->name }}</td>
                </tr>
            @endif

            <tr>
                <td>Evenement</td>
                <td>{{ $order->event->name }}</td>
            </tr>

            @if(count($order->ticketCategory->eventDates) > 0)
                <tr>
                    <td>Datum</td>
                    <td>{{ $order->ticketCategory->getDatesForDisplay() }}</td>
                </tr>
            @endif

            @if($order->event->venue)
                <tr>
                    <td>Locatie</td>
                    <td>{{ $order->event->venue->getAddressFull() }}</td>
                </tr>
            @endif

            <tr>
                <td>Categorie</td>
                <td>{{ $order->ticketCategory->name }}</td>
            </tr>

            @foreach($orderData['items'] as $item)
                <tr>
                    <td>{{ $item['name'] }}</td>
                    <td>
                        {{ toMoney($item['price'] + $item['vat']) }}
                        <span class="small">(incl. {{ toMoney($item['vat']) }} btw)</span>
                    </td>
                </tr>
            @endforeach

            <tr class="total">
                <td>Totaal</td>
                <td>{{ toMoney($orderData['price']) }}</td>
            </tr>
        </table>
    </div>

@endsection
