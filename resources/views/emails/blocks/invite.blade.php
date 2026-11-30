{{-- Needs $order. Shows nothing for an order without a team or without an id (a preview). --}}
@if(($order ?? null) && $order->id && $order->group_id)
    <p>
        <a href="{{ $order->getInviteUrl() }}">Nodig je teamgenoten uit</a>, dan krijgen zij deze info en het agendabestand ook.
    </p>
@endif
