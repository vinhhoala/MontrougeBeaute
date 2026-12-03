<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Informations légales : valeurs par défaut, surchargées par 'legal' => [...] dans config.php. */
function legal(string $k): string {
    static $d = [
        'name'      => 'SAS MAISON LAPHAM',
        'brand'     => 'Montrouge Beauté',
        'form'      => 'Société par actions simplifiée (SAS)',
        'capital'   => '',
        'siren'     => '102 970 829',
        'vat'       => 'FR91 102 970 829',
        'rcs'       => '',
        'seat'      => "19 avenue de l'Yser, 78800 Houilles",
        'salon'     => '57 Rue Gabriel Péri, 92120 Montrouge',
        'director'  => '',
        'email'     => 'contact@montrouge-beaute.com',
        'phone'     => '07 82 39 88 66',
        'host'      => 'LWS (Groupe LWS SARL), 2 rue Jules Ferry, 88190 Golbey, France',
        'host_site' => 'https://www.lws.fr',
        'updated'   => '3 décembre 2026',
    ];
    $over = cfg('legal');
    if (is_array($over) && isset($over[$k]) && $over[$k] !== '') return (string)$over[$k];
    return $d[$k] ?? '';
}

function legal_head(string $title, string $desc): void { ?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= h($title) ?> – Montrouge Beauté</title>
  <meta name="description" content="<?= h($desc) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,600;0,700;1,400;1,600&family=Raleway:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="css/style.css">
  <link rel="stylesheet" href="css/giftcard.css">
</head>
<body class="gc-page">
<div class="gc-wrap">
  <div class="gc-nav"><a href="/">Montrouge Beauté</a><a class="back" href="/">← Retour au site</a></div>
  <div class="legal">
  <h1><?= h($title) ?></h1>
  <p class="gc-lead">Dernière mise à jour : <?= h(legal('updated')) ?></p>
<?php }

function legal_foot(): void { ?>
  </div>
  <p class="legal-links"><a href="mentions-legales.php">Mentions légales</a> · <a href="confidentialite.php">Politique de confidentialité</a></p>
</div>
</body>
</html>
<?php }
