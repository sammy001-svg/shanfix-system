#!/bin/bash
# More than one person to tell.
#
# A client record used to hold one email address and one phone number, so
# an invoice reached one inbox and whoever else needed it was sent it by
# hand. This suite defends the arrangement that replaced that: contacts
# are rows, the office can add as many as the client has, and every one of
# them that is marked for notification gets its own copy of a quotation,
# an invoice, a statement or a job update.
#
# The two things that must stay true, and that this suite exists to catch
# if they stop being true:
#
#   * One queue row per recipient. Not one row with four addresses in it —
#     a bounce has to belong to the address that bounced.
#   * A verification code goes to one place. Fan a code out to the whole
#     accounts department and everybody in it can sign in as the client.
source "$(dirname "${BASH_SOURCE[0]}")/config.sh"

JAR="$D/jar_contacts.txt"; rm -f "$JAR"

NAME="Lakeview Millers"
EMAIL="director@lakeview.co.ke"
PHONE="0722814777"

# Nothing may leave this machine. Both channels have to be ON or the queue
# is never written to and there would be nothing to assert, so they are on
# and pointed at closed ports: the rows are created, the sending fails.
SETTINGS_KEYS="smtp_enabled sms_enabled smtp_host smtp_port sms_base_url tpl_sms_invoice_sent tpl_sms_statement_sent"
declare -A BEFORE
for k in $SETTINGS_KEYS; do BEFORE[$k]=$(q "SELECT setting_value FROM settings WHERE setting_key='$k';"); done

restore() {
  local k
  for k in $SETTINGS_KEYS; do
    q "INSERT INTO settings (setting_key, setting_value) VALUES ('$k','${BEFORE[$k]}')
       ON DUPLICATE KEY UPDATE setting_value='${BEFORE[$k]}';" 2>/dev/null
  done
}
trap restore EXIT

setting() {
  q "INSERT INTO settings (setting_key, setting_value) VALUES ('$1','$2')
     ON DUPLICATE KEY UPDATE setting_value='$2';"
}

setting smtp_enabled 1
setting sms_enabled  1
setting smtp_host    127.0.0.1
setting smtp_port    59998
setting sms_base_url 'http://127.0.0.1:9'
setting tpl_sms_invoice_sent   'Invoice {{doc_number}} for {{amount}} is ready: {{link}}'
setting tpl_sms_statement_sent 'Your statement: balance {{balance}}. {{link}}'

echo ""
echo "=== Setup ==="
signin_admin
eq "signed in" "$(code /dashboard)" "200"

# A clean slate for this client only, so a re-run does not trip over the
# unique key on (client_id, kind, value).
OLD=$(q "SELECT id FROM clients WHERE name='$NAME' LIMIT 1;")
if [ -n "$OLD" ]; then
  q "DELETE FROM notifications WHERE client_id=$OLD;
     DELETE FROM client_contacts WHERE client_id=$OLD;
     DELETE FROM documents WHERE client_id=$OLD;
     DELETE FROM clients WHERE id=$OLD;"
fi

echo ""
echo "=== 1. Registering a client with several ways to reach it ==="
T=$(tok /clients/create)
REG=$(post /clients \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_type=company" \
  --data-urlencode "name=$NAME" \
  --data-urlencode "contact_person=Alice Kamau" \
  --data-urlencode "email=$EMAIL" \
  --data-urlencode "phone=$PHONE" \
  --data-urlencode "city=Kisumu" \
  --data-urlencode "status=active" \
  --data-urlencode "credit_limit=0" \
  --data-urlencode "contacts[0][kind]=email" \
  --data-urlencode "contacts[0][value]=accounts@lakeview.co.ke" \
  --data-urlencode "contacts[0][person]=Jane Wanjiru" \
  --data-urlencode "contacts[0][label]=Accounts" \
  --data-urlencode "contacts[0][notify]=1" \
  --data-urlencode "contacts[1][kind]=email" \
  --data-urlencode "contacts[1][value]=STORES@Lakeview.CO.KE" \
  --data-urlencode "contacts[1][label]=Stores" \
  --data-urlencode "contacts[1][notify]=1" \
  --data-urlencode "contacts[2][kind]=phone" \
  --data-urlencode "contacts[2][value]=0733 444 555" \
  --data-urlencode "contacts[2][person]=Peter Otieno" \
  --data-urlencode "contacts[2][label]=Stores" \
  --data-urlencode "contacts[2][notify]=1" \
  --data-urlencode "contacts[3][kind]=phone" \
  --data-urlencode "contacts[3][value]=+254722814777" \
  --data-urlencode "contacts[3][label]=Same as primary" \
  --data-urlencode "contacts[3][notify]=1")
eq "client registered" "$REG" "302"

CID=$(q "SELECT id FROM clients WHERE name='$NAME' LIMIT 1;")
eq "client exists"            "$([ -n "$CID" ] && echo yes)" "yes"
eq "four contacts stored"     "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID;")" "4"
eq "two of them emails"       "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND kind='email';")" "2"
eq "two of them phones"       "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND kind='phone';")" "2"
eq "email lower-cased"        "$(q "SELECT value FROM client_contacts WHERE client_id=$CID AND label='Stores' AND kind='email';")" "stores@lakeview.co.ke"
eq "number kept as typed"     "$(q "SELECT value FROM client_contacts WHERE client_id=$CID AND person='Peter Otieno';")" "0733 444 555"
eq "whose it is recorded"     "$(q "SELECT person FROM client_contacts WHERE client_id=$CID AND label='Accounts';")" "Jane Wanjiru"
eq "notify on by default"     "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND notify=1;")" "4"
eq "order preserved"          "$(q "SELECT GROUP_CONCAT(label ORDER BY kind, sort) FROM client_contacts WHERE client_id=$CID;")" "Accounts,Stores,Stores,Same as primary"

echo ""
echo "=== 2. The profile says who will hear from us ==="
PAGE=$(page "/clients/$CID")
has "lists the primary address"   "$PAGE" "$EMAIL"
has "lists the accounts address"  "$PAGE" "accounts@lakeview.co.ke"
has "lists the stores address"    "$PAGE" "stores@lakeview.co.ke"
has "lists the stores number"     "$PAGE" "0733 444 555"
has "counts them"                 "$PAGE" "3 emails"
# The number typed twice in two formats is one number, so one text.
has "same number not counted twice" "$PAGE" "2 numbers"
has "warns about the SMS cost"    "$PAGE" "a single message"

echo ""
echo "=== 3. A mistyped address is refused, not quietly dropped ==="
BAD_BEFORE=$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID;")
T=$(tok "/clients/$CID/edit")
BADPOST=$(post "/clients/$CID" \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_type=company" \
  --data-urlencode "name=$NAME" \
  --data-urlencode "email=$EMAIL" \
  --data-urlencode "phone=$PHONE" \
  --data-urlencode "status=active" \
  --data-urlencode "credit_limit=0" \
  --data-urlencode "contacts[0][kind]=email" \
  --data-urlencode "contacts[0][value]=not-an-address" \
  --data-urlencode "contacts[0][notify]=1")
eq "bounced back to the form" "$BADPOST" "302"
eq "nothing was overwritten"  "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID;")" "$BAD_BEFORE"
has "and says what was wrong" "$(page "/clients/$CID/edit")" "not a valid email address"

echo ""
echo "=== 4. The same address twice is refused ==="
T=$(tok "/clients/$CID/edit")
post "/clients/$CID" \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_type=company" --data-urlencode "name=$NAME" \
  --data-urlencode "email=$EMAIL" --data-urlencode "phone=$PHONE" \
  --data-urlencode "status=active" --data-urlencode "credit_limit=0" \
  --data-urlencode "contacts[0][kind]=email" \
  --data-urlencode "contacts[0][value]=twice@lakeview.co.ke" \
  --data-urlencode "contacts[0][notify]=1" \
  --data-urlencode "contacts[1][kind]=email" \
  --data-urlencode "contacts[1][value]=Twice@Lakeview.co.ke" \
  --data-urlencode "contacts[1][notify]=1" > /dev/null
has "told it is already listed" "$(page "/clients/$CID/edit")" "already on the list"
eq  "and nothing was stored"    "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND value='twice@lakeview.co.ke';")" "0"

echo ""
echo "=== 5. Editing the list: one off, one muted ==="
T=$(tok "/clients/$CID/edit")
EDIT=$(post "/clients/$CID" \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_type=company" \
  --data-urlencode "name=$NAME" \
  --data-urlencode "contact_person=Alice Kamau" \
  --data-urlencode "email=$EMAIL" \
  --data-urlencode "phone=$PHONE" \
  --data-urlencode "city=Kisumu" \
  --data-urlencode "status=active" \
  --data-urlencode "credit_limit=0" \
  --data-urlencode "contacts[0][kind]=email" \
  --data-urlencode "contacts[0][value]=accounts@lakeview.co.ke" \
  --data-urlencode "contacts[0][person]=Jane Wanjiru" \
  --data-urlencode "contacts[0][label]=Finance" \
  --data-urlencode "contacts[0][notify]=1" \
  --data-urlencode "contacts[1][kind]=email" \
  --data-urlencode "contacts[1][value]=lawyer@lakeview.co.ke" \
  --data-urlencode "contacts[1][label]=Legal")
eq "edit accepted"              "$EDIT" "302"
eq "the stores address is gone" "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND value='stores@lakeview.co.ke';")" "0"
eq "the numbers are gone too"   "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND kind='phone';")" "0"
eq "the kept one survived"      "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID AND value='accounts@lakeview.co.ke';")" "1"
eq "and its label changed"      "$(q "SELECT label FROM client_contacts WHERE client_id=$CID AND value='accounts@lakeview.co.ke';")" "Finance"
eq "unticked box means no send" "$(q "SELECT notify FROM client_contacts WHERE client_id=$CID AND value='lawyer@lakeview.co.ke';")" "0"
has "profile says it is muted"  "$(page "/clients/$CID")" "not notified"

echo ""
echo "=== 6. Sending an invoice reaches all of them ==="
# Two addresses to notify (primary + accounts), one muted, one number.
T=$(tok "/clients/$CID/edit")
post "/clients/$CID" \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_type=company" --data-urlencode "name=$NAME" \
  --data-urlencode "contact_person=Alice Kamau" \
  --data-urlencode "email=$EMAIL" --data-urlencode "phone=$PHONE" \
  --data-urlencode "status=active" --data-urlencode "credit_limit=0" \
  --data-urlencode "contacts[0][kind]=email" \
  --data-urlencode "contacts[0][value]=accounts@lakeview.co.ke" \
  --data-urlencode "contacts[0][person]=Jane Wanjiru" \
  --data-urlencode "contacts[0][label]=Accounts" \
  --data-urlencode "contacts[0][notify]=1" \
  --data-urlencode "contacts[1][kind]=email" \
  --data-urlencode "contacts[1][value]=lawyer@lakeview.co.ke" \
  --data-urlencode "contacts[1][label]=Legal" \
  --data-urlencode "contacts[2][kind]=phone" \
  --data-urlencode "contacts[2][value]=0733 444 555" \
  --data-urlencode "contacts[2][person]=Peter Otieno" \
  --data-urlencode "contacts[2][notify]=1" > /dev/null

T=$(tok /invoices/create)
post /invoices \
  --data-urlencode "_token=$T" \
  --data-urlencode "client_id=$CID" \
  --data-urlencode "issue_date=$(date +%Y-%m-%d)" \
  --data-urlencode "due_date=$(date -d '+14 days' +%Y-%m-%d)" \
  --data-urlencode "title=Maize milling signage" \
  --data-urlencode "status=unpaid" \
  --data-urlencode "discount_type=none" --data-urlencode "discount_value=0" \
  --data-urlencode "vat_mode=exclusive" --data-urlencode "vat_rate=16" \
  --data-urlencode "items[0][item_type]=custom" \
  --data-urlencode "items[0][description]=Mill facia sign" \
  --data-urlencode "items[0][quantity]=1" \
  --data-urlencode "items[0][unit_price]=120000" > /dev/null

INV=$(q "SELECT id FROM documents WHERE client_id=$CID AND doc_type='invoice' ORDER BY id DESC LIMIT 1;")
eq "invoice created" "$([ -n "$INV" ] && echo yes)" "yes"

# The send panel has to offer what it will actually do.
MODAL=$(page "/invoices/$INV")
has "panel names the primary"  "$MODAL" "$EMAIL"
has "panel names accounts"     "$MODAL" "accounts@lakeview.co.ke"
has "panel says each gets one" "$MODAL" "own copy"
if echo "$MODAL" | grep -q "lawyer@lakeview.co.ke"; then
  bad "muted contact not offered" "offered" "left out"; else ok "muted contact not offered" "left out"; fi

q "DELETE FROM notifications WHERE client_id=$CID;"
T=$(tok "/invoices/$INV")
SEND=$(post "/documents/$INV/send" --data-urlencode "_token=$T" \
   --data-urlencode "channels[]=email" --data-urlencode "channels[]=sms")
eq "send accepted" "$SEND" "302"

eq "one email row per address"  "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND channel='email';")" "2"
eq "one SMS row per number"     "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND channel='sms';")" "2"
eq "the primary is one of them" "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND recipient='$EMAIL';")" "1"
eq "accounts is the other"      "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND recipient='accounts@lakeview.co.ke';")" "1"
eq "the muted one got nothing"  "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND recipient='lawyer@lakeview.co.ke';")" "0"
eq "numbers normalised to send" "$(q "SELECT GROUP_CONCAT(recipient ORDER BY recipient) FROM notifications WHERE entity_id=$INV AND channel='sms';")" "254722814777,254733444555"
eq "each copy greets its own"   "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND channel='email' AND recipient_name='Jane Wanjiru';")" "1"
eq "every row is the same doc"  "$(q "SELECT COUNT(DISTINCT entity_id) FROM notifications WHERE client_id=$CID;")" "1"
eq "accounts copy says Jane"    "$(q "SELECT COUNT(*) FROM notifications WHERE entity_id=$INV AND recipient='accounts@lakeview.co.ke' AND body LIKE '%Jane%';")" "1"

echo ""
echo "=== 7. A statement goes to all of them too ==="
q "DELETE FROM notifications WHERE client_id=$CID;"
T=$(tok "/clients/$CID/statement")
post "/clients/$CID/statement/send" --data-urlencode "_token=$T" \
   --data-urlencode "channels[]=email" --data-urlencode "channels[]=sms" > /dev/null
eq "statement emailed twice" "$(q "SELECT COUNT(*) FROM notifications WHERE client_id=$CID AND event='statement_sent' AND channel='email';")" "2"
eq "statement texted twice"  "$(q "SELECT COUNT(*) FROM notifications WHERE client_id=$CID AND event='statement_sent' AND channel='sms';")" "2"

echo ""
echo "=== 7b. The link the client actually opens ==="
#
# A client opens their statement with no login, on a token. That page died
# with a 500 on a deployment whose migrations had not been run: it renders
# fine, and the one line that stamps "they have seen it" threw before it
# was reached. The stamp is bookkeeping; the statement is the point.
T=$(tok "/clients/$CID/statement")
STOKEN=$(q "SELECT public_token FROM clients WHERE id=$CID;")
eq "a token was minted" "$(echo -n "$STOKEN" | grep -cE '^[a-f0-9]{48}$')" "1"

# No cookie jar at all — this is the client, not us.
SPAGE=$(curl -s "$BASE/statement/$STOKEN")
eq  "opens with no login"      "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/statement/$STOKEN")" "200"
has "and it is their statement" "$SPAGE" "$NAME"
has "with the invoice on it"    "$SPAGE" "INV-"
if echo "$SPAGE" | grep -qi "sidebar__nav\|Audit Trail\|Back to client"; then
  bad "no staff controls leaked" "leaked" "clean"; else ok "no staff controls leaked" "clean"; fi

eq "the short link works too" "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/s/${STOKEN:0:10}")" "200"
eq "a made-up token is a 404"  "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/statement/$(printf 'c%.0s' {1..48})")" "404"

# The stamp is recorded when it can be.
q "UPDATE clients SET statement_viewed_at=NULL WHERE id=$CID;"
curl -s -o /dev/null "$BASE/statement/$STOKEN"
eq "it records that they looked" "$(q "SELECT IF(statement_viewed_at IS NOT NULL,'yes','no') FROM clients WHERE id=$CID;")" "yes"

# And when it cannot, the client still gets to read what they were sent.
# This is the production failure, reproduced: the column is put out of
# reach exactly as an un-run migration would leave it.
q "UPDATE clients SET statement_viewed_at=NULL WHERE id=$CID;
   ALTER TABLE clients CHANGE COLUMN statement_viewed_at statement_viewed_at_bak DATETIME NULL;"
SBROKE=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/statement/$STOKEN")
DOCTOK=$(q "SELECT public_token FROM documents WHERE id=$INV;")
q "ALTER TABLE clients CHANGE COLUMN statement_viewed_at_bak statement_viewed_at DATETIME NULL;"
eq "unstampable statement still opens" "$SBROKE" "200"

# The shared invoice carries the same stamp, so it carried the same fault.
q "UPDATE documents SET viewed_at=NULL WHERE id=$INV;
   ALTER TABLE documents CHANGE COLUMN viewed_at viewed_at_bak DATETIME NULL;"
IBROKE=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/view/$DOCTOK")
q "ALTER TABLE documents CHANGE COLUMN viewed_at_bak viewed_at DATETIME NULL;"
eq "unstampable invoice still opens"   "$IBROKE" "200"

echo ""
echo "=== 7c. A deployment that lands before its migration ==="
#
# The contact list is read on the client pages and on every send. If the
# table is not there yet, those must fall back to the address on the client
# record rather than taking the clients module down.
q "RENAME TABLE client_contacts TO client_contacts_bak;"
NOTBL_LIST=$(code /clients)
NOTBL_SHOW=$(code "/clients/$CID")
NOTBL_EDIT=$(code "/clients/$CID/edit")
NOTBL_INV=$(code "/invoices/$INV")
q "DELETE FROM notifications WHERE client_id=$CID;"
T=$(tok "/invoices/$INV")
post "/documents/$INV/send" --data-urlencode "_token=$T" --data-urlencode "channels[]=email" > /dev/null
NOTBL_SENT=$(q "SELECT GROUP_CONCAT(recipient) FROM notifications WHERE entity_id=$INV AND channel='email';")
q "RENAME TABLE client_contacts_bak TO client_contacts;"

eq "client list stays up"       "$NOTBL_LIST" "200"
eq "client profile stays up"    "$NOTBL_SHOW" "200"
eq "the form stays up"          "$NOTBL_EDIT" "200"
eq "the invoice stays up"       "$NOTBL_INV"  "200"
eq "and it still reaches them"  "$NOTBL_SENT" "$EMAIL"
eq "the contacts came back"     "$(q "SELECT COUNT(*) FROM client_contacts WHERE client_id=$CID;")" "3"

echo ""
echo "=== 8. A verification code goes to one place only ==="
q "DELETE FROM notifications WHERE client_id=$CID;"
$PHP -r '
require getenv("SHANFIX_ROOT") . "/app/bootstrap.php";
App\Core\Config::load(CONFIG_PATH . "/config.php");
App\Core\Database::connect(App\Core\Config::get("db"));
App\Services\Notifier::dispatch("client_otp", [
    "client_id"    => (int) $argv[1],
    "client_name"  => "Lakeview Millers",
    "contact_name" => "Alice",
    "email"        => $argv[2],
    "phone"        => $argv[3],
    "code"         => "123456",
    "entity_type"  => "client_otp",
    "entity_id"    => 0,
], true);
' "$CID" "$EMAIL" "$PHONE" > /dev/null 2>&1
eq "code emailed once, not twice" "$(q "SELECT COUNT(*) FROM notifications WHERE client_id=$CID AND event='client_otp' AND channel='email';")" "1"
eq "code went to the one asking"  "$(q "SELECT recipient FROM notifications WHERE client_id=$CID AND event='client_otp' AND channel='email';")" "$EMAIL"

echo ""
echo "=== 9. A client reachable only through its contact list ==="
q "UPDATE clients SET email=NULL, phone=NULL WHERE id=$CID;
   DELETE FROM notifications WHERE client_id=$CID;"
MODAL=$(page "/invoices/$INV")
if echo "$MODAL" | grep -q "No email address on file"; then
  bad "send still offered" "refused" "offered"; else ok "send still offered" "offered"; fi
T=$(tok "/invoices/$INV")
post "/documents/$INV/send" --data-urlencode "_token=$T" --data-urlencode "channels[]=email" > /dev/null
eq "and it reaches accounts" "$(q "SELECT recipient FROM notifications WHERE entity_id=$INV AND channel='email' ORDER BY id DESC LIMIT 1;")" "accounts@lakeview.co.ke"

echo ""
echo "=== 10. Finding a client by a number that is not their primary ==="
q "UPDATE clients SET email='$EMAIL', phone='$PHONE' WHERE id=$CID;"
has "search matches a contact" "$(page '/clients?q=0733+444+555')" "$NAME"

echo ""
echo "=== 11. The export carries them ==="
CSV=$(page /clients/export)
has "header has the extra columns" "$CSV" "Other Emails"
has "and the addresses are in it"  "$CSV" "accounts@lakeview.co.ke"

q "DELETE FROM notifications WHERE client_id=$CID;"
report
