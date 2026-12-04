<?php
declare(strict_types=1);
require __DIR__ . '/../lib/loyalty.php';
require __DIR__ . '/../lib/card.php';
security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

start_secure_session('mb_admin', '/admin', 'Strict');
if (empty($_SESSION['admin']) || !loy_enabled()) { header('Location: index.php'); exit; }
$csrf = $_SESSION['csrf'];

$flash = ''; $flashErr = '';
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($GLOBALS['csrf']) . '">'; }
function pv(string $k): string { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : ''; }

$view = isset($_GET['view']) ? (string)$_GET['view'] : 'list';
$cid = (int)(isset($_GET['id']) ? $_GET['id'] : 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, pv('csrf'))) { http_response_code(403); exit('CSRF'); }
    $action = pv('action');
    $cid = (int)pv('id');
    $c = $cid ? loy_customer($cid) : null;
    $view = 'customer';

    switch ($action) {
        case 'create':
            list($newId, $e) = loy_create_customer(pv('name'), pv('email'), pv('phone'), null, 'admin');
            if ($e !== '') { $flashErr = $e; $view = 'new'; break; }
            $nc = loy_customer($newId);
            $sent = !empty($nc['email']) && notify_loyalty_link($nc, loy_reset_token($newId, 7 * 86400), true);
            header('Location: fidelite.php?view=customer&id=' . $newId . '&created=' . ($sent ? 'mail' : 'nomail')); exit;
        case 'spend':
            if (!$c) { $flashErr = 'Client introuvable.'; break; }
            $cents = parse_euros(pv('amount'));
            $pts = $cents === null ? 0 : loy_points_for($cents);
            if ($cents === null || $pts < 1) { $flashErr = 'Montant invalide (minimum 1 €).'; break; }
            if (!loy_add_points($cid, $pts, 'earn', $cents, pv('note') !== '' ? pv('note') : 'Dépense au salon')) { $flashErr = 'Échec de l\'ajout.'; break; }
            $c = loy_customer($cid);
            $mailed = notify_loyalty_points($c, $pts, $cents);
            $flash = "+$pts point" . ($pts > 1 ? 's' : '') . " ajouté" . ($pts > 1 ? 's' : '') . " (" . eur($cents) . "). Nouveau solde : {$c['points']} points." . ($mailed ? ' E-mail envoyé au client.' : '');
            break;
        case 'adjust':
            if (!$c) { $flashErr = 'Client introuvable.'; break; }
            $n = pv('points');
            if (!preg_match('/^[+-]?\d{1,6}$/', $n) || (int)$n === 0) { $flashErr = 'Indiquez un nombre de points (ex. 20 ou -20).'; break; }
            if (pv('note') === '') { $flashErr = 'Une raison est obligatoire pour un ajustement.'; break; }
            if (!loy_add_points($cid, (int)$n, 'adjust', 0, pv('note'))) { $flashErr = 'Impossible : le solde ne peut pas devenir négatif.'; break; }
            $flash = 'Ajustement de ' . (int)$n . ' points enregistré.';
            break;
        case 'redeem':
            if (!$c) { $flashErr = 'Client introuvable.'; break; }
            list($v, $e) = loy_redeem($cid, (int)pv('tranches'));
            if ($e !== '') { $flashErr = $e; break; }
            $flash = 'Bon -' . (int)$v['percent'] . ' % créé : ' . $v['code'] . '.';
            break;
        case 'use_voucher':
            $flash = loy_use_voucher((int)pv('vid')) ? 'Bon marqué comme utilisé.' : '';
            if ($flash === '') $flashErr = 'Bon déjà utilisé, expiré ou annulé.';
            break;
        case 'cancel_voucher':
            $flash = loy_cancel_voucher((int)pv('vid')) ? 'Bon annulé, points restitués.' : '';
            if ($flash === '') $flashErr = 'Ce bon ne peut pas être annulé.';
            break;
        case 'invite':
            if (!$c || empty($c['email'])) { $flashErr = 'Ce client n\'a pas d\'e-mail.'; break; }
            $flash = notify_loyalty_link($c, loy_reset_token($cid, 7 * 86400), $c['password_hash'] === null)
                ? 'E-mail envoyé à ' . $c['email'] . '.' : '';
            if ($flash === '') $flashErr = 'Envoi impossible (voir data/mail.log).';
            break;
        case 'edit':
            if (!$c) break;
            $email = strtolower(pv('email'));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $flashErr = 'E-mail invalide.'; break; }
            $dup = $email !== '' ? loy_customer_by_email($email) : null;
            if ($dup && (int)$dup['id'] !== $cid) { $flashErr = 'Cet e-mail est déjà utilisé par un autre client.'; break; }
            if (pv('name') === '') { $flashErr = 'Le nom est obligatoire.'; break; }
            loy_db()->prepare('UPDATE customers SET name=?, email=?, phone=? WHERE id=?')->execute([pv('name'), $email === '' ? null : $email, pv('phone'), $cid]);
            $flash = 'Coordonnées mises à jour.';
            break;
        case 'delete':
            if ($c && pv('confirm') === 'SUPPRIMER') { loy_delete_customer($cid); header('Location: fidelite.php?deleted=1'); exit; }
            $flashErr = 'Tapez SUPPRIMER pour confirmer.';
            break;
    }
}
if (isset($_GET['deleted'])) $flash = 'Client supprimé.';
if (isset($_GET['created'])) $flash = 'Client créé.' . ($_GET['created'] === 'mail' ? ' Un e-mail d\'activation a été envoyé.' : ' Pas d\'e-mail : le client est identifié par son numéro de membre.');

$q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
if ($q !== '' && $view === 'list') { // recherche directe par code de bon
    $st = loy_db()->prepare('SELECT customer_id FROM vouchers WHERE code = ?');
    $st->execute([strtoupper($q)]);
    $hit = $st->fetchColumn();
    if ($hit) { header('Location: fidelite.php?view=customer&id=' . (int)$hit); exit; }
}

$customer = ($view === 'customer' && $cid) ? loy_customer($cid) : null;
$rows = [];
if ($view === 'list') {
    $where = '1=1'; $params = [];
    if ($q !== '') {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $where = "(name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\' OR member_no LIKE ? ESCAPE '\\')";
        $params = [$like, $like, $like, $like];
    }
    $st = loy_db()->prepare("SELECT c.*, (SELECT COUNT(*) FROM vouchers v WHERE v.customer_id=c.id AND v.status='unused' AND v.expires_on>=?) AS open_vouchers
                             FROM customers c WHERE $where ORDER BY c.name COLLATE NOCASE LIMIT 300");
    $st->execute(array_merge([date('Y-m-d')], $params));
    $rows = $st->fetchAll();
}
$totals = loy_db()->query('SELECT COUNT(*) n, COALESCE(SUM(points),0) p FROM customers')->fetch();
$per = loy('points_per_reward'); $pct = loy('reward_percent');
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Admin fidélité – Montrouge Beauté</title>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600&family=Raleway:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/style.css"><link rel="stylesheet" href="../css/giftcard.css">
<style>
 .gc-wrap{max-width:1100px}
 .bar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
 .kpis{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px}
 .kpi{background:#fff;border:1px solid var(--clr-border);border-radius:12px;padding:14px 20px}
 .kpi b{display:block;font-family:'Playfair Display',serif;font-size:1.6rem;color:var(--clr-primary-dark)}
 .kpi span{font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--clr-muted)}
 .tabs{display:flex;justify-content:flex-start;gap:6px;flex-wrap:wrap;margin-bottom:16px}
 .tab{padding:8px 16px;border-radius:999px;border:1px solid var(--clr-border);text-decoration:none;color:var(--clr-dark);background:#fff;font-size:.9rem}
 .tab.on{background:var(--clr-dark);color:#fff;border-color:var(--clr-dark)}
 table.t{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--clr-border);border-radius:12px;overflow:hidden;font-size:.9rem}
 table.t th,table.t td{padding:10px 12px;text-align:left;border-bottom:1px solid var(--clr-border);vertical-align:middle}
 table.t th{background:var(--clr-bg-alt);font-size:.72rem;text-transform:uppercase;letter-spacing:.08em}
 .mono{font-family:ui-monospace,Menlo,monospace}
 .inline{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0}
 .inline input,.inline select{padding:8px 10px;border:1px solid var(--clr-border);border-radius:6px;font:inherit}
 .pts{font-family:'Playfair Display',serif;font-size:2.2rem;color:var(--clr-primary-dark);line-height:1}
 .scroll{overflow-x:auto}
 .box h2{font-size:1.05rem;margin-bottom:10px}
</style></head>
<body class="gc-page"><div class="gc-wrap">
<div class="bar">
  <h1 style="margin:0">Fidélité</h1>
  <a class="gc-btn gc-btn--ghost gc-btn--sm" href="index.php">← Cartes cadeaux</a>
</div>
<?php if ($mf = mail_failing()) echo '<div class="gc-err"><strong>⚠ Les e-mails ne partent plus</strong> (dernier échec : ' . h($mf) . '). Vérifiez le mot de passe de la boîte contact@ dans config.php (smtp_pass).</div>'; ?>
<?php if ($flash) echo '<div class="gc-ok">' . h($flash) . '</div>'; if ($flashErr) echo '<div class="gc-err">' . h($flashErr) . '</div>'; ?>

<div class="kpis">
  <div class="kpi"><b><?= (int)$totals['n'] ?></b><span>Clients</span></div>
  <div class="kpi"><b><?= (int)$totals['p'] ?></b><span>Points en circulation</span></div>
  <div class="kpi"><b><?= $per ?> pts = <?= $pct ?> %</b><span>Règle d'échange</span></div>
</div>
<div class="tabs">
  <a class="tab<?= $view === 'list' ? ' on' : '' ?>" href="fidelite.php">Clients</a>
  <a class="tab<?= $view === 'new' ? ' on' : '' ?>" href="fidelite.php?view=new">+ Nouveau client</a>
</div>

<?php if ($view === 'new'): ?>
  <form method="post" class="gc-box" style="max-width:520px">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <h2>Nouveau client fidélité</h2>
    <div class="gc-field"><label for="n_name">Nom et prénom</label><input type="text" id="n_name" name="name" required maxlength="80" value="<?= h(pv('name')) ?>"></div>
    <div class="gc-field"><label for="n_email">E-mail (facultatif)</label><input type="email" id="n_email" name="email" value="<?= h(pv('email')) ?>">
      <small>Avec un e-mail, le client reçoit un lien pour activer son espace en ligne.</small></div>
    <div class="gc-field"><label for="n_phone">Téléphone (facultatif)</label><input type="text" id="n_phone" name="phone" maxlength="30" value="<?= h(pv('phone')) ?>"></div>
    <button class="gc-btn">Créer le client</button>
  </form>

<?php elseif ($view === 'customer'): ?>
  <p><a href="fidelite.php">← Tous les clients</a></p>
  <?php if (!$customer): ?><div class="gc-err">Client introuvable.</div><?php else:
      $vouchers = loy_vouchers((int)$customer['id']); $hist = loy_history((int)$customer['id'], 100);
      $maxN = loy_max_tranches($customer);
  ?>
  <div class="gc-grid">
    <div>
      <?= render_loyalty_card($customer) ?>
      <div class="gc-box box" style="margin-top:20px">
        <h2>Coordonnées</h2>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
          <div class="gc-field"><label>Nom</label><input type="text" name="name" value="<?= h($customer['name']) ?>" required maxlength="80"></div>
          <div class="gc-field"><label>E-mail</label><input type="email" name="email" value="<?= h((string)$customer['email']) ?>"></div>
          <div class="gc-field"><label>Téléphone</label><input type="text" name="phone" value="<?= h($customer['phone']) ?>" maxlength="30"></div>
          <button class="gc-btn gc-btn--ghost gc-btn--sm">Enregistrer</button>
        </form>
        <p style="font-size:.85rem;color:var(--clr-muted);margin-bottom:6px">Accès en ligne : <?= $customer['password_hash'] ? (empty($customer['email_verified_at']) ? '<strong>en attente de confirmation e-mail</strong>' : 'activé') : 'non activé' ?> · inscrit via <?= $customer['source'] === 'admin' ? 'le salon' : 'le site' ?> le <?= h(fmt_date($customer['created_at'])) ?></p>
        <?php if ($customer['email']): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
          <button class="gc-btn gc-btn--ghost gc-btn--sm" name="action" value="invite"><?= $customer['password_hash'] ? 'Envoyer un lien de réinitialisation' : 'Envoyer le lien d\'activation' ?></button></form>
        <?php endif; ?>
      </div>
    </div>

    <div>
      <div class="gc-box box">
        <div class="pts"><?= (int)$customer['points'] ?> <span style="font-size:1rem;color:var(--clr-muted)">points</span></div>
        <p style="color:var(--clr-muted);margin:6px 0 0"><?= (int)$customer['lifetime_points'] ?> points gagnés depuis l'inscription</p>
      </div>

      <div class="gc-box box" style="margin-top:16px">
        <h2>Ajouter une dépense</h2>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="spend"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
          <input name="amount" inputmode="decimal" placeholder="Montant payé (€)" required style="width:150px" aria-label="Montant payé en euros">
          <input name="note" placeholder="Prestation (facultatif)" style="width:190px" aria-label="Prestation">
          <button class="gc-btn gc-btn--sm">+ Points</button></form>
        <p style="font-size:.8rem;color:var(--clr-muted);margin:8px 0 0">1 € = 1 point (arrondi à l'euro inférieur). Saisissez le montant réellement payé, après réduction éventuelle.</p>
      </div>

      <div class="gc-box box" style="margin-top:16px">
        <h2>Bons de réduction</h2>
        <?php if ($maxN >= 1): ?>
        <form method="post" class="inline" onsubmit="return confirm('Échanger ces points contre un bon ?')"><?= csrf_field() ?><input type="hidden" name="action" value="redeem"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
          <select name="tranches" aria-label="Tranches">
            <?php for ($i = 1; $i <= $maxN; $i++): ?><option value="<?= $i ?>"><?= $i * $pct ?> % (<?= $i * $per ?> pts)</option><?php endfor; ?>
          </select><button class="gc-btn gc-btn--sm">Créer un bon</button></form>
        <?php else: ?><p style="margin:0 0 8px;color:var(--clr-muted)">Pas assez de points pour un bon (<?= $per ?> requis).</p><?php endif; ?>
        <?php foreach ($vouchers as $v): $s = voucher_state($v); ?>
          <div class="lc-voucher<?= $s !== 'unused' ? ' lc-voucher--off' : '' ?>" style="margin-top:10px">
            <div><strong>-<?= (int)$v['percent'] ?> %</strong> <span class="mono"><?= h($v['code']) ?></span>
              <div style="font-size:.8rem;color:var(--clr-muted)"><?= h(VOUCHER_LABELS[$s]) ?><?= $s === 'unused' ? ' · jusqu\'au ' . h(fmt_date($v['expires_on'])) : ($s === 'used' ? ' le ' . h(fmt_date($v['used_at'])) : '') ?></div></div>
            <?php if ($s === 'unused'): ?>
            <div class="inline">
              <form method="post" onsubmit="return confirm('Marquer le bon <?= h($v['code']) ?> (-<?= (int)$v['percent'] ?> %) comme utilisé ?')"><?= csrf_field() ?><input type="hidden" name="action" value="use_voucher"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>"><input type="hidden" name="vid" value="<?= (int)$v['id'] ?>"><button class="gc-btn gc-btn--sm">Appliqué</button></form>
              <form method="post" onsubmit="return confirm('Annuler ce bon et rendre <?= (int)$v['points_spent'] ?> points ?')"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_voucher"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>"><input type="hidden" name="vid" value="<?= (int)$v['id'] ?>"><button class="gc-btn gc-btn--ghost gc-btn--sm">Annuler</button></form>
            </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="gc-box box" style="margin-top:16px">
        <h2>Ajustement manuel</h2>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="adjust"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
          <input name="points" placeholder="± points" required style="width:100px" aria-label="Points (positif ou négatif)">
          <input name="note" placeholder="Raison (obligatoire)" required style="width:220px" aria-label="Raison">
          <button class="gc-btn gc-btn--ghost gc-btn--sm">Appliquer</button></form>
      </div>
    </div>
  </div>

  <div class="gc-box box" style="margin-top:24px">
    <h2>Historique</h2>
    <div class="scroll"><table class="lc-table"><tr><th>Date</th><th>Opération</th><th>Points</th><th>Solde</th></tr>
      <?php foreach ($hist as $t): ?><tr><td><?= h(date('d/m/Y H:i', strtotime($t['created_at']))) ?></td>
        <td><?= h(loy_tx_label($t)) ?><?= (int)$t['amount_cents'] > 0 ? ' (' . h(eur((int)$t['amount_cents'])) . ')' : '' ?></td>
        <td><?= ((int)$t['points'] > 0 ? '+' : '') . (int)$t['points'] ?></td><td><?= (int)$t['balance_after'] ?></td></tr><?php endforeach; ?>
      <?php if (!$hist): ?><tr><td colspan="4" style="color:var(--clr-muted)">Aucun mouvement.</td></tr><?php endif; ?>
    </table></div>
  </div>

  <details style="margin-top:24px"><summary style="cursor:pointer;color:var(--clr-muted)">Supprimer ce client</summary>
    <form method="post" class="gc-field" style="margin-top:12px" onsubmit="return confirm('Suppression définitive du client, de ses points et de ses bons. Continuer ?')">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$customer['id'] ?>">
      <label>Tapez SUPPRIMER pour confirmer</label><input type="text" name="confirm" autocomplete="off" style="max-width:260px">
      <p><button class="gc-btn gc-btn--danger gc-btn--sm">Supprimer définitivement</button></p>
    </form></details>
  <?php endif; ?>

<?php else: ?>
  <form method="get" class="inline" style="margin-bottom:16px">
    <input name="q" value="<?= h($q) ?>" placeholder="Nom, e-mail, téléphone, n° de membre ou code de bon…" style="width:min(420px,100%);padding:10px 12px" aria-label="Rechercher un client">
    <button class="gc-btn gc-btn--sm">Rechercher</button>
  </form>
  <div class="scroll"><table class="t">
    <tr><th>N°</th><th>Client</th><th>Contact</th><th>Points</th><th>Bons valables</th><th></th></tr>
    <?php foreach ($rows as $r): ?>
    <tr>
      <td class="mono"><?= h($r['member_no']) ?></td>
      <td><a href="?view=customer&id=<?= (int)$r['id'] ?>"><strong><?= h($r['name']) ?></strong></a></td>
      <td><?= h((string)$r['email']) ?><?= $r['phone'] !== '' ? '<br><small>' . h($r['phone']) . '</small>' : '' ?></td>
      <td><b><?= (int)$r['points'] ?></b></td>
      <td><?= (int)$r['open_vouchers'] ?: '—' ?></td>
      <td><a class="gc-btn gc-btn--sm" href="?view=customer&id=<?= (int)$r['id'] ?>">Ouvrir</a></td>
    </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="6" style="text-align:center;color:var(--clr-muted);padding:32px"><?= $q !== '' ? 'Aucun résultat.' : 'Aucun client pour le moment.' ?></td></tr><?php endif; ?>
  </table></div>
<?php endif; ?>
</div></body></html>
