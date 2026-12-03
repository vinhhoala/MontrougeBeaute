<?php
declare(strict_types=1);
/**
 * Envoi d'e-mails : SMTP (Gmail, port 465 SSL) si smtp_pass est renseigné dans config.php,
 * sinon repli sur mail() de PHP. Les échecs sont journalisés dans data/mail.log.
 */

function mail_log(string $msg): void {
    @file_put_contents(__DIR__ . '/../data/mail.log', '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function mime_message(string $to, string $subject, string $text, ?string $html): array {
    $from = (string)cfg('mail_from');
    $enc = function (string $s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; };
    $h = [
        'From: ' . $enc('Montrouge Beauté') . " <$from>",
        'Reply-To: ' . (string)(cfg('shop_email') ?: $from),
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (parse_url((string)cfg('site_url'), PHP_URL_HOST) ?: 'montrouge-beaute.com') . '>',
        'MIME-Version: 1.0',
    ];
    $b64 = function (string $s) { return chunk_split(base64_encode($s), 76, "\r\n"); };
    if ($html === null) {
        $h[] = 'Content-Type: text/plain; charset=UTF-8';
        $h[] = 'Content-Transfer-Encoding: base64';
        $body = $b64($text);
    } else {
        $bd = 'mb_' . bin2hex(random_bytes(8));
        $h[] = "Content-Type: multipart/alternative; boundary=\"$bd\"";
        $body = "--$bd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text)
              . "--$bd\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($html)
              . "--$bd--\r\n";
    }
    return [$h, $body, $enc($subject)];
}

function smtp_read($fp): array {
    $code = 0; $all = '';
    while (($line = fgets($fp, 515)) !== false) {
        $all .= $line;
        $code = (int)substr($line, 0, 3);
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return [$code, trim($all)];
}

function smtp_cmd($fp, string $cmd, array $ok): void {
    fwrite($fp, $cmd . "\r\n");
    [$code, $resp] = smtp_read($fp);
    if (!in_array($code, $ok, true)) throw new RuntimeException("SMTP $code après " . (str_starts_with($cmd, 'AUTH') || strlen($cmd) > 60 ? '[masqué]' : $cmd) . " : $resp");
}

function smtp_send(string $to, string $subject, array $headers, string $body): void {
    $host = (string)(cfg('smtp_host') ?: 'smtp.gmail.com');
    $port = (int)(cfg('smtp_port') ?: 465);
    $fp = @stream_socket_client("ssl://$host:$port", $errno, $errstr, 15);
    if (!$fp) throw new RuntimeException("Connexion SMTP impossible : $errstr");
    stream_set_timeout($fp, 20);
    try {
        [$code] = smtp_read($fp);
        if ($code !== 220) throw new RuntimeException("SMTP bannière $code");
        smtp_cmd($fp, 'EHLO montrouge-beaute.com', [250]);
        smtp_cmd($fp, 'AUTH LOGIN', [334]);
        smtp_cmd($fp, base64_encode((string)cfg('smtp_user')), [334]);
        smtp_cmd($fp, base64_encode((string)cfg('smtp_pass')), [235]);
        smtp_cmd($fp, 'MAIL FROM:<' . cfg('smtp_user') . '>', [250]);
        smtp_cmd($fp, "RCPT TO:<$to>", [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);
        $data = implode("\r\n", array_merge($headers, ["To: <$to>", "Subject: $subject"])) . "\r\n\r\n" . $body;
        $data = preg_replace('/^\./m', '..', $data);   // dot-stuffing
        fwrite($fp, rtrim($data, "\r\n") . "\r\n.\r\n");
        [$code, $resp] = smtp_read($fp);
        if ($code !== 250) throw new RuntimeException("SMTP DATA $code : $resp");
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

/** Envoie un e-mail ; renvoie true si accepté par le serveur d'envoi. */
/** Mémorise l'état de la messagerie (fichier data/mail.fail présent = dernier envoi en échec). */
function mail_state(bool $ok, string $why = ''): void {
    $f = __DIR__ . '/../data/mail.fail';
    if ($ok) { if (is_file($f)) @unlink($f); }
    else @file_put_contents($f, date('d/m/Y H:i') . ' — ' . $why, LOCK_EX);
}

/** Texte de l'alerte si le dernier envoi a échoué, sinon null (affiché dans l'admin). */
function mail_failing(): ?string {
    $f = __DIR__ . '/../data/mail.fail';
    return is_file($f) ? (string)@file_get_contents($f) : null;
}

function send_mail(string $to, string $subject, string $text, ?string $html = null): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    [$headers, $body, $encSubject] = mime_message($to, $subject, $text, $html);
    try {
        if (cfg('smtp_pass')) {
            smtp_send($to, $encSubject, $headers, $body);
            mail_state(true);
            return true;
        }
        $ok = @mail($to, $encSubject, $body, implode("\r\n", $headers));
        if (!$ok) { mail_log("mail() a échoué vers $to ($subject)"); mail_state(false, 'mail() a échoué'); }
        else mail_state(true);
        return $ok;
    } catch (Throwable $e) {
        mail_log("Échec envoi vers $to ($subject) : " . $e->getMessage());
        mail_state(false, $e->getMessage());
        return false;
    }
}

/* ------------------------------------------------------------------ */
/*  Modèles d'e-mails                                                  */
/* ------------------------------------------------------------------ */

function mail_shell(string $title, string $inner): string {
    return '<!DOCTYPE html><html lang="fr"><body style="margin:0;padding:0;background:#faf8f5;">'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#faf8f5"><tr><td align="center" style="padding:24px 12px;">'
      . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;font-family:Raleway,Helvetica,Arial,sans-serif;color:#3d3935;">'
      . '<tr><td style="padding:0 0 18px;font-family:Georgia,\'Playfair Display\',serif;font-size:24px;color:#1c1a18;">Montrouge Beauté</td></tr>'
      . '<tr><td style="background:#ffffff;border:1px solid #e0d8cf;border-radius:12px;padding:28px;font-size:15px;line-height:1.55;">'
      . '<h1 style="margin:0 0 14px;font-family:Georgia,\'Playfair Display\',serif;font-size:22px;color:#1c1a18;font-weight:normal;">' . h($title) . '</h1>'
      . $inner . '</td></tr>'
      . '<tr><td style="padding:16px 4px;font-size:12px;color:#8a837c;">Montrouge Beauté · ' . h((string)cfg('shop_address')) . '<br>Cet e-mail vous est adressé suite à une commande de carte cadeau sur ' . h((string)cfg('site_url')) . '.</td></tr>'
      . '</table></td></tr></table></body></html>';
}

/** Carte cadeau compatible clients mail (tables + styles inline, pas de dégradé obligatoire). */
function mail_card_html(array $c): string {
    $to   = $c['recipient_name'] !== '' ? '<div style="font-weight:bold;">Pour ' . h($c['recipient_name']) . '</div>' : '';
    $msg  = $c['message'] !== '' ? '<div style="font-style:italic;font-family:Georgia,serif;margin:4px 0;">« ' . nl2br(h($c['message'])) . ' »</div>' : '';
    $from = $c['buyer_name'] !== '' ? '<div style="color:#ecddd0;font-size:12px;">De la part de ' . h($c['buyer_name']) . '</div>' : '';
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#1c1a18" style="background:#1c1a18;background-image:linear-gradient(135deg,#2a2420,#1c1a18 45%,#3b2e25);border-radius:16px;color:#ffffff;margin:18px 0;">'
      . '<tr><td style="padding:22px 24px 6px;">'
      .   '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
      .   '<td style="font-family:Georgia,serif;font-size:20px;color:#ffffff;">Montrouge Beauté</td>'
      .   '<td align="right" style="font-size:11px;letter-spacing:3px;text-transform:uppercase;color:#ecddd0;">Carte cadeau</td></tr></table>'
      . '</td></tr>'
      . '<tr><td style="padding:14px 24px;font-family:Georgia,serif;font-size:48px;line-height:1;color:#e9c9a8;">' . h(eur((int)$c['amount_cents'])) . '</td></tr>'
      . '<tr><td style="padding:0 24px 14px;font-size:14px;color:#efe6dc;">' . $to . $msg . $from . '</td></tr>'
      . '<tr><td style="padding:0 24px 22px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #6b5a4c;"><tr>'
      .   '<td style="padding-top:12px;"><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#ecddd0;">Code</div>'
      .   '<div style="font-family:Menlo,Consolas,monospace;font-size:18px;letter-spacing:1px;color:#ffffff;">' . h($c['code']) . '</div></td>'
      .   '<td align="right" style="padding-top:12px;color:#ffffff;font-size:14px;"><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#ecddd0;">Valable jusqu\'au</div>' . h(fmt_date($c['expires_on'])) . '</td>'
      . '</tr></table></td></tr></table>';
}

function btn(string $url, string $label): string {
    return '<p style="margin:22px 0;"><a href="' . h($url) . '" style="background:#b8855a;color:#ffffff;text-decoration:none;padding:12px 26px;border-radius:999px;font-weight:bold;display:inline-block;">' . h($label) . '</a></p>';
}

/** E-mail 1 : commande enregistrée, en attente de paiement. */
function notify_order_received(array $c): bool {
    $virement = $c['source'] === 'web_virement';
    $amount = eur((int)$c['amount_cents']);
    $ref = $c['reference'];

    if ($virement) {
        $how_txt = "Merci d'effectuer un virement de $amount :\n  Bénéficiaire : " . cfg('account_name') . "\n  IBAN : " . cfg('iban') . "\n  BIC : " . cfg('bic') . "\n  Libellé / référence (obligatoire) : $ref";
        $how_html = '<p>Merci d\'effectuer un virement de <strong>' . h($amount) . '</strong> avec <strong>cette référence dans le libellé</strong> :</p>'
          . '<table role="presentation" cellpadding="6" cellspacing="0" style="background:#faf8f5;border:1px solid #e0d8cf;border-radius:8px;width:100%;font-size:14px;">'
          . '<tr><td style="color:#8a837c;width:110px;">Bénéficiaire</td><td>' . h((string)cfg('account_name')) . '</td></tr>'
          . '<tr><td style="color:#8a837c;">IBAN</td><td style="font-family:Menlo,Consolas,monospace;">' . h((string)cfg('iban')) . '</td></tr>'
          . '<tr><td style="color:#8a837c;">BIC</td><td style="font-family:Menlo,Consolas,monospace;">' . h((string)cfg('bic')) . '</td></tr>'
          . '<tr><td style="color:#8a837c;">Montant</td><td>' . h($amount) . '</td></tr>'
          . '<tr><td style="color:#8a837c;">Libellé</td><td style="font-family:Menlo,Consolas,monospace;font-weight:bold;color:#9a6e48;">' . h($ref) . '</td></tr></table>';
    } else {
        $how_txt = "Vous avez choisi de régler au salon. Présentez-vous à " . cfg('shop_address') . " en indiquant la référence $ref pour payer $amount.";
        $how_html = '<p>Vous avez choisi de régler <strong>directement au salon</strong>. Présentez-vous à ' . h((string)cfg('shop_address')) . ' en indiquant la référence <strong>' . h($ref) . '</strong> pour payer <strong>' . h($amount) . '</strong>.</p>';
    }

    $text = "Bonjour {$c['buyer_name']},\n\nVotre commande de carte cadeau de $amount (référence $ref) a bien été enregistrée. Elle est en attente de validation du paiement.\n\n$how_txt\n\n"
          . ($virement ? "Dès réception de votre virement, nous validerons votre commande et vous enverrons votre carte cadeau par e-mail.\n" : "Dès que le paiement sera effectué au salon, vous recevrez votre carte cadeau par e-mail.\n")
          . "\nMontrouge Beauté";

    $html = mail_shell('Votre commande est enregistrée',
        '<p>Bonjour ' . h($c['buyer_name']) . ',</p>'
      . '<p>Votre commande de carte cadeau de <strong>' . h($amount) . '</strong> a bien été enregistrée. Elle est <strong>en attente de validation du paiement</strong>.</p>'
      . '<p style="margin:16px 0 4px;color:#8a837c;font-size:12px;letter-spacing:2px;text-transform:uppercase;">Référence de commande</p>'
      . '<p style="margin:0 0 18px;font-family:Menlo,Consolas,monospace;font-size:24px;font-weight:bold;color:#9a6e48;">' . h($ref) . '</p>'
      . $how_html
      . '<p>' . ($virement
            ? 'Dès réception de votre virement, nous validerons votre commande et vous enverrons <strong>votre carte cadeau par e-mail</strong>.'
            : 'Dès que le paiement sera effectué au salon, vous recevrez <strong>votre carte cadeau par e-mail</strong>.') . '</p>'
      . '<p>À très bientôt,<br>Montrouge Beauté</p>');

    return send_mail($c['buyer_email'], "Commande de carte cadeau $ref : en attente de paiement", $text, $html);
}

/** Notification interne au salon. */
function notify_shop_new_order(array $c): bool {
    $mode = $c['source'] === 'web_virement' ? 'virement' : 'paiement au salon';
    return send_mail((string)cfg('shop_email'),
        "Nouvelle commande carte cadeau {$c['reference']} : " . eur((int)$c['amount_cents']),
        "{$c['buyer_name']} <{$c['buyer_email']}> a commandé une carte de " . eur((int)$c['amount_cents']) . " ($mode).\nRéférence : {$c['reference']}\n\nÀ valider dans : " . cfg('site_url') . "/admin/");
}

/** E-mail 2 : paiement validé, carte virtuelle. */
function notify_card_validated(array $c): bool {
    $url = cfg('site_url') . '/carte.php?c=' . urlencode($c['code']);
    $amount = eur((int)$c['amount_cents']);
    $text = "Bonjour {$c['buyer_name']},\n\nNous avons bien reçu votre paiement : votre carte cadeau de $amount est validée.\n\n"
          . "Code : {$c['code']}\nValable jusqu'au " . fmt_date($c['expires_on']) . "\n\n"
          . "Voir / imprimer la carte : $url\n\n"
          . "Vous pouvez la transférer au destinataire. Elle se présente au salon, imprimée ou sur téléphone, pour régler les prestations. Réservation : https://www.planity.com/montrouge-beaute-92120\n\nMontrouge Beauté";
    $html = mail_shell('Votre carte cadeau est prête',
        '<p>Bonjour ' . h($c['buyer_name']) . ',</p>'
      . '<p>Nous avons bien reçu votre paiement : votre carte cadeau de <strong>' . h($amount) . '</strong> est <strong>validée</strong>. La voici :</p>'
      . mail_card_html($c)
      . btn($url, 'Voir et imprimer la carte')
      . '<p>Vous pouvez transférer cet e-mail au destinataire. La carte se présente au salon, imprimée ou sur téléphone, pour régler les prestations. Le solde est mis à jour après chaque utilisation.</p>'
      . '<p><a href="https://www.planity.com/montrouge-beaute-92120" style="color:#9a6e48;">Réserver un rendez-vous</a></p>'
      . '<p>Merci pour votre confiance,<br>Montrouge Beauté</p>');
    return send_mail($c['buyer_email'], 'Votre carte cadeau Montrouge Beauté', $text, $html);
}
