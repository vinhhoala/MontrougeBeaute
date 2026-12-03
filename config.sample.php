<?php
// Copier en config.php (jamais commité) et remplir.
return [
    // Mot de passe admin — générer le hash avec :
    //   php -r "echo password_hash('VOTRE_MOT_DE_PASSE', PASSWORD_DEFAULT), PHP_EOL;"
    'admin_user'          => 'admin',
    'admin_password_hash' => '',

    'site_url'   => 'https://montrouge-beaute.com',
    'shop_email' => 'contact@montrouge-beaute.com', // reçoit les notifications de commande
    'mail_from'  => 'noreply@montrouge-beaute.com',

    // Coordonnées bancaires affichées au client pour le virement
    'iban'         => 'FR76 XXXX XXXX XXXX XXXX XXXX XXX',
    'bic'          => 'XXXXXXXX',
    'account_name' => 'SAS MAISON LAPHAM',

    'shop_address' => 'Montrouge Beauté, 57 Rue Gabriel Péri, 92120 Montrouge',
    'validity_months' => 12,        // durée de validité à partir de la validation du paiement
    'min_amount' => 20,             // en euros
    'max_amount' => 500,
    'presets'    => [30, 50, 80, 100],
];
