{{-- Needs $orders, the team's upcoming orders. Prints nothing without orders. --}}
@if (isset($orders) && count($orders) > 0)
    <p>Het team speelt binnenkort:</p>

    <ul>
        @foreach ($orders as $order)
            <li>
                <strong>{{ $order->event->name }}</strong>,
                {{ $order->getFirstStartDate()->translatedFormat('l j F Y') }}
            </li>
        @endforeach
    </ul>

    <p>
        De praktische info en het agendabestand krijg je nadat je hebt geaccepteerd.
    </p>
@endif
