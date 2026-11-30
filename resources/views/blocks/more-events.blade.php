{{--
    A row of event cards under a section title.

    @param \Illuminate\Support\Collection|\App\Models\Event[] $moreEvents
    @param string $moreTitle
    @param string $moreSub
--}}
@if(count($moreEvents) > 0)
    <section class="kv-sec">
        <div class="kv-wrap">
            <h2 class="kv-sec-title">{{ $moreTitle }} <small>{{ $moreSub }}</small></h2>
            <div class="kv-cards">
                @foreach($moreEvents as $v)
                    @include('blocks.event-card', [ 'cardEvent' => $v ])
                @endforeach
            </div>
        </div>
    </section>
@endif
