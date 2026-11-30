# Team invitations and a calendar file in the confirmation mail

Date: 2026-11-30
Status: approved on 2026-11-30

## Intent

The confirmation mail asks the buyer to register their team members. The line is the first item under "Voorbereiding", so it reads as a required step. The flow behind it is long, and the mail does not say what a team gets for the work.

Thijs decided to keep team invitations for one reason: the newsletter audience. A teammate who accepts an invitation logs in through accounts. Accounts then shows its consent step with the Eukles opt-ins, and one of those is the newsletter. Each teammate who finishes the step is a possible new subscriber.

The teammate needs a reason to finish the step. The reason is the event mail with a calendar file (.ics) attached. Today the confirmation mail has no calendar file.

This is two parts of work. Part 1 puts the calendar file in the mail. Part 2 makes the invitation flow shorter. Part 1 goes first, because part 2 promises the file to teammates.

## Goals

- The confirmation mail carries the dates of the order as an .ics attachment.
- A buyer can invite teammates on the thanks page, right after the order.
- An invited teammate reaches "accepted" with one click in the mail plus the accounts login.
- The invitation mail says which quiz it is about and who sent the invitation.
- The confirmation mail presents the invitation as an offer, not as preparation.

## Non-goals

- No consent or newsletter code in this site. Accounts and Eukles own that.
- No change to the consent step of accounts. The newsletter spec in accounts notes that pre-ticked boxes do not count as consent under EU law. That point stays with accounts.
- No inline "add to calendar" card with accept and decline buttons in mail clients. The file is a plain attachment.
- No removal of the members tab on the team page. It stays as the place to manage members later.

## Anti-goals

- A teammate must not be added to a team, or to any list, without their own login and acceptance.
- The invitation mail must not hold the full practical information and the calendar file. Those come after acceptance. If the invitation holds everything, few teammates log in.
- A failed or missing attachment must never stop the confirmation mail.

## How it works today

- `App\Listeners\SendEmail::sendConfirmationEmail` renders the mail through `App\Services\EmailTemplates` and sends it with `ApiClient::sendEmail($subject, $body, $recipient, $fromName)` from `catlabinteractive/laravel-catlab-accounts` (v4.5.0).
- Accounts receives it on `POST api/1.0/users/{id}/mail` (`Accounts\Controllers\API\Users::mail`), limits it to 20 mails per hour per user, and stores it in `mail_queue` (`Accounts\Mailing\MailQueue`). A cron command sends the queue through `CatLab\Mailer`. No part of this chain knows attachments. The SMTP service of the mailer attaches only images.
- `App\Services\OrderCalendar::render($order)` already builds the .ics text. `OrderController@calendar` serves it from the thanks page.
- A team admin adds a member on the members tab of the team page (`GroupMemberController`, a generic CRUD screen). `Api\V1\Controllers\Groups\GroupMemberController::afterSaveEntity` creates the row with a token and sends the `groupInvite` mail.
- The mail links to `GroupController@viewInvitation`, a page with one button "Accepteren". The button goes to `GroupController@acceptInvitation`, which is behind login. After login the member row gets its user, and `SendConfirmationEmailAfterGroupJoin` sends the confirmation mail of each accepted order that is not finished.
- A team from a guest order (an order without login) has no members until the buyer logs in and claims it. `GroupMemberPolicy::create` allows only a team admin to add members, so a guest buyer cannot invite anyone before the claim.

## Approaches

Three ways to give teammates the event information were on the table.

1. A link in the mail to the existing .ics download, plus a line that asks the buyer to forward the mail. Small, one repository. It drops the member flow, so it adds nothing to the newsletter audience.
2. A real .ics attachment. It needs a change in accounts and in the client library before this site can use it.
3. Keep member registration and make the flow shorter.

Thijs picked 2 and 3 together. Approach 1 was my recommendation before the newsletter goal was known. With that goal, the accept step with login is the point of the feature, and 2 and 3 fit it.

Inside approach 3, I first proposed an accept step without an account. Thijs kept the login, because the opt-in question lives in the accounts login.

## Part 1: calendar attachment

Four pull requests, in this order. Each one is safe to deploy alone.

### Mailer (`catlabinteractive/mailer`)

- The mailer has one service, `Services/SMTP.php`, and it attaches only `Image` objects from a file path. `Mail` has no generic attachment.
- Add an attachment to `Mail` that holds a filename, a content type and the content as a string. The SMTP service sends it. Release the package, then update it in accounts.

### Accounts (`accounts.catlab.eu`)

- `POST api/1.0/users/{id}/mail` accepts an optional `attachments` list. Each item has `filename`, `contentType` and `content` (base64).
- Limits, my call: at most 3 attachments, at most 256 KB decoded in total, and only the content type `text/calendar`. A request that breaks a limit gets a 400 answer and no mail is queued. The caller decides what to do next. The short allow-list keeps the route from becoming a general file sender. If a product needs another type, add it to the list.
- `mail_queue` gets a nullable column for the attachments as JSON. `MailQueue::push` stores them and `MailQueue::send` adds them to the mail. If adding an attachment throws, the queue sends the mail without it and logs the error.
- Wire format, my call: the builder picks nested form fields or a JSON body. The form post that the 4.5.0 client sends today must keep working unchanged.
- A request without `attachments` behaves exactly as today.

### Client library (`laravel-catlab-accounts`)

- `ApiClient::sendEmail` gets an optional last parameter `$attachments`, an array of `[ filename, contentType, content ]` with raw content. The client does the base64 step.
- The library does not limit attachments. It passes on any number, size and content type. Thijs decided that only accounts enforces the limits. The same applies to the mailer package.
- Release as 4.6.0. Existing callers do not change.

### This site

- If the order is accepted and its ticket category has a date with a start time, `SendEmail::sendConfirmationEmail` attaches `OrderCalendar::render($order)`. This applies to both confirmation types. The filename is the event slug plus `.ics`, the same as the download.
- If rendering the calendar throws, log it and send the mail without the file.
- If accounts answers 400 to a mail with an attachment, send the mail once more without the file and log the answer.
- The mail text does not need a new placeholder. The attachment is not part of the editable text, so organisations with their own text get it too.
- The cancellation mail gets no attachment.

Accounts ignores unknown input today, so this site can ship before accounts without an error. The file then appears as soon as accounts is live.

## Part 2: invitation flow

All in this repository.

### Confirmation mail

- Remove "Stel de leden van je team in op de team pagina" from "Voorbereiding" in `emails/tickets/confirmation.blade.php` and in `emails/editable/confirmation.html`. The play-link versions do not have the line.
- Add one paragraph below the preparation list: "Nodig je teamgenoten uit, dan krijgen zij deze info en het agendabestand ook." with a link.
- The link target, my call: the thanks page of the order (signed URL) for the buyer, with the invitation form in view. A member who got the mail after joining sees the same link and lands on the same page.
- New placeholder `order.invite_url` for own texts. An organisation that already wrote its own confirmation text keeps its old line until someone edits it. No migration of stored texts.

### Thanks page

- For an accepted order with a team, the thanks page gets a block "Nodig je teamgenoten uit". It has a short line on what teammates get, and a form with a name and an email address per teammate. The buyer can add rows.
- The block lists the invitations that were already sent for this team. Accepted ones have a mark. A buyer who returns sees the state.
- An open invitation has a "withdraw" action that deletes it. This frees its place and corrects a typing error. An accepted member can be removed only on the team page, by a team admin.
- Submit creates one invitation per row and sends one invitation mail per row. It reuses the logic that `afterSaveEntity` has today. Move that logic to a service that both callers use.
- Access, my call: the same rule as the thanks page itself. A logged-in user who can view the order can invite, and so can a visitor with the signed thanks URL. This lets a guest buyer invite without the claim step.
- Inviter, my call: if a user is logged in, that user is the inviter. For a visitor with the signed URL, the inviter is the order's buyer (`$order->user`). The inviter is the reply-to address, and the mail counts against the inviter's limit in accounts.
- Inviter name in the mail, my call: the username. A guest buyer has no username. In that case the mail says that the team invites the teammate, for example "Team Quizmasters nodigt je uit".
- Limits, my call: at most 10 open invitations per team, and one invitation per address per team. A second submit of the same address sends nothing and shows the address as already invited. The accounts limit of 20 mails per hour per user still applies. If accounts refuses a mail, show the existing message for that case.
- The limits live in the shared service, so they apply to the members tab too.
- Rows are handled one by one. If a mail fails, that row is not saved and the page names it. Rows that were sent before it stay.
- Addresses of other people are not shown in full to a visitor who is not the logged-in buyer or a team member. Use the existing `OrderController::maskEmail`.

### Invitation mail

- The default text names the inviter, the team, and the upcoming quizzes of the team: event name and first date of each accepted order that is not finished. With no upcoming quiz, the mail falls back to the team line alone.
- It says what the teammate gets after acceptance: the practical information and the calendar file.
- One button, "Ik speel mee", that goes straight to `GroupController@acceptInvitation`.
- New placeholder for own texts, for example `team.events`, a block with the upcoming quizzes. The existing placeholders keep their meaning. `invitation.button` now points to the accept URL.

### Accept step

- The button in the mail goes to the accept route. It is behind login, so the teammate passes the accounts login and its consent step, then returns and is a member.
- `viewInvitation` stays for links in old mails. If the token is valid, it redirects to the accept route.
- After acceptance the teammate lands on a short page, my call: "Je bent erbij", with the team name, the upcoming quizzes and the "Toevoegen aan agenda" button for each. Today they land on the generic team page.
- `SendConfirmationEmailAfterGroupJoin` already sends the confirmation mail after the join. With part 1 that mail carries the calendar file. No change needed there.
- A team from a guest order has no admin yet. If a teammate accepts before the buyer claims the team, the teammate joins as a plain member.
- The claim rule changes, my call. Today `OrderController@claim` and `ClaimGuestCheckoutTeams` refuse the claim of a team that has a member (`Group::hasMembers()`). With that rule, one accepted teammate blocks the claim for good. In the new rule, a team without an admin is open to a claim by the buyer. If the buyer is already a plain member, the claim makes that member row admin.
- Until the claim, the buyer of such a team is not a member. The confirmation and cancellation mails go to members, so the buyer is added as a recipient for a team without an admin.

## Tests

- Integration tests exist for the invitation mail (`GroupInvitationMailTest`), the thanks page (`OrderThanksPageTest`), guest orders (`GuestCheckoutTest`) and mail templates. Extend them for these cases:
  - The attachment reaches the client.
  - If the calendar fails or accounts answers 400, the mail still goes out.
  - The invitation form works for a logged-in buyer and for a signed URL.
  - The limits, the withdraw action and a failed row.
  - The new mail text and the direct accept link.
  - The claim of a guest team that already has a member.
- Accounts and the client library get tests in their own style for the attachment limits and the queue round trip.

## Left to the builder

- The exact Dutch wording of the new texts, in the tone of the existing mails and thanks page.
- The layout of the invitation block, with the styles the thanks page already uses.
- The column type and JSON shape in `mail_queue`.
- The wire format of `attachments`.
