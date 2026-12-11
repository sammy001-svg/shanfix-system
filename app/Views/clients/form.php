<?php
require_once APP_PATH . '/Views/partials/icons.php';

$editing = $client !== null;
$action  = $editing ? url('/clients/' . $client['id']) : url('/clients');

$val = static function (string $key, $fallback = '') use ($client) {
    $old = \App\Core\Session::old($key, null);
    if ($old !== null && $old !== '') {
        return $old;
    }
    return $client[$key] ?? $fallback;
};

// The extra contacts, as rows to paint. What was just typed wins over what
// is on file, so a save refused for one bad address does not throw away the
// other three the operator entered with it.
$posted = \App\Core\Session::old('contacts', null);

$rows = is_array($posted)
    ? array_values(array_filter(
        array_map(static fn($r) => is_array($r) ? $r : [], $posted),
        static fn(array $r) => trim((string) ($r['value'] ?? '')) !== ''
      ))
    : ($contacts ?? []);
?>

<div class="page-head">
  <div class="page-head__text">
    <div class="breadcrumb">
      <a href="<?= url('/clients') ?>">Clients</a> <span>/</span>
      <?= $editing ? e($client['name']) : 'New client' ?>
    </div>
    <h1><?= $editing ? 'Edit client' : 'Register new client' ?></h1>
    <div class="page-head__sub">
      <?= $editing
          ? 'Update contact and billing details.'
          : 'Once registered you can raise quotations, invoices and receipts from this client\'s profile.' ?>
    </div>
  </div>
</div>

<form method="post" action="<?= e($action) ?>">
  <?= csrf_field() ?>

  <div class="grid-sidebar">
    <div>
      <div class="card">
        <div class="card__head"><div class="card__title">Client identity</div></div>
        <div class="card__body">
          <div class="field mb-16">
            <label class="label">Client type</label>
            <div class="radio-cards">
              <label class="radio-card">
                <input type="radio" name="client_type" value="company"
                       <?= $val('client_type', 'company') === 'company' ? 'checked' : '' ?>>
                <span class="radio-card__title">Company</span>
                <span class="radio-card__desc">Business, NGO or institution</span>
              </label>
              <label class="radio-card">
                <input type="radio" name="client_type" value="individual"
                       <?= $val('client_type', 'company') === 'individual' ? 'checked' : '' ?>>
                <span class="radio-card__title">Individual</span>
                <span class="radio-card__desc">Personal client</span>
              </label>
            </div>
          </div>

          <div class="form-grid form-grid--2">
            <div class="field">
              <label class="label" for="name">Client name <span class="req">*</span></label>
              <input class="input <?= isset($errors['name']) ? 'has-error' : '' ?>" id="name" name="name"
                     value="<?= e($val('name')) ?>" required maxlength="180"
                     placeholder="Company or full name">
              <?= error_for($errors ?? [], 'name') ?>
            </div>

            <div class="field">
              <label class="label" for="contact_person">Contact person</label>
              <input class="input" id="contact_person" name="contact_person"
                     value="<?= e($val('contact_person')) ?>" maxlength="140"
                     placeholder="Who do you deal with?">
            </div>

            <div class="field">
              <label class="label" for="industry">Industry</label>
              <input class="input" id="industry" name="industry" value="<?= e($val('industry')) ?>"
                     maxlength="120" placeholder="e.g. Hospitality, SACCO, Retail">
            </div>

            <div class="field">
              <label class="label" for="kra_pin">KRA PIN</label>
              <input class="input" id="kra_pin" name="kra_pin" value="<?= e($val('kra_pin')) ?>"
                     maxlength="30" placeholder="e.g. P051234567X" style="text-transform:uppercase">
              <span class="field-hint">Printed on VAT invoices.</span>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card__head">
          <div>
            <div class="card__title">Contact details</div>
            <div class="card__sub">A phone number is required for M-Pesa STK Push requests.</div>
          </div>
        </div>
        <div class="card__body">
          <div class="form-grid form-grid--2">
            <div class="field">
              <label class="label" for="phone">Phone number</label>
              <input class="input <?= isset($errors['phone']) ? 'has-error' : '' ?>" id="phone" name="phone"
                     value="<?= e($val('phone')) ?>" maxlength="30" placeholder="0712 345 678">
              <span class="field-hint">Safaricom number used for STK Push prompts.</span>
              <?= error_for($errors ?? [], 'phone') ?>
            </div>

            <div class="field">
              <label class="label" for="email">Email address</label>
              <input class="input <?= isset($errors['email']) ? 'has-error' : '' ?>" type="email" id="email" name="email"
                     value="<?= e($val('email')) ?>" maxlength="160" placeholder="accounts@client.co.ke">
              <span class="field-hint">The one printed on their documents. More below.</span>
              <?= error_for($errors ?? [], 'email') ?>
            </div>

            <div class="field">
              <label class="label" for="city">Town / City</label>
              <input class="input" id="city" name="city" value="<?= e($val('city')) ?>"
                     maxlength="80" placeholder="e.g. Nairobi">
            </div>

            <div class="field field--full">
              <label class="label" for="address">Physical / postal address</label>
              <input class="input" id="address" name="address" value="<?= e($val('address')) ?>"
                     maxlength="255" placeholder="e.g. Kimathi Street, Rehema House, 3rd Floor">
              <?= error_for($errors ?? [], 'address') ?>
            </div>

            <div class="field field--full">
              <label class="label" for="notes">Internal notes</label>
              <textarea class="textarea" id="notes" name="notes" rows="3"
                        placeholder="Payment behaviour, preferred contact times, special instructions…"><?= e($val('notes')) ?></textarea>
              <span class="field-hint">Only visible to your team — never printed on client documents.</span>
            </div>
          </div>
        </div>
      </div>

      <?php // Everyone else at the client who should hear from us. The
            // invoice goes to accounts, the quotation to whoever asked for
            // it, the delivery text to the person at the gate — so each
            // one of them gets their own copy rather than one of them
            // being asked to forward it. ?>
      <div class="card">
        <div class="card__head">
          <div>
            <div class="card__title">Who else gets notified</div>
            <div class="card__sub">
              Quotations, invoices, statements and job updates go to the details
              above <em>and</em> to everyone on this list.
            </div>
          </div>
          <div class="card__actions">
            <button class="btn btn--outline btn--sm" type="button" id="add-contact">
              <?= icon('plus') ?> Add another
            </button>
          </div>
        </div>
        <div class="card__body">
          <?php if (!empty($errors['contacts'])): ?>
            <div class="alert alert--danger mb-16">
              <?= icon('alert-triangle') ?>
              <div class="alert__body">
                <?php foreach ((array) $errors['contacts'] as $message): ?>
                  <div><?= e($message) ?></div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <div id="contacts-wrap">
            <?php foreach ($rows as $i => $row): ?>
              <?php
                $kind   = ($row['kind'] ?? 'email') === 'phone' ? 'phone' : 'email';
                $notify = !array_key_exists('notify', $row) || !empty($row['notify']);
              ?>
              <div class="contact-row" data-contact>
                <div class="field contact-row__kind">
                  <label class="label label--sr">Kind</label>
                  <select class="select" data-f="kind" name="contacts[<?= (int) $i ?>][kind]"
                          aria-label="Email address or phone number">
                    <option value="email" <?= $kind === 'email' ? 'selected' : '' ?>>Email</option>
                    <option value="phone" <?= $kind === 'phone' ? 'selected' : '' ?>>Phone</option>
                  </select>
                </div>
                <div class="field contact-row__value">
                  <label class="label label--sr">Address or number</label>
                  <input class="input" data-f="value" name="contacts[<?= (int) $i ?>][value]"
                         value="<?= e((string) ($row['value'] ?? '')) ?>" maxlength="160"
                         aria-label="Address or number"
                         placeholder="<?= $kind === 'phone' ? '0712 345 678' : 'accounts@client.co.ke' ?>">
                </div>
                <div class="field contact-row__person">
                  <label class="label label--sr">Whose it is</label>
                  <input class="input" data-f="person" name="contacts[<?= (int) $i ?>][person]"
                         value="<?= e((string) ($row['person'] ?? '')) ?>" maxlength="140"
                         aria-label="Whose it is" placeholder="Name (optional)">
                </div>
                <div class="field contact-row__label">
                  <label class="label label--sr">What it is for</label>
                  <input class="input" data-f="label" name="contacts[<?= (int) $i ?>][label]"
                         value="<?= e((string) ($row['label'] ?? '')) ?>" maxlength="60"
                         aria-label="What it is for" placeholder="Accounts, Stores…">
                </div>
                <label class="check contact-row__notify" title="Uncheck to keep it on the record without sending to it">
                  <input type="checkbox" data-f="notify" name="contacts[<?= (int) $i ?>][notify]"
                         value="1" <?= $notify ? 'checked' : '' ?>>
                  <span class="check__text"><strong>Notify</strong></span>
                </label>
                <button class="items-table__del contact-row__del" type="button" data-remove-contact
                        aria-label="Remove this contact"><?= icon('trash') ?></button>
              </div>
            <?php endforeach; ?>
          </div>

          <p class="text-sm text-muted mb-0" id="contacts-empty"
             <?= $rows !== [] ? 'hidden' : '' ?>>
            Nobody else yet. Add the accounts address, the director's number —
            whoever needs to see what we send.
          </p>
        </div>
      </div>
    </div>

    <aside>
      <div class="card">
        <div class="card__head"><div class="card__title">Account settings</div></div>
        <div class="card__body">
          <div class="field mb-16">
            <label class="label" for="credit_limit">Credit limit</label>
            <div class="input-group">
              <span class="input-group__addon input-group__addon--pre"><?= e(setting('currency', 'KES')) ?></span>
              <input class="input" type="number" step="0.01" min="0" id="credit_limit" name="credit_limit"
                     value="<?= e($val('credit_limit', '0.00')) ?>">
            </div>
            <span class="field-hint">0 means no limit is tracked.</span>
          </div>

          <?php // Who introduced them. This is what earns a partner
                // commission on everything this customer ever pays, so it
                // is a deliberate choice rather than something inferred. ?>
          <?php if (!empty($partners) && \App\Core\Auth::can('partners.manage')): ?>
            <div class="field mb-16">
              <label class="label" for="partner_id">Introduced by</label>
              <select class="select" id="partner_id" name="partner_id">
                <option value="">Nobody — we found them ourselves</option>
                <?php foreach ($partners as $ptr): ?>
                  <option value="<?= (int) $ptr['id'] ?>"
                    <?= (string) $val('partner_id', '') === (string) $ptr['id'] ? 'selected' : '' ?>>
                    <?= e($ptr['company'] ?: $ptr['name']) ?>
                    (<?= e(rtrim(rtrim(number_format((float) $ptr['default_rate'], 2), '0'), '.')) ?>%)
                  </option>
                <?php endforeach; ?>
              </select>
              <span class="field-hint">
                Every invoice this customer pays earns them commission, including
                repeat work. Changing it rebuilds the commission on this
                customer's history.
              </span>
            </div>
          <?php endif; ?>

          <div class="field">
            <label class="label" for="status">Status</label>
            <select class="select" id="status" name="status">
              <option value="active"   <?= $val('status', 'active') === 'active'   ? 'selected' : '' ?>>Active</option>
              <option value="inactive" <?= $val('status', 'active') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
            </select>
          </div>
        </div>
      </div>

      <?php if ($editing): ?>
        <div class="card">
          <div class="card__head"><div class="card__title">Record</div></div>
          <div class="card__body">
            <dl class="dl">
              <dt>Client code</dt><dd><code><?= e($client['client_code']) ?></code></dd>
              <dt>Registered</dt><dd><?= e(fdate($client['created_at'])) ?></dd>
              <dt>Added by</dt><dd><?= e($client['created_by_name'] ?? 'System') ?></dd>
            </dl>
          </div>
        </div>
      <?php endif; ?>

      <div class="card">
        <div class="card__body">
          <button class="btn btn--primary btn--block" type="submit">
            <?= icon('save') ?> <?= $editing ? 'Save changes' : 'Register client' ?>
          </button>
          <a class="btn btn--ghost btn--block mt-8"
             href="<?= $editing ? url('/clients/' . $client['id']) : url('/clients') ?>">Cancel</a>
        </div>
      </div>
    </aside>
  </div>
</form>

<!-- Blank contact row, cloned when "Add another" is pressed -->
<template id="contact-row-template">
  <div class="contact-row" data-contact>
    <div class="field contact-row__kind">
      <label class="label label--sr">Kind</label>
      <select class="select" data-f="kind" aria-label="Email address or phone number">
        <option value="email" selected>Email</option>
        <option value="phone">Phone</option>
      </select>
    </div>
    <div class="field contact-row__value">
      <label class="label label--sr">Address or number</label>
      <input class="input" data-f="value" maxlength="160" aria-label="Address or number"
             placeholder="accounts@client.co.ke">
    </div>
    <div class="field contact-row__person">
      <label class="label label--sr">Whose it is</label>
      <input class="input" data-f="person" maxlength="140" aria-label="Whose it is"
             placeholder="Name (optional)">
    </div>
    <div class="field contact-row__label">
      <label class="label label--sr">What it is for</label>
      <input class="input" data-f="label" maxlength="60" aria-label="What it is for"
             placeholder="Accounts, Stores…">
    </div>
    <label class="check contact-row__notify" title="Uncheck to keep it on the record without sending to it">
      <input type="checkbox" data-f="notify" value="1" checked>
      <span class="check__text"><strong>Notify</strong></span>
    </label>
    <button class="items-table__del contact-row__del" type="button" data-remove-contact
            aria-label="Remove this contact"><?= icon('trash') ?></button>
  </div>
</template>

<?php // Adding and removing contacts. Names are rebuilt from scratch after
      // every change, so a row removed from the middle does not leave a gap
      // in the posted array for PHP to turn into a string key. ?>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var wrap  = document.getElementById('contacts-wrap');
  var add   = document.getElementById('add-contact');
  var tpl   = document.getElementById('contact-row-template');
  var empty = document.getElementById('contacts-empty');
  if (!wrap || !add || !tpl) return;

  var PLACEHOLDER = { email: 'accounts@client.co.ke', phone: '0712 345 678' };

  function renumber() {
    var rows = wrap.querySelectorAll('[data-contact]');

    rows.forEach(function (row, i) {
      row.querySelectorAll('[data-f]').forEach(function (field) {
        field.name = 'contacts[' + i + '][' + field.getAttribute('data-f') + ']';
      });
    });

    if (empty) empty.hidden = rows.length > 0;
  }

  // The hint in the box should say what kind of thing goes in it.
  function retitle(row) {
    var kind  = row.querySelector('[data-f="kind"]');
    var value = row.querySelector('[data-f="value"]');
    if (!kind || !value) return;
    value.placeholder = PLACEHOLDER[kind.value] || '';
    value.type = kind.value === 'phone' ? 'tel' : 'email';
  }

  add.addEventListener('click', function () {
    var row = tpl.content.firstElementChild.cloneNode(true);
    wrap.appendChild(row);
    renumber();
    var value = row.querySelector('[data-f="value"]');
    if (value) value.focus();
  });

  wrap.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-remove-contact]');
    if (!btn) return;
    btn.closest('[data-contact]').remove();
    renumber();
  });

  wrap.addEventListener('change', function (e) {
    if (e.target.matches('[data-f="kind"]')) {
      retitle(e.target.closest('[data-contact]'));
    }
  });

  wrap.querySelectorAll('[data-contact]').forEach(retitle);
  renumber();
})();
</script>
