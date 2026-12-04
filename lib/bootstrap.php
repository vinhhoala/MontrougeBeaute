<?php
declare(strict_types=1);

$__cfgFile = __DIR__ . '/../config.php';
if (!is_file($__cfgFile)) {
    http_response_code(500);
    exit('Configuration manquante (config.php).');
}
$GLOBALS['CONFIG'] = require $__cfgFile;
date_default_timezone_set('Europe/Paris');

if (!function_exists('str_starts_with')) {
    function str_starts_with(string $h, string $n): bool { return $n === '' || strncmp($h, $n, strlen($n)) === 0; }
}

function cfg(string $key) { return $GLOBALS['CONFIG'][$key] ?? null; }

/** Programme de fidélité visible ? Désactivé par défaut ; 'loyalty_enabled' => true dans config.php pour l'ouvrir. */
function loy_enabled(): bool { return (bool)cfg('loyalty_enabled'); }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . __DIR__ . '/../data/giftcards.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS cards (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,          -- code secret de la carte (affiché une fois payée)
        reference TEXT NOT NULL UNIQUE,     -- référence de virement / de commande
        amount_cents INTEGER NOT NULL,
        balance_cents INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',   -- pending | active | cancelled
        source TEXT NOT NULL,               -- web_virement | web_boutique | boutique
        buyer_name TEXT NOT NULL,
        buyer_email TEXT NOT NULL DEFAULT '',
        recipient_name TEXT NOT NULL DEFAULT '',
        message TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        paid_at TEXT,
        expires_on TEXT,                    -- Y-m-d, dernier jour de validité
        ip TEXT NOT NULL DEFAULT ''
      );
      CREATE TABLE IF NOT EXISTS transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        card_id INTEGER NOT NULL REFERENCES cards(id),
        type TEXT NOT NULL,                 -- create | validate | debit | cancel
        amount_cents INTEGER NOT NULL DEFAULT 0,
        balance_after INTEGER NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
      );
      CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, ts INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS idx_cards_status ON cards(status);
    ");
    return $pdo;
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function now(): string { return date('Y-m-d H:i:s'); }
function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45); }

function eur(int $cents): string {
    $v = $cents / 100;
    return (fmod($v, 1) == 0 ? number_format($v, 0, ',', ' ') : number_format($v, 2, ',', ' ')) . ' €';
}

/** "50", "50,5", "50.50 €" -> centimes, ou null si invalide */
function parse_euros(string $s): ?int {
    $s = str_replace([',', '€', ' '], ['.', '', ''], trim($s));
    if (!preg_match('/^\d{1,5}(\.\d{1,2})?$/', $s)) return null;
    return (int) round(((float)$s) * 100);
}

function fmt_date(?string $d): string {
    return $d ? date('d/m/Y', strtotime($d)) : '—';
}

const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // sans 0/O/1/I/L

function rand_str(int $n): string {
    $s = '';
    for ($i = 0; $i < $n; $i++) $s .= ALPHABET[random_int(0, strlen(ALPHABET) - 1)];
    return $s;
}

function unique(string $table, string $col, callable $gen): string {
    for ($i = 0; $i < 20; $i++) {
        $v = $gen();
        $st = db()->prepare("SELECT 1 FROM $table WHERE $col = ?");
        $st->execute([$v]);
        if (!$st->fetch()) return $v;
    }
    throw new RuntimeException('Impossible de générer un identifiant unique');
}

function gen_code(): string { return unique('cards', 'code', function () { return 'MB-' . rand_str(4) . '-' . rand_str(4) . '-' . rand_str(4); }); }
function gen_reference(): string { return unique('cards', 'reference', function () { return 'CC-' . rand_str(6); }); }

/** Normalise un code saisi : majuscules, tirets */
function norm_code(string $s): string {
    $s = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s));
    if (strlen($s) === 14 && str_starts_with($s, 'MB')) return 'MB-' . substr($s, 2, 4) . '-' . substr($s, 6, 4) . '-' . substr($s, 10, 4);
    return $s;
}

function log_tx(int $cardId, string $type, int $amount, int $balanceAfter, string $note = ''): void {
    db()->prepare('INSERT INTO transactions (card_id,type,amount_cents,balance_after,note,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$cardId, $type, $amount, $balanceAfter, $note, now()]);
}

/** Dernier jour de validité : durée (9 mois par défaut) à compter de la date d'achat. */
function expiry_from(string $purchasedAt): string {
    $ts = strtotime($purchasedAt) ?: time();
    $d = new DateTime(date('Y-m-d', $ts));
    $day = (int)$d->format('j');
    $d->modify('first day of this month')->modify('+' . (int)(cfg('validity_months') ?: 9) . ' months');
    $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, (int)$d->format('t')));  // 31 mai + 9 mois = 28 févr., pas 3 mars
    return $d->format('Y-m-d');
}

/** Statut affichable : pending | active | used | expired | cancelled */
function card_state(array $c): string {
    if ($c['status'] === 'cancelled') return 'cancelled';
    if ($c['status'] === 'pending') return 'pending';
    if ((int)$c['balance_cents'] <= 0) return 'used';
    if ($c['expires_on'] && $c['expires_on'] < date('Y-m-d')) return 'expired';
    return 'active';
}

const STATE_LABELS = [
    'pending' => 'En attente de paiement', 'active' => 'Valide', 'used' => 'Soldée',
    'expired' => 'Expirée', 'cancelled' => 'Annulée',
];

/** Valide le paiement : pending -> active (atomique, idempotent). */
function validate_card(int $id): bool {
    $pdo = db();
    $row = get_card($id);
    if (!$row) return false;
    $st = $pdo->prepare("UPDATE cards SET status='active', paid_at=?, expires_on=? WHERE id=? AND status='pending'");
    $st->execute([now(), expiry_from((string)$row['created_at']), $id]);
    if ($st->rowCount() !== 1) return false;
    $c = get_card($id);
    log_tx($id, 'validate', (int)$c['amount_cents'], (int)$c['balance_cents'], 'Paiement validé');
    return true;
}

/** Débite : refusé si solde insuffisant, carte inactive ou expirée (atomique). */
function debit_card(int $id, int $cents, string $note = ''): string {
    if ($cents <= 0) return 'Montant invalide.';
    $st = db()->prepare("UPDATE cards SET balance_cents = balance_cents - :a
        WHERE id = :id AND status='active' AND balance_cents >= :a
          AND (expires_on IS NULL OR expires_on >= :today)");
    $st->execute([':a' => $cents, ':id' => $id, ':today' => date('Y-m-d')]);
    if ($st->rowCount() !== 1) return 'Débit refusé : carte inactive, expirée ou solde insuffisant.';
    $c = get_card($id);
    log_tx($id, 'debit', -$cents, (int)$c['balance_cents'], $note);
    return '';
}

function get_card(int $id): ?array {
    $st = db()->prepare('SELECT * FROM cards WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function start_secure_session(string $name, string $path, string $samesite): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => $https, 'httponly' => true, 'samesite' => $samesite]);
    } else {
        session_set_cookie_params(0, $path . '; samesite=' . $samesite, '', $https, true);
    }
    session_name($name);
    session_start();
}

function security_headers(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
}

require_once __DIR__ . '/mail.php';
