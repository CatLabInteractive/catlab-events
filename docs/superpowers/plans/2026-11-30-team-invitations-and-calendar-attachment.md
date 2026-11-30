# Team Invitations and Calendar Attachment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use `- [ ]` syntax for tracking.

**Goal:** A buyer invites teammates on the thanks page. A teammate accepts with one click plus login. The order mail carries the dates as an .ics attachment.

**Architecture:** A new service `App\Services\TeamInvitations` owns the invitation rules and the invitation mail. The API controller and a new thanks-page controller both call it. `App\Listeners\SendEmail` passes the calendar file to the accounts client as a fifth argument.

**Tech Stack:** Laravel, Blade, PHPUnit integration tests in docker (`bin/integration-tests.sh`), `catlabinteractive/laravel-catlab-accounts`.

**Spec:** `docs/superpowers/specs/2026-11-30-team-invitations-and-calendar-attachment-design.md`

## Scope

This plan covers this repository only. The spec also needs changes in three other repositories: `catlabinteractive/mailer`, `accounts.catlab.eu` and `laravel-catlab-accounts`. Each of those gets its own plan in its own repository. Tasks 1 to 6 do not depend on them. Task 7 works with client 4.5.0, but the file reaches the mailbox only after the other three releases.

## Global Constraints

- Run PHP, Composer and artisan in the container: `docker compose exec webserver ...`. The host has no PHP.
- Run one test class with `bin/integration-tests.sh --filter <ClassName>`.
- Work on the branch `daedeloth/invitation-to-add-team-members`. Run `git branch --show-current` before each commit. Do not commit on `master`.
- End each commit message with `Co-Authored-By: Claude Fable 5.2 <noreply@anthropic.com>`.
- At most 10 open invitations per team. One invitation per address per team.
- An open invitation is a `GroupMember` row with `user_id` null.
- The invitation mail must not contain the venue address, the practical text or a calendar file.
- A calendar or attachment failure must never stop the confirmation mail.
- No newsletter or consent code in this site.
- All visible text is Dutch, in the tone of the existing mails and thanks page.
- Mail tests read `$this->catlabApi->sendEmailCalls` from `Tests\Integration\Fakes\FakeCatLabApiClient`.

## Review Focus

1. The same address in another letter case or with spaces around it counts as the same invitation. Test in Task 1.
2. The address of a person who is already a team member gets no mail. Test in Task 1.
3. A withdraw request with an invitation of another team answers 404 and deletes nothing. Test in Task 5.
4. A form submit with only empty rows sends nothing and shows no error page. Test in Task 5.
5. A team that has an accepted teammate but no admin: the buyer still gets the confirmation and cancellation mails. Test in Task 4.

## File Structure

- Create `app/Services/TeamInvitations.php`: invitation rules, invitation mail, upcoming orders of a team.
- Create `app/Exceptions/Groups/InvitationException.php`: one exception with a reason constant.
- Create `app/Http/Controllers/OrderInvitationController.php`: the form on the thanks page.
- Create `resources/views/orders/blocks/invite.blade.php`: the invitation block.
- Create `resources/views/emails/blocks/teamEvents.blade.php`: list of upcoming quizzes for the invitation mail.
- Create `resources/views/groups/welcome.blade.php`: the page after acceptance.
- Modify existing controllers, models, listeners, mail templates and `routes/web.php`. Each task lists its files.

---

### Task 1: The invitation service

**Files:**
- Create: `app/Services/TeamInvitations.php`, `app/Exceptions/Groups/InvitationException.php`
- Modify: `app/Http/Api/V1/Controllers/Groups/GroupMemberController.php` (`beforeSaveEntity`, `afterSaveEntity`)
- Test: `tests/Integration/TeamInvitationServiceTest.php`, existing `tests/Integration/GroupInvitationMailTest.php`

**Interfaces:**
- Produces:
  - `InvitationException` with `public string $reason` and constants `LIMIT`, `DUPLICATE`, `RATE_LIMITED`, `MAIL_FAILED`. Static constructor `InvitationException::make(string $reason, ?\Throwable $previous = null)`.
  - `TeamInvitations::MAX_OPEN = 10`
  - `TeamInvitations::guard(Group $group, string $email): void` throws `LIMIT` or `DUPLICATE`.
  - `TeamInvitations::send(GroupMember $invitation, User $inviter): void` sends the `groupInvite` mail through `CatLabApiClientFactory::forUser($inviter)`. It throws `RATE_LIMITED` on HTTP 429 and `MAIL_FAILED` on any other `GuzzleException`.
  - `TeamInvitations::invite(Group $group, User $inviter, string $name, string $email): GroupMember` runs `guard`, creates the row with a 12 character token, and runs `send`, all in one database transaction.
  - `TeamInvitations::withdraw(GroupMember $invitation): void` deletes an open invitation. It throws `\LogicException` for a row with a user.
  - `TeamInvitations::openInvitations(Group $group): Collection` of `GroupMember`.
  - `TeamInvitations::upcomingOrders(Group $group): Collection` of `Order`: state accepted, event has a start date, event not finished, sorted by event start date.

- [ ] **Step 1: Write the failing tests** in `TeamInvitationServiceTest` (use `CreatesEventFixtures`, build a team with an admin as `GroupInvitationMailTest::setUp` does):

```php
public function testInviteCreatesAnOpenInvitationAndMailsIt()
{
    $invitation = app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');

    $this->assertNull($invitation->user_id);
    $this->assertSame(12, strlen($invitation->token));
    $this->assertCount(1, $this->catlabApi->sendEmailCalls);
    $this->assertSame('invitee@example.com', $this->catlabApi->sendEmailCalls[0]['target']);
    $this->assertSame($this->captain->id, $this->catlabApi->sendEmailCalls[0]['user']->id);
}

public function testSameAddressInAnotherCaseIsADuplicate()
{
    $service = app(TeamInvitations::class);
    $service->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');

    try {
        $service->invite($this->group, $this->captain, 'Invitee', '  Invitee@Example.com ');
        $this->fail('Expected a duplicate');
    } catch (InvitationException $e) {
        $this->assertSame(InvitationException::DUPLICATE, $e->reason);
    }
    $this->assertCount(1, $this->catlabApi->sendEmailCalls);
}

public function testAddressOfAMemberIsADuplicate()   // invite $this->captain->email, expect DUPLICATE, 0 mails
public function testEleventhOpenInvitationIsRefused() // 10 invites pass, the 11th throws LIMIT, 10 mails
public function testFailedMailLeavesNoRow()           // sendEmailException = ConnectException, expect MAIL_FAILED, 0 rows
public function testRateLimitIsReported()             // sendEmailException = ClientException 429, expect RATE_LIMITED, 0 rows
public function testWithdrawDeletesAnOpenInvitationOnly() // open row is deleted, the captain row throws LogicException
public function testUpcomingOrdersSkipFinishedAndCancelledOrders()
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter TeamInvitationServiceTest`. Expected: FAIL, class `TeamInvitations` not found.

- [ ] **Step 3: Implement** the exception and the service. Move the mail code out of `GroupMemberController::afterSaveEntity` into `send`. Compare addresses with `mb_strtolower(trim($email))` against open invitations and against the addresses of member users.

- [ ] **Step 4: Rewire the API controller.** `beforeSaveEntity` calls `guard` and keeps the token line. `afterSaveEntity` calls `send` with `\Auth::getUser()`. Map `RATE_LIMITED` to `CharonHttpException` 429 and `MAIL_FAILED` to 503 with the two existing Dutch messages. Map `LIMIT` and `DUPLICATE` to 422 with a Dutch message each.

- [ ] **Step 5: Run** `bin/integration-tests.sh --filter 'TeamInvitationServiceTest|GroupInvitationMailTest'`. Expected: PASS.

- [ ] **Step 6: Commit** with the message `Move team invitations to a service with limits`.

---

### Task 2: The invitation mail

**Files:**
- Create: `resources/views/emails/blocks/teamEvents.blade.php`
- Modify: `resources/views/emails/groups/invite.blade.php`, `resources/views/emails/editable/groupInvite.html`, `app/Services/EmailTemplates.php` (`getPlaceholders`, `getValues`, preview data for `GROUP_INVITE`), `app/Services/TeamInvitations.php` (`send`)
- Test: `tests/Integration/TeamInvitationMailContentTest.php`, existing `EmailTemplateTest`

**Interfaces:**
- Consumes: `TeamInvitations::upcomingOrders`, `TeamInvitations::invite`.
- Produces:
  - Mail attribute `orders` (Collection of `Order`) next to `from`, `group`, `invitation`, `inviteUrl`.
  - `inviteUrl` is `action('GroupController@acceptInvitation', [ $id, $token ])`.
  - Placeholder `team.events`, an `HtmlString` from the view `emails.blocks.teamEvents`.
  - Placeholder `inviter.name` is the username of the inviter. For an empty username it is the text `Team <team name>`.
  - The button label is `Ik speel mee`.

- [ ] **Step 1: Write the failing tests:**

```php
public function testMailNamesTheUpcomingQuizAndLinksStraightToAccept()
{
    // team with one accepted order for an event named 'Grote Herfstquiz' that starts in 10 days
    $invitation = app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');
    $body = $this->catlabApi->sendEmailCalls[0]['body'];

    $this->assertStringContainsString('Grote Herfstquiz', $body);
    $this->assertStringContainsString('Ik speel mee', $body);
    $this->assertStringContainsString('/invitations/' . $invitation->id . '/' . $invitation->token . '/accept', $body);
    $this->assertStringContainsString('agendabestand', $body);
    $this->assertStringNotContainsString($this->venue->getAddressFull(), $body);
}

public function testMailWithoutUpcomingQuizStillNamesTheTeam()   // no orders: body contains 'Test team', no empty list markup
public function testInviterWithoutUsernameIsShownAsTheTeam()     // inviter username '': body contains 'Team Test team', not ' heeft je'
public function testOwnOrganisationTextCanUseTeamEvents()        // organisation version '{{ team.events }}' renders 'Grote Herfstquiz'
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter TeamInvitationMailContentTest`. Expected: FAIL on the missing text.

- [ ] **Step 3: Implement.** `teamEvents.blade.php` lists one line per order: event name and the first start date in the format `l j F Y`. The mail text says who invites, for which team, which quizzes, and that the practical information and the calendar file follow after acceptance. Use the same words in the Blade file and in `groupInvite.html`.

- [ ] **Step 4: Run** `bin/integration-tests.sh --filter 'TeamInvitationMailContentTest|EmailTemplateTest|EmailLibraryTest|MailHtmlTest'`. Expected: PASS.

- [ ] **Step 5: Commit** with the message `Invitation mail names the quiz and links straight to accept`.

---

### Task 3: The accept step

**Files:**
- Create: `resources/views/groups/welcome.blade.php`
- Modify: `app/Http/Controllers/GroupController.php` (`viewInvitation`, `acceptInvitation`, new `welcome`), `routes/web.php`
- Test: `tests/Integration/InvitationAcceptTest.php`

**Interfaces:**
- Consumes: `TeamInvitations::upcomingOrders`.
- Produces: route `GET groups/{id}/welcome` to `GroupController@welcome`, inside the login group, registered before the `GroupController::routes(...)` line.

- [ ] **Step 1: Write the failing tests:**

```php
public function testOldInvitationLinkRedirectsToAccept()
{
    $this->get('/invitations/' . $invitation->id . '/' . $invitation->token)
        ->assertRedirect(action('GroupController@acceptInvitation', [ $invitation->id, $invitation->token ]));
}

public function testAcceptMakesTheUserAMemberAndShowsTheWelcomePage()
{
    $this->actingAs($invitee)->get('/invitations/' . $invitation->id . '/' . $invitation->token . '/accept')
        ->assertRedirect(action('GroupController@welcome', [ $this->group->id ]));

    $this->assertTrue($this->group->fresh()->isMember($invitee));
    $this->actingAs($invitee)->get('/groups/' . $this->group->id . '/welcome')
        ->assertOk()
        ->assertSee('Je bent erbij')
        ->assertSee('Grote Herfstquiz')
        ->assertSee('/orders/' . $order->id . '/calendar.ics');
}

public function testAcceptSendsTheConfirmationMailOfTheUpcomingOrder() // 1 sendEmailCall to the invitee after accept
public function testWelcomePageIsForMembersOnly()                      // another user gets 403
public function testWithdrawnInvitationLinkShowsAMessage()             // deleted row: status 403, text 'niet geldig'
public function testAcceptWithAWrongTokenChangesNothing()              // redirect to the team page, invitee is no member
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter InvitationAcceptTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** `viewInvitation` redirects to the accept route for a valid token. `acceptInvitation` uses `GroupMember::find` and answers 403 with `Deze uitnodiging is niet geldig.` for a missing row. After the join it redirects to `welcome`. A user who was already a member also goes to `welcome`. The welcome page extends `layouts/front`, lists the upcoming orders, and has a `Toevoegen aan agenda` button per order that points to `OrderController@calendar` without a signature.

- [ ] **Step 4: Run** `bin/integration-tests.sh --filter InvitationAcceptTest`. Expected: PASS.

- [ ] **Step 5: Commit** with the message `Accept an invitation in one step and land on a welcome page`.

---

### Task 4: Claim a guest team that already has a member

**Files:**
- Modify: `app/Models/Group.php`, `app/Http/Controllers/OrderController.php` (`claim`), `app/Listeners/ClaimGuestCheckoutTeams.php`, `app/Listeners/SendConfirmationEmail.php`, `app/Listeners/SendCancelConfirmation.php`
- Test: `tests/Integration/GuestTeamClaimTest.php`, existing `GuestCheckoutTest`

**Interfaces:**
- Produces:
  - `Group::hasAdmin(): bool`, true for a member row with a user and the role `GroupMemberRoles::ADMIN`.
  - `Group::claimFor(User $user): ?GroupMember`. For a team with an admin it does nothing and returns null. For a team without an admin it makes the user admin: it promotes the existing member row of the user, or it calls `addAdmin`.

- [ ] **Step 1: Write the failing tests** (build a paid guest order as `GuestCheckoutTest::testGuestTeamHasNoMembersAndTheConfirmationMailCarriesTheClaimLink` does, then add a plain member with a user):

```php
public function testBuyerClaimsATeamThatAlreadyHasAPlainMember()
{
    $this->actingAs($buyer)->get('/orders/' . $order->id . '/claim')->assertRedirect();

    $group = $order->group->fresh();
    $this->assertTrue($group->isAdmin($buyer));
    $this->assertFalse($group->isAdmin($teammate));
}

public function testLoginClaimsATeamThatAlreadyHasAPlainMember()   // fire Illuminate\Auth\Events\Login for $buyer, buyer is admin
public function testBuyerWhoIsAPlainMemberIsPromotedNotDuplicated() // one member row for the buyer, role admin
public function testTeamWithAnAdminIsNotClaimed()                   // buyer is not a member afterwards
public function testBuyerOfAnAdminlessTeamStillGetsTheConfirmationMail()
{
    // team has one plain member (the teammate) and no admin, then OrderConfirmed fires
    $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
    $this->assertContains($buyer->email, $targets);
    $this->assertContains($teammate->email, $targets);
    // the mail to the buyer contains 'Team beheren', the mail to the teammate does not
}
public function testBuyerOfAnAdminlessTeamStillGetsTheCancellationMail()
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter GuestTeamClaimTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** `claim` and `ClaimGuestCheckoutTeams` call `claimFor` in place of the `hasMembers` test. In both mail listeners, mail the members as today. Then, for a team without an admin whose order user is not a member, also mail the order user. The confirmation mail to that user carries the `emails.tickets.claimTeam` block. Keep `hasMembers()` for `Group::findActiveWithName`.

- [ ] **Step 4: Run** `bin/integration-tests.sh --filter 'GuestTeamClaimTest|GuestCheckoutTest|OrderAccessTest'`. Expected: PASS.

- [ ] **Step 5: Commit** with the message `Let the buyer claim a guest team that already has a member`.

---

### Task 5: Invite on the thanks page

**Files:**
- Create: `app/Http/Controllers/OrderInvitationController.php`, `resources/views/orders/blocks/invite.blade.php`
- Modify: `resources/views/orders/thanks.blade.php`, `app/Http/Controllers/OrderController.php` (`thanks` view data), `app/Models/Order.php`, `routes/web.php`, the thanks page styles in `resources/assets/sass/` for the block
- Test: `tests/Integration/ThanksPageInvitationTest.php`

**Interfaces:**
- Consumes: `TeamInvitations::invite`, `withdraw`, `openInvitations`, `MAX_OPEN`, `InvitationException`, `OrderController::maskEmail`.
- Produces:
  - `Order::getInviteUrl(): string`, the thanks URL plus `#teamgenoten`.
  - `POST orders/{id}/invitations` to `OrderInvitationController@store`. Input: `sig` and `members[n][name]`, `members[n][email]`.
  - `POST orders/{id}/invitations/{invitation}/withdraw` to `OrderInvitationController@withdraw`. Input: `sig`.
  - Both routes sit next to `orders/{id}/thanks`, outside the login group.
  - Session flash `invitationResults`: `[ 'sent' => string[], 'failed' => [ [ 'email' => string, 'message' => string ] ] ]`.

Rules for both actions:
- Access: `\Gate::allows('view', $order)` or a valid `sig`, else 403. The same rule as `OrderController@thanks`.
- The order must be accepted and must have a team, else 404.
- The inviter is `\Auth::user()` for a logged-in user who passes the gate. For any other visitor it is `$order->user`.
- `store` skips rows where name and email are both empty. A row needs a name (string, at most 255) and a valid address. Rows are handled one by one. A failed row goes to `failed` with a Dutch message for its reason, and the next rows continue. After `RATE_LIMITED`, the remaining rows are not tried and are reported as failed with the same message.
- `withdraw` answers 404 for an invitation whose `group_id` differs from the order's team, and for a row with a user.
- Both redirect to `$order->getInviteUrl()`.

The block (`id="teamgenoten"`) shows these parts in order:
- The title `Nodig je teamgenoten uit` and one line on what teammates get.
- The results of the last submit.
- The list of members and open invitations.
- The form.

The form starts with 3 rows and has a button that adds a row. It is hidden once the team has 10 open invitations. An accepted member has a mark. An open invitation has a withdraw button. A visitor who is not logged in as the buyer or as a team member sees addresses through `maskEmail`.

- [ ] **Step 1: Write the failing tests:**

```php
public function testThanksPageOfATeamOrderShowsTheInvitationBlock() // signed URL: sees 'Nodig je teamgenoten uit' and 'members[0][email]'
public function testOrderWithoutATeamShowsNoBlock()
public function testPendingOrderShowsNoBlock()

public function testVisitorWithTheSignedUrlInvitesOnBehalfOfTheBuyer()
{
    $this->post('/orders/' . $order->id . '/invitations', [
        'sig' => $order->thanksSignature(),
        'members' => [
            [ 'name' => 'An', 'email' => 'an@example.com' ],
            [ 'name' => '', 'email' => '' ],
            [ 'name' => 'Bo', 'email' => 'bo@example.com' ],
        ],
    ])->assertRedirect($order->getInviteUrl());

    $this->assertCount(2, $this->catlabApi->sendEmailCalls);
    $this->assertSame($order->user_id, $this->catlabApi->sendEmailCalls[0]['user']->id);
    $this->assertSame(2, GroupMember::where('group_id', $order->group_id)->whereNull('user_id')->count());
}

public function testLoggedInMemberIsTheInviter()            // actingAs a team member, no sig: 'user' of the call is that member
public function testInviteWithoutSignatureOrLoginIsRefused() // 403, 0 mails
public function testInviteOnAPendingOrderIs404()
public function testOnlyEmptyRowsSendNothing()               // redirect, 0 mails, 0 rows
public function testInvalidAddressFailsThatRowOnly()         // rows 'an@example.com' and 'not-an-address': 1 mail, flash failed has 1 item
public function testDuplicateAddressIsReportedAndNotMailedAgain()
public function testRateLimitStopsTheRemainingRows()         // exception set: 0 rows saved, all rows in failed
public function testWithdrawDeletesTheOpenInvitation()
public function testWithdrawOfAnotherTeamsInvitationIs404()  // row still exists
public function testWithdrawOfAnAcceptedMemberIs404()
public function testAddressesAreMaskedForAVisitorWithOnlyTheSignedUrl() // sees 'a***@example.com', not 'an@example.com'
public function testBuyerSeesFullAddresses()
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter ThanksPageInvitationTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the controller, the routes, `getInviteUrl`, the block and its styles. Both forms carry `@csrf` and a hidden `sig` field with the value of the current request.

- [ ] **Step 4: Run** `bin/integration-tests.sh --filter 'ThanksPageInvitationTest|OrderThanksPageTest|CsrfProtectionTest'`. Expected: PASS.

- [ ] **Step 5: Build and look.** Run `docker compose exec webserver npm run dev`. Open the thanks page of a team order from the test data at http://localhost:8095. Take a screenshot of the block at desktop width and at phone width. Fix layout problems.

- [ ] **Step 6: Commit** with the message `Invite teammates from the thanks page`.

---

### Task 6: The confirmation mail offers the invitation

**Files:**
- Modify: `resources/views/emails/tickets/confirmation.blade.php`, `resources/views/emails/editable/confirmation.html`, `app/Services/EmailTemplates.php` (`getPlaceholders`, `getValues`)
- Test: `tests/Integration/ConfirmationMailInviteTest.php`, existing mail template tests

**Interfaces:**
- Consumes: `Order::getInviteUrl()`.
- Produces: placeholder `order.invite_url` for the type `CONFIRMATION`, empty for an order without a team or without an id.

- [ ] **Step 1: Write the failing tests:**

```php
public function testConfirmationMailOffersTheInvitationBelowThePreparation()
{
    // accepted team order, OrderConfirmed fired
    $body = $this->catlabApi->sendEmailCalls[0]['body'];

    $this->assertStringNotContainsString('Stel de leden van je team in', $body);
    $this->assertStringContainsString('Nodig je teamgenoten uit', $body);
    $this->assertStringContainsString(e($order->getInviteUrl()), $body);
    $this->assertGreaterThan(strpos($body, 'Voorbereiding'), strpos($body, 'Nodig je teamgenoten uit'));
}

public function testOrderWithoutATeamGetsNoInvitationLine()
public function testOwnOrganisationTextCanUseTheInviteUrl() // version '{{ order.invite_url }}' renders the thanks URL
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter ConfirmationMailInviteTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** Remove the list item from both templates. Below the list, add the paragraph `Nodig je teamgenoten uit, dan krijgen zij deze info en het agendabestand ook.` with the link. Keep `team.url` as a placeholder: stored organisation texts use it.

- [ ] **Step 4: Run** `bin/integration-tests.sh --filter 'ConfirmationMailInviteTest|EmailTemplateTest|EventEmailTest|EventEmailResolutionTest|GuestCheckoutTest'`. Expected: PASS.

- [ ] **Step 5: Commit** with the message `Confirmation mail offers the team invitation`.

---

### Task 7: The calendar attachment

**Files:**
- Modify: `app/Listeners/SendEmail.php` (`sendConfirmationEmail`), `app/Services/OrderCalendar.php`, `app/Http/Controllers/OrderController.php` (`calendar`), `tests/Integration/Fakes/FakeCatLabApiClient.php`
- Test: `tests/Integration/ConfirmationMailAttachmentTest.php`

**Interfaces:**
- Produces:
  - `OrderCalendar::filename(Order $order): string`, the event slug or `quiz`, plus `.ics`. `OrderController@calendar` uses it.
  - `OrderCalendar::attachments(Order $order): array`. It returns `[]` for an order that is not accepted or has no date with a start time. Else it returns one item: `[ 'filename' => string, 'contentType' => 'text/calendar', 'content' => string ]` with the raw .ics text.
  - The call to the client is `sendEmail($subject, $body, $recipient, $fromName, $attachments)`. This array shape is the contract for `laravel-catlab-accounts` 4.6.0.
  - `FakeCatLabApiClient::sendEmail` gets a fifth parameter `$attachments = []` and records it under the key `attachments`. New property `public $sendEmailExceptionWithAttachments = null`, thrown only for a call with attachments.

- [ ] **Step 1: Write the failing tests:**

```php
public function testConfirmationMailCarriesTheCalendarFile()
{
    $call = $this->catlabApi->sendEmailCalls[0];

    $this->assertCount(1, $call['attachments']);
    $this->assertSame('text/calendar', $call['attachments'][0]['contentType']);
    $this->assertStringEndsWith('.ics', $call['attachments'][0]['filename']);
    $this->assertStringStartsWith('BEGIN:VCALENDAR', $call['attachments'][0]['content']);
}

public function testPlayLinkConfirmationCarriesTheCalendarFile()
public function testMailAfterJoiningATeamCarriesTheCalendarFile() // GroupMemberJoined event
public function testEventWithoutAStartTimeGetsNoAttachment()      // 'attachments' === []
public function testCancellationMailHasNoAttachment()
public function testMailGoesOutWithoutTheFileWhenTheCalendarFails()
{
    // bind an OrderCalendar whose attachments() throws \RuntimeException
    $this->assertCount(1, $this->catlabApi->sendEmailCalls);
    $this->assertSame([], $this->catlabApi->sendEmailCalls[0]['attachments']);
}
public function testMailIsSentAgainWithoutTheFileWhenAccountsAnswers400()
{
    // sendEmailExceptionWithAttachments = ClientException with a 400 response
    $this->assertCount(1, $this->catlabApi->sendEmailCalls);
    $this->assertSame([], $this->catlabApi->sendEmailCalls[0]['attachments']);
}
public function testA429IsNotRetried() // sendEmailException = ClientException 429: 0 calls recorded, no second attempt
```

- [ ] **Step 2: Run** `bin/integration-tests.sh --filter ConfirmationMailAttachmentTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** Catch `\Throwable` around `attachments()` and log it. Retry once with `[]` only for a `ClientException` with status 400 on a call that had attachments, and log the response body.

- [ ] **Step 4: Run the full suites.** `bin/integration-tests.sh` and `docker compose exec webserver vendor/bin/phpunit --testsuite Unit`. Expected: PASS.

- [ ] **Step 5: Commit** with the message `Attach the calendar file to the confirmation mail`.

- [ ] **Step 6: Follow-up outside this plan.** After the release of `laravel-catlab-accounts` 4.6.0, run `docker compose exec webserver composer require catlabinteractive/laravel-catlab-accounts:^4.6`. Until then client 4.5.0 ignores the fifth argument and the mail goes out without the file.
