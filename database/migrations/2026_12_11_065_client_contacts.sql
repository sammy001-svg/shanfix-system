-- =====================================================================
-- Migration 065 — more than one person to tell
--
-- A client record held exactly one email address and two phone numbers,
-- and only the first of each was ever written to. That is not how the
-- clients actually work. The invoice needs to reach accounts, the
-- quotation needs to reach the person who asked for it, the delivery
-- text needs to reach whoever is at the gate, and in a company of any
-- size those are three different people. Today the office works round
-- it by forwarding our email by hand, which means the one that does not
-- get forwarded is the one somebody later swears was never sent.
--
-- So contacts become rows. `clients.email` and `clients.phone` stay
-- exactly as they are — the primary, the one printed on the document,
-- the one STK Push prompts — and this table holds everyone else who
-- should hear about it. Notifier sends to the primary first and then to
-- every row here, as separate queue entries, so each delivery succeeds
-- or fails on its own and the log says which address it went to.
--
-- Two decisions worth writing down:
--
--   * `notify` is per contact, and defaults to on. A client's lawyer
--     belongs on the record without being texted every time a job goes
--     into production, and the only person who knows that is the one
--     typing the number in.
--
--   * `clients.alt_phone` is NOT dropped, and its values are NOT
--     cleared. The partner portal's customer-registration form still
--     writes it, and clearing a column to tidy up a schema is how a
--     number nobody had written down anywhere else disappears. Its
--     existing values are copied in here, and the resolver dedupes, so
--     a number held in both places is sent to once.
--
-- Safe to re-run. Apply with:  php migrate.php  (or open upgrade.php)
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- The contacts themselves
-- ---------------------------------------------------------------------
-- One table for both kinds rather than client_emails and client_phones.
-- Everything asked of a contact — list it, send to it, stop sending to
-- it — is the same question for both, and the UI puts them in one block,
-- so splitting them would mean writing each of those twice.
CREATE TABLE IF NOT EXISTS client_contacts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id  INT UNSIGNED NOT NULL,
  kind       ENUM('email','phone') NOT NULL,
  value      VARCHAR(160) NOT NULL
             COMMENT 'The address, or the number as it was typed. Normalised when it is sent, not when it is stored',
  person     VARCHAR(140) NULL COMMENT 'Whose it is — used as the greeting on their copy',
  label      VARCHAR(60)  NULL COMMENT 'What it is for: Accounts, Director, Stores',
  notify     TINYINT(1)   NOT NULL DEFAULT 1
             COMMENT '0 keeps the contact on the record without sending to it',
  sort       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  -- The same address twice on one client is always a mistake, and the
  -- database is the right place to keep saying so: the form rebuilds the
  -- whole list on every save, and a double-submitted form would
  -- otherwise double the list.
  UNIQUE KEY uq_client_contact (client_id, kind, value),
  KEY idx_client_contacts_send (client_id, kind, notify),
  -- Finding a client from a number or an address that is not their
  -- primary: the portal access queue and the client search both do it.
  KEY idx_client_contacts_value (kind, value),
  CONSTRAINT fk_client_contacts_client FOREIGN KEY (client_id)
    REFERENCES clients (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Bring the alternative numbers already on file across
-- ---------------------------------------------------------------------
-- Skips the ones that only repeat the primary, which is most of them.
INSERT INTO client_contacts (client_id, kind, value, label, notify, sort)
SELECT c.id, 'phone', TRIM(c.alt_phone), 'Alternative', 1, 10
  FROM clients c
 WHERE c.alt_phone IS NOT NULL
   AND TRIM(c.alt_phone) <> ''
   AND TRIM(c.alt_phone) <> IFNULL(TRIM(c.phone), '~no~')
ON DUPLICATE KEY UPDATE sort = client_contacts.sort;
