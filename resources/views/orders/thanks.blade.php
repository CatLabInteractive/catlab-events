@extends('layouts/front')

@section('title')
    @if($order->isCancelled())
        Betaling mislukt
    @elseif($order->isPending())
        Bijna klaar
    @else
        Bedankt!
    @endif
@endsection

@php
    /** @var \App\Models\Order $order */
    /** @var \App\Models\Event $event */
    $startsLater = $firstDate && $firstDate->startDate && $firstDate->startDate->isFuture();

    // Packets whose quiz only opens on a later date get their link by mail on that date.
    $playLink = $order->isAccepted() && $order->play_link && !($isPackage && $startsLater) ? $order->play_link : null;
@endphp

@section('bodyClass')kv-page {{ $event->getColourClass() }}@endsection

@section('content')

    <section class="kv-sec">
    <div class="kv-wrap kv-wrap-narrow">
    <div class="order-thanks">

        @if($order->isCancelled())
            <div class="alert alert-danger order-thanks-retry">
                <p><strong>Oh nee!</strong> De betaling is mislukt. Er werd niets aangerekend.</p>

                <a href="{{ $retryUrl }}" class="btn btn-danger">Probeer het opnieuw</a>
            </div>
        @endif

        {{-- The ticket --}}
        <div class="order-ticket">
            <div class="order-ticket-poster @if($event->poster) order-ticket-poster-image @endif"
                @if($event->poster)
                    style="background-image: linear-gradient(to bottom, rgba(31,51,38,.15), rgba(31,51,38,.85)), url('{{ $event->poster->getUrl([ 'width' => 800 ]) }}')"
                @endif
            >
                <small>{{ $isPackage ? 'Quizpakket' : ($livestreamUrl ? 'Online quiz' : 'Live quiz') }}</small>
                <strong>{{ $event->name }}</strong>
            </div>

            <dl class="order-ticket-rows">
                @if($order->group)
                    <div><dt>Team</dt><dd>{{ $order->group->name }}</dd></div>
                @endif
                <div><dt>Bestelling</dt><dd>#{{ $order->id }}</dd></div>

                @if(!$isPackage && $firstDate && $firstDate->startDate)
                    <div>
                        <dt>Datum</dt>
                        <dd>
                            @foreach($eventDates as $eventDate)
                                {{ ucfirst($eventDate->startDate->translatedFormat('D j M, H:i')) }}@if(!$loop->last)<br />@endif
                            @endforeach
                        </dd>
                    </div>
                    @if($event->venue)
                        <div><dt>Locatie</dt><dd>{{ $event->venue->getShortLocation() }}</dd></div>
                    @endif
                @endif

                @if($isPackage)
                    @if($ticketCategory->max_players)
                        <div><dt>Spelers</dt><dd>max. {{ $ticketCategory->max_players }}</dd></div>
                    @endif
                    @if($startsLater)
                        <div><dt>Speelbaar vanaf</dt><dd>{{ $firstDate->startDate->translatedFormat('j F Y') }}</dd></div>
                    @elseif($order->play_link)
                        <div><dt>Speeltijd</dt><dd>72 uur na activatie</dd></div>
                    @endif
                @endif

                <div><dt>Ticket</dt><dd>{{ $ticketCategory->name }}</dd></div>
            </dl>

            <div class="order-ticket-perforation"></div>

            <div class="order-ticket-status order-ticket-status-{{ $order->isAccepted() ? 'ok' : ($order->isPending() ? 'pending' : 'failed') }}">
                @if($order->isAccepted())
                    @include('blocks.icon', [ 'name' => 'check' ]) Bevestigd
                @elseif($order->isPending())
                    @include('blocks.icon', [ 'name' => 'clock' ]) Betaling wordt verwerkt
                @else
                    @include('blocks.icon', [ 'name' => 'times' ]) Betaling mislukt
                @endif
            </div>
        </div>

        {{-- What now? --}}
        @if($order->isPending())
            <div class="order-thanks-mail">
                @include('blocks.icon', [ 'name' => 'envelope' ])
                <p>
                    <strong>We verwerken je betaling.</strong>
                    Zodra die is goedgekeurd, sturen we
                    {{ $isPackage ? 'de link om te spelen' : 'je tickets' }}
                    @if($email) naar <strong>{{ $email }}</strong>.@else per e-mail.@endif
                    Dat duurt meestal maar een paar minuten.
                </p>
            </div>
        @elseif($order->isAccepted())
            <h3 class="order-thanks-title">Wat nu?</h3>
            <ol class="order-thanks-steps">

                @if($playLink)
                    <li>
                        <strong>Start de quiz</strong>
                        <p>Open de link op het scherm waar iedereen naar kijkt, bijvoorbeeld een laptop of tv.</p>
                        <a href="{{ $playLink }}" class="btn btn-primary order-thanks-play" target="_blank" rel="noopener">Start de quiz @include('blocks.icon', [ 'name' => 'arrow-right' ])</a>
                        <div class="order-thanks-link">
                            <input type="text" readonly value="{{ $playLink }}" id="order-play-link" aria-label="Link om te spelen">
                            <button type="button" class="btn btn-default btn-sm" data-copy="#order-play-link">Kopieer</button>
                        </div>
                    </li>
                    <li>
                        <strong>Activeer wanneer je klaar bent</strong>
                        <p>Je mag de link gerust al openen: de quiz start pas na activatie. Daarna kan je 72 uur spelen.</p>
                    </li>
                    <li>
                        <strong>Bewaar de mail</strong>
                        <p>
                            We stuurden de link en de uitleg ook
                            @if($email) naar <strong>{{ $email }}</strong>.@else per e-mail.@endif
                            Niets ontvangen? Kijk even in je spam.
                        </p>
                    </li>

                @elseif($isPackage)
                    <li>
                        <strong>Check je mailbox</strong>
                        <p>
                            We stuurden een bevestiging
                            @if($email) naar <strong>{{ $email }}</strong>.@else per e-mail.@endif
                            Niets ontvangen? Kijk even in je spam.
                        </p>
                    </li>
                    <li>
                        <strong>Wacht op de link</strong>
                        <p>
                            @if($startsLater)
                                Vanaf {{ $firstDate->startDate->translatedFormat('j F Y') }} krijg je een mail met de link en de instructies om de quiz thuis te spelen.
                            @else
                                Je krijgt een mail met de link en de instructies om de quiz thuis te spelen.
                            @endif
                        </p>
                    </li>

                @else
                    <li>
                        <strong>Check je mailbox</strong>
                        <p>
                            Je tickets en alle praktische info zijn onderweg
                            @if($email) naar <strong>{{ $email }}</strong>.@else per e-mail.@endif
                            Niets ontvangen na 10 minuten? Kijk even in je spam.
                        </p>
                    </li>
                    @if($firstDate && $firstDate->startDate)
                        <li>
                            <strong>Zet het in je agenda</strong>
                            <p>
                                @if($firstDate->doorsDate)
                                    {{ ucfirst($firstDate->startDate->translatedFormat('l j F Y')) }}: deuren open om {{ $firstDate->doorsDate->format('H:i') }}, de quiz start om {{ $firstDate->startDate->format('H:i') }}.
                                @else
                                    {{ ucfirst($firstDate->startDate->translatedFormat('l j F Y')) }} om {{ $firstDate->startDate->format('H:i') }}.
                                @endif
                                @if(count($eventDates) > 1)
                                    Je ticket geldt voor {{ count($eventDates) }} data, ze staan allemaal in het agendabestand.
                                @endif
                            </p>
                            <a href="{{ $calendarUrl }}" class="btn btn-default">@include('blocks.icon', [ 'name' => 'calendar-plus' ]) Toevoegen aan agenda</a>
                        </li>
                    @endif
                    @if($livestreamUrl)
                        <li>
                            <strong>Speel online mee</strong>
                            <p>Je kan het spel nu al opstarten. De link staat ook in je mail.</p>
                            <a href="{{ $livestreamUrl }}" class="btn btn-primary order-thanks-play">Start spel @include('blocks.icon', [ 'name' => 'arrow-right' ])</a>
                        </li>
                    @elseif($event->venue)
                        <li>
                            <strong>Kom quizzen</strong>
                            <p>{{ $event->venue->getAddressFull() }}. Neem je team mee!</p>
                        </li>
                    @endif
                @endif
            </ol>
        @endif

        <div class="order-thanks-footer">
            @auth
                <a href="{{ action('OrderController@view', [ $order->id ]) }}" class="btn btn-default">Bekijk je bestelling</a>
            @endauth

            @if($order->isAccepted() && $event->getFacebookEventUrl())
                <p>
                    Zet je ook 'aanwezig' op ons <a href="{{ $event->getFacebookEventUrl() }}">@include('blocks.icon', [ 'name' => 'facebook' ]) Facebook-evenement</a>? Dank je! @include('blocks.icon', [ 'name' => 'heart' ])
                </p>
            @endif
        </div>
    </div>

    @if($trackingRestore)
        {{--
            The order was made in another browser (see App\Services\TrackingOrigin).
            This runs before Google Tag Manager loads the trackers on
            DOMContentLoaded, so the page view and the order below are
            counted for the buyer's own visitor, campaign and ad click.
        --}}
        <script type="text/javascript">
            (function () {
                var trackingRestore = {!! json_encode($trackingRestore, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};

                // Each cookie on the widest domain the browser accepts, which
                // is where the trackers look for it (their "auto" domain).
                var labels = location.hostname.split('.');
                var domains = [];
                for (var i = labels.length - 2; i >= 0; i--) {
                    domains.push('; domain=' + labels.slice(i).join('.'));
                }
                domains.push('');

                var secure = location.protocol === 'https:' ? '; Secure' : '';
                for (var name in trackingRestore.cookies) {
                    var pair = name + '=' + trackingRestore.cookies[name];
                    for (var d = 0; d < domains.length; d++) {
                        document.cookie = pair + '; path=/; max-age=7776000; SameSite=Lax' + secure + domains[d];
                        if (('; ' + document.cookie + ';').indexOf('; ' + pair + ';') !== -1) {
                            break;
                        }
                    }
                }

                window._paq = window._paq || [];
                for (var c = 0; c < trackingRestore.matomo.length; c++) {
                    window._paq.push(trackingRestore.matomo[c]);
                }
            })();
        </script>
    @endif

    @if($trackConversion)
        {{--
            Purchase event for Google Tag Manager (Matomo goal + ecommerce
            order, Google Ads, Meta, Reddit). The keys are read by data layer
            variables in the container: do not rename them.

            The controller sets $trackConversion on the first view of an
            accepted order only (orders.tracker_sent), so a reload does not
            push again. The page is NOT reloaded after the push: a navigation
            cancels the tracking requests that are still under way.
        --}}
        <script type="text/javascript">
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push({!! json_encode($trackerData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!});
        </script>
    @elseif($order->isPending())
        {{--
            Payment not confirmed yet: look again a few times, so the page
            (and the purchase event above) follows once the order is accepted.
        --}}
        <script type="text/javascript">
            (function () {
                var key = 'order-thanks-poll-{{ $order->id }}';
                var tries = 0;
                try { tries = parseInt(sessionStorage.getItem(key) || '0', 10); } catch (e) {}
                if (tries >= 8) {
                    return;
                }
                setTimeout(function () {
                    try { sessionStorage.setItem(key, String(tries + 1)); } catch (e) {}
                    window.location.reload();
                }, 4000 + tries * 2000);
            })();
        </script>
    @endif

    </div>
    </section>
@endsection
