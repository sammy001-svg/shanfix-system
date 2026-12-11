<?php
namespace App\Services;

use App\Core\Database;
use App\Core\Logger;

/**
 * Every address and number a client should be reached on.
 *
 * `clients.email` and `clients.phone` are still the primary — they are
 * what a document is printed with and what an M-Pesa prompt goes to. This
 * class is what turns one of those into the full list: the primary first,
 * then every row in `client_contacts`, deduplicated, so a number held in
 * two places is sent to once.
 *
 * Notifier calls emails()/phones() at queue time and writes one queue row
 * per recipient. Nothing here sends anything.
 */
class Contacts
{
    public const KINDS = ['email', 'phone'];

    /**
     * How many extra contacts of one kind a client may have.
     *
     * Not a storage limit — a sanity limit. A quotation going to thirty
     * addresses is somebody having pasted a mailing list into the client
     * form, and the place to find that out is the form, not the SMS bill.
     */
    public const MAX_PER_KIND = 15;

    // -- Reading -------------------------------------------------------

    /**
     * Every extra contact on file for a client, emails before phones,
     * in the order the office put them in.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function forClient(int $clientId): array
    {
        if ($clientId <= 0) {
            return [];
        }

        return self::read(
            "SELECT * FROM client_contacts
              WHERE client_id = :c
           ORDER BY FIELD(kind,'email','phone'), sort, id",
            ['c' => $clientId]
        );
    }

    /**
     * One kind only.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function ofKind(int $clientId, string $kind): array
    {
        if ($clientId <= 0 || !in_array($kind, self::KINDS, true)) {
            return [];
        }

        return self::read(
            'SELECT * FROM client_contacts
              WHERE client_id = :c AND kind = :k
           ORDER BY sort, id',
            ['c' => $clientId, 'k' => $kind]
        );
    }

    /**
     * Where this client's email should go.
     *
     * The primary comes first whether or not it is on file — an event with
     * no client behind it (a one-off address, a verification code) passes
     * a primary and a client id of 0, and gets a one-item list back, so
     * the caller has a single code path either way.
     *
     * Invalid entries are dropped rather than reported: a malformed
     * address among four good ones must not stop the other three, and the
     * form is what refuses to store one in the first place.
     *
     * @return array<int,array{value:string,name:string,label:string}>
     */
    public static function emails(int $clientId, string $primary = '', string $primaryName = ''): array
    {
        $out  = [];
        $seen = [];

        $add = static function (string $value, string $name, string $label) use (&$out, &$seen): void {
            $value = strtolower(trim($value));

            if ($value === '' || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return;
            }

            if (isset($seen[$value])) {
                return;
            }

            $seen[$value] = true;
            $out[] = ['value' => $value, 'name' => $name, 'label' => $label];
        };

        $add($primary, $primaryName, '');

        foreach (self::sendable($clientId, 'email') as $row) {
            $add((string) $row['value'], (string) ($row['person'] ?? ''), (string) ($row['label'] ?? ''));
        }

        return $out;
    }

    /**
     * Where this client's text should go.
     *
     * Numbers are compared on their last nine digits, which is what makes
     * 0712 345 678, +254712345678 and 254712345678 one number rather than
     * three texts. The value handed back is the one that was stored;
     * Notifier normalises it as it always has.
     *
     * @return array<int,array{value:string,name:string,label:string}>
     */
    public static function phones(int $clientId, string $primary = '', string $primaryName = ''): array
    {
        $out  = [];
        $seen = [];

        $add = static function (string $value, string $name, string $label) use (&$out, &$seen): void {
            $key = self::phoneKey($value);

            if ($key === '' || isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $out[] = ['value' => trim($value), 'name' => $name, 'label' => $label];
        };

        $add($primary, $primaryName, '');

        foreach (self::sendable($clientId, 'phone') as $row) {
            $add((string) $row['value'], (string) ($row['person'] ?? ''), (string) ($row['label'] ?? ''));
        }

        return $out;
    }

    /**
     * Rows that are marked to be notified, plus — for phones — the
     * alternative number still held on the client record.
     *
     * `clients.alt_phone` is read here rather than migrated away because
     * the partner portal's registration form still writes it. phones()
     * dedupes, so a number in both places costs one text, not two.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function sendable(int $clientId, string $kind): array
    {
        if ($clientId <= 0) {
            return [];
        }

        $rows = self::read(
            'SELECT value, person, label FROM client_contacts
              WHERE client_id = :c AND kind = :k AND notify = 1
           ORDER BY sort, id',
            ['c' => $clientId, 'k' => $kind]
        );

        if ($kind === 'phone') {
            $alt = Database::scalar(
                'SELECT alt_phone FROM clients WHERE id = :c',
                ['c' => $clientId]
            );

            if (is_string($alt) && trim($alt) !== '') {
                $rows[] = ['value' => trim($alt), 'person' => null, 'label' => 'Alternative'];
            }
        }

        return $rows;
    }

    /** How many addresses and numbers a client would actually be sent to. */
    public static function countFor(int $clientId, string $primaryEmail = '', string $primaryPhone = ''): array
    {
        return [
            'email' => count(self::emails($clientId, $primaryEmail)),
            'phone' => count(self::phones($clientId, $primaryPhone)),
        ];
    }

    // -- Writing -------------------------------------------------------

    /**
     * Read what the client form posted into rows we can store.
     *
     * Returns the rows and the complaints separately, so the caller can
     * hand the complaints to its validator and redirect before anything
     * is written. Blank rows are dropped silently — an empty row is
     * somebody who clicked "add" and changed their mind, not an error.
     *
     * @param  array $posted $_POST['contacts'], as the form built it
     * @return array{rows:array<int,array<string,mixed>>, errors:array<int,string>}
     */
    public static function parse(array $posted): array
    {
        $rows   = [];
        $errors = [];
        $seen   = [];
        $counts = ['email' => 0, 'phone' => 0];

        $n = 0;

        foreach ($posted as $raw) {
            $n++;

            if (!is_array($raw)) {
                continue;
            }

            $kind  = (string) ($raw['kind'] ?? 'email');
            $value = trim((string) ($raw['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            if (!in_array($kind, self::KINDS, true)) {
                $errors[] = 'Contact ' . $n . ': choose whether it is an email address or a phone number.';
                continue;
            }

            if ($kind === 'email') {
                $value = strtolower($value);

                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Contact ' . $n . ': "' . $value . '" is not a valid email address.';
                    continue;
                }

                if (mb_strlen($value) > 160) {
                    $errors[] = 'Contact ' . $n . ': that email address is too long.';
                    continue;
                }

                $key = 'email:' . $value;
            } else {
                $digits = preg_replace('/\D+/', '', $value);

                if (strlen((string) $digits) < 9 || strlen((string) $digits) > 15) {
                    $errors[] = 'Contact ' . $n . ': "' . $value . '" is not a valid phone number.';
                    continue;
                }

                $key = 'phone:' . self::phoneKey($value);
            }

            if (isset($seen[$key])) {
                $errors[] = 'Contact ' . $n . ': "' . $value . '" is already on the list.';
                continue;
            }

            $counts[$kind]++;

            if ($counts[$kind] > self::MAX_PER_KIND) {
                $errors[] = 'That is more than ' . self::MAX_PER_KIND . ' extra '
                          . ($kind === 'email' ? 'email addresses' : 'phone numbers')
                          . '. Keep the ones that need the invoices.';
                continue;
            }

            $seen[$key] = true;

            $rows[] = [
                'kind'   => $kind,
                'value'  => $value,
                'person' => mb_substr(trim((string) ($raw['person'] ?? '')), 0, 140) ?: null,
                'label'  => mb_substr(trim((string) ($raw['label'] ?? '')), 0, 60) ?: null,
                'notify' => empty($raw['notify']) ? 0 : 1,
                'sort'   => count($rows),
            ];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Make a client's extra contacts exactly this list.
     *
     * Rewrites rather than diffs. The list is short, the form posts all of
     * it, and a rewrite cannot leave a row behind that the form thought it
     * had deleted. Rows are matched on their value so an existing
     * contact's created_at survives a save that only changed its label.
     */
    public static function save(int $clientId, array $rows): void
    {
        if ($clientId <= 0) {
            return;
        }

        // A deployment can land before its migration runs; this codebase
        // already expects that (see ClientNotifier::unreadCount). Saving a
        // client who has no extra contacts must not fail because of it —
        // but contacts somebody actually typed must not vanish in silence
        // either, so that case is still allowed to fail loudly.
        if (!self::available()) {
            if ($rows !== []) {
                throw new \RuntimeException(
                    'Extra contacts cannot be saved yet: the client_contacts table is missing. '
                    . 'Run the pending database migrations.'
                );
            }

            return;
        }

        $keep = [];

        foreach ($rows as $row) {
            $existing = Database::first(
                'SELECT id FROM client_contacts
                  WHERE client_id = :c AND kind = :k AND value = :v',
                ['c' => $clientId, 'k' => $row['kind'], 'v' => $row['value']]
            );

            if ($existing) {
                Database::update('client_contacts', [
                    'person' => $row['person'],
                    'label'  => $row['label'],
                    'notify' => $row['notify'],
                    'sort'   => $row['sort'],
                ], ['id' => $existing['id']]);

                $keep[] = (int) $existing['id'];
                continue;
            }

            $keep[] = Database::insert('client_contacts', $row + ['client_id' => $clientId]);
        }

        // Anything the form did not post back has been removed from it.
        $sql    = 'DELETE FROM client_contacts WHERE client_id = :c';
        $params = ['c' => $clientId];

        if ($keep !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_map('intval', $keep)) . ')';
        }

        Database::run($sql, $params);
    }

    /**
     * Describe what changed, for the activity log — the office needs to be
     * able to see when an address was added or taken off, because "we
     * never got the invoice" is usually answered by that line.
     */
    public static function summarise(array $rows): string
    {
        $emails = 0;
        $phones = 0;

        foreach ($rows as $row) {
            if (($row['kind'] ?? '') === 'email') {
                $emails++;
            } else {
                $phones++;
            }
        }

        if ($emails === 0 && $phones === 0) {
            return 'no additional contacts';
        }

        $parts = [];

        if ($emails > 0) {
            $parts[] = $emails . ' extra email' . ($emails === 1 ? '' : 's');
        }

        if ($phones > 0) {
            $parts[] = $phones . ' extra number' . ($phones === 1 ? '' : 's');
        }

        return implode(' and ', $parts);
    }

    // -- Internals -----------------------------------------------------

    /**
     * Run a read, and treat a missing table as an empty list.
     *
     * Only a missing table — 42S02. Anything else is a fault in the query
     * or the database and is left to surface, because a bug that returns
     * "this client has no other contacts" is a bug nobody ever finds.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function read(string $sql, array $params): array
    {
        try {
            return Database::all($sql, $params);
        } catch (\PDOException $e) {
            if (($e->getCode() !== '42S02') && !str_contains($e->getMessage(), 'client_contacts')) {
                throw $e;
            }

            Logger::warning(
                'client_contacts is not there yet — falling back to the address on the client record. '
                . 'Run the pending database migrations.'
            );

            return [];
        }
    }

    /** Whether the contacts table exists to be written to. */
    private static function available(): bool
    {
        try {
            Database::scalar('SELECT 1 FROM client_contacts LIMIT 1', [], null);

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * What makes two numbers the same number: their last nine digits.
     *
     * Nine because that is a Kenyan subscriber number without its
     * leading zero or country code, and because comparing fewer would
     * start calling different numbers equal.
     */
    private static function phoneKey(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value);

        if ($digits === '' || $digits === null) {
            return '';
        }

        return strlen($digits) <= 9 ? $digits : substr($digits, -9);
    }
}
