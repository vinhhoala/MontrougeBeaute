<?php
declare(strict_types=1);
/**
 * Programme de fidélité : 1 € dépensé = 1 point ; chaque tranche de 100 points = 10 % de réduction.
 * Les réglages (config.php, facultatifs) : points_per_euro, points_per_reward, reward_percent,
 * reward_max_tranches, voucher_validity_months.
 */
require_once __DIR__ . '/bootstrap.php';

function loy(string $key): int {
    $defaults = ['points_per_euro' => 1, 'points_per_reward' => 100, 'reward_percent' => 10,
                 'reward_max_tranches' => 5, 'voucher_validity_months' => 3];
    $v = cfg($key);
    return (int)($v !== null ? $v : $defaults[$key]);
}

function loy_db(): PDO {
    static $ready = false;
    $pdo = db();
    if (!$ready) {
        $pdo->exec("
          CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_no TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            email TEXT UNIQUE,                 -- minuscules, NULL si inconnu
            phone TEXT NOT NULL DEFAULT '',
            password_hash TEXT,                -- NULL = pas encore d'accès en ligne
            points INTEGER NOT NULL DEFAULT 0,
            lifetime_points INTEGER NOT NULL DEFAULT 0,
            source TEXT NOT NULL DEFAULT 'web', -- web | admin
            reset_hash TEXT,
            reset_expires INTEGER,
            email_verified_at TEXT,            -- NULL = e-mail pas encore confirmé
            verify_hash TEXT,
            verify_expires INTEGER,
            created_at TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS loyalty_tx (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id),
            type TEXT NOT NULL,                -- earn | adjust | redeem | refund
            points INTEGER NOT NULL,
            amount_cents INTEGER NOT NULL DEFAULT 0,
            balance_after INTEGER NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS vouchers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id),
            code TEXT NOT NULL UNIQUE,
            percent INTEGER NOT NULL,
            points_spent INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'unused', -- unused | used | cancelled
            created_at TEXT NOT NULL,
            expires_on TEXT NOT NULL,
            used_at TEXT
          );
          CREATE INDEX IF NOT EXISTS idx_vouchers_customer ON vouchers(customer_id);
          CREATE INDEX IF NOT EXISTS idx_loytx_customer ON loyalty_tx(customer_id);
        ");
        // Migration : comptes créés avant la confirmation d'e-mail
        $cols = array_column($pdo->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
        if (!in_array('email_verified_at', $cols, true)) {
            $pdo->exec('ALTER TABLE customers ADD COLUMN email_verified_at TEXT');
            $pdo->exec('ALTER TABLE customers ADD COLUMN verify_hash TEXT');
            $pdo->exec('ALTER TABLE customers ADD COLUMN verify_expires INTEGER');
            $pdo->exec('UPDATE customers SET email_verified_at = created_at WHERE password_hash IS NOT NULL');
        }
        $ready = true;
    }
    return $pdo;
}

function loy_customer(int $id): ?array {
    $st = loy_db()->prepare('SELECT * FROM customers WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function loy_customer_by_email(string $email): ?array {
    $st = loy_db()->prepare('SELECT * FROM customers WHERE email = ?');
    $st->execute([strtolower(trim($email))]);
    $r = $st->fetch();
    return $r ?: null;
}

/** Crée un client. Renvoie [id, erreur]. $password null = pas d'accès en ligne (créé par l'admin). */
function loy_create_customer(string $name, string $email, string $phone, ?string $password, string $source): array {
    $name = trim($name);
    $email = strtolower(trim($email));
    $phone = trim($phone);
    if ($name === '' || mb_strlen($name) > 80) return [0, 'Merci d\'indiquer un nom (80 caractères max).'];
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return [0, 'Adresse e-mail invalide.'];
    if (mb_strlen($phone) > 30) return [0, 'Numéro de téléphone trop long.'];
    if ($password !== null && strlen($password) < 8) return [0, 'Le mot de passe doit contenir au moins 8 caractères.'];
    if ($email !== '' && $source === 'web') loy_purge_unverified();
    if ($email !== '' && loy_customer_by_email($email)) return [0, 'Un compte existe déjà avec cet e-mail (s\'il vient d\'être créé, confirmez-le via le lien reçu par e-mail).'];
    $no = unique('customers', 'member_no', function () { return 'FID-' . rand_str(6); });
    loy_db()->prepare('INSERT INTO customers (member_no,name,email,phone,password_hash,source,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$no, $name, $email === '' ? null : $email, $phone, $password === null ? null : password_hash($password, PASSWORD_DEFAULT), $source, now()]);
    return [(int)loy_db()->lastInsertId(), ''];
}

function loy_log(int $cid, string $type, int $points, int $amountCents, string $note): void {
    $c = loy_customer($cid);
    loy_db()->prepare('INSERT INTO loyalty_tx (customer_id,type,points,amount_cents,balance_after,note,created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$cid, $type, $points, $amountCents, (int)$c['points'], $note, now()]);
}

/** Ajoute (ou retire si négatif) des points, atomiquement ; le solde ne peut pas devenir négatif. */
function loy_add_points(int $cid, int $points, string $type, int $amountCents = 0, string $note = ''): bool {
    if ($points === 0) return false;
    $pdo = loy_db();
    $st = $pdo->prepare('UPDATE customers SET points = points + :p, lifetime_points = lifetime_points + :l WHERE id = :id AND points + :p >= 0');
    $st->execute([':p' => $points, ':l' => max(0, $points), ':id' => $cid]);
    if ($st->rowCount() !== 1) return false;
    loy_log($cid, $type, $points, $amountCents, $note);
    return true;
}

/** Dépense en centimes -> points (arrondi à l'euro inférieur). */
function loy_points_for(int $cents): int {
    return intdiv($cents, 100) * loy('points_per_euro');
}

function loy_max_tranches(array $c): int {
    return max(0, min(loy('reward_max_tranches'), intdiv((int)$c['points'], loy('points_per_reward'))));
}

/** Échange $n tranches contre un bon de réduction. Renvoie [voucher|null, erreur]. */
function loy_redeem(int $cid, int $n): array {
    $per = loy('points_per_reward');
    if ($n < 1 || $n > loy('reward_max_tranches')) return [null, 'Nombre de tranches invalide.'];
    $cost = $n * $per;
    $pdo = loy_db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('UPDATE customers SET points = points - :c WHERE id = :id AND points >= :c');
        $st->execute([':c' => $cost, ':id' => $cid]);
        if ($st->rowCount() !== 1) { $pdo->rollBack(); return [null, 'Points insuffisants.']; }
        $code = unique('vouchers', 'code', function () { return 'RF-' . rand_str(8); });
        $pct = $n * loy('reward_percent');
        $exp = date('Y-m-d', strtotime('+' . loy('voucher_validity_months') . ' months'));
        $pdo->prepare('INSERT INTO vouchers (customer_id,code,percent,points_spent,created_at,expires_on) VALUES (?,?,?,?,?,?)')
            ->execute([$cid, $code, $pct, $cost, now(), $exp]);
        $vid = (int)$pdo->lastInsertId();
        loy_log($cid, 'redeem', -$cost, 0, "Bon -$pct% ($code)");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return [null, 'Erreur technique, réessayez.'];
    }
    $v = $pdo->prepare('SELECT * FROM vouchers WHERE id = ?'); $v->execute([$vid]);
    return [$v->fetch(), ''];
}

function voucher_state(array $v): string {
    if ($v['status'] !== 'unused') return $v['status'];
    return $v['expires_on'] < date('Y-m-d') ? 'expired' : 'unused';
}

const VOUCHER_LABELS = ['unused' => 'Valable', 'used' => 'Utilisé', 'expired' => 'Expiré', 'cancelled' => 'Annulé'];

function loy_use_voucher(int $vid): bool {
    $st = loy_db()->prepare("UPDATE vouchers SET status='used', used_at=? WHERE id=? AND status='unused' AND expires_on >= ?");
    $st->execute([now(), $vid, date('Y-m-d')]);
    return $st->rowCount() === 1;
}

/** Annule un bon non utilisé et rend les points. */
function loy_cancel_voucher(int $vid): bool {
    $pdo = loy_db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM vouchers WHERE id = ?'); $q->execute([$vid]); $v = $q->fetch();
        $st = $pdo->prepare("UPDATE vouchers SET status='cancelled' WHERE id=? AND status='unused'");
        $st->execute([$vid]);
        if (!$v || $st->rowCount() !== 1) { $pdo->rollBack(); return false; }
        $pdo->prepare('UPDATE customers SET points = points + ? WHERE id = ?')->execute([(int)$v['points_spent'], (int)$v['customer_id']]);
        loy_log((int)$v['customer_id'], 'refund', (int)$v['points_spent'], 0, 'Bon ' . $v['code'] . ' annulé');
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return false;
    }
}

/** Jeton de (ré)initialisation du mot de passe. Renvoie le jeton en clair (seul son hash est stocké). */
function loy_reset_token(int $cid, int $ttlSeconds): string {
    $t = bin2hex(random_bytes(24));
    loy_db()->prepare('UPDATE customers SET reset_hash = ?, reset_expires = ? WHERE id = ?')
        ->execute([hash('sha256', $t), time() + $ttlSeconds, $cid]);
    return $t;
}

/** Jeton de confirmation d'e-mail (48 h). */
function loy_verify_token(int $cid): string {
    $t = bin2hex(random_bytes(24));
    loy_db()->prepare('UPDATE customers SET verify_hash = ?, verify_expires = ? WHERE id = ?')
        ->execute([hash('sha256', $t), time() + 48 * 3600, $cid]);
    return $t;
}

/** Confirme l'e-mail si le jeton est valide. Renvoie le client ou null. */
function loy_verify_email(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $st = loy_db()->prepare('SELECT * FROM customers WHERE verify_hash = ? AND verify_expires >= ?');
    $st->execute([hash('sha256', $token), time()]);
    $c = $st->fetch();
    if (!$c) return null;
    loy_db()->prepare('UPDATE customers SET email_verified_at = ?, verify_hash = NULL, verify_expires = NULL WHERE id = ?')
        ->execute([now(), $c['id']]);
    return loy_customer((int)$c['id']);
}

/** Supprime les inscriptions web jamais confirmées après 48 h (sans points, sans activité) pour libérer l'e-mail. */
function loy_purge_unverified(): void {
    loy_db()->prepare("DELETE FROM customers WHERE source = 'web' AND email_verified_at IS NULL AND lifetime_points = 0
        AND (verify_expires IS NULL OR verify_expires < ?) AND NOT EXISTS (SELECT 1 FROM vouchers v WHERE v.customer_id = customers.id)
        AND NOT EXISTS (SELECT 1 FROM loyalty_tx t WHERE t.customer_id = customers.id)")->execute([time()]);
}

function loy_customer_by_token(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $st = loy_db()->prepare('SELECT * FROM customers WHERE reset_hash = ? AND reset_expires >= ?');
    $st->execute([hash('sha256', $token), time()]);
    $r = $st->fetch();
    return $r ?: null;
}

function loy_set_password(int $cid, string $password): void {
    loy_db()->prepare('UPDATE customers SET password_hash = ?, reset_hash = NULL, reset_expires = NULL, email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), now(), $cid]);
}

function loy_delete_customer(int $cid): void {
    $pdo = loy_db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM vouchers WHERE customer_id = ?')->execute([$cid]);
    $pdo->prepare('DELETE FROM loyalty_tx WHERE customer_id = ?')->execute([$cid]);
    $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$cid]);
    $pdo->commit();
}

function loy_history(int $cid, int $limit = 50): array {
    $st = loy_db()->prepare('SELECT * FROM loyalty_tx WHERE customer_id = ? ORDER BY id DESC LIMIT ' . (int)$limit);
    $st->execute([$cid]);
    return $st->fetchAll();
}

function loy_vouchers(int $cid): array {
    $st = loy_db()->prepare('SELECT * FROM vouchers WHERE customer_id = ? ORDER BY id DESC');
    $st->execute([$cid]);
    return $st->fetchAll();
}

function loy_tx_label(array $t): string {
    $labels = ['earn' => 'Points gagnés', 'adjust' => 'Ajustement', 'redeem' => 'Échange contre un bon', 'refund' => 'Points restitués'];
    return ($labels[$t['type']] ?? $t['type']) . ($t['note'] !== '' ? ' — ' . $t['note'] : '');
}

/** Contrôle l'état des 3 compteurs d'anti brute-force (réutilise login_attempts). */
function loy_throttled(string $bucket, int $max, int $windowSeconds): bool {
    $pdo = db();
    $pdo->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - 3600]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ts > ?');
    $st->execute([$bucket . client_ip(), time() - $windowSeconds]);
    return (int)$st->fetchColumn() >= $max;
}
function loy_hit(string $bucket): void {
    db()->prepare('INSERT INTO login_attempts (ip,ts) VALUES (?,?)')->execute([$bucket . client_ip(), time()]);
}

/* ------------------------------ E-mails ------------------------------ */

function loy_url(string $path): string { return rtrim((string)cfg('site_url'), '/') . '/' . ltrim($path, '/'); }

function notify_loyalty_welcome(array $c): bool {
    if (empty($c['email'])) return false;
    $url = loy_url('fidelite.php');
    $per = loy('points_per_reward'); $pct = loy('reward_percent');
    $text = "Bonjour {$c['name']},\n\nBienvenue dans le programme de fidélité de Montrouge Beauté !\n\nVotre numéro de membre : {$c['member_no']}\n\n"
          . "1 € dépensé = 1 point. Chaque tranche de $per points s'échange contre $pct % de réduction.\n\nVotre espace : $url\n\nMontrouge Beauté";
    $html = mail_shell('Bienvenue dans votre espace fidélité',
        '<p>Bonjour ' . h($c['name']) . ',</p>'
      . '<p>Merci de nous rejoindre ! Votre numéro de membre : <strong style="font-family:Menlo,Consolas,monospace;">' . h($c['member_no']) . '</strong></p>'
      . '<p><strong>1 € dépensé = 1 point.</strong> Chaque tranche de ' . $per . ' points s\'échange contre <strong>' . $pct . ' % de réduction</strong> sur votre prochaine prestation.</p>'
      . btn($url, 'Accéder à mon espace') . '<p>À très bientôt,<br>Montrouge Beauté</p>');
    return send_mail($c['email'], 'Bienvenue dans le programme de fidélité Montrouge Beauté', $text, $html);
}

function notify_loyalty_verify(array $c, string $token): bool {
    if (empty($c['email'])) return false;
    $url = loy_url('fidelite.php?verify=' . $token);
    $text = "Bonjour {$c['name']},\n\nMerci de votre inscription au programme de fidélité de Montrouge Beauté. Pour activer votre compte, confirmez votre adresse e-mail (lien valable 48 heures) :\n$url\n\nSi vous n'êtes pas à l'origine de cette inscription, ignorez ce message : aucun compte ne sera activé.\n\nMontrouge Beauté";
    $html = mail_shell('Confirmez votre adresse e-mail', '<p>Bonjour ' . h($c['name']) . ',</p><p>Merci de votre inscription au programme de fidélité ! Pour activer votre compte, confirmez votre adresse e-mail (lien valable 48 heures) :</p>'
        . btn($url, 'Confirmer mon e-mail') . '<p style="color:#8a837c;font-size:13px;">Si vous n\'êtes pas à l\'origine de cette inscription, ignorez ce message : aucun compte ne sera activé.</p>');
    return send_mail($c['email'], 'Confirmez votre adresse e-mail — Montrouge Beauté', $text, $html);
}

function notify_loyalty_link(array $c, string $token, bool $invite): bool {
    if (empty($c['email'])) return false;
    $url = loy_url('fidelite.php?reset=' . $token);
    $title = $invite ? 'Activez votre espace fidélité' : 'Réinitialisation de votre mot de passe';
    $intro = $invite
        ? "Un compte fidélité a été créé pour vous au salon (membre {$c['member_no']}). Choisissez votre mot de passe pour y accéder :"
        : "Vous avez demandé à réinitialiser votre mot de passe. Ce lien est valable 1 heure :";
    $text = "Bonjour {$c['name']},\n\n$intro\n$url\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n\nMontrouge Beauté";
    $html = mail_shell($title, '<p>Bonjour ' . h($c['name']) . ',</p><p>' . h($intro) . '</p>' . btn($url, $invite ? 'Choisir mon mot de passe' : 'Choisir un nouveau mot de passe')
        . '<p style="color:#8a837c;font-size:13px;">Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.</p>');
    return send_mail($c['email'], $title . ' — Montrouge Beauté', $text, $html);
}

function notify_loyalty_points(array $c, int $points, int $amountCents): bool {
    if (empty($c['email']) || $points <= 0) return false;
    $url = loy_url('fidelite.php');
    $per = loy('points_per_reward');
    $text = "Bonjour {$c['name']},\n\nMerci pour votre visite ! Vous avez gagné $points point" . ($points > 1 ? 's' : '') . " (" . eur($amountCents) . " dépensés).\nVotre solde : {$c['points']} points.\n\nVotre espace : $url\n\nMontrouge Beauté";
    $html = mail_shell('Vous avez gagné ' . $points . ' point' . ($points > 1 ? 's' : ''),
        '<p>Bonjour ' . h($c['name']) . ',</p><p>Merci pour votre visite ! Pour ' . h(eur($amountCents)) . ' dépensés, vous avez gagné <strong>' . $points . ' point' . ($points > 1 ? 's' : '') . '</strong>.</p>'
      . '<p style="font-size:20px;margin:16px 0;">Votre solde : <strong style="color:#9a6e48;">' . (int)$c['points'] . ' points</strong></p>'
      . '<p>Chaque tranche de ' . $per . ' points s\'échange contre ' . loy('reward_percent') . ' % de réduction.</p>' . btn($url, 'Voir mon espace'));
    return send_mail($c['email'], "Vous avez gagné $points point" . ($points > 1 ? 's' : '') . ' chez Montrouge Beauté', $text, $html);
}

/** Carte de fidélité (même design que la carte cadeau). */
function render_loyalty_card(array $c): string {
    ob_start(); ?>
<div class="gc">
  <div class="gc__deco gc__deco--1"></div><div class="gc__deco gc__deco--2"></div>
  <div class="gc__top"><div class="gc__brand">Montrouge Beauté</div><div class="gc__kind">Fidélité</div></div>
  <div class="gc__amount"><?= (int)$c['points'] ?> <span style="font-size:.4em;letter-spacing:.1em;text-transform:uppercase;">pts</span></div>
  <div class="gc__msg"><div class="gc__to"><?= h($c['name']) ?></div></div>
  <div class="gc__bottom">
    <div><div class="gc__label">N° de membre</div><div class="gc__code"><?= h($c['member_no']) ?></div></div>
    <div class="gc__valid"><div class="gc__label">Membre depuis</div><div><?= h(fmt_date($c['created_at'])) ?></div></div>
  </div>
</div>
<?php return ob_get_clean();
}
