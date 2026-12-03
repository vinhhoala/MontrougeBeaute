<?php
declare(strict_types=1);
// Page de la carte (lien envoyé à l'acheteur après validation). Le code secret fait office de clé d'accès.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/card.php';
security_headers();
header('X-Robots-Tag: noindex, nofollow');

$st = db()->prepare("SELECT * FROM cards WHERE code = ? AND status <> 'pending'");
$st->execute([norm_code((string)($_GET['c'] ?? ''))]);
$card = $st->fetch();
if (!$card) http_response_code(404);
?><!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title>Votre carte cadeau – Montrouge Beauté</title>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,600&family=Raleway:wght@400;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="css/style.css">
  <link rel="stylesheet" href="css/giftcard.css">
</head>
<body class="gc-page"><div class="gc-wrap">
  <div class="gc-nav"><a href="/">Montrouge Beauté</a></div>
<?php if (!$card): ?>
  <h1>Carte introuvable</h1>
  <p class="gc-lead">Ce lien n'est pas valide, ou le paiement n'a pas encore été confirmé.</p>
<?php else: ?>
  <h1>Votre carte cadeau</h1>
  <p class="gc-lead">Présentez ce code (ou cette page) au salon pour régler vos prestations. Le solde se met à jour après chaque utilisation.</p>
  <?= render_card($card) ?>
  <p class="gc-noprint" style="margin-top:24px">
    <button class="gc-btn" onclick="window.print()">Imprimer / enregistrer en PDF</button>
    <a class="gc-btn gc-btn--ghost" href="https://www.planity.com/montrouge-beaute-92120" target="_blank" rel="noopener">Réserver un rendez-vous</a>
  </p>
<?php endif; ?>
</div></body></html>
