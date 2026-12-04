<?php
declare(strict_types=1);
require __DIR__ . '/lib/loyalty.php';
require __DIR__ . '/lib/card.php';
security_headers();
if (!loy_enabled()) { http_response_code(404); header('X-Robots-Tag: noindex'); exit('<!DOCTYPE html><meta charset="utf-8"><title>Page introuvable</title><p style="font-family:sans-serif;padding:40px">Page introuvable. <a href="/">Retour au site</a></p>'); }
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

start_secure_session('mb_client', '/', 'Lax');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

$flash = ''; $err = ''; $tab = 'login';
$resetToken = isset($_GET['reset']) ? (string)$_GET['reset'] : '';
$resetCustomer = $resetToken !== '' ? loy_customer_by_token($resetToken) : null;
if (isset($_GET['verify'])) {
    $vc = loy_verify_email((string)$_GET['verify']);
    if ($vc) { notify_loyalty_welcome($vc); $flash = 'Merci ! Votre adresse e-mail est confirmée. Vous pouvez maintenant vous connecter.'; }
    else { $err = 'Ce lien de confirmation n\'est plus valide (il expire après 48 heures). Reconnectez-vous ou réinscrivez-vous pour en recevoir un nouveau.'; }
}
$unverified = '';
$me = !empty($_SESSION['cid']) ? loy_customer((int)$_SESSION['cid']) : null;
if (!$me) unset($_SESSION['cid']);

function post(string $k): string { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : ''; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, post('csrf'))) { http_response_code(403); exit('Session expirée : rechargez la page.'); }
    $action = post('action');

    if ($action === 'login') {
        $tab = 'login';
        if (loy_throttled('cl:', 8, 900)) {
            $err = 'Trop de tentatives. Réessayez dans quelques minutes.';
        } else {
            $c = loy_customer_by_email(post('email'));
            $hash = ($c && $c['password_hash']) ? $c['password_hash'] : '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234';
            $okPw = password_verify((string)($_POST['password'] ?? ''), $hash) && $c && $c['password_hash'];
            if ($okPw && empty($c['email_verified_at'])) {
                $unverified = $c['email'];
                $err = 'Votre adresse e-mail n\'est pas encore confirmée. Cliquez sur le lien reçu par e-mail pour activer votre compte.';
            } elseif ($okPw) {
                session_regenerate_id(true);
                $_SESSION['cid'] = (int)$c['id'];
                $_SESSION['csrf'] = bin2hex(random_bytes(16));
                header('Location: fidelite.php'); exit;
            } else {
                loy_hit('cl:');
                $err = 'E-mail ou mot de passe incorrect.';
            }
        }
    } elseif ($action === 'register') {
        $tab = 'register';
        if (!empty($_POST['website'])) exit; // honeypot
        if (post('consent') !== '1') {
            $err = 'Merci d\'accepter la conservation de vos données pour le programme de fidélité.';
        } elseif (loy_throttled('cr:', 5, 3600)) {
            $err = 'Trop d\'inscriptions depuis cette connexion. Réessayez plus tard ou venez au salon.';
        } elseif (post('email') === '') {
            $err = 'Merci d\'indiquer votre adresse e-mail.';
        } elseif (post('password') !== (string)($_POST['password2'] ?? '')) {
            $err = 'Les deux mots de passe ne correspondent pas.';
        } else {
            list($id, $e) = loy_create_customer(post('name'), post('email'), post('phone'), (string)($_POST['password'] ?? ''), 'web');
            if ($e !== '') { $err = $e; }
            else {
                loy_hit('cr:');
                $nc = loy_customer($id);
                if (!notify_loyalty_verify($nc, loy_verify_token($id))) $sendFailed = true;
                $sentTo = $nc['email'];
            }
        }
    } elseif ($action === 'resend') {
        if (!loy_throttled('cv:', 5, 3600)) {
            loy_hit('cv:');
            $c = loy_customer_by_email(post('email'));
            if ($c && $c['password_hash'] && empty($c['email_verified_at']) && !notify_loyalty_verify($c, loy_verify_token((int)$c['id']))) $sendFailed = true;
        }
        $sentTo = post('email');
    } elseif ($action === 'forgot') {
        $tab = 'forgot';
        if (!loy_throttled('cf:', 5, 3600)) {
            loy_hit('cf:');
            $c = loy_customer_by_email(post('email'));
            if ($c) notify_loyalty_link($c, loy_reset_token((int)$c['id'], 3600), false);
        }
        $flash = 'Si un compte existe pour cette adresse, un e-mail vient d\'être envoyé avec un lien (valable 1 heure).';
    } elseif ($action === 'reset') {
        $c = loy_customer_by_token(post('token'));
        if (!$c) { $err = 'Ce lien n\'est plus valide. Demandez-en un nouveau.'; }
        elseif ((string)($_POST['password'] ?? '') !== (string)($_POST['password2'] ?? '')) { $err = 'Les deux mots de passe ne correspondent pas.'; $resetToken = post('token'); $resetCustomer = $c; }
        elseif (strlen((string)($_POST['password'] ?? '')) < 8) { $err = 'Le mot de passe doit contenir au moins 8 caractères.'; $resetToken = post('token'); $resetCustomer = $c; }
        else {
            loy_set_password((int)$c['id'], (string)$_POST['password']);
            session_regenerate_id(true);
            $_SESSION['cid'] = (int)$c['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header('Location: fidelite.php?welcome=1'); exit;
        }
    } elseif ($me) {
        if ($action === 'logout') {
            session_destroy(); header('Location: fidelite.php'); exit;
        } elseif ($action === 'convert') {
            list($v, $e) = loy_redeem((int)$me['id'], (int)post('tranches'));
            if ($e !== '') $err = $e;
            else {
                $flash = 'Votre bon -' . (int)$v['percent'] . ' % est prêt : ' . $v['code'] . '. Présentez-le au salon avant le règlement.';
                $me = loy_customer((int)$me['id']);
            }
        } elseif ($action === 'delete') {
            $delTab = true;
            if (mb_strtoupper(trim(post('confirm'))) === 'SUPPRIMER') { loy_delete_customer((int)$me['id']); session_destroy(); header('Location: fidelite.php?deleted=1'); exit; }
            $delErr = 'Pour supprimer votre compte, tapez le mot SUPPRIMER dans la case ci-dessous, puis validez.'; $err = '';
        }
    }
}

if (isset($_GET['welcome'])) $flash = 'Bienvenue ! Votre espace fidélité est prêt.';
if (isset($_GET['deleted'])) $flash = 'Votre compte et vos données ont été supprimés.';

$delErr = isset($delErr) ? $delErr : '';
$sendFailed = isset($sendFailed) ? $sendFailed : false;
$sentTo = isset($sentTo) ? $sentTo : '';
$per = loy('points_per_reward'); $pct = loy('reward_percent'); $maxT = loy('reward_max_tranches');
function field(string $name, string $label, string $type = 'text', array $o = []): string {
    $id = isset($o['id']) ? $o['id'] : $name;
    $val = ($type === 'password') ? '' : h(isset($_POST[$name]) ? (string)$_POST[$name] : '');
    return '<div class="gc-field"><label for="' . $id . '">' . h($label) . '</label><input type="' . $type . '" id="' . $id . '" name="' . $name . '" value="' . $val . '"'
        . (isset($o['auto']) ? ' autocomplete="' . $o['auto'] . '"' : '') . (!empty($o['req']) ? ' required' : '') . (isset($o['max']) ? ' maxlength="' . $o['max'] . '"' : '') . '></div>';
}
?><!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title>Espace fidélité – Montrouge Beauté</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,600;0,700;1,400&family=Raleway:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="css/style.css">
  <link rel="stylesheet" href="css/giftcard.css">
</head>
<body class="gc-page"><div class="gc-wrap">
  <div class="gc-nav"><a href="/">Montrouge Beauté</a><a class="back" href="/">← Retour au site</a></div>
  <h1>Espace fidélité</h1>
  <?php if ($flash): ?><div class="gc-ok"><?= h($flash) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="gc-err"><?= h($err) ?></div><?php endif; ?>

<?php if ($me): // ================= Tableau de bord =================
    $vouchers = loy_vouchers((int)$me['id']); $hist = loy_history((int)$me['id']);
    $into = (int)$me['points'] % $per; $maxN = loy_max_tranches($me);
?>
  <p class="gc-lead">Bonjour <?= h($me['name']) ?> ! 1 € dépensé = 1 point. Chaque tranche de <?= $per ?> points = <?= $pct ?> % de réduction.</p>
  <div class="gc-grid">
    <div>
      <?= render_loyalty_card($me) ?>
      <div class="gc-box" style="margin-top:20px">
        <p style="margin:0 0 8px"><strong><?= $into ?></strong> / <?= $per ?> points vers votre prochain palier de <?= $pct ?> %</p>
        <div class="lc-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $per ?>" aria-valuenow="<?= $into ?>"><span style="width:<?= (int)round($into * 100 / $per) ?>%"></span></div>
      </div>
    </div>
    <div>
      <div class="gc-box">
        <h2>Échanger mes points</h2>
        <?php if ($maxN >= 1): ?>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="convert">
            <div class="gc-field"><label for="tranches">Nombre de tranches (<?= $per ?> points = <?= $pct ?> %)</label>
              <select id="tranches" name="tranches">
                <?php for ($i = 1; $i <= $maxN; $i++): ?><option value="<?= $i ?>"><?= $i * $pct ?> % de réduction (<?= $i * $per ?> points)</option><?php endfor; ?>
              </select>
              <small>Un bon est valable <?= loy('voucher_validity_months') ?> mois et s'utilise sur une seule visite, à présenter avant le règlement.</small></div>
            <button class="gc-btn" type="submit">Obtenir mon bon</button>
          </form>
        <?php else: ?>
          <p>Il vous manque <strong><?= $per - (int)$me['points'] ?> points</strong> pour obtenir un bon de <?= $pct ?> %.</p>
        <?php endif; ?>
      </div>

      <?php if ($vouchers): ?>
      <div class="gc-box" style="margin-top:20px">
        <h2>Mes bons de réduction</h2>
        <?php foreach ($vouchers as $v): $s = voucher_state($v); ?>
          <div class="lc-voucher<?= $s !== 'unused' ? ' lc-voucher--off' : '' ?>">
            <div><strong>-<?= (int)$v['percent'] ?> %</strong> <span class="mono" style="font-family:ui-monospace,Menlo,monospace"><?= h($v['code']) ?></span></div>
            <div style="font-size:.85rem;color:var(--clr-muted)"><?= h(VOUCHER_LABELS[$s]) ?><?= $s === 'unused' ? ' jusqu\'au ' . h(fmt_date($v['expires_on'])) : '' ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="gc-box" style="margin-top:28px">
    <h2>Historique</h2>
    <?php if (!$hist): ?><p style="color:var(--clr-muted)">Aucun mouvement pour le moment. Vos points apparaîtront après votre prochaine visite.</p><?php else: ?>
    <div style="overflow-x:auto"><table class="lc-table"><tr><th>Date</th><th>Opération</th><th>Points</th><th>Solde</th></tr>
      <?php foreach ($hist as $t): ?><tr><td><?= h(date('d/m/Y', strtotime($t['created_at']))) ?></td><td><?= h(loy_tx_label($t)) ?></td>
        <td><?= ((int)$t['points'] > 0 ? '+' : '') . (int)$t['points'] ?></td><td><?= (int)$t['balance_after'] ?></td></tr><?php endforeach; ?>
    </table></div><?php endif; ?>
  </div>

  <div class="gc-box" style="margin-top:28px">
    <h2>Mon compte</h2>
    <p style="margin-top:0">Identifiant : <?= h((string)$me['email']) ?: 'compte créé au salon' ?><?= $me['phone'] !== '' ? ' · ' . h($me['phone']) : '' ?></p>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="gc-btn gc-btn--ghost gc-btn--sm" name="action" value="logout">Se déconnecter</button></form>
    <details id="del" style="margin-top:16px" <?= $delErr !== '' ? 'open' : '' ?>><summary style="cursor:pointer;color:var(--clr-muted)">Supprimer mon compte et mes données</summary>
      <form method="post" class="gc-field" style="margin-top:12px">
        <?php if ($delErr !== ''): ?><div class="gc-err"><?= h($delErr) ?></div><?php endif; ?>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="delete">
        <label for="confirm">Cette action est définitive : vos points, bons et données seront effacés. Tapez <strong>SUPPRIMER</strong> pour confirmer.</label>
        <input type="text" id="confirm" name="confirm" autocomplete="off" style="max-width:260px">
        <p><button class="gc-btn gc-btn--danger gc-btn--sm">Supprimer définitivement</button></p>
      </form></details>
  </div>

<?php elseif ($resetCustomer): // ================= Choix du mot de passe ================= ?>
  <p class="gc-lead">Bonjour <?= h($resetCustomer['name']) ?>, choisissez votre mot de passe.</p>
  <form method="post" class="gc-box" style="max-width:460px">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="reset"><input type="hidden" name="token" value="<?= h($resetToken) ?>">
    <?= field('password', 'Nouveau mot de passe (8 caractères min.)', 'password', ['auto' => 'new-password', 'req' => 1]) ?>
    <?= field('password2', 'Confirmer le mot de passe', 'password', ['auto' => 'new-password', 'req' => 1]) ?>
    <button class="gc-btn">Enregistrer</button>
  </form>

<?php else: // ================= Visiteur : connexion / inscription ================= ?>
<?php if ($sentTo !== ''): ?>
  <div class="gc-box" style="max-width:560px">
    <?php if ($sendFailed): ?>
    <h2>L'e-mail n'a pas pu être envoyé</h2>
    <div class="gc-err">Un problème technique nous empêche d'envoyer l'e-mail de confirmation pour le moment. Réessayez dans quelques minutes, ou passez au salon : nous activerons votre compte.</div>
    <?php else: ?>
    <h2>Vérifiez votre boîte e-mail</h2>
    <p>Si l'adresse <strong><?= h($sentTo) ?></strong> est valide, un e-mail de confirmation vient d'être envoyé. <strong>Cliquez sur le lien qu'il contient pour activer votre compte</strong> (valable 48 heures). Pensez à regarder dans vos spams.</p>
    <p style="font-size:.85rem;color:var(--clr-muted)">Sans confirmation, le compte ne pourra pas être utilisé.</p>
    <?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="resend"><input type="hidden" name="email" value="<?= h($sentTo) ?>">
      <button class="gc-btn gc-btn--ghost gc-btn--sm">Renvoyer l'e-mail</button></form>
  </div>
<?php else: ?>
  <p class="gc-lead">Gagnez 1 point par euro dépensé au salon. Chaque tranche de <?= $per ?> points s'échange contre <?= $pct ?> % de réduction. Les points sont ajoutés par le salon après chaque visite.</p>
  <div class="gc-grid">
    <div class="gc-box">
      <h2>Se connecter</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="login">
        <?= field('email', 'E-mail', 'email', ['auto' => 'username', 'req' => 1]) ?>
        <?= field('password', 'Mot de passe', 'password', ['auto' => 'current-password', 'req' => 1]) ?>
        <button class="gc-btn">Connexion</button>
      </form>
      <details style="margin-top:18px" <?= $tab === 'forgot' ? 'open' : '' ?>><summary style="cursor:pointer;color:var(--clr-primary-dark)">Mot de passe oublié ?</summary>
        <form method="post" style="margin-top:12px">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="forgot">
          <div class="gc-field"><label for="femail">Votre e-mail</label><input type="email" id="femail" name="email" required></div>
          <button class="gc-btn gc-btn--ghost gc-btn--sm">Recevoir un lien</button>
        </form></details>
      <?php if ($unverified !== ''): ?>
      <form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="resend"><input type="hidden" name="email" value="<?= h($unverified) ?>">
        <button class="gc-btn gc-btn--ghost gc-btn--sm">Renvoyer l'e-mail de confirmation</button></form>
      <?php endif; ?>
      <p style="font-size:.85rem;color:var(--clr-muted);margin-top:18px">Compte créé directement au salon ? Utilisez « Mot de passe oublié » avec votre e-mail pour activer votre accès.</p>
    </div>
    <div class="gc-box" id="inscription">
      <h2>Créer mon compte</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="register">
        <?= field('name', 'Prénom et nom', 'text', ['id' => 'r_name', 'auto' => 'name', 'req' => 1, 'max' => 80]) ?>
        <?= field('email', 'E-mail', 'email', ['id' => 'r_email', 'auto' => 'email', 'req' => 1]) ?>
        <?= field('phone', 'Téléphone (facultatif)', 'text', ['id' => 'r_phone', 'auto' => 'tel', 'max' => 30]) ?>
        <?= field('password', 'Mot de passe (8 caractères min.)', 'password', ['id' => 'r_password', 'auto' => 'new-password', 'req' => 1]) ?>
        <?= field('password2', 'Confirmer le mot de passe', 'password', ['id' => 'r_password2', 'auto' => 'new-password', 'req' => 1]) ?>
        <input type="text" name="website" class="gc-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
        <label class="gc-radio"><input type="checkbox" name="consent" value="1"> J'accepte que Montrouge Beauté conserve mon nom, mon e-mail et mon historique de points pour gérer mon compte fidélité. Je peux supprimer mon compte à tout moment. <a href="confidentialite.php" target="_blank" rel="noopener">Politique de confidentialité</a></label>
        <button class="gc-btn">Créer mon compte</button>
      </form>
    </div>
  </div>
<?php endif; ?>
<?php endif; ?>
</div></body></html>
