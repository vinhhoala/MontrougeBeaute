<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/card.php';
security_headers();

$errors = [];
$min = (int)cfg('min_amount'); $max = (int)cfg('max_amount');
$presets = cfg('presets') ?: [30, 50, 80, 100];

// ---------- Étape 2 : confirmation avec instructions de paiement ----------
if (isset($_GET['ref'])) {
    $st = db()->prepare('SELECT * FROM cards WHERE reference = ?');
    $st->execute([strtoupper((string)$_GET['ref'])]);
    $order = $st->fetch();
}

// ---------- Étape 1 : création de la commande ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $amount = ($_POST['amount'] ?? '') === 'custom'
        ? parse_euros((string)($_POST['custom_amount'] ?? ''))
        : parse_euros((string)($_POST['amount'] ?? ''));
    $buyer  = trim((string)($_POST['buyer_name'] ?? ''));
    $email  = trim((string)($_POST['buyer_email'] ?? ''));
    $recip  = trim((string)($_POST['recipient_name'] ?? ''));
    $msg    = trim((string)($_POST['message'] ?? ''));
    $method = ($_POST['method'] ?? '') === 'boutique' ? 'web_boutique' : 'web_virement';

    if (!empty($_POST['website'])) { exit; } // honeypot
    if ($amount === null || $amount < $min * 100 || $amount > $max * 100) $errors[] = "Le montant doit être compris entre $min € et $max €.";
    if ($buyer === '' || mb_strlen($buyer) > 80) $errors[] = 'Merci d\'indiquer votre nom.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Adresse e-mail invalide.';
    if (mb_strlen($recip) > 80) $errors[] = 'Nom du destinataire trop long.';
    if (mb_strlen($msg) > 200) $errors[] = 'Message limité à 200 caractères.';

    if (!$errors) {
        $st = db()->prepare("SELECT COUNT(*) FROM cards WHERE ip = ? AND status='pending' AND created_at > ?");
        $st->execute([client_ip(), date('Y-m-d H:i:s', time() - 3600)]);
        if ((int)$st->fetchColumn() >= 5) $errors[] = 'Trop de commandes en attente. Réessayez plus tard ou contactez le salon.';
    }

    if (!$errors) {
        $ref = gen_reference();
        db()->prepare('INSERT INTO cards (code,reference,amount_cents,balance_cents,status,source,buyer_name,buyer_email,recipient_name,message,created_at,ip)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([gen_code(), $ref, $amount, $amount, 'pending', $method, $buyer, $email, $recip, $msg, now(), client_ip()]);
        $id = (int)db()->lastInsertId();
        log_tx($id, 'create', $amount, $amount, $method);

        $how = $method === 'web_virement'
            ? "Merci d'effectuer un virement de " . eur($amount) . " :\nBénéficiaire : " . cfg('account_name') . "\nIBAN : " . cfg('iban') . "\nBIC : " . cfg('bic') . "\nRéférence (obligatoire) : $ref"
            : "Vous avez choisi de payer en boutique. Présentez-vous au salon (" . cfg('shop_address') . ") en indiquant la référence $ref.";
        send_mail($email, "Votre commande de carte cadeau $ref", "Bonjour $buyer,\n\nVotre commande de carte cadeau de " . eur($amount) . " est enregistrée.\n\n$how\n\nDès réception du paiement, vous recevrez un e-mail avec votre carte cadeau à imprimer ou transférer.\n\nMontrouge Beauté");
        send_mail((string)cfg('shop_email'), "Nouvelle commande carte cadeau $ref — " . eur($amount), "$buyer <$email> — " . ($method === 'web_virement' ? 'virement' : 'paiement en boutique') . "\nÀ valider dans " . cfg('site_url') . "/admin/");
        header('Location: cartes-cadeaux.php?ref=' . urlencode($ref));
        exit;
    }
}
?><!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Carte cadeau – Montrouge Beauté</title>
  <meta name="description" content="Offrez une carte cadeau Montrouge Beauté : nail art, épilation, soins. Paiement par virement ou en boutique.">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,600;0,700;1,400;1,600&family=Raleway:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="css/style.css">
  <link rel="stylesheet" href="css/giftcard.css">
</head>
<body class="gc-page">
<div class="gc-wrap">
  <div class="gc-nav"><a href="/">Montrouge Beauté</a><a class="back" href="/">← Retour au site</a></div>

<?php if (!empty($order)): $isV = $order['source'] === 'web_virement'; ?>
  <h1>Merci, <?= h($order['buyer_name']) ?> !</h1>
  <p class="gc-lead">Votre commande est enregistrée. La carte cadeau vous sera envoyée par e-mail dès réception de votre paiement.</p>
  <div class="gc-grid">
    <div class="gc-box gc-bank">
      <h2>Comment payer</h2>
      <p>Référence de commande :</p>
      <p class="gc-ref"><?= h($order['reference']) ?></p>
      <?php if ($isV): ?>
        <p>Effectuez un virement de <strong><?= h(eur((int)$order['amount_cents'])) ?></strong> en <strong>indiquant cette référence dans le libellé</strong> :</p>
        <dl>
          <dt>Bénéficiaire</dt><dd><?= h(cfg('account_name')) ?></dd>
          <dt>IBAN</dt><dd><?= h(cfg('iban')) ?></dd>
          <dt>BIC</dt><dd><?= h(cfg('bic')) ?></dd>
          <dt>Montant</dt><dd><?= h(eur((int)$order['amount_cents'])) ?></dd>
          <dt>Libellé</dt><dd><?= h($order['reference']) ?></dd>
        </dl>
        <p style="color:var(--clr-muted);font-size:.9rem">Le virement est généralement validé sous 1 à 2 jours ouvrés.</p>
      <?php else: ?>
        <p>Présentez-vous au salon avec cette référence pour régler <strong><?= h(eur((int)$order['amount_cents'])) ?></strong> :</p>
        <p><?= h(cfg('shop_address')) ?></p>
      <?php endif; ?>
      <p style="font-size:.9rem;color:var(--clr-muted)">Un récapitulatif a été envoyé à <?= h($order['buyer_email']) ?> (pensez à vérifier vos spams).</p>
    </div>
    <div class="gc-sticky">
      <?php $preview = $order; $preview['code'] = 'MB-••••-••••-••••'; $preview['expires_on'] = null; $preview['status'] = 'active'; echo render_card($preview); ?>
      <p style="color:var(--clr-muted);font-size:.85rem">Aperçu — le code de la carte vous sera communiqué après validation du paiement.</p>
    </div>
  </div>

<?php else: ?>
  <h1>Offrir une carte cadeau</h1>
  <p class="gc-lead">Nail art, épilation, soins… Faites plaisir à un proche. Choisissez un montant, personnalisez votre message, et réglez par virement ou directement au salon.</p>

  <form method="post" action="cartes-cadeaux.php" class="gc-grid" id="gc-form" novalidate>
    <div class="gc-box">
      <?php if ($errors): ?><div class="gc-err"><?php foreach ($errors as $e) echo '<div>' . h($e) . '</div>'; ?></div><?php endif; ?>

      <div class="gc-field"><fieldset>
        <legend>Montant</legend>
        <?php $sel = $_POST['amount'] ?? (string)$presets[1]; ?>
        <div class="gc-amounts">
          <?php foreach ($presets as $p): ?>
            <input type="radio" name="amount" id="a<?= $p ?>" value="<?= $p ?>" <?= $sel === (string)$p ? 'checked' : '' ?>><label for="a<?= $p ?>"><?= $p ?> €</label>
          <?php endforeach; ?>
          <input type="radio" name="amount" id="acustom" value="custom" <?= $sel === 'custom' ? 'checked' : '' ?>><label for="acustom">Autre</label>
        </div>
        <input type="text" inputmode="decimal" name="custom_amount" id="custom_amount" placeholder="Montant en € (<?= $min ?>–<?= $max ?>)" value="<?= h($_POST['custom_amount'] ?? '') ?>" style="margin-top:10px;display:none">
      </fieldset></div>

      <div class="gc-field"><label for="recipient_name">Pour (optionnel)</label>
        <input type="text" id="recipient_name" name="recipient_name" maxlength="80" value="<?= h($_POST['recipient_name'] ?? '') ?>" placeholder="Prénom du destinataire"></div>
      <div class="gc-field"><label for="message">Message (optionnel)</label>
        <textarea id="message" name="message" rows="3" maxlength="200" placeholder="Joyeux anniversaire !"><?= h($_POST['message'] ?? '') ?></textarea></div>
      <div class="gc-field"><label for="buyer_name">Votre nom</label>
        <input type="text" id="buyer_name" name="buyer_name" maxlength="80" required autocomplete="name" value="<?= h($_POST['buyer_name'] ?? '') ?>"></div>
      <div class="gc-field"><label for="buyer_email">Votre e-mail</label>
        <input type="email" id="buyer_email" name="buyer_email" required autocomplete="email" value="<?= h($_POST['buyer_email'] ?? '') ?>">
        <small>La carte vous sera envoyée à cette adresse après validation du paiement.</small></div>

      <div class="gc-field"><fieldset>
        <legend>Paiement</legend>
        <?php $m = $_POST['method'] ?? 'virement'; ?>
        <label class="gc-radio"><input type="radio" name="method" value="virement" <?= $m !== 'boutique' ? 'checked' : '' ?>>Virement bancaire — IBAN et référence fournis à l'étape suivante</label>
        <label class="gc-radio"><input type="radio" name="method" value="boutique" <?= $m === 'boutique' ? 'checked' : '' ?>>Je paie directement au salon</label>
      </fieldset></div>

      <input type="text" name="website" class="gc-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
      <button class="gc-btn" type="submit">Commander</button>
      <p style="font-size:.8rem;color:var(--clr-muted);margin-bottom:0">Valable <?= (int)cfg('validity_months') ?> mois à compter du paiement, sur toutes les prestations du salon. Non remboursable, non échangeable contre des espèces.</p>
    </div>

    <div class="gc-sticky">
      <div id="gc-preview"></div>
      <p style="color:var(--clr-muted);font-size:.85rem">Aperçu de votre carte.</p>
    </div>
  </form>

  <template id="gc-tpl"><?php
    echo render_card(['code' => 'MB-XXXX-XXXX-XXXX', 'amount_cents' => 5000, 'balance_cents' => 5000, 'status' => 'active',
      'recipient_name' => '', 'message' => '', 'buyer_name' => '', 'expires_on' => null]);
  ?></template>
  <script>
  (function () {
    var f = document.getElementById('gc-form'), box = document.getElementById('gc-preview');
    var custom = document.getElementById('custom_amount');
    function amount() {
      var r = f.querySelector('input[name=amount]:checked');
      if (!r) return 0;
      if (r.value === 'custom') { var v = parseFloat(custom.value.replace(',', '.')); return isNaN(v) ? 0 : v; }
      return parseFloat(r.value);
    }
    function fmt(v) { return (v % 1 ? v.toFixed(2).replace('.', ',') : String(v)) + ' €'; }
    function render() {
      custom.style.display = f.querySelector('input[name=amount]:checked').value === 'custom' ? 'block' : 'none';
      box.innerHTML = document.getElementById('gc-tpl').innerHTML;
      box.querySelector('.gc__amount').textContent = amount() ? fmt(amount()) : '— €';
      var to = f.recipient_name.value.trim(), msg = f.message.value.trim(), from = f.buyer_name.value.trim();
      var m = box.querySelector('.gc__msg'); m.textContent = '';
      function add(cls, t) { var d = document.createElement('div'); d.className = cls; d.textContent = t; m.appendChild(d); }
      if (to) add('gc__to', 'Pour ' + to);
      if (msg) add('gc__text', '« ' + msg + ' »');
      if (from) add('gc__from', 'De la part de ' + from);
    }
    f.addEventListener('input', render); f.addEventListener('change', render); render();
  })();
  </script>
<?php endif; ?>
</div>
</body>
</html>
