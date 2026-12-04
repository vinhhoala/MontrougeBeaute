<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/card.php';
security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

start_secure_session('mb_admin', '/admin', 'Strict');

$pdo = db();
$flash = ''; $flashErr = '';

// ---------------- Login / logout ----------------
if (isset($_POST['login'])) {
    $ip = client_ip();
    $pdo->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - 900]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?'); $st->execute([$ip]);
    if ((int)$st->fetchColumn() >= 5) {
        $flashErr = 'Trop de tentatives. Réessayez dans 15 minutes.';
    } elseif (cfg('admin_password_hash')
        && ($okPass = password_verify((string)($_POST['password'] ?? ''), (string)cfg('admin_password_hash')))
        && hash_equals((string)cfg('admin_user'), (string)($_POST['username'] ?? ''))) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        header('Location: index.php'); exit;
    } else {
        $pdo->prepare('INSERT INTO login_attempts (ip,ts) VALUES (?,?)')->execute([$ip, time()]);
        sleep(1);
        $flashErr = 'Identifiant ou mot de passe incorrect.';
    }
}
if (isset($_POST['logout']) && hash_equals($_SESSION['csrf'] ?? '', (string)$_POST['csrf'])) {
    session_destroy(); header('Location: index.php'); exit;
}

$authed = !empty($_SESSION['admin']);
if (!$authed) { ?><!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Admin – Montrouge Beauté</title>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600&family=Raleway:wght@400;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/style.css"><link rel="stylesheet" href="../css/giftcard.css"></head>
<body class="gc-page"><div class="gc-wrap" style="max-width:400px;padding-top:12vh">
<h1>Administration</h1><p class="gc-lead">Cartes cadeaux — Montrouge Beauté</p>
<form method="post" class="gc-box">
<?php if ($flashErr) echo '<div class="gc-err">' . h($flashErr) . '</div>'; ?>
<div class="gc-field"><label for="username">Identifiant</label><input type="text" id="username" name="username" autofocus autocomplete="username" required></div>
<div class="gc-field"><label for="password">Mot de passe</label><input type="password" id="password" name="password" autocomplete="current-password" required></div>
<button class="gc-btn" name="login" value="1">Se connecter</button></form></div></body></html>
<?php exit; }

// ---------------- Actions (POST + CSRF) ----------------
$csrf = $_SESSION['csrf'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('CSRF'); }
    $id = (int)($_POST['id'] ?? 0);
    switch ($_POST['action']) {
        case 'validate':
            if (validate_card($id)) {
                $c = get_card($id);
                if ($c['buyer_email'] === '') $flash = "Paiement validé pour {$c['reference']} (pas d'e-mail enregistré : remettre la carte en main propre ou l'imprimer).";
                elseif (notify_card_validated($c)) $flash = "Paiement validé pour {$c['reference']} : carte envoyée à {$c['buyer_email']}.";
                else $flashErr = "Paiement validé pour {$c['reference']}, mais l'e-mail n'a PAS pu être envoyé à {$c['buyer_email']} (voir data/mail.log). Ouvrez la carte et transmettez-la manuellement.";
            } else $flashErr = 'Déjà validée ou introuvable.';
            break;
        case 'debit':
            $cents = parse_euros((string)$_POST['amount']);
            if ($cents === null) { $flashErr = 'Montant invalide.'; break; }
            $err = debit_card($id, $cents, trim((string)($_POST['note'] ?? '')));
            if ($err) { $flashErr = $err; break; }
            $c = get_card($id);
            $flash = 'Débit de ' . eur($cents) . ' effectué. Solde restant : ' . eur((int)$c['balance_cents']) . '.';
            break;
        case 'cancel':
            $st = $pdo->prepare("UPDATE cards SET status='cancelled' WHERE id=? AND status IN ('pending','active')");
            $st->execute([$id]);
            if ($st->rowCount()) { $c = get_card($id); log_tx($id, 'cancel', 0, (int)$c['balance_cents'], trim((string)($_POST['note'] ?? ''))); $flash = 'Carte annulée.'; }
            break;
        case 'create_shop':
            $amount = parse_euros((string)$_POST['amount']);
            $buyer = trim((string)$_POST['buyer_name']);
            if ($amount === null || $amount < 100 || $buyer === '') { $flashErr = 'Montant ou nom invalide.'; break; }
            $pdo->prepare('INSERT INTO cards (code,reference,amount_cents,balance_cents,status,source,buyer_name,buyer_email,recipient_name,message,created_at,ip)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([gen_code(), gen_reference(), $amount, $amount, 'pending', 'boutique', $buyer, trim((string)$_POST['buyer_email']), trim((string)$_POST['recipient_name']), mb_substr(trim((string)$_POST['message']), 0, 200), now(), 'admin']);
            $newId = (int)$pdo->lastInsertId();
            log_tx($newId, 'create', $amount, $amount, 'vente en boutique');
            validate_card($newId);
            header('Location: index.php?view=card&id=' . $newId . '&ok=1'); exit;
    }
}

// ---------------- Données ----------------
$view = $_GET['view'] ?? 'pending';
$q = trim((string)($_GET['q'] ?? ''));
$today = date('Y-m-d');
$counts = $pdo->prepare("SELECT
    SUM(status='pending') AS pending,
    SUM(status='active' AND balance_cents>0 AND (expires_on IS NULL OR expires_on>=:t)) AS active,
    COALESCE(SUM(CASE WHEN status='active' AND (expires_on IS NULL OR expires_on>=:t) THEN balance_cents END),0) AS liability
  FROM cards");
$counts->execute([':t' => $today]); $counts = $counts->fetch();

$params = []; $where = '1=1';
if ($view === 'pending') $where = "status='pending'";
elseif ($view === 'active') { $where = "status='active' AND balance_cents>0 AND (expires_on IS NULL OR expires_on>=?)"; $params[] = $today; }
if ($q !== '') {
    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
    $where .= " AND (code LIKE ? ESCAPE '\\' OR reference LIKE ? ESCAPE '\\' OR buyer_name LIKE ? ESCAPE '\\' OR recipient_name LIKE ? ESCAPE '\\' OR buyer_email LIKE ? ESCAPE '\\')";
    array_push($params, $like, $like, $like, $like, $like);
}
$rows = [];
if ($view !== 'card') {
    $st = $pdo->prepare("SELECT * FROM cards WHERE $where ORDER BY created_at DESC LIMIT 300");
    $st->execute($params); $rows = $st->fetchAll();
}
$detail = null; $hist = [];
if ($view === 'card') {
    $detail = get_card((int)($_GET['id'] ?? 0));
    if ($detail) { $st = $pdo->prepare('SELECT * FROM transactions WHERE card_id=? ORDER BY id DESC'); $st->execute([$detail['id']]); $hist = $st->fetchAll(); }
}
if (isset($_GET['ok']) && $detail) $flash = 'Carte créée et activée.';

function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($GLOBALS['csrf']) . '">'; }
function tab(string $v, string $label, $n = null): string {
    global $view;
    return '<a class="tab' . ($view === $v ? ' on' : '') . '" href="?view=' . $v . '">' . h($label) . ($n !== null ? ' <b>' . (int)$n . '</b>' : '') . '</a>';
}
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Admin cartes cadeaux – Montrouge Beauté</title>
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
 .tab b{margin-left:4px}
 table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--clr-border);border-radius:12px;overflow:hidden;font-size:.9rem}
 th,td{padding:10px 12px;text-align:left;border-bottom:1px solid var(--clr-border);vertical-align:middle}
 th{background:var(--clr-bg-alt);font-size:.72rem;text-transform:uppercase;letter-spacing:.08em}
 .mono{font-family:ui-monospace,Menlo,monospace}
 .badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:.75rem;font-weight:600;background:var(--clr-bg-alt)}
 .badge.pending{background:#fff1d6;color:#7a5200}.badge.active{background:#dff2e3;color:#1f5a2b}.badge.cancelled,.badge.expired{background:#f3dcdc;color:#7a2323}
 .inline{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0}
 .inline input{padding:6px 8px;border:1px solid var(--clr-border);border-radius:6px;font:inherit;width:90px}
 .inline input.note{width:130px}
 .scroll{overflow-x:auto}
 details summary{cursor:pointer;color:var(--clr-primary-dark);font-weight:600}
 @media print{.bar,.kpis,.tabs,.gc-box{display:none}}
</style></head>
<body class="gc-page"><div class="gc-wrap">
<div class="bar">
  <h1 style="margin:0">Cartes cadeaux</h1>
  <form method="post" style="margin:0"><?= csrf_field() ?><button class="gc-btn gc-btn--ghost gc-btn--sm" name="logout" value="1">Déconnexion</button></form>
</div>
<?php if ($mf = mail_failing()) echo '<div class="gc-err"><strong>⚠ Les e-mails ne partent plus</strong> (dernier échec : ' . h($mf) . '). Vérifiez le mot de passe de la boîte contact@ dans config.php (smtp_pass).</div>'; ?>
<?php if ($flash) echo '<div class="gc-ok">' . h($flash) . '</div>'; if ($flashErr) echo '<div class="gc-err">' . h($flashErr) . '</div>'; ?>

<div class="kpis">
  <div class="kpi"><b><?= (int)$counts['pending'] ?></b><span>À valider</span></div>
  <div class="kpi"><b><?= (int)$counts['active'] ?></b><span>Cartes valides</span></div>
  <div class="kpi"><b><?= h(eur((int)$counts['liability'])) ?></b><span>Solde total à honorer</span></div>
</div>

<div class="tabs">
  <?= tab('pending', 'À valider', $counts['pending']) ?>
  <?= tab('active', 'Cartes valides', $counts['active']) ?>
  <?= tab('all', 'Toutes') ?>
  <?= tab('new', '+ Vente en boutique') ?>
  <?php if (loy_enabled()): ?><a class="tab" href="fidelite.php">Fidélité →</a><?php endif; ?>
</div>

<?php if ($view === 'new'): ?>
  <form method="post" class="gc-box" style="max-width:520px">
    <?= csrf_field() ?><input type="hidden" name="action" value="create_shop">
    <h2>Carte vendue au salon</h2>
    <p class="gc-lead" style="margin-bottom:16px">Le paiement est encaissé : la carte est créée et activée immédiatement.</p>
    <div class="gc-field"><label>Montant (€)</label><input type="text" inputmode="decimal" name="amount" required></div>
    <div class="gc-field"><label>Nom de l'acheteur</label><input type="text" name="buyer_name" required maxlength="80"></div>
    <div class="gc-field"><label>E-mail (optionnel)</label><input type="email" name="buyer_email"></div>
    <div class="gc-field"><label>Pour</label><input type="text" name="recipient_name" maxlength="80"></div>
    <div class="gc-field"><label>Message</label><textarea name="message" rows="2" maxlength="200"></textarea></div>
    <button class="gc-btn">Créer et activer</button>
  </form>

<?php elseif ($view === 'card'): ?>
  <p><a href="?view=active">← Retour</a></p>
  <?php if (!$detail): ?><div class="gc-err">Carte introuvable.</div><?php else: $s = card_state($detail); ?>
  <div class="gc-grid">
    <div>
      <?= render_card($detail) ?>
      <p class="gc-noprint" style="margin-top:16px"><button class="gc-btn gc-btn--sm" onclick="window.print()">Imprimer la carte</button></p>
    </div>
    <div class="gc-box">
      <p><span class="badge <?= h($s) ?>"><?= h(STATE_LABELS[$s]) ?></span> &nbsp; Réf. <span class="mono"><?= h($detail['reference']) ?></span></p>
      <p>Acheteur : <?= h($detail['buyer_name']) ?> <?= $detail['buyer_email'] ? '(' . h($detail['buyer_email']) . ')' : '' ?><br>Créée le <?= h(fmt_date($detail['created_at'])) ?> · <?= h($detail['source']) ?></p>
      <?php if ($s === 'active'): ?>
        <form method="post" class="inline" onsubmit="return confirm('Débiter ce montant ?')"><?= csrf_field() ?><input type="hidden" name="action" value="debit"><input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
          <input name="amount" inputmode="decimal" placeholder="€" required><input class="note" name="note" placeholder="Prestation"><button class="gc-btn gc-btn--sm">Débiter</button></form>
      <?php endif; ?>
      <h2 style="margin-top:24px;font-size:1.1rem">Historique</h2>
      <table><tr><th>Date</th><th>Opération</th><th>Montant</th><th>Solde</th></tr>
      <?php foreach ($hist as $t): ?><tr><td><?= h(date('d/m/Y H:i', strtotime($t['created_at']))) ?></td><td><?= h($t['type'] . ($t['note'] ? ' — ' . $t['note'] : '')) ?></td><td><?= h(eur((int)$t['amount_cents'])) ?></td><td><?= h(eur((int)$t['balance_after'])) ?></td></tr><?php endforeach; ?></table>
    </div>
  </div>
  <?php endif; ?>

<?php else: ?>
  <form method="get" class="inline" style="margin-bottom:16px">
    <input type="hidden" name="view" value="<?= h($view) ?>">
    <input name="q" value="<?= h($q) ?>" placeholder="Code, référence, nom, e-mail…" style="width:min(340px,100%);padding:10px 12px" aria-label="Rechercher">
    <button class="gc-btn gc-btn--sm">Rechercher</button>
  </form>
  <div class="scroll"><table>
    <tr><th>Date</th><th>Réf.</th><th>Code</th><th>Acheteur / pour</th><th>Montant</th><th>Solde</th><th>Statut</th><th>Action</th></tr>
    <?php foreach ($rows as $c): $s = card_state($c); ?>
    <tr>
      <td><?= h(fmt_date($c['created_at'])) ?></td>
      <td class="mono"><?= h($c['reference']) ?><br><small><?= $c['source'] === 'web_virement' ? 'virement' : ($c['source'] === 'web_boutique' ? 'en boutique' : 'vente salon') ?></small></td>
      <td class="mono"><a href="?view=card&id=<?= (int)$c['id'] ?>"><?= h($c['code']) ?></a></td>
      <td><?= h($c['buyer_name']) ?><?= $c['recipient_name'] ? '<br><small>→ ' . h($c['recipient_name']) . '</small>' : '' ?></td>
      <td><?= h(eur((int)$c['amount_cents'])) ?></td>
      <td><b><?= h(eur((int)$c['balance_cents'])) ?></b><?= $c['expires_on'] ? '<br><small>exp. ' . h(fmt_date($c['expires_on'])) . '</small>' : '' ?></td>
      <td><span class="badge <?= h($s) ?>"><?= h(STATE_LABELS[$s]) ?></span></td>
      <td>
        <?php if ($s === 'pending'): ?>
          <form method="post" class="inline" onsubmit="return confirm('Confirmer la réception de <?= h(eur((int)$c['amount_cents'])) ?> (réf. <?= h($c['reference']) ?>) ?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="validate"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="gc-btn gc-btn--sm">✓ Paiement reçu</button></form>
        <?php elseif ($s === 'active'): ?>
          <form method="post" class="inline" onsubmit="return confirm('Débiter ce montant de la carte <?= h($c['code']) ?> ?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="debit"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <input name="amount" inputmode="decimal" placeholder="€" required aria-label="Montant à débiter"><button class="gc-btn gc-btn--sm">Débiter</button></form>
        <?php endif; ?>
        <?php if (in_array($s, ['pending', 'active'], true)): ?>
          <form method="post" style="margin:6px 0 0" onsubmit="return confirm('Annuler cette carte ?')"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="gc-btn gc-btn--ghost gc-btn--sm" style="padding:3px 10px">Annuler</button></form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="8" style="text-align:center;color:var(--clr-muted);padding:32px">Aucune carte.</td></tr><?php endif; ?>
  </table></div>
<?php endif; ?>
</div></body></html>
