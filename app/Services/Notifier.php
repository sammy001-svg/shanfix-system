<?php
namespace App\Services;

use App\Core\ActivityLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Settings;
use App\Core\View;

/**
 * Decides what to send, renders it, queues it, and dispatches it.
 *
 * Everything goes through the queue so a slow or unreachable mail server
 * never blocks the person clicking "send", and every attempt is on record.
 */
class Notifier
{
    public const EVENTS = [
        // Quotations
        'quotation_sent'      => 'Quotation sent to client',
        'quotation_accepted'  => 'Quotation accepted — confirming we are proceeding',
        'quotation_expiring'  => 'Quotation about to expire',

        // Invoices and money
        'invoice_sent'        => 'Invoice sent to client',
        'payment_reminder'    => 'Payment due shortly (before the due date)',
        'invoice_overdue'     => 'Overdue invoice reminder',
        'payment_partial'     => 'Part payment received, balance outstanding',
        'payment_received'    => 'Payment received in full',
        'receipt_issued'      => 'Receipt issued',

        // Production
        'proof_ready'         => 'Proof ready for client approval',
        'job_in_production'   => 'Job has gone into production',
        'job_ready'           => 'Job ready for collection',

        // Delivery
        'delivery_dispatched' => 'Delivery dispatched — on the way',
        'delivery_confirmed'  => 'Delivery received and signed for',

        // Account
        'statement_sent'      => 'Statement of account',

        // Artwork
        'artwork_ready'       => 'Artwork ready for client approval',
        'artwork_approved'    => 'Artwork approved — thank you',

        // Asking a client what they want
        'job_request'         => 'Asking a client to fill in a job brief',

        // Client portal
        'client_otp'          => 'Verification code for the client portal',

        // Somebody who asked to see one of the systems we sell, and has
        // been given a login to it.
        'demo_ready'          => 'Demo account ready — the link and the login',

        // Partners
        //
        // Registered here as well as dispatched, because this list is what
        // the Settings screen offers to write a template for. An event
        // missing from it can still be sent — with the event name as the
        // subject, no body, and no SMS at all, because there is no
        // template for one.
        'partner_code'        => 'Verification code for the partner portal',
        'partner_approved'    => 'Partner application approved',
        'partner_paid'        => 'Commission paid out to a partner',

        // Keeping a partner told about their own customers. They cannot
        // raise a quotation, an invoice or a payment themselves — that is
        // ours to do — so without these they would only find out what has
        // happened on their account by logging in and looking.
        'partner_client_registered' => 'A partner has registered a customer',
        'partner_document'          => 'Quotation or invoice raised for a partner\'s customer',
        'partner_payment'           => 'A partner\'s customer has paid',

        // Bulk SMS — the platform customers and partners send their own
        // texts through. BulkSms\Alerts is what sends these.
        'bulk_campaign_done'   => 'SMS campaign finished sending',
        'bulk_low_balance'     => 'SMS balance running low',
        'bulk_topup'           => 'SMS units added to an account',
        'bulk_sender_approved' => 'Sender ID approved',
        'bulk_sender_rejected' => 'Sender ID not approved',
    ];

    /**
     * Characters of the share token used in the SMS short link. Ten hex
     * characters is 40 bits — far too many to guess — and saves about 41
     * characters against the full link, which is the difference between one
     * billable SMS part and two.
     */
    public const SHORT_TOKEN_LENGTH = 10;

    /**
     * Events whose message is about a job or a delivery rather than a
     * document. The email template uses this to pick the detail block.
     */
    public const JOB_EVENTS = [
        'proof_ready', 'job_in_production', 'job_ready',
        'delivery_dispatched', 'delivery_confirmed',
    ];

    /**
     * Events that go to one recipient and no other, whatever else is on
     * the client's record.
     *
     * A client may list four addresses and three numbers, and every
     * invoice, quotation and delivery note should reach all of them. A
     * verification code is the exception: it is a credential, and copying
     * it to the whole accounts department hands everyone in it a way into
     * somebody else's portal. So a code goes where it was asked for.
     */
    public const PRIVATE_EVENTS = ['client_otp', 'partner_code'];

    // -- Queueing ------------------------------------------------------

    /**
     * Queue a message on each requested channel.
     *
     * @param array      $context  Placeholder values plus recipient details
     * @param bool       $force    Ignore the per-event toggles (an operator
     *                             pressing "send" overrides the automation)
     * @param array|null $channels Restrict to these channels; null = both
     *
     * @return array{queued:int, skipped:array<int,string>}
     */
    public static function dispatch(
        string $event,
        array $context,
        bool $force = false,
        ?array $channels = null
    ): array {
        $queued  = 0;
        $skipped = [];

        foreach (['email', 'sms'] as $channel) {
            if ($channels !== null && !in_array($channel, $channels, true)) {
                continue;
            }

            $enabled = Settings::bool("notify_{$event}_{$channel}", false);

            if (!$enabled && !$force) {
                continue;
            }

            $result = $channel === 'email'
                ? self::queueEmail($event, $context)
                : self::queueSms($event, $context);

            // An int is how many recipients were queued on this channel —
            // a client with three addresses on file queues three.
            if (is_int($result)) {
                $queued += $result;
            } elseif (is_string($result)) {
                $skipped[] = $result;
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /**
     * Queue the email, once for every address the client should get it on.
     *
     * One row per recipient rather than one row with four addresses in it:
     * a bounce then belongs to the address that bounced, a retry retries
     * only that one, and the log answers "was it sent to accounts?" by
     * naming accounts.
     *
     * @return int|string recipients queued, or why none were
     */
    private static function queueEmail(string $event, array $context): int|string
    {
        if (!Settings::bool('smtp_enabled')) {
            return 'Email is not enabled in Settings.';
        }

        $to = self::recipients('email', $event, $context);

        if ($to === []) {
            return 'No valid email address on file for ' . ($context['client_name'] ?? 'this client') . '.';
        }

        $company = Settings::company();

        // Mail clients fetch images over the internet, so the logo needs an
        // absolute URL and a route that does not require a session.
        $company['logo_url'] = $company['logo'] !== ''
            ? self::absoluteUrl('/brand/logo')
            : '';

        $queued = 0;

        foreach ($to as $one) {
            // Each copy is addressed to whoever that address belongs to, so
            // the accounts clerk is not greeted by the managing director's
            // first name. Where we were not told, the client's own contact
            // name stands, exactly as before.
            $ctx = $context;

            if ($one['name'] !== '') {
                $ctx['contact_name'] = self::firstName($one['name']);
            }

            $subject = self::render(Settings::get("tpl_{$event}_subject", ucfirst($event)), $ctx);
            $intro   = self::render(Settings::get("tpl_{$event}_intro", ''), $ctx);

            $html = View::capture('emails/document', [
                'event'   => $event,
                'intro'   => $intro,
                'context' => $ctx,
                'company' => $company,
                'footer'  => Settings::get('email_footer_note', ''),
            ], null);

            Database::insert('notifications', [
                'channel'        => 'email',
                'event'          => $event,
                'recipient'      => $one['value'],
                'recipient_name' => $one['name'] !== ''
                                      ? $one['name']
                                      : ($context['contact_name'] ?? ($context['client_name'] ?? null)),
                'subject'        => mb_substr($subject, 0, 255),
                'body'           => $html,
                'entity_type'    => $context['entity_type'] ?? null,
                'entity_id'      => $context['entity_id'] ?? null,
                'client_id'      => $context['client_id'] ?? null,
                'created_by'     => Auth::id(),
            ]);

            $queued++;
        }

        return $queued;
    }

    /**
     * Queue the text, once for every number the client should get it on.
     *
     * Each one is a billable text, which is the point: the office asked
     * for the numbers to be told, and a number on the list that is not
     * texted is the one somebody later says never heard.
     *
     * @return int|string recipients queued, or why none were
     */
    private static function queueSms(string $event, array $context): int|string
    {
        if (!Settings::bool('sms_enabled')) {
            return 'SMS is not enabled in Settings.';
        }

        $template = Settings::get("tpl_sms_{$event}", '');

        if (trim((string) $template) === '') {
            return 'No SMS template set for this event.';
        }

        $to = self::recipients('sms', $event, $context);

        // SMS links must be short enough to leave room for the message.
        $smsContext = $context;
        $smsContext['link'] = $context['short_link'] ?? ($context['link'] ?? '');

        $queued = 0;

        foreach ($to as $one) {
            // A number the gateway cannot dial is dropped here rather than
            // failing three times at the gateway's expense. Normalising is
            // what decides that, and it is the same test as before.
            $phone = normalize_phone($one['value']);

            if ($phone === null) {
                continue;
            }

            $ctx = $smsContext;

            if ($one['name'] !== '') {
                $ctx['contact_name'] = self::firstName($one['name']);
            }

            Database::insert('notifications', [
                'channel'        => 'sms',
                'event'          => $event,
                'recipient'      => $phone,
                'recipient_name' => $one['name'] !== ''
                                      ? $one['name']
                                      : ($context['contact_name'] ?? ($context['client_name'] ?? null)),
                'body'           => self::render($template, $ctx),
                'entity_type'    => $context['entity_type'] ?? null,
                'entity_id'      => $context['entity_id'] ?? null,
                'client_id'      => $context['client_id'] ?? null,
                'created_by'     => Auth::id(),
            ]);

            $queued++;
        }

        if ($queued === 0) {
            return 'No valid phone number on file for ' . ($context['client_name'] ?? 'this client') . '.';
        }

        return $queued;
    }

    /**
     * Everybody this message should reach on this channel.
     *
     * The address in the context comes first — it is the one on the client
     * record, the one printed on the document — then every other contact
     * on file for the same client. Where there is no client behind the
     * message, which is most of the internal and partner events, the list
     * is just the one address, and the caller does not have to know the
     * difference.
     *
     * @param  string $channel 'email' or 'sms'
     * @return array<int,array{value:string,name:string,label:string}>
     */
    private static function recipients(string $channel, string $event, array $context): array
    {
        $isEmail     = $channel === 'email';
        $primary     = trim((string) ($context[$isEmail ? 'email' : 'phone'] ?? ''));
        $primaryName = trim((string) ($context['contact_name'] ?? ($context['client_name'] ?? '')));

        $clientId = (int) ($context['client_id'] ?? 0);

        // A verification code is not copied to the rest of the office.
        if (in_array($event, self::PRIVATE_EVENTS, true)) {
            $clientId = 0;
        }

        // A caller that has already decided who gets it — a reply to one
        // person, a resend to one address — says so and is obeyed.
        if (!empty($context['only_primary'])) {
            $clientId = 0;
        }

        return $isEmail
            ? Contacts::emails($clientId, $primary, $primaryName)
            : Contacts::phones($clientId, $primary, $primaryName);
    }

    // -- Sending -------------------------------------------------------

    /**
     * Send queued messages. Called by cron.php, or directly after a user
     * action so they see the result immediately.
     *
     * @return array{sent:int, failed:int, processed:int}
     */
    /**
     * Send what is waiting.
     *
     * @param int|null $limit     how many to attempt; null takes the setting
     * @param int|null $onlyId    one message, whatever its schedule
     * @param bool     $clientToo whether client-facing messages may go now.
     *                            False holds them for the sending window and
     *                            sends everything internal — a colleague's
     *                            e-mail at nine at night wakes nobody, and a
     *                            client's text does.
     *
     * @return array{sent:int, failed:int, processed:int, held:int, stopped:?string}
     */
    public static function processQueue(
        ?int $limit = null,
        ?int $onlyId = null,
        bool $clientToo = true
    ): array {
        $maxAttempts = Settings::int('notify_max_attempts', 3);
        $limit       = $limit ?? max(1, Settings::int('notify_batch_size', 60));
        $giveUpAfter = max(1, Settings::int('notify_give_up_after', 5));

        $where  = "status = 'queued' AND attempts < :max";
        $params = ['max' => $maxAttempts];

        if ($onlyId !== null) {
            $where .= ' AND id = :id';
            $params['id'] = $onlyId;
        } else {
            $where .= ' AND (scheduled_at IS NULL OR scheduled_at <= NOW())';

            if (!$clientToo) {
                $where .= " AND audience = 'internal'";
            }
        }

        $rows = Database::all(
            "SELECT * FROM notifications WHERE {$where} ORDER BY id ASC LIMIT " . max(1, $limit),
            $params
        );

        $sent    = 0;
        $failed  = 0;
        $stopped = null;

        // How many in a row have failed to leave the building. One bad
        // address among good ones is nothing to do with the transport;
        // five refusals in a row is the mail server being down, and the
        // sixth attempt will fail exactly like the first — it will just
        // take another two seconds to say so. Forty of those is most of
        // the gap between cron runs, and it buries the log.
        $inARow = 0;

        $mailer = new Mailer();
        $sms    = new Sms();

        foreach ($rows as $row) {
            if ($inARow >= $giveUpAfter) {
                $stopped = 'gave up after ' . $inARow . ' failures in a row — '
                         . 'the mail or SMS server looks to be down. '
                         . 'What is left stays queued for the next run.';
                break;
            }

            // Claim the row so two overlapping cron runs cannot double-send.
            $claimed = Database::run(
                "UPDATE notifications SET status = 'sending', attempts = attempts + 1
                  WHERE id = :id AND status = 'queued'",
                ['id' => $row['id']]
            )->rowCount();

            if ($claimed === 0) {
                continue;
            }

            $result = $row['channel'] === 'email'
                ? $mailer->send(
                    $row['recipient'],
                    (string) ($row['recipient_name'] ?? ''),
                    (string) $row['subject'],
                    (string) $row['body']
                  )
                : $sms->send($row['recipient'], (string) $row['body']);

            if ($result['ok']) {
                Database::update('notifications', [
                    'status'       => 'sent',
                    'sent_at'      => date('Y-m-d H:i:s'),
                    'provider_ref' => $result['ref'] ?? null,
                    'cost'         => $result['cost'] ?? null,
                    'last_error'   => null,
                ], ['id' => $row['id']]);

                $sent++;
                $inARow = 0;
            } else {
                $attempts = (int) $row['attempts'] + 1;
                $giveUp   = $attempts >= $maxAttempts;

                Database::update('notifications', [
                    'status'     => $giveUp ? 'failed' : 'queued',
                    'last_error' => mb_substr((string) ($result['error'] ?? 'Unknown error'), 0, 500),
                ], ['id' => $row['id']]);

                $failed++;
                $inARow++;

                Logger::warning('Notification send failed', [
                    'id'      => $row['id'],
                    'channel' => $row['channel'],
                    'error'   => $result['error'] ?? '',
                ]);
            }
        }

        return [
            'sent'      => $sent,
            'failed'    => $failed,
            'processed' => $sent + $failed,
            // What was left where it was because this is not its hour.
            'held'      => $onlyId === null && !$clientToo ? self::heldForWindow() : 0,
            'stopped'   => $stopped,
        ];
    }

    /** Client messages waiting for the sending window to come round. */
    public static function heldForWindow(): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM notifications
              WHERE status = 'queued' AND audience = 'client'
                AND attempts < :max
                AND (scheduled_at IS NULL OR scheduled_at <= NOW())",
            ['max' => Settings::int('notify_max_attempts', 3)],
            0
        );
    }

    // -- Building context ----------------------------------------------

    /**
     * Everything a template might need about a document, including the
     * public share link.
     */
    public static function documentContext(array $doc): array
    {
        $token = self::ensureToken((int) $doc['id'], $doc['public_token'] ?? null);
        $link  = self::publicUrl($token);

        $paid    = (float) ($doc['amount_paid'] ?? 0);
        $balance = (float) ($doc['balance'] ?? 0);

        return [
            'entity_type'  => 'document',
            'entity_id'    => (int) $doc['id'],
            'client_id'    => (int) $doc['client_id'],
            'client_name'  => $doc['client_name'] ?? '',
            'contact_name' => self::firstName($doc['client_contact'] ?? ($doc['client_name'] ?? '')),
            'email'        => $doc['client_email'] ?? '',
            'phone'        => $doc['client_phone'] ?? '',
            'company_name' => Settings::get('company_name', 'Shanfix Technology'),
            'company_phone'=> Settings::get('company_phone', ''),
            'doc_number'   => $doc['doc_number'] ?? '',
            'doc_type'     => ucfirst((string) ($doc['doc_type'] ?? 'document')),
            'title'        => $doc['title'] ?? '',
            'amount'       => money($doc['total'] ?? 0),
            'subtotal'     => money($doc['subtotal'] ?? 0),
            'vat'          => money($doc['vat_amount'] ?? 0),
            'discount'     => money($doc['discount_amount'] ?? 0),
            'paid'         => money($paid),
            'balance'      => money($balance),
            'total_raw'    => (float) ($doc['total'] ?? 0),
            'balance_raw'  => $balance,
            'issue_date'   => fdate($doc['issue_date'] ?? null),
            'due_date'     => fdate($doc['due_date'] ?? null),
            'valid_until'  => fdate($doc['valid_until'] ?? null),
            'days_to_due'  => self::daysUntil($doc['due_date'] ?? null),
            'days_to_expiry' => self::daysUntil($doc['valid_until'] ?? null),
            'link'         => $link,
            'short_link'   => self::shortUrl($token),
            'document'     => $doc,
        ];
    }

    public static function jobContext(array $job): array
    {
        $stages = [
            'pending' => 'Queued', 'artwork' => 'Artwork', 'proof_sent' => 'Proof sent',
            'approved' => 'Approved', 'production' => 'In production', 'finishing' => 'Finishing',
            'ready' => 'Ready', 'delivered' => 'Delivered', 'on_hold' => 'On hold',
            'cancelled' => 'Cancelled',
        ];

        return [
            'entity_type'  => 'job',
            'entity_id'    => (int) $job['id'],
            'client_id'    => (int) $job['client_id'],
            'client_name'  => $job['client_name'] ?? '',
            'contact_name' => self::firstName($job['client_contact'] ?? ($job['client_name'] ?? '')),
            'email'        => $job['client_email'] ?? '',
            'phone'        => $job['client_phone'] ?? '',
            'company_name' => Settings::get('company_name', 'Shanfix Technology'),
            'company_phone'=> Settings::get('company_phone', ''),
            'company_address' => Settings::get('company_address', ''),
            'job_number'   => $job['job_number'] ?? '',
            'job_title'    => $job['title'] ?? '',
            'job_stage'    => $stages[$job['stage'] ?? ''] ?? ucfirst((string) ($job['stage'] ?? '')),
            'description'  => $job['description'] ?? '',
            'due_date'     => fdate($job['due_date'] ?? null),
            'doc_number'   => $job['doc_number'] ?? '',
            'link'         => '',
            'job'          => $job,
        ];
    }

    /**
     * Context for a delivery note. Carries the details a client actually
     * wants when something is on its way: who is bringing it, in what, and
     * where to.
     */
    public static function deliveryContext(array $note): array
    {
        return [
            'entity_type'   => 'delivery_note',
            'entity_id'     => (int) $note['id'],
            'client_id'     => (int) $note['client_id'],
            'client_name'   => $note['client_name'] ?? '',
            'contact_name'  => self::firstName($note['client_contact'] ?? ($note['client_name'] ?? '')),
            'email'         => $note['client_email'] ?? '',
            'phone'         => $note['client_phone'] ?? '',
            'company_name'  => Settings::get('company_name', 'Shanfix Technology'),
            'company_phone' => Settings::get('company_phone', ''),
            'dn_number'     => $note['dn_number'] ?? '',
            'job_number'    => $note['job_number'] ?? '',
            'doc_number'    => $note['doc_number'] ?? '',
            'job_title'     => $note['job_title'] ?? '',
            'delivery_date' => fdate($note['delivery_date'] ?? null),
            'delivered_to'  => $note['delivered_to'] ?? '',
            'delivery_address' => $note['delivery_address'] ?? '',
            'delivered_by'  => $note['delivered_by'] ?? '',
            'vehicle_reg'   => $note['vehicle_reg'] ?? '',
            'received_by'   => $note['received_by'] ?? '',
            'received_at'   => fdate($note['received_at'] ?? null),
            'link'          => '',
            'delivery'      => $note,
        ];
    }

    /**
     * Context for a statement of account.
     *
     * @param array $client    clients row, including its public_token
     * @param array $statement the built statement, for the figures
     */
    public static function statementContext(array $client, array $statement): array
    {
        $token   = Statement::ensureToken((int) $client['id'], $client['public_token'] ?? null);
        $ageing  = $statement['ageing'] ?? [];
        $overdue = array_sum($ageing) - (float) ($ageing['current'] ?? 0);

        // The oldest bucket carrying anything, in words a client understands.
        $oldest = '';
        foreach (['90_plus' => 'over 90 days', '61_90' => 'over 60 days',
                  '31_60' => 'over 30 days', '1_30' => 'up to 30 days'] as $key => $label) {
            if ((float) ($ageing[$key] ?? 0) > 0.004) {
                $oldest = $label;
                break;
            }
        }

        return [
            'entity_type'     => 'client',
            'entity_id'       => (int) $client['id'],
            'client_id'       => (int) $client['id'],
            'client_name'     => $client['name'] ?? '',
            'contact_name'    => self::firstName($client['contact_person'] ?? ($client['name'] ?? '')),
            'email'           => $client['email'] ?? '',
            'phone'           => $client['phone'] ?? '',
            'company_name'    => Settings::get('company_name', 'Shanfix Technology'),
            'company_phone'   => Settings::get('company_phone', ''),
            'balance'         => money($statement['closing'] ?? 0),
            'balance_raw'     => (float) ($statement['closing'] ?? 0),
            'overdue'         => money($overdue),
            'oldest_days'     => $oldest,
            'invoice_count'   => (string) count($statement['open_invoices'] ?? []),
            'statement_month' => date('F Y'),
            'link'            => self::absoluteUrl('/statement/' . $token),
            'short_link'      => self::absoluteUrl('/s/' . substr($token, 0, self::SHORT_TOKEN_LENGTH)),
            'statement'       => $statement,
        ];
    }

    /** Whole days from today until $date; null when there is no date. */
    private static function daysUntil(?string $date): string
    {
        if (!$date) {
            return '';
        }

        $target = strtotime($date);

        if ($target === false) {
            return '';
        }

        $days = (int) floor(($target - strtotime('today')) / 86400);

        return (string) $days;
    }

    /**
     * The newest proof still awaiting a decision on this job, with a share
     * token minted if it does not have one yet.
     *
     * Returns null when there is nothing pending — a proof_ready message
     * with no proof behind it would only confuse the client.
     *
     * @return array{id:int, token:string, link:string, short_link:string}|null
     */
    public static function pendingProof(int $jobId): ?array
    {
        $proof = Database::first(
            "SELECT id, public_token, version
               FROM job_files
              WHERE job_id = :id AND file_type = 'proof' AND status = 'pending'
           ORDER BY version DESC, id DESC
              LIMIT 1",
            ['id' => $jobId]
        );

        if (!$proof) {
            return null;
        }

        $token = (string) ($proof['public_token'] ?? '');

        if ($token === '') {
            $token = bin2hex(random_bytes(24));   // 48 hex chars
            Database::update('job_files', ['public_token' => $token], ['id' => $proof['id']]);
        }

        return [
            'id'         => (int) $proof['id'],
            'version'    => (int) $proof['version'],
            'token'      => $token,
            'link'       => self::absoluteUrl('/proof/' . $token),
            'short_link' => self::absoluteUrl('/p/' . substr($token, 0, self::SHORT_TOKEN_LENGTH)),
        ];
    }

    /** Mint a share token the first time a document needs a public link. */
    public static function ensureToken(int $documentId, ?string $existing = null): string
    {
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $token = bin2hex(random_bytes(24));   // 48 hex chars

        Database::update('documents', ['public_token' => $token], ['id' => $documentId]);

        return $token;
    }

    public static function publicUrl(string $token): string
    {
        return self::absoluteUrl('/view/' . $token);
    }

    /**
     * The same document on a much shorter URL, for SMS.
     *
     * The full link is 79 characters, which alone pushes a routine text over
     * one billable part. This trims it to about 38.
     */
    public static function shortUrl(string $token): string
    {
        return self::absoluteUrl('/v/' . substr($token, 0, self::SHORT_TOKEN_LENGTH));
    }

    /**
     * A full https://host/... URL. Email needs this: a mail client fetching
     * an image has no idea what our base path is, and cron runs have no
     * request to infer a host from — so set app.url in config.php.
     */
    public static function absoluteUrl(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $base = rtrim((string) Config::get('app.url', ''), '/');

        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url($path);
        }

        return $base . base_path() . $path;
    }

    /**
     * Can we build a link a client could actually click?
     *
     * In a web request the host header stands in for a missing app.url, so
     * links come out right. Cron has no request: the fallback resolves to
     * "localhost", and every share link, proof link and logo in a reminder
     * would point at the server's own loopback address. Better to hold the
     * message than to send a dead link to a customer.
     */
    public static function canBuildLinks(): bool
    {
        if (rtrim((string) Config::get('app.url', ''), '/') !== '') {
            return true;
        }

        return !empty($_SERVER['HTTP_HOST']);
    }

    /**
     * Replace {placeholders}. Unknown ones are stripped rather than left
     * visible, so a stray token never reaches a client.
     */
    public static function render(?string $template, array $context): string
    {
        $template = (string) $template;

        if ($template === '') {
            return '';
        }

        // Values that are true of every message, whoever dispatched it.
        // Eight templates use {company}, and before this it resolved only
        // on the paths that happened to remember to pass it — the rest
        // sent "nobody from  will ever ask you for it" and an SMS opening
        // with a bare colon. A caller that passes its own still wins.
        $context += [
            'company'         => Settings::get('company_name', 'Shanfix Technology'),
            'company_phone'   => Settings::get('company_phone', ''),
            'company_email'   => Settings::get('company_email', ''),
            'company_website' => Settings::get('company_website', ''),
        ];

        $out = preg_replace_callback(
            '/\{([a-z_]+)\}/i',
            static function (array $m) use ($context): string {
                $key = strtolower($m[1]);
                $val = $context[$key] ?? '';
                return is_scalar($val) ? (string) $val : '';
            },
            $template
        );

        // Tidy up the gaps left by empty placeholders.
        $out = preg_replace('/ {2,}/', ' ', (string) $out);

        return trim((string) $out);
    }

    private static function firstName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return 'there';
        }
        return explode(' ', $name)[0];
    }

    // -- Automatic reminders -------------------------------------------

    /**
     * Chase overdue invoices on the configured day offsets.
     * A lock row per invoice-per-offset stops repeat chasing.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueOverdueReminders(): array
    {
        return self::chase(
            'invoice_overdue',
            'overdue',
            (string) Settings::get('notify_overdue_days', '1,7,14'),
            "d.doc_type = 'invoice'
               AND d.status NOT IN ('cancelled','paid','draft')
               AND d.balance > 0
               AND d.due_date IS NOT NULL
               AND DATEDIFF(CURDATE(), d.due_date) = :days",
            'days_overdue'
        );
    }

    /**
     * Nudge before the due date, not after. Same machinery as the overdue
     * chase, counting the other way.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueDueReminders(): array
    {
        return self::chase(
            'payment_reminder',
            'due',
            (string) Settings::get('notify_due_days', '3'),
            "d.doc_type = 'invoice'
               AND d.status NOT IN ('cancelled','paid','draft')
               AND d.balance > 0
               AND d.due_date IS NOT NULL
               AND DATEDIFF(d.due_date, CURDATE()) = :days",
            'days_to_due'
        );
    }

    /**
     * Chase a quotation before it lapses. Only ones still open — an accepted
     * or rejected quote needs no chasing.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueExpiringQuotations(): array
    {
        return self::chase(
            'quotation_expiring',
            'expiring',
            (string) Settings::get('notify_expiry_days', '3'),
            "d.doc_type = 'quotation'
               AND d.status = 'sent'
               AND d.valid_until IS NOT NULL
               AND DATEDIFF(d.valid_until, CURDATE()) = :days",
            'days_to_expiry'
        );
    }

    /**
     * Monthly statements to everyone carrying a balance.
     *
     * Runs on one configured day of the month. The lock is keyed by month
     * rather than by date, so a cron that misses its day — server down,
     * outside the sending window — still catches up on the next run
     * without sending twice to anyone who already had theirs.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueStatements(): array
    {
        $day = Settings::int('notify_statement_day', 0);

        if ($day < 1 || $day > 28) {
            return ['queued' => 0, 'checked' => 0];   // 0 or nonsense = switched off
        }

        // Only from the chosen day onwards, so an early run does nothing.
        if ((int) date('j') < $day) {
            return ['queued' => 0, 'checked' => 0];
        }

        if (!Settings::bool('notify_statement_sent_email')
            && !Settings::bool('notify_statement_sent_sms')) {
            return ['queued' => 0, 'checked' => 0];
        }

        $clients = Database::all(
            "SELECT c.* FROM clients c
              WHERE c.status = 'active'
                AND EXISTS (SELECT 1 FROM documents d
                             WHERE d.client_id = c.id
                               AND d.doc_type = 'invoice'
                               AND d.status NOT IN ('cancelled','paid','draft')
                               AND d.balance > 0.004)"
        );

        $queued  = 0;
        $checked = 0;
        $month   = date('Y-m');

        foreach ($clients as $client) {
            $checked++;

            try {
                Database::run(
                    'INSERT INTO notification_locks (lock_key) VALUES (:k)',
                    ['k' => 'statement:' . $client['id'] . ':' . $month]
                );
            } catch (\Throwable) {
                continue;   // already had this month's statement
            }

            $statement = Statement::build($client, null, date('Y-m-d'));
            $result    = self::dispatch('statement_sent', self::statementContext($client, $statement));

            if ($result['queued'] > 0) {
                $queued += $result['queued'];
                Database::update(
                    'clients',
                    ['statement_sent_at' => date('Y-m-d H:i:s')],
                    ['id' => $client['id']]
                );
            }
        }

        if ($queued > 0) {
            ActivityLog::record(
                'statements_queued',
                'notification',
                null,
                $queued . ' statement message(s) queued for ' . date('F Y')
            );
        }

        return ['queued' => $queued, 'checked' => $checked];
    }

    /**
     * The shared engine behind every date-based chase.
     *
     * @param string $event     Which notification to send
     * @param string $lockKey   Prefix for the idempotency lock
     * @param string $offsets   Comma-separated day offsets from settings
     * @param string $where     SQL predicate over documents d / clients c, using :days
     * @param string $dayField  Context key to expose the offset under
     *
     * @return array{queued:int, checked:int}
     */
    /**
     * Warn a client that a recurring service is coming up for renewal.
     *
     * Not built on chase(): that walks the documents table, and a renewal
     * has no invoice yet — warning about it before one exists is the whole
     * point. The idempotency guard is the same though, so a client is
     * chased once per offset however many times cron runs.
     *
     * A subscription may set its own reminder_days; blank falls back to the
     * system setting.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueRenewalReminders(): array
    {
        if (!Settings::bool('notify_renewal_due_email') && !Settings::bool('notify_renewal_due_sms')) {
            return ['queued' => 0, 'checked' => 0];
        }

        $fallback = (string) Settings::get('notify_renewal_days', '30,14,7,1');

        $subs = Database::all(
            "SELECT s.*, c.name AS client_name, c.email AS client_email,
                    c.phone AS client_phone, c.contact_person AS client_contact
               FROM subscriptions s
               JOIN clients c ON c.id = s.client_id
              WHERE s.status = 'active'
                AND s.next_renewal_date >= CURDATE()"
        );

        $queued  = 0;
        $checked = 0;

        foreach ($subs as $sub) {
            $offsets = trim((string) $sub['reminder_days']) !== ''
                ? (string) $sub['reminder_days']
                : $fallback;

            $days = array_values(array_filter(array_map(
                static fn($d) => (int) trim($d),
                explode(',', $offsets)
            ), static fn($d) => $d >= 0));

            $daysToGo = (int) floor(
                (strtotime($sub['next_renewal_date']) - strtotime(date('Y-m-d'))) / 86400
            );

            if (!in_array($daysToGo, $days, true)) {
                continue;
            }

            $checked++;

            try {
                Database::run(
                    'INSERT INTO notification_locks (lock_key) VALUES (:k)',
                    ['k' => 'renewal:' . $sub['id'] . ':' . $sub['next_renewal_date'] . ':' . $daysToGo]
                );
            } catch (\Throwable) {
                continue;   // already warned at this offset for this renewal
            }

            // Same key names documentContext() uses — dispatch() reads
            // 'email' and 'phone' to find the recipient, and the templates
            // are written against 'company', 'amount' and the rest.
            $queued += self::dispatch('renewal_due', [
                'entity_type'     => 'subscription',
                'entity_id'       => (int) $sub['id'],
                'client_id'       => (int) $sub['client_id'],
                'client_name'     => $sub['client_name'] ?? '',
                'contact_name'    => self::firstName($sub['client_contact'] ?? ($sub['client_name'] ?? '')),
                'email'           => $sub['client_email'] ?? '',
                'phone'           => $sub['client_phone'] ?? '',
                'company'         => Settings::get('company_name', 'Shanfix Technology'),
                'company_name'    => Settings::get('company_name', 'Shanfix Technology'),
                'company_phone'   => Settings::get('company_phone', ''),
                'service_name'    => $sub['name'],
                'service_url'     => $sub['url'] ?? '',
                'renewal_date'    => fdate($sub['next_renewal_date']),
                'days_to_renewal' => (string) $daysToGo,
                'amount'          => money($sub['amount']),
            ])['queued'];
        }

        if ($queued > 0) {
            ActivityLog::record('renewal_due_queued', 'notification', null, $queued . ' renewal reminder(s) queued');
        }

        return ['queued' => $queued, 'checked' => $checked];
    }

    /**
     * Tell everyone invited that a meeting is about to start.
     *
     * Unlike the document chases, this fans out per person rather than per
     * record: a meeting has many attendees, each with their own address and
     * their own reason to be reminded. The lock is per participant per
     * offset, so twelve people get one message each, once.
     *
     * @return array{queued:int, checked:int}
     */
    public static function queueMeetingReminders(): array
    {
        if (!Settings::bool('notify_meeting_reminder_email')
            && !Settings::bool('notify_meeting_reminder_sms')) {
            return ['queued' => 0, 'checked' => 0];
        }

        $queued  = 0;
        $checked = 0;

        foreach (Meetings::dueForReminder() as $due) {
            $meeting = $due['meeting'];
            $offset  = $due['minutes'];

            foreach (Meetings::participants((int) $meeting['id']) as $p) {
                $email = $p['email'] ?: ($p['user_email'] ?? '');
                $phone = $p['phone'] ?: ($p['user_phone'] ?? '');

                if ($email === '' && $phone === '') {
                    continue;   // nowhere to send it
                }

                $checked++;

                try {
                    Database::run(
                        'INSERT INTO notification_locks (lock_key) VALUES (:k)',
                        ['k' => 'meeting:' . $meeting['id'] . ':' . $p['id'] . ':' . $offset]
                    );
                } catch (\Throwable) {
                    continue;   // already told at this offset
                }

                $queued += self::dispatch('meeting_reminder', [
                    'entity_type'      => 'meeting',
                    'entity_id'        => (int) $meeting['id'],
                    'client_name'      => $p['name'],
                    'contact_name'     => self::firstName($p['name']),
                    'email'            => $email,
                    'phone'            => $phone,
                    'company'          => Settings::get('company_name', 'Shanfix Technology'),
                    'company_name'     => Settings::get('company_name', 'Shanfix Technology'),
                    'company_phone'    => Settings::get('company_phone', ''),
                    'meeting_title'    => $meeting['title'],
                    'meeting_date'     => fdate($meeting['scheduled_at']),
                    'meeting_time'     => date('H:i', strtotime($meeting['scheduled_at'])),
                    'minutes_to_start' => (string) $offset,
                    'join_link'        => Meetings::joinUrl($meeting['public_token']),
                    'link'             => Meetings::joinUrl($meeting['public_token']),
                ])['queued'];

                // A colleague is usually at a screen, so the bell is the
                // channel most likely to be seen before the meeting starts.
                // Guests have no account, so email and SMS are all they get.
                if (!empty($p['user_id'])) {
                    StaffNotifier::notify([(int) $p['user_id']], [
                        'event'       => 'meeting_reminder',
                        'title'       => 'Starting in ' . $offset . ' minutes: ' . $meeting['title'],
                        'body'        => fdate($meeting['scheduled_at'], 'D d M \a\t H:i'),
                        'link'        => '/meetings/' . $meeting['id'],
                        'entity_type' => 'meeting',
                        'entity_id'   => (int) $meeting['id'],
                    ]);
                }
            }
        }

        if ($queued > 0) {
            ActivityLog::record('meeting_reminder_queued', 'notification', null,
                $queued . ' meeting reminder(s) queued');
        }

        return ['queued' => $queued, 'checked' => $checked];
    }

    private static function chase(
        string $event,
        string $lockKey,
        string $offsets,
        string $where,
        string $dayField
    ): array {
        // Nothing enabled on either channel means nothing to do.
        if (!Settings::bool("notify_{$event}_email") && !Settings::bool("notify_{$event}_sms")) {
            return ['queued' => 0, 'checked' => 0];
        }

        $days = array_values(array_filter(array_map(
            static fn($d) => (int) trim($d),
            explode(',', $offsets)
        ), static fn($d) => $d >= 0));

        if ($days === []) {
            return ['queued' => 0, 'checked' => 0];
        }

        $queued  = 0;
        $checked = 0;

        foreach ($days as $offset) {
            $rows = Database::all(
                "SELECT d.*, c.name AS client_name, c.email AS client_email,
                        c.phone AS client_phone, c.contact_person AS client_contact
                   FROM documents d
                   JOIN clients c ON c.id = d.client_id
                  WHERE {$where}",
                ['days' => $offset]
            );

            foreach ($rows as $row) {
                $checked++;

                // INSERT on a unique key is our idempotency guard.
                try {
                    Database::run(
                        'INSERT INTO notification_locks (lock_key) VALUES (:k)',
                        ['k' => $lockKey . ':' . $row['id'] . ':' . $offset]
                    );
                } catch (\Throwable) {
                    continue;   // already chased at this offset
                }

                $context = self::documentContext($row);
                $context[$dayField] = (string) $offset;

                $queued += self::dispatch($event, $context)['queued'];
            }
        }

        if ($queued > 0) {
            ActivityLog::record(
                $event . '_queued',
                'notification',
                null,
                $queued . ' ' . str_replace('_', ' ', $event) . ' message(s) queued'
            );
        }

        return ['queued' => $queued, 'checked' => $checked];
    }
}
