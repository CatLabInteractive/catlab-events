{{--
    Invite teammates from the thanks page.
    Needs $order and $invite (see OrderController@thanks). Without JavaScript
    the three rows still work; the button only adds more.
--}}
@php
    $results = $invite['results'];
    $mask = $invite['mask'];
    $show = function ($email) use ($mask) {
        return $mask ? \App\Http\Controllers\OrderController::maskEmail((string)$email) : $email;
    };
    $freeSlots = \App\Services\TeamInvitations::MAX_OPEN - $invite['open']->count();
@endphp

<div class="order-invite" id="teamgenoten">
    <h3 class="order-thanks-title">Nodig je teamgenoten uit</h3>
    <p class="order-invite-intro">Zij krijgen een mail met een knop om aan te sluiten bij <strong>{{ $order->group->name }}</strong> en zien dan meteen de quiz van je team.</p>

    @if($results)
        @if(!empty($results['sent']))
            <div class="alert alert-success">
                <p><strong>Uitgenodigd:</strong></p>
                <ul>
                    @foreach($results['sent'] as $sentEmail)
                        <li>{{ $sentEmail }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if(!empty($results['failed']))
            <div class="alert alert-danger">
                <p><strong>Dit lukte niet:</strong></p>
                <ul>
                    @foreach($results['failed'] as $failure)
                        <li>@if(($failure['name'] ?? '') !== '')<strong>{{ $failure['name'] }}</strong>@if($failure['email'] !== '') ({{ $failure['email'] }})@endif: @elseif($failure['email'] !== ''){{ $failure['email'] }}: @endif{{ $failure['message'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif

    @if($invite['members']->count() || $invite['open']->count())
        <ul class="order-invite-list">
            @foreach($invite['members'] as $member)
                <li>
                    <span class="order-invite-who">
                        <strong>{{ $member->getName() ?: 'Teamlid' }}</strong>
                        @if($member->user && $member->user->email)<small>{{ $show($member->user->email) }}</small>@endif
                    </span>
                    <span class="order-invite-state order-invite-state-ok">@include('blocks.icon', [ 'name' => 'check' ]) Lid van het team</span>
                </li>
            @endforeach
            @foreach($invite['open'] as $invitation)
                <li>
                    <span class="order-invite-who">
                        <strong>{{ $invitation->name }}</strong>
                        <small>{{ $show($invitation->email) }}</small>
                    </span>
                    <form method="post" action="{{ action('OrderInvitationController@withdraw', [ $order->id, $invitation->id ]) }}" class="order-invite-withdraw">
                        @csrf
                        <input type="hidden" name="sig" value="{{ $invite['sig'] }}">
                        <button type="submit" class="btn btn-default btn-sm" aria-label="Uitnodiging voor {{ $invitation->name }} intrekken">Intrekken</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    @if($invite['canInviteMore'])
        <form method="post" action="{{ action('OrderInvitationController@store', [ $order->id ]) }}" class="order-invite-form" id="order-invite-form">
            @csrf
            <input type="hidden" name="sig" value="{{ $invite['sig'] }}">

            <div class="order-invite-rows" id="order-invite-rows" data-free="{{ $freeSlots }}">
                @for($i = 0; $i < min(3, $freeSlots); $i++)
                    <div class="order-invite-row">
                        <div class="rf-field">
                            <label for="invite-name-{{ $i }}" class="rf-label">Naam</label>
                            <input type="text" class="rf-input" id="invite-name-{{ $i }}" name="members[{{ $i }}][name]" maxlength="255" autocomplete="off">
                        </div>
                        <div class="rf-field">
                            <label for="invite-email-{{ $i }}" class="rf-label">E-mailadres</label>
                            <input type="email" class="rf-input" id="invite-email-{{ $i }}" name="members[{{ $i }}][email]" autocomplete="off">
                        </div>
                    </div>
                @endfor
            </div>

            <div class="order-invite-actions">
                <button type="button" class="btn btn-default btn-sm" id="order-invite-add" hidden>+ Nog iemand</button>
                <button type="submit" class="btn btn-primary">Verstuur uitnodigingen</button>
            </div>
        </form>

        <script type="text/javascript">
            (function () {
                var rows = document.getElementById('order-invite-rows');
                var add = document.getElementById('order-invite-add');
                if (!rows || !add) {
                    return;
                }
                // Never offer more rows than the team has room for.
                var free = parseInt(rows.getAttribute('data-free'), 10);
                var update = function () { add.hidden = rows.children.length >= free; };
                add.addEventListener('click', function () {
                    var last = rows.lastElementChild;
                    var next = last.cloneNode(true);
                    var index = rows.children.length;
                    Array.prototype.forEach.call(next.querySelectorAll('input'), function (input) {
                        var field = input.type === 'email' ? 'email' : 'name';
                        input.name = 'members[' + index + '][' + field + ']';
                        input.id = 'invite-' + field + '-' + index;
                        input.value = '';
                    });
                    Array.prototype.forEach.call(next.querySelectorAll('label'), function (label) {
                        var input = label.parentNode.querySelector('input');
                        label.setAttribute('for', input.id);
                    });
                    rows.appendChild(next);
                    next.querySelector('input').focus();
                    update();
                });
                update();
            })();
        </script>
    @else
        <p class="order-invite-full">Er staan al {{ \App\Services\TeamInvitations::MAX_OPEN }} uitnodigingen open. Trek er een in, of wacht tot iemand reageert.</p>
    @endif
</div>
