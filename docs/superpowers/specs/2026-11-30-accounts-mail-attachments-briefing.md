# Briefing for catlab-accounts: attachments on the product mail route

Date: 2026-11-30
From: the catlab-events work in pull request CatLabInteractive/catlab-events#152
For: the developers of `catlab-accounts`

## The request in one paragraph

Products send mail through `POST api/1.0/users/{id}/mail`. The tickets site (catlab-events) wants to attach a calendar file (.ics) to the order mail, so a quiz team has the date in its agenda. The route and the mail queue cannot carry an attachment today. We ask for an optional `attachments` field on that route, stored in the queue and sent with the mail. A request without the field must behave exactly as today.

## Why

The tickets site invites teammates of a buyer by mail. A teammate who accepts logs in through accounts and meets the Eukles opt-in step there. The calendar file in the order mail is the reason for a teammate to accept. So this change supports the newsletter audience, not only convenience.

## What exists today

These facts come from the `catlab-accounts` checkout at commit `ac34dbe7`.

- `Accounts\Controllers\API\Users::mail` reads `subject`, `body`, `target` and `fromName` with `$this->request->input(...)`. It limits each user to 20 mails per hour (`MAIL_PER_HOUR`) and calls `MailQueue::push`.
- `Accounts\Mailing\MailQueue` stores the mail in the table `mail_queue`. The cron command `commands/sendQueuedMails.php` sends it. Sent rows are deleted after 7 days, failed rows after 30 days.
- `MailQueue::send` builds a `CatLab\Mailer\Models\Mail` and calls `Mailer::getInstance()->send($mail)`.
- `catlabinteractive/mailer` is at v4.0.0. Its `Mail` model has images only. `Services/SMTP.php` passes each image to PHPMailer with `addAttachment($path, ...)`, from a file path.
- The client library `laravel-catlab-accounts` 4.5.0 posts the mail as form fields (`form_params`).
- `tests/integration/Api/UsersMailClientCredentialsTest.php` covers the route and the queue.

## What we ask you to build

### 1. Mailer package: a generic attachment

- Add an attachment to `CatLab\Mailer\Models\Mail` that holds a filename, a content type and the content as a string in memory.
- `Services/SMTP.php` sends it. PHPMailer has `addStringAttachment($content, $filename, $encoding, $type)` for this.
- The package does not limit the type, the size or the number of attachments. Thijs decided that only accounts enforces limits.
- Release the package and update it in `catlab-accounts`.

### 2. The route accepts `attachments`

`attachments` is an optional list. Each item has three fields:

| Field | Meaning |
|---|---|
| `filename` | The name the recipient sees, for example `grote-herfstquiz.ics` |
| `contentType` | The media type, for example `text/calendar` |
| `content` | The file content, base64 encoded |

Proposal for the wire format: a request with attachments has a JSON body, as `POST api/1.0/users` already accepts. A request without attachments keeps the form post of client 4.5.0. Please settle the format together with the change in `laravel-catlab-accounts`, because both sides must match. Example body:

```json
{
  "subject": "Grote Herfstquiz: We zijn er bij!",
  "body": "<html>...</html>",
  "target": "teamlid@example.com",
  "fromName": "Quizfabriek",
  "attachments": [
    {
      "filename": "grote-herfstquiz.ics",
      "contentType": "text/calendar",
      "content": "QkVHSU46VkNBTEVOREFSDQo..."
    }
  ]
}
```

### 3. Limits, enforced in accounts only

- At most 3 attachments in one mail.
- At most 256 KB in total, measured after base64 decoding.
- Only the content type `text/calendar`. If a product needs another type later, add it to the list.
- `content` must be valid base64.
- `filename` must be a plain name: no path, no control characters, a sensible maximum length. It ends up in a mail header.

A request that breaks a limit gets HTTP 400 with the usual JSON error, and no mail is queued. The route must not drop the attachment silently, because the product decides what happens next.

The short allow-list keeps the route from becoming a general file sender for any product that holds client credentials.

### 4. The rate limit and a rejected request

The tickets site reacts to a 400 on a mail with an attachment in one way: it sends the same mail once more without the file. Two points follow from that.

- Please apply the attachment limits before the rate limiter counts the request. If the limiter counts first, one order mail uses 2 of the 20 mails per hour of that user.
- Please use 400 only for a request that the caller can repair. The tickets site does not retry on 429 or on a 5xx answer.

### 5. The queue stores the attachments

- Add a nullable column to `mail_queue`, for example `mq_attachments` as `mediumtext` with JSON. Add the upgrade file in `db/` and update `db/schema.sql`.
- `MailQueue::push` gets an optional parameter for the attachments and stores them.
- `MailQueue::send` adds them to the `Mail` before it sends.
- If adding an attachment throws, send the mail without it and log the error. A broken attachment must never cost the buyer the order mail. The retry and backoff logic stays as it is for real send failures.
- The existing cleanup already deletes sent rows after 7 days, so the stored file content does not grow without limit.

## Compatibility and order of release

1. Release the mailer package.
2. Deploy `catlab-accounts` with the route and queue change.
3. Release `laravel-catlab-accounts` 4.6.0, where `sendEmail` gets a fifth parameter `$attachments`.
4. The tickets site updates the client library. Its code already passes the file (pull request #152).

Each step is safe alone. Client 4.5.0 never sends the field, so nothing changes for existing products until step 4.

## Tests we expect

- A mail with one calendar attachment is queued, and the sent `Mail` carries it with the right name, type and content.
- A request without `attachments` gives the same queue row as today.
- Each limit answers 400 and queues nothing: a fourth attachment, more than 256 KB, another content type, invalid base64, a filename with a path.
- A rejected request does not count against the limit of 20 mails per hour.
- A failure while adding the attachment still sends the mail, without the file.
- A failed send with an attachment is retried later and keeps the attachment.

## Out of scope

- Inline calendar invitations with accept and decline buttons in the mail client. The file is a plain attachment with `METHOD:PUBLISH`.
- Attachments on the mails that accounts sends itself.
- Any change to the consent step or to the Eukles opt-ins.

## Where to read more

- Design: `docs/superpowers/specs/2026-11-30-team-invitations-and-calendar-attachment-design.md` in catlab-events, section "Part 1: calendar attachment".
- The caller: `App\Listeners\SendEmail::sendConfirmationEmail` and `App\Services\OrderCalendar::attachments` in catlab-events.
- The tickets site sends this array to the client library: `[ 'filename' => string, 'contentType' => 'text/calendar', 'content' => raw string ]`. The client library does the base64 step.
